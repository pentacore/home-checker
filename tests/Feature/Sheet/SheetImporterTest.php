<?php

declare(strict_types=1);

use App\Audit\Audit;
use App\Costs\ContributionKind;
use App\Costs\CostGroup;
use App\Costs\CostItem;
use App\Costs\CostItemVersion;
use App\Costs\CostMonth;
use App\Costs\CostMonthLine;
use App\Costs\CostMonthMember;
use App\Costs\Events\CostRulesChanged;
use App\Costs\LineSource;
use App\Costs\MonthOpener;
use App\Costs\MonthStatus;
use App\Costs\SplitRule;
use App\Households\Household;
use App\Households\MemberContribution;
use App\Households\MemberIncome;
use App\Models\User;
use App\Money\Money;
use App\Sheet\ParityReport;
use App\Sheet\SheetData;
use App\Sheet\SheetImporter;
use App\Sheet\SheetImportFailed;
use App\Utilities\UtilityEstimator;
use App\Utilities\UtilityKind;
use App\Utilities\UtilityReading;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\Support\FakeWorkbook;

beforeEach(function (): void {
    $this->travelTo('2026-12-17 10:00:00');

    $this->household = Household::factory()->create(['name' => 'Home', 'transfer_rounding_minor' => 10000]);
    $this->sam = User::factory()->inHousehold($this->household)->create(['name' => 'Sam']);
    $this->alex = User::factory()->inHousehold($this->household)->create(['name' => 'Alex']);
    $this->household->update(['payer_id' => $this->sam->id]);
});

/**
 * @param  array<string, list<list<mixed>>>|null  $sheets
 */
function runSheetImport(Household $household, ?array $sheets = null, string $through = '2026-11-01', bool $dryRun = false): ParityReport
{
    return resolve(SheetImporter::class)->import(
        SheetData::fromSheets($sheets ?? FakeWorkbook::sheets()),
        $household,
        CarbonImmutable::parse($through),
        $dryRun,
    );
}

function sheetItem(string $name): CostItem
{
    return CostItem::query()->where('name', $name)->with(['versions', 'group'])->firstOrFail();
}

/**
 * @return list<array{string, int|null}>
 */
function sheetVersions(string $name): array
{
    return sheetItem($name)->versions->sortBy('valid_from')->map(fn (CostItemVersion $version): array => [$version->valid_from->format('Y-m'), $version->amount_minor])->values()->all();
}

function sheetLine(string $month, string $item): CostMonthLine
{
    return CostMonthLine::query()
        ->whereHas('month', fn (Builder $query) => $query->where('month', $month.'-01'))
        ->where('item_name', $item)
        ->firstOrFail();
}

it('creates incomes, items and versions in the right groups and split rules', function (): void {
    runSheetImport($this->household);

    $incomes = MemberIncome::query()->orderBy('user_id')->get();
    $fee = sheetItem('Avgift till förening');
    $loan = sheetItem('Lån');
    $electricity = sheetItem('El');
    $water = sheetItem('Vatten');
    $broadband = sheetItem('Bredband');

    expect($incomes)->toHaveCount(2)
        ->and($incomes[0]->user_id)->toBe($this->sam->id)
        ->and($incomes[0]->amount->minor)->toBe(4100000)
        ->and($incomes[0]->valid_from->toDateString())->toBe('2026-08-01')
        ->and($incomes[1]->user_id)->toBe($this->alex->id)
        ->and($incomes[1]->amount->minor)->toBe(2200000)
        ->and($fee->group->name)->toBe('Boende')
        ->and($fee->versions->every(fn (CostItemVersion $version): bool => $version->split_rule === SplitRule::IncomeShare))->toBeTrue()
        ->and($loan->group->name)->toBe('Lån')
        ->and($loan->versions->every(fn (CostItemVersion $version): bool => $version->split_rule === SplitRule::IncomeShare))->toBeTrue()
        ->and($electricity->group->name)->toBe('El & vatten')
        ->and($electricity->utility_kind)->toBe(UtilityKind::Electricity)
        ->and($electricity->versions->sole()->amount_minor)->toBeNull()
        ->and($electricity->versions->sole()->split_rule)->toBe(SplitRule::Equal)
        ->and($water->group->name)->toBe('El & vatten')
        ->and($water->utility_kind)->toBe(UtilityKind::Metered)
        ->and($water->utility_unit)->toBe('m³')
        ->and($broadband->group->name)->toBe('Övrigt')
        ->and($broadband->versions->sole()->split_rule)->toBe(SplitRule::Equal)
        ->and(sheetItem('Parkering')->group->name)->toBe('Boende')
        ->and(CostItem::query()->pluck('currency')->unique()->all())->toBe(['SEK']);
});

it('creates versions only where a value changes', function (): void {
    runSheetImport($this->household);

    expect(sheetVersions('Avgift till förening'))->toBe([['2026-08', 400000], ['2026-11', 415000]])
        // Parking is blank before November, so it only exists from then on.
        ->and(sheetVersions('Parkering'))->toBe([['2026-11', 30000]])
        // The kindergarten fee is blank in September, which is a zero, and comes back in October.
        ->and(sheetVersions('Förskola'))->toBe([['2026-08', 135000], ['2026-09', 0], ['2026-10', 134000]])
        ->and(sheetVersions('Bredband'))->toBe([['2026-08', 29900]])
        ->and(sheetVersions('Bränsle'))->toBe([['2026-08', 91240]])
        ->and(sheetVersions('Inglasning'))->toBe([['2026-08', 28735]])
        // The loan has the tab's total, rounded to a whole krona, in every month but the hardcoded one, which has interest plus amortisation. December has no row of its own in the other tabs, but the loan tab has one.
        ->and(sheetVersions('Lån'))->toBe([['2026-08', 0], ['2026-09', 900000], ['2026-10', 899000], ['2026-11', 898000], ['2026-12', 897000]])
        ->and(sheetVersions('El'))->toBe([['2026-08', null]])
        ->and(sheetVersions('Vatten'))->toBe([['2026-08', null]]);
});

it('freezes closed months at the sheets values with a note on carried forward utilities', function (): void {
    runSheetImport($this->household);

    $months = CostMonth::query()->orderBy('month')->get();

    expect($months->map(fn (CostMonth $month): string => $month->month->format('Y-m'))->all())->toBe(['2026-08', '2026-09', '2026-10', '2026-11'])
        ->and($months->every(fn (CostMonth $month): bool => $month->status === MonthStatus::Closed))->toBeTrue()
        ->and($months->every(fn (CostMonth $month): bool => $month->closed_by === $this->sam->id && $month->payer_id === $this->sam->id && $month->participants->sole()->user_id === $this->alex->id))->toBeTrue()
        // October's electricity and water have rows of their own and come from their readings.
        ->and(sheetLine('2026-10', 'El')->actual_minor)->toBe(65300)
        ->and(sheetLine('2026-10', 'El')->source)->toBe(LineSource::Rule)
        ->and(sheetLine('2026-10', 'El')->note)->toBeNull()
        ->and(sheetLine('2026-10', 'Vatten')->actual_minor)->toBe(44000)
        // November has none: the sheet looked October's value up.
        ->and(sheetLine('2026-11', 'El')->actual_minor)->toBe(65300)
        ->and(sheetLine('2026-11', 'El')->source)->toBe(LineSource::Sheet)
        ->and(sheetLine('2026-11', 'El')->note)->toBe('Carried forward in the sheet')
        ->and(sheetLine('2026-11', 'Vatten')->actual_minor)->toBe(44000)
        ->and(sheetLine('2026-11', 'Vatten')->note)->toBe('Carried forward in the sheet')
        // August has a row of zeros: a line at the sheet's zero, with nothing carried forward.
        ->and(sheetLine('2026-08', 'El')->actual_minor)->toBe(0)
        ->and(sheetLine('2026-08', 'El')->source)->toBe(LineSource::Sheet)
        ->and(sheetLine('2026-08', 'El')->note)->toBeNull()
        // Frozen: the closed months hold their split.
        ->and(sheetLine('2026-11', 'Avgift till förening')->shares->sole()->ratio)->toBe('0.3492063492')
        ->and($months->last()->shared_total_minor)->toBe(1750675)
        ->and(UtilityReading::query()->count())->toBe(4);

    $reading = UtilityReading::query()->whereHas('item', fn (Builder $query) => $query->where('name', 'El'))->where('month', '2026-09-01')->sole();

    expect($reading->inputs)->toBe(['spot_ore' => '60', 'variable_ore' => '7', 'markup_ore' => '6', 'kwh' => '200', 'grid_fee_minor' => 25000])
        ->and($reading->total->minor)->toBe(43300);
});

it('carries the hardcoded loan month as an actual over plan with savings and a note', function (): void {
    runSheetImport($this->household);

    $september = sheetLine('2026-09', 'Lån');
    $october = sheetLine('2026-10', 'Lån');

    expect($september->planned_minor)->toBe(900000)
        ->and($september->actual_minor)->toBe(1700000)
        ->and($september->from_savings_minor)->toBe(400000)
        ->and($september->note)->toBe('Från sparande')
        ->and($october->planned_minor)->toBe(899000)
        ->and($october->actual_minor)->toBeNull()
        ->and($october->from_savings_minor)->toBe(0)
        ->and($october->note)->toBeNull()
        ->and(CostMonth::query()->where('month', '2026-09-01')->sole()->shared_total_minor)->toBe(1946175);
});

it('takes the mark of the bank figures away from a loan line it writes, also when the amount is the same', function (): void {
    // A line the bank's figures set (flagged) already holds the exact amount the sheet then states: the write changes nothing,
    // so the saving hook, which only looks at a changed amount, would leave the mark on a figure the sheet now vouches for.
    Event::listen('eloquent.created: '.CostMonthLine::class, function (CostMonthLine $line): void {
        if ($line->item_name === 'Lån' && $line->month->month->format('Y-m') === '2026-09') {
            DB::table('cost_month_lines')->where('id', $line->id)->update(['actual_minor' => 1700000, 'actual_from_mortgage' => true]);
        }
    });

    runSheetImport($this->household);

    $september = sheetLine('2026-09', 'Lån');

    expect($september->actual_minor)->toBe(1700000)
        ->and($september->actual_from_mortgage)->toBeFalse();
});

it('keeps the sheets transfer as an override with a reason where it differs from the calculation', function (): void {
    runSheetImport($this->household);

    $august = CostMonth::query()->where('month', '2026-08-01')->sole()->participants->sole();
    $september = CostMonth::query()->where('month', '2026-09-01')->sole()->participants->sole();

    expect($august->override_minor)->toBe(252000)
        ->and($august->calculated_minor)->toBe(280000)
        // The first month's 36 % is named as what it is.
        ->and($august->override_reason)->toBe('Imported from the sheet, which gave 2520 kr (36 % of its total of 6994 kr, rounded up to ten); the calculation gives 2800 kr.')
        // The sheet's September agrees with the calculation: nothing to override.
        ->and($september->override_minor)->toBeNull()
        ->and($september->override_reason)->toBeNull()
        ->and($september->calculated_minor)->toBe(700000)
        ->and(CostMonthMember::query()->whereNotNull('override_minor')->count())->toBe(1);
});

it('reports parity per month and flags an unexplained difference', function (): void {
    $report = runSheetImport($this->household);

    expect($report->months)->toHaveCount(4)
        ->and($report->hasUnexplainedDifference())->toBeFalse()
        ->and($report->written)->toBeTrue()
        ->and($report->months[0]->month->format('Y-m'))->toBe('2026-08')
        ->and($report->months[0]->sheetTotal->minor)->toBe(699400)
        // The apartment tab rounds its sum to a whole krona; the app counts the öre: 5 199,75 + 1 794.
        ->and($report->months[0]->appTotal->minor)->toBe(699375)
        ->and($report->months[0]->overridden)->toBeTrue()
        ->and($report->months[0]->sheetTransfer->minor)->toBe(252000)
        ->and($report->months[0]->appCalculatedTransfer->minor)->toBe(280000)
        ->and($report->months[0]->explanation)->toBe('Imported from the sheet, which gave 2520 kr (36 % of its total of 6994 kr, rounded up to ten); the calculation gives 2800 kr.')
        ->and($report->months[1]->overridden)->toBeFalse()
        ->and($report->months[1]->explanation)->toBeNull()
        ->and($report->months[1]->sheetTotal->minor)->toBe(1946200)
        ->and($report->months[1]->appTotal->minor)->toBe(1946175);

});

it('flags a total that differs from the sheet beyond its rounding', function (): void {
    $sheets = FakeWorkbook::sheets();
    // October's total in the sheet is 5 kr more than its lines add up to.
    $sheets['Översikt'][3][3] += 5;

    $report = runSheetImport($this->household, $sheets);

    expect($report->hasUnexplainedDifference())->toBeTrue()
        ->and($report->months[2]->unexplained)->toBeTrue()
        ->and($report->months[2]->sheetTotal->minor)->toBe(1707200)
        ->and($report->months[2]->appTotal->minor)->toBe(1706675)
        ->and($report->months[2]->explanation)->not->toBeNull()
        ->and($report->months[1]->unexplained)->toBeFalse()
        // An import with a difference nobody can explain is not kept.
        ->and($report->written)->toBeFalse()
        ->and(CostItem::query()->count())->toBe(0)
        ->and(CostMonth::query()->count())->toBe(0);
});

it('flags a month whose group columns differ from the lines of their groups, though its total agrees', function (): void {
    $sheets = FakeWorkbook::sheets();
    // September's sheet counts 300 kr of the apartment under Övrigt: the total is the same, the groups are not.
    $sheets['Översikt'][2][4] -= 300;
    $sheets['Översikt'][2][8] += 300;

    $report = runSheetImport($this->household, $sheets);

    expect($report->hasUnexplainedDifference())->toBeTrue()
        ->and($report->months[1]->sheetTotal->minor)->toBe($report->months[1]->appTotal->minor + 25)
        ->and($report->months[1]->unexplained)->toBeTrue()
        ->and($report->months[1]->explanation)->toBe("The sheet's Avgift is 4900 kr and the lines of Boende add up to 5199.75 kr. The sheet's Övrigt is 744 kr and the lines of Övrigt add up to 444 kr.")
        ->and($report->months[0]->unexplained)->toBeFalse()
        ->and($report->months[2]->unexplained)->toBeFalse()
        ->and($report->written)->toBeFalse()
        ->and(CostMonth::query()->count())->toBe(0);
});

it('flags a utility or loan column that differs from its line by a krona or more, and accepts less', function (int $column, int|float $change, bool $unexplained): void {
    $sheets = FakeWorkbook::sheets();
    // Moved from Övrigt, so October's total still agrees.
    $sheets['Översikt'][3][$column] += $change;
    $sheets['Översikt'][3][8] -= $change;

    $report = runSheetImport($this->household, $sheets);

    expect($report->months[2]->unexplained)->toBe($unexplained);
})->with([
    'loan off by a krona' => [5, 1, true],
    'electricity off by a krona' => [6, 1, true],
    'water off by a krona' => [7, -1, true],
    'water off by half a krona' => [7, 0.5, false],
]);

it('compares only the group columns the overview names in its header', function (): void {
    $sheets = FakeWorkbook::sheets();
    $sheets['Översikt'][0][4] = 'Fee';
    $sheets['Översikt'][2][4] -= 300;
    $sheets['Översikt'][2][8] += 300;

    $report = runSheetImport($this->household, $sheets);

    // Without its Avgift column the move shows only in Övrigt.
    expect($report->months[1]->unexplained)->toBeTrue()
        ->and($report->months[1]->explanation)->toBe("The sheet's Övrigt is 744 kr and the lines of Övrigt add up to 444 kr.");
});

it('is atomic', function (): void {
    $sheets = FakeWorkbook::sheets();
    // The sheet has no row for November, the last month: the months before it are done by then.
    unset($sheets['Översikt'][4]);
    $sheets['Översikt'] = array_values($sheets['Översikt']);

    expect(fn (): ParityReport => runSheetImport($this->household, $sheets))->toThrow(SheetImportFailed::class, '2026-11')
        ->and(CostItem::query()->count())->toBe(0)
        ->and(CostGroup::query()->count())->toBe(0)
        ->and(CostMonth::query()->count())->toBe(0)
        ->and(CostMonthLine::query()->count())->toBe(0)
        ->and(UtilityReading::query()->count())->toBe(0)
        ->and(MemberIncome::query()->count())->toBe(0)
        ->and(Audit::query()->where('event', 'sheet_imported')->count())->toBe(0);
});

it('refuses a second import', function (): void {
    runSheetImport($this->household);
    $items = CostItem::query()->count();
    $months = CostMonth::query()->count();

    expect(fn (): ParityReport => runSheetImport($this->household))->toThrow(SheetImportFailed::class, 'already has cost items')
        ->and(CostItem::query()->count())->toBe($items)
        ->and(CostMonth::query()->count())->toBe($months);
});

it('does nothing on a dry run', function (): void {
    $audits = Audit::query()->count();
    $report = runSheetImport($this->household, dryRun: true);

    expect($report->months)->toHaveCount(4)
        ->and($report->written)->toBeFalse()
        ->and($report->months[0]->overridden)->toBeTrue()
        ->and(CostItem::query()->count())->toBe(0)
        ->and(CostGroup::query()->count())->toBe(0)
        ->and(CostMonth::query()->count())->toBe(0)
        ->and(MemberIncome::query()->count())->toBe(0)
        ->and(Audit::query()->count())->toBe($audits);

    // Nothing is left behind, so a real import can follow.
    expect(runSheetImport($this->household)->written)->toBeTrue();
});

it('refuses a household without a payer or with one member', function (): void {
    $this->household->update(['payer_id' => null]);

    expect(fn (): ParityReport => runSheetImport($this->household))->toThrow(SheetImportFailed::class, 'no payer')
        ->and(CostItem::query()->count())->toBe(0)
        ->and(CostGroup::query()->count())->toBe(0);

    $this->household->update(['payer_id' => $this->sam->id]);
    $this->alex->update(['household_id' => Household::factory()->create()->id]);

    expect(fn (): ParityReport => runSheetImport($this->household))->toThrow(SheetImportFailed::class, 'exactly two members')
        ->and(CostItem::query()->count())->toBe(0)
        ->and(MemberIncome::query()->count())->toBe(0);
});

it('keeps an income equal to the sheets and aborts on a different one', function (): void {
    MemberIncome::factory()->for($this->sam)->create(['amount' => Money::of(4100000, 'SEK'), 'valid_from' => '2026-01-01']);

    runSheetImport($this->household);

    expect(MemberIncome::query()->where('user_id', $this->sam->id)->count())->toBe(1)
        ->and(MemberIncome::query()->where('user_id', $this->alex->id)->count())->toBe(1);

    $other = Household::factory()->create();
    $payer = User::factory()->inHousehold($other)->create();
    User::factory()->inHousehold($other)->create();
    $other->update(['payer_id' => $payer->id]);
    MemberIncome::factory()->for($payer)->create(['amount' => Money::of(3900000, 'SEK'), 'valid_from' => '2026-01-01']);

    expect(fn (): ParityReport => runSheetImport($other))->toThrow(SheetImportFailed::class, 'income')
        ->and($other->costItems()->count())->toBe(0);
});

it('aborts when an older equal income is superseded by a different one before the first month', function (): void {
    MemberIncome::factory()->for($this->sam)->create(['amount' => Money::of(4100000, 'SEK'), 'valid_from' => '2026-01-01']);
    MemberIncome::factory()->for($this->sam)->create(['amount' => Money::of(3900000, 'SEK'), 'valid_from' => '2026-06-01']);

    expect(fn (): ParityReport => runSheetImport($this->household))->toThrow(SheetImportFailed::class, 'Delete that income on the household settings page (an income can be deleted while it starts after the latest stored month) and import again.')
        ->and(CostItem::query()->count())->toBe(0)
        ->and(CostMonth::query()->count())->toBe(0)
        ->and(MemberIncome::query()->count())->toBe(2);
});

it('keeps an income in force at the first month that equals the sheets, whatever starts after it', function (): void {
    MemberIncome::factory()->for($this->sam)->create(['amount' => Money::of(3900000, 'SEK'), 'valid_from' => '2026-01-01']);
    MemberIncome::factory()->for($this->sam)->create(['amount' => Money::of(4100000, 'SEK'), 'valid_from' => '2026-07-01']);
    MemberIncome::factory()->for($this->sam)->create(['amount' => Money::of(4500000, 'SEK'), 'valid_from' => '2026-10-01']);

    runSheetImport($this->household);

    expect(MemberIncome::query()->where('user_id', $this->sam->id)->count())->toBe(3)
        ->and(CostMonth::query()->count())->toBe(4);
});

it('refuses a household that already has a month inside the import range', function (): void {
    CostMonth::factory()->for($this->household)->create(['month' => '2026-09-01']);

    expect(fn (): ParityReport => runSheetImport($this->household))->toThrow(SheetImportFailed::class, '2026-09')
        ->and(CostItem::query()->count())->toBe(0)
        ->and(MemberIncome::query()->count())->toBe(0)
        ->and(CostMonth::query()->count())->toBe(1);

    app()->setLocale('sv');

    expect(fn (): ParityReport => runSheetImport($this->household))->toThrow(SheetImportFailed::class, 'Hushållet har redan månaden');
});

it('does not mind an open month outside the import range', function (): void {
    CostMonth::factory()->for($this->household)->create(['month' => '2026-12-01']);
    MemberIncome::factory()->for($this->sam)->create(['amount' => Money::of(4100000, 'SEK'), 'valid_from' => '2026-08-01']);
    MemberIncome::factory()->for($this->alex)->create(['amount' => Money::of(2200000, 'SEK'), 'valid_from' => '2026-08-01']);

    expect(runSheetImport($this->household)->written)->toBeTrue();
});

it('maps a month the opener refuses to a failed import', function (string $refusal): void {
    // Something changes between the check and the opening of the first month, as the first cost is made.
    $done = false;
    Event::listen(CostRulesChanged::class, function () use (&$done, $refusal): void {
        if ($done) {
            return;
        }

        $done = true;

        if ($refusal === 'exists') {
            CostMonth::factory()->for($this->household)->create(['month' => '2026-08-01']);
        } else {
            $this->travelTo('2026-07-01 10:00:00');
        }
    });

    expect(fn (): ParityReport => runSheetImport($this->household))->toThrow(SheetImportFailed::class, '2026-08')
        ->and(CostItem::query()->count())->toBe(0)
        ->and(CostMonth::query()->count())->toBe(0)
        ->and(MemberIncome::query()->count())->toBe(0);
})->with(['the month exists' => 'exists', 'the month has not begun' => 'future']);

it('refuses a last month before the first month of the sheet', function (): void {
    expect(fn (): ParityReport => runSheetImport($this->household, through: '2026-07-01'))->toThrow(SheetImportFailed::class, '2026-07')
        ->and(CostItem::query()->count())->toBe(0)
        ->and(CostMonth::query()->count())->toBe(0)
        ->and(MemberIncome::query()->count())->toBe(0);

    app()->setLocale('sv');

    expect(fn (): ParityReport => runSheetImport($this->household, through: '2026-07-01'))->toThrow(SheetImportFailed::class, 'Arket börjar');
});

it('does not migrate months from the current one on', function (): void {
    $report = runSheetImport($this->household, through: '2027-03-01');

    expect($report->months)->toHaveCount(4)
        ->and(CostMonth::query()->orderByDesc('month')->firstOrFail()->month->toDateString())->toBe('2026-11-01')
        ->and(CostMonth::query()->where('month', '>=', '2026-12-01')->count())->toBe(0)
        // The rules run through the current month, so December can be opened from them.
        ->and(sheetVersions('Lån'))->toContain(['2026-12', 897000]);
});

it('gives an open month that exists before the import its estimates from the imported readings', function (): void {
    // The daily command opened the current month before the import, with the incomes the sheet has.
    MemberIncome::factory()->for($this->sam)->create(['amount' => Money::of(4100000, 'SEK'), 'valid_from' => '2026-08-01']);
    MemberIncome::factory()->for($this->alex)->create(['amount' => Money::of(2200000, 'SEK'), 'valid_from' => '2026-08-01']);
    $december = resolve(MonthOpener::class)->open($this->household, CarbonImmutable::parse('2026-12-01'));

    runSheetImport($this->household);

    $electricity = CostMonthLine::query()->where('cost_month_id', $december->id)->where('item_name', 'El')->sole();
    $water = CostMonthLine::query()->where('cost_month_id', $december->id)->where('item_name', 'Vatten')->sole();

    expect($electricity->actual_minor)->toBeNull()
        ->and($electricity->planned_minor)->toBe(UtilityEstimator::estimate(sheetItem('El'), CarbonImmutable::parse('2026-12-01'))?->minor)
        ->and($electricity->planned_minor)->toBeGreaterThan(0)
        ->and($water->planned_minor)->toBe(UtilityEstimator::estimate(sheetItem('Vatten'), CarbonImmutable::parse('2026-12-01'))?->minor)
        ->and($water->planned_minor)->toBeGreaterThan(0)
        ->and($december->fresh()?->status)->toBe(MonthStatus::Open);
});

it('records the import in the audit trail of the household', function (): void {
    runSheetImport($this->household);

    $audit = Audit::query()->where('event', 'sheet_imported')->sole();

    expect($audit->household_id)->toBe($this->household->id)
        ->and($audit->channel)->toBe('cli')
        ->and($audit->new_values)->toEqual(['through' => '2026-11', 'months' => 4]);
});

it('converts kronor to minor units by rounding half up at two decimals', function (): void {
    expect(SheetData::kronorToMoney(4397.19)->minor)->toBe(439719)
        ->and(SheetData::kronorToMoney(4000)->minor)->toBe(400000)
        ->and(SheetData::kronorToMoney('137.085')->minor)->toBe(13709)
        ->and(SheetData::kronorToMoney(0.29)->minor)->toBe(29)
        ->and(SheetData::kronorToMoney(1.005)->minor)->toBe(101)
        ->and(SheetData::kronorToMoney(-4000.0)->minor)->toBe(-400000)
        ->and(SheetData::kronorToMoney(4397.185)->minor)->toBe(439719)
        ->and(fn (): Money => SheetData::kronorToMoney('abc'))->toThrow(SheetImportFailed::class);
});

it('gives the partner a share from the first month of the sheet when none is in force then', function (): void {
    $this->alex->contributions()->sole()->update(['valid_from' => '2026-12-01']);

    runSheetImport($this->household);

    expect($this->alex->contributions()->orderBy('valid_from')->get()->map(fn (MemberContribution $contribution): array => [$contribution->kind, $contribution->valid_from->toDateString()])->all())
        ->toBe([[ContributionKind::Share, '2026-08-01'], [ContributionKind::Share, '2026-12-01']])
        ->and(CostMonth::query()->count())->toBe(4);
});

it('refuses a partner who is not on a share of the costs', function (): void {
    $this->alex->contributions()->sole()->update(['kind' => ContributionKind::Fixed, 'amount_minor' => 150000]);

    expect(fn (): ParityReport => runSheetImport($this->household))->toThrow(SheetImportFailed::class, 'not on a share')
        ->and(CostMonth::query()->count())->toBe(0)
        ->and(CostItem::query()->count())->toBe(0);
});

it('leaves a deactivated member out of the two', function (): void {
    User::factory()->inHousehold($this->household)->deactivated()->create(['name' => 'Kim']);

    runSheetImport($this->household);

    expect(CostMonth::query()->count())->toBe(4)
        ->and(CostMonthMember::query()->where('user_id', '!=', $this->alex->id)->count())->toBe(0);
});

it('gives a partner without any contribution a share from the first month there is', function (): void {
    $this->alex->contributions()->delete();

    runSheetImport($this->household);

    $contribution = $this->alex->contributions()->sole();

    expect($contribution->kind)->toBe(ContributionKind::Share)
        ->and($contribution->valid_from->toDateString())->toBe('1000-01-01')
        ->and(CostMonth::query()->count())->toBe(4);
});

it('does not ask for the frozen shares of each line', function (): void {
    $single = 0;
    DB::listen(function ($query) use (&$single): void {
        $single += str_contains($query->sql, 'from "cost_month_line_shares" where "cost_month_line_shares"."cost_month_line_id" = ?') ? 1 : 0;
    });

    runSheetImport($this->household);

    expect($single)->toBe(0);
});

it('locks the household before anything is written, and imports it as it is then', function (): void {
    $statements = [];
    $changed = false;

    // Another request changes the payer after the import was asked for and before it holds the household's lock.
    DB::listen(function ($query) use (&$statements, &$changed): void {
        $statements[] = $query->sql;

        if (! $changed && str_contains($query->sql, 'from "households"') && str_ends_with($query->sql, 'for update')) {
            $changed = true;
            DB::table('households')->where('id', $this->household->id)->update(['payer_id' => $this->alex->id]);
        }
    });

    runSheetImport($this->household);

    $locks = array_values(array_filter($statements, fn (string $sql): bool => preg_match('/ for (update|no key update|share|key share)$/', $sql) === 1));
    $lock = array_search($locks[0], $statements, true);
    $income = array_find_key($statements, fn (string $sql): bool => str_starts_with($sql, 'insert into "member_incomes"'));

    // `for update`: the import can give the partner a contribution, which no month may open past.
    expect($locks[0])->toContain('from "households"')->toEndWith('for update')
        ->and($lock)->toBeLessThan($income)
        ->and($changed)->toBeTrue()
        ->and(CostMonth::query()->pluck('payer_id')->unique()->all())->toBe([$this->alex->id]);
});
