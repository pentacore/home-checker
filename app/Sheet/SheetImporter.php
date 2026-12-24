<?php

declare(strict_types=1);

namespace App\Sheet;

use App\Audit\Audit;
use App\Costs\ContributionKind;
use App\Costs\CostGroup;
use App\Costs\CostItem;
use App\Costs\CostMonth;
use App\Costs\CostMonthLine;
use App\Costs\Exceptions\MonthAlreadyExists;
use App\Costs\Exceptions\MonthCannotBePlanned;
use App\Costs\Exceptions\MonthCannotClose;
use App\Costs\Exceptions\MonthInFuture;
use App\Costs\HouseholdDefaults;
use App\Costs\LineConverter;
use App\Costs\LineSource;
use App\Costs\MonthCloser;
use App\Costs\MonthEditor;
use App\Costs\MonthKey;
use App\Costs\MonthOpener;
use App\Costs\MonthRefresher;
use App\Costs\MonthStatus;
use App\Costs\SplitRule;
use App\Costs\StoredMonthView;
use App\Households\Household;
use App\Households\MemberIncome;
use App\Models\User;
use App\Money\Money;
use App\Utilities\ElectricityInputs;
use App\Utilities\MeteredInputs;
use App\Utilities\UtilityCalculator;
use App\Utilities\UtilityKind;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * The one-off import of the household sheet: the incomes, the recurring costs with their versions, and a closed month
 * for every month of the sheet before the current one, frozen at the sheet's own values.
 *
 * It builds all of it through the models and services the app uses, so the split, the transfer and the totals of an
 * imported month are worked out by the same code as any other. Where the sheet disagrees with the calculation it is
 * kept as visible data and not as a silent difference: the loan the sheet typed in by hand is an actual over the plan
 * with the part from savings and its comment, the electricity and water the sheet looked up from an earlier row are
 * lines marked as carried forward, and a partner amount that differs from the calculated transfer is an override with
 * the reason. Every month is then set against the sheet's total.
 *
 * All of it runs in one transaction. A dry run, and an import with a total that differs from the sheet beyond the
 * sheet's own whole-krona rounding, are rolled back after the report is made.
 */
final readonly class SheetImporter
{
    /** The note of a utility line whose figure the sheet looked up from an earlier month. Stored data, never translated. */
    public const string CARRIED_FORWARD = 'Carried forward in the sheet';

    /** The sheet rounds its apartment and electricity columns to a whole krona, which a month's total may differ by, each. */
    private const int ROUNDED_COLUMNS = 2;

    private const string LOAN_ITEM = 'Lån';

    private const string ELECTRICITY_ITEM = 'El';

    private const string WATER_ITEM = 'Vatten';

    private const string WATER_UNIT = 'm³';

    private const string HOUSING_GROUP = 'Boende';

    private const string LOAN_GROUP = 'Lån';

    private const string UTILITY_GROUP = 'El & vatten';

    /** The first month of the sheet gave the partner a fixed share of its total, rounded up to ten kronor. */
    private const int FIRST_MONTH_PERCENT = 36;

    public function __construct(
        private MonthOpener $opener,
        private MonthCloser $closer,
        private MonthEditor $editor,
        private LineConverter $converter,
        private MonthRefresher $refresher,
    ) {}

    /**
     * Imports the sheet into a household that has no costs yet, up to and including the month `$through`, and never a
     * month from the current one on. Returns how every month compares with the sheet.
     *
     * @throws SheetImportFailed when the household or the sheet is not fit for it; nothing is written
     */
    public function import(SheetData $data, Household $household, CarbonImmutable $through, bool $dryRun): ParityReport
    {
        $current = CarbonImmutable::now()->startOfMonth();
        $last = $through->startOfMonth()->min($current->subMonthNoOverflow());

        DB::beginTransaction();

        try {
            $report = $this->run($data, $household, $current, $last);
        } catch (Throwable $throwable) {
            DB::rollBack();

            throw $throwable;
        }

        $keep = ! $dryRun && ! $report->hasUnexplainedDifference();

        if ($keep) {
            DB::commit();
        } else {
            DB::rollBack();
        }

        return $report->withWritten($keep);
    }

    /**
     * @throws SheetImportFailed
     */
    private function assertReady(SheetData $data, Household $household, CarbonImmutable $last): void
    {
        try {
            $this->twoMembers($household);
        } catch (MonthCannotBePlanned $monthCannotBePlanned) {
            throw SheetImportFailed::because($monthCannotBePlanned->getMessage());
        }

        throw_if($household->costItems()->exists(), SheetImportFailed::alreadyHasCosts());
        throw_if($household->base_currency !== SheetData::CURRENCY, SheetImportFailed::notKronor($household->base_currency));
        throw_if($last->lessThan($data->firstMonth), SheetImportFailed::noMonthToImport($data->firstMonth, $last));

        // A month the household opened itself would be opened a second time; only a month from the current one on may exist.
        $existing = $household->costMonths()
            ->whereBetween('month', [$data->firstMonth->toDateString(), $last->toDateString()])
            ->orderBy('month')
            ->first();

        if ($existing instanceof CostMonth) {
            throw SheetImportFailed::monthExists($existing->month);
        }
    }

    /**
     * @throws SheetImportFailed when the household or the sheet is not fit for it
     */
    private function run(SheetData $data, Household $household, CarbonImmutable $current, CarbonImmutable $last): ParityReport
    {
        // The first lock, before the incomes: the import can give the partner a contribution, which no month may open past.
        // Whether the household is fit for the import, and who pays, is what it says once nothing else can change it.
        Household::lockAgainstOpening($household->id);
        $household->refresh();
        $this->assertReady($data, $household, $last);

        [$payer, $partner] = $this->twoMembers($household);
        $this->importIncomes($data, $payer, $partner);
        $this->ensureContribution($household, $partner, $data->firstMonth);

        $rulesMonths = $this->monthsBetween($data->firstMonth, $current);
        $items = $this->importItems($data, $household, $rulesMonths);
        $readings = $this->importReadings($data, $items, $current);
        $this->refreshOpenMonths($household);

        $report = [];

        foreach ($this->monthsBetween($data->firstMonth, $last) as $month) {
            $report[] = $this->importMonth($data, $household, $payer, $partner, $readings, $month);
        }

        Audit::record($household, 'sheet_imported', [], ['through' => MonthKey::format($last), 'months' => count($report)]);

        return new ParityReport($report, true);
    }

    /**
     * The payer's and the partner's income from the first month of the sheet, each kept as it is when the income in
     * force for the member at that month is equal to the sheet's.
     *
     * @throws SheetImportFailed when a member has no income in force at the first month, or one that differs
     */
    private function importIncomes(SheetData $data, User $payer, User $partner): void
    {
        foreach ([[$payer, $data->payerIncome], [$partner, $data->partnerIncome]] as [$member, $income]) {
            $existing = MemberIncome::query()->where('user_id', $member->id)->orderBy('valid_from')->get();

            if ($existing->isEmpty()) {
                MemberIncome::query()->create(['user_id' => $member->id, 'amount' => $income, 'valid_from' => $data->firstMonth]);

                continue;
            }

            // The income in force at the first month is the latest one that has begun by then, not just any equal one.
            $inForce = $existing->last(fn (MemberIncome $stored): bool => $stored->valid_from->toDateString() <= $data->firstMonth->toDateString());

            throw_unless($inForce instanceof MemberIncome && $inForce->amount->equals($income), SheetImportFailed::differentIncome($member->name, ($inForce ?? $existing->firstOrFail())->amount, $income, $data->firstMonth));
        }
    }

    /**
     * The household's payer and its other active member, the two people the sheet is about.
     *
     * @return array{0: User, 1: User}
     *
     * @throws MonthCannotBePlanned when the household has no payer or not exactly two active members
     */
    private function twoMembers(Household $household): array
    {
        $members = $household->members()->whereNull('deactivated_at')->orderBy('id')->get();
        $payer = $members->firstWhere('id', $household->payer_id) ?? throw MonthCannotBePlanned::noPayer();
        $partner = $members->first(fn (User $member): bool => $member->id !== $payer->id);

        return $partner instanceof User && $members->count() === 2 ? [$payer, $partner] : throw MonthCannotBePlanned::notTwoMembers();
    }

    /**
     * Gives the partner a share of the costs when no contribution of theirs is in force at the first month of the sheet: from
     * then on, or since always for a partner who has no contribution at all.
     */
    private function ensureContribution(Household $household, User $partner, CarbonImmutable $firstMonth): void
    {
        if ($partner->contributions()->where('valid_from', '<=', $firstMonth->toDateString())->exists()) {
            return;
        }

        $partner->contributions()->create([
            'kind' => ContributionKind::Share,
            'currency' => $household->base_currency,
            'valid_from' => $partner->contributions()->exists() ? $firstMonth->toDateString() : MonthKey::FIRST_DAY,
        ]);
    }

    /**
     * Creates the cost items of the sheet with a version at the first month an item has a figure and at every month it
     * changes, through the current month.
     *
     * @param  list<CarbonImmutable>  $months  The first month of the sheet through the current one.
     * @return array<string, CostItem> The items by name.
     *
     * @throws SheetImportFailed when two costs share a name
     */
    private function importItems(SheetData $data, Household $household, array $months): array
    {
        HouseholdDefaults::seed($household);
        $currency = $household->base_currency;
        $items = [];

        foreach ($this->plans($data, $months) as $plan) {
            throw_if(isset($items[$plan['name']]), SheetImportFailed::duplicateName($plan['name']));

            $item = $household->costItems()->create([
                'cost_group_id' => $this->group($household, $plan['group'])->id,
                'name' => $plan['name'],
                'currency' => $currency,
                'utility_kind' => $plan['kind'],
                'utility_unit' => $plan['unit'],
            ]);

            foreach ($plan['versions'] as $version) {
                $item->versions()->create([
                    'amount_minor' => $version['amount'],
                    'currency' => $currency,
                    'split_rule' => $plan['rule'],
                    'valid_from' => $version['month'],
                ]);
            }

            $items[$plan['name']] = $item;
        }

        return $items;
    }

    /**
     * The costs the sheet has, in the order of its tabs, each with the versions its figures make.
     *
     * @param  list<CarbonImmutable>  $months
     * @return list<array{name: string, group: string, kind: UtilityKind|null, unit: string|null, rule: SplitRule, versions: list<array{month: CarbonImmutable, amount: int|null}>}>
     */
    private function plans(SheetData $data, array $months): array
    {
        $plans = [];

        foreach ($data->housing as $name => $cells) {
            $plans[] = ['name' => $name, 'group' => self::HOUSING_GROUP, 'kind' => null, 'unit' => null, 'rule' => SplitRule::IncomeShare, 'versions' => $this->versions($this->minors($cells), $months)];
        }

        $loan = array_map(fn (array $row): int => $row['planned']->minor, $data->loan);
        $plans[] = ['name' => self::LOAN_ITEM, 'group' => self::LOAN_GROUP, 'kind' => null, 'unit' => null, 'rule' => SplitRule::IncomeShare, 'versions' => $this->versions($loan, $months)];

        // A utility has one version, with no amount: what it costs comes from the readings.
        $utility = [['month' => $data->firstMonth, 'amount' => null]];
        $plans[] = ['name' => self::ELECTRICITY_ITEM, 'group' => self::UTILITY_GROUP, 'kind' => UtilityKind::Electricity, 'unit' => null, 'rule' => SplitRule::Equal, 'versions' => $utility];
        $plans[] = ['name' => self::WATER_ITEM, 'group' => self::UTILITY_GROUP, 'kind' => UtilityKind::Metered, 'unit' => self::WATER_UNIT, 'rule' => SplitRule::Equal, 'versions' => $utility];

        foreach ($data->services as $name => $cells) {
            $plans[] = ['name' => $name, 'group' => HouseholdDefaults::FALLBACK_GROUP, 'kind' => null, 'unit' => null, 'rule' => SplitRule::Equal, 'versions' => $this->versions($this->minors($cells), $months)];
        }

        return array_values(array_filter($plans, static fn (array $plan): bool => $plan['versions'] !== []));
    }

    /**
     * @param  array<string, Money|null>  $cells
     * @return array<string, int|null>
     */
    private function minors(array $cells): array
    {
        return array_map(static fn (?Money $money): ?int => $money?->minor, $cells);
    }

    /**
     * The versions an item's figures make: one at the first month with a figure and one at every month it differs from
     * the month before. A month the sheet has no row for takes the last row's figure, as the sheet looks it up; a
     * blank cell after the first figure is a zero.
     *
     * @param  array<string, int|null>  $rows  The item's figure in each month that has a row, null for a blank cell.
     * @param  list<CarbonImmutable>  $months
     * @return list<array{month: CarbonImmutable, amount: int|null}>
     */
    private function versions(array $rows, array $months): array
    {
        $versions = [];
        $started = false;
        $figure = null;
        $previous = null;

        foreach ($months as $month) {
            $key = $month->toDateString();

            if (array_key_exists($key, $rows)) {
                $figure = $rows[$key];
            }

            if ($figure === null && ! $started) {
                continue;
            }

            $started = true;
            $amount = $figure ?? 0;

            if ($amount !== $previous) {
                $versions[] = ['month' => $month, 'amount' => $amount];
                $previous = $amount;
            }
        }

        return $versions;
    }

    private function group(Household $household, string $name): CostGroup
    {
        $group = $household->costGroups()->where('name', $name)->first();

        if ($group instanceof CostGroup) {
            return $group;
        }

        // A household that renamed a default group gets it back, as the import needs it.
        return $household->costGroups()->create([
            'name' => $name,
            'sort_order' => ((int) $household->costGroups()->max('sort_order')) + 1,
            'default_split_rule' => HouseholdDefaults::GROUPS[$name] ?? SplitRule::Equal,
        ]);
    }

    /**
     * Saves the readings of the El and Vatten rows that have inputs of their own, through the current month. A row
     * whose inputs add up to nothing is no reading: it would only drag the estimates of the months after it down.
     *
     * @param  array<string, CostItem>  $items
     * @return array<string, array<string, true>> The months that have a reading, by item name.
     */
    private function importReadings(SheetData $data, array $items, CarbonImmutable $current): array
    {
        $saved = [];
        $rows = [
            self::ELECTRICITY_ITEM => [UtilityKind::Electricity, $data->electricity],
            self::WATER_ITEM => [UtilityKind::Metered, $data->water],
        ];

        foreach ($rows as $name => [$kind, $inputsByMonth]) {
            $item = $items[$name];

            /** @var ElectricityInputs|MeteredInputs $inputs */
            foreach ($inputsByMonth as $key => $inputs) {
                $month = CarbonImmutable::parse($key);
                $total = UtilityCalculator::total($kind, $inputs, $item->currency);

                if ($month->greaterThan($current) || $total->isZero()) {
                    continue;
                }

                $item->readings()->create(['month' => $month, 'inputs' => $inputs->toArray(), 'total' => $total]);
                $saved[$name][$key] = true;
            }
        }

        return $saved;
    }

    /**
     * Brings the household's open months, the current one if the daily command opened it before the import, in line
     * with the readings just saved: their utility lines were made when there were none and would stay at nothing.
     */
    private function refreshOpenMonths(Household $household): void
    {
        $months = CostMonth::query()
            ->where('household_id', $household->id)
            ->where('status', MonthStatus::Open->value)
            ->orderBy('month')
            ->get();

        $this->refresher->refreshAll($household, $months);
    }

    /**
     * Opens a month from the rules, sets its lines to what the sheet says where the rules do not, settles its transfer
     * and closes it, and sets it against the sheet.
     *
     * @param  array<string, array<string, true>>  $readings
     */
    private function importMonth(SheetData $data, Household $household, User $payer, User $partner, array $readings, CarbonImmutable $month): ParityMonth
    {
        $key = $month->toDateString();
        $sheet = $data->overview[$key] ?? throw SheetImportFailed::noRow($month);

        try {
            $opened = $this->opener->open($household, $month);
            $this->settleLines($data, $opened, $readings, $key);

            $stored = CostMonth::query()->with(['household', ...StoredMonthView::RELATIONS])->findOrFail($opened->id);
            $transfers = StoredMonthView::of($stored)->split->transfers;

            // The sheet knows two people: the months it gives are only theirs when nobody else takes part.
            throw_unless(
                count($transfers) === 1 && $transfers[0]->userId === $partner->id && $transfers[0]->kind === ContributionKind::Share,
                SheetImportFailed::notDividedBetweenTwo($partner->name, $month),
            );

            $calculated = $transfers[0]->calculated;
            $reason = null;

            if (! $calculated->equals($sheet['partner'])) {
                $reason = $month->equalTo($data->firstMonth) && $this->isFirstMonthShare($sheet['partner'], $sheet['total'])
                    ? sprintf(
                        'Imported from the sheet, which gave %s kr (%d %% of its total of %s kr, rounded up to ten); the calculation gives %s kr.',
                        SheetData::formatKronor($sheet['partner']),
                        self::FIRST_MONTH_PERCENT,
                        SheetData::formatKronor($sheet['total']),
                        SheetData::formatKronor($calculated),
                    )
                    : sprintf(
                        'Imported from the sheet, which gave %s kr; the calculation gives %s kr.',
                        SheetData::formatKronor($sheet['partner']),
                        SheetData::formatKronor($calculated),
                    );
                $stored = $this->editor->update($stored, $partner, ['override' => ['amount_minor' => $sheet['partner']->minor, 'reason' => $reason]]);
            }

            $closed = $this->closer->close($stored, $payer);
        } catch (MonthCannotBePlanned|MonthCannotClose|MonthAlreadyExists|MonthInFuture $exception) {
            throw SheetImportFailed::monthFailed($month, $exception->getMessage());
        } catch (ValidationException $invalid) {
            throw SheetImportFailed::monthFailed($month, implode(' ', $invalid->validator->errors()->all()));
        }

        $appTotal = Money::of((int) $closed->shared_total_minor, $household->base_currency);
        $difference = abs($appTotal->minor - $sheet['total']->minor);
        $problems = $difference >= 100 * self::ROUNDED_COLUMNS ? [$this->differenceMessage($sheet['total'], $appTotal)] : [];
        $problems = [...$problems, ...$this->groupDifferences($closed, $sheet['groups'])];

        $unexplained = $problems !== [];

        return new ParityMonth(
            month: $month,
            sheetTotal: $sheet['total'],
            appTotal: $appTotal,
            sheetTransfer: $sheet['partner'],
            appCalculatedTransfer: $calculated,
            overridden: $reason !== null,
            explanation: $unexplained ? implode(' ', $problems) : $reason,
            unexplained: $unexplained,
        );
    }

    /**
     * Whether the sheet's partner amount is the first month's fixed share of its total, rounded up to ten kronor.
     */
    private function isFirstMonthShare(Money $partner, Money $total): bool
    {
        // Ten kronor are 1 000 öre; the percentage is applied in integers and rounded up to the next 1 000 öre.
        $share = intdiv($total->minor * self::FIRST_MONTH_PERCENT + 100 * 1000 - 1, 100 * 1000) * 1000;

        return $total->minor > 0 && $partner->minor === $share;
    }

    /**
     * The group columns of the overview set against the closed month's lines: Avgift against the lines of Boende, Lån
     * of Lån and Övrigt of Övrigt, El and Vatten against their items' lines, each line counted as it counts in the total
     * (less what comes from savings). Each column is one figure the sheet may have rounded to a whole krona, so a
     * difference of a krona or more is not explained. A column the overview does not have is not compared.
     *
     * @param  array<string, Money>  $sheetGroups  By column name.
     * @return list<string> What differs, a sentence per column.
     */
    private function groupDifferences(CostMonth $closed, array $sheetGroups): array
    {
        $lines = $closed->lines()->get();
        $columns = [
            'Avgift' => ['group_name', self::HOUSING_GROUP],
            'Lån' => ['group_name', self::LOAN_GROUP],
            'El' => ['item_name', self::ELECTRICITY_ITEM],
            'Vatten' => ['item_name', self::WATER_ITEM],
            'Övrigt' => ['group_name', HouseholdDefaults::FALLBACK_GROUP],
        ];
        $problems = [];

        foreach ($columns as $column => [$field, $name]) {
            $sheet = $sheetGroups[$column] ?? null;

            if (! $sheet instanceof Money) {
                continue;
            }

            $app = $lines->where($field, $name)->sum(fn (CostMonthLine $line): int => (int) $line->base_minor - $line->from_savings_minor);

            if (abs($app - $sheet->minor) >= 100) {
                $problems[] = __("The sheet's :column is :sheet kr and the lines of :name add up to :app kr.", [
                    'column' => $column,
                    'sheet' => SheetData::formatKronor($sheet),
                    'name' => $name,
                    'app' => SheetData::formatKronor(Money::of($app, $closed->household->base_currency)),
                ]);
            }
        }

        return $problems;
    }

    private function differenceMessage(Money $sheet, Money $app): string
    {
        return __('The sheet totals :sheet and the lines add up to :app.', ['sheet' => SheetData::formatKronor($sheet), 'app' => SheetData::formatKronor($app)]);
    }

    /**
     * Sets the lines of an opened month the rules cannot make: a utility without a reading of its own is a line at the
     * sheet's value, and the loan the sheet typed in by hand is an actual over the plan with the part from savings.
     *
     * @param  array<string, array<string, true>>  $readings
     */
    private function settleLines(SheetData $data, CostMonth $month, array $readings, string $key): void
    {
        $month->load('lines.item');
        $overview = $data->overview[$key];
        $loan = $data->loan[$key] ?? null;

        foreach ($month->lines as $line) {
            $name = $line->item?->name;

            if ($name === self::ELECTRICITY_ITEM || $name === self::WATER_ITEM) {
                $this->settleUtility($line, $name === self::ELECTRICITY_ITEM ? $overview['electricity'] : $overview['water'], isset($readings[$name][$key]), array_key_exists($key, $name === self::ELECTRICITY_ITEM ? $data->electricity : $data->water));
            } elseif ($name === self::LOAN_ITEM && $loan !== null && $loan['hardcoded']) {
                $line->actual_minor = $loan['total']->plus($loan['savings'])->minor;
                // Explicitly, like `LineEditor`: the saving hook only looks at a changed amount, and this one may equal the bank's.
                $line->actual_from_mortgage = false;
                $line->from_savings_minor = $loan['savings']->minor;
                $line->note = $loan['comment'];
                $this->converter->convert($line);
                $line->save();
            }
        }
    }

    /**
     * A utility month with a reading is already its total. Without one, the line is the sheet's value, from the sheet;
     * with the note when the sheet had no row of its own and looked an earlier one up.
     */
    private function settleUtility(CostMonthLine $line, Money $value, bool $hasReading, bool $hasRow): void
    {
        if ($hasReading) {
            return;
        }

        $line->planned_minor = $value->minor;
        $line->actual_minor = $value->minor;
        $line->actual_from_mortgage = false;
        $line->source = LineSource::Sheet;
        $line->note = $hasRow ? null : self::CARRIED_FORWARD;

        $this->converter->convert($line);
        $line->save();
    }

    /**
     * The first day of each month from `$from` through `$to`.
     *
     * @return list<CarbonImmutable>
     */
    private function monthsBetween(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $months = [];

        for ($month = $from->startOfMonth(); $month->lessThanOrEqualTo($to); $month = $month->addMonthNoOverflow()) {
            $months[] = $month;
        }

        return $months;
    }
}
