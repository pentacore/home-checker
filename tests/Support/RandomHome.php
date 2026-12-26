<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Costs\ContributionKind;
use App\Costs\CostGroup;
use App\Costs\CostItem;
use App\Costs\CostItemVersion;
use App\Costs\CostMonth;
use App\Costs\MonthCloser;
use App\Costs\MonthOpener;
use App\Costs\SplitRule;
use App\Households\Household;
use App\Households\MemberIncome;
use App\Ledger\EntryKind;
use App\Ledger\LedgerEntry;
use App\Ledger\LedgerShare;
use App\Ledger\PartyType;
use App\Models\User;
use App\Money\Money;
use App\Personal\Debts\DebtKind;
use App\Personal\Debts\PaymentWay;
use App\Personal\Debts\PersonalDebt;
use App\Personal\Exceptions\PersonalChangeRefused;
use App\Personal\Expenses\CardMark;
use App\Personal\Expenses\PersonalExpense;
use App\Personal\Overview\Explanation;
use App\Personal\Overview\OverviewMonth;
use App\Personal\Overview\OverviewRow;
use App\Personal\Overview\PersonalOverview;
use App\Personal\PaymentDirection;
use App\Personal\PaymentInterval;
use App\Personal\PersonalLineView;
use App\Personal\PersonalMonth;
use App\Personal\PersonalMonthEditor;
use App\Personal\PersonalMonths;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Random\Engine\Mt19937;
use Random\Randomizer;

/**
 * A household with everything an overview can meet, decided by a seed, seen from one of its members on 17 December 2026. That
 * member opened their first month in September. Its amounts are odd on purpose.
 */
final class RandomHome
{
    /** What `kindsOf()` can say of a month with a total. */
    public const array KINDS = [
        'open', 'closed', 'planned', 'coming', 'before the upgrade', 'payer', 'sharer', 'fixed', 'contributor', 'adjusted', 'set by hand',
        'incomplete', 'from savings', 'by card', 'bill left out', 'lent', 'laid out', 'paid by others', 'in euro',
        'changed since',
    ];

    public User $owner;

    private readonly Randomizer $random;

    private Household $household;

    /** @var list<User> */
    private array $members = [];

    private string $part;

    /** @var array<string, PersonalMonth> */
    private array $stored = [];

    /** @var array<string, CostMonth> */
    private array $costMonths = [];

    /** @var list<PersonalDebt> */
    private array $cards = [];

    private function __construct(int $seed)
    {
        $this->random = new Randomizer(new Mt19937($seed));
    }

    /**
     * Reads the overview of the household of each seed under the rule, and that every kind of month was among those with a total.
     * All seeds in one file would take a minute; the files that share them run beside each other.
     */
    public static function checkAll(int $from, int $to): void
    {
        $seen = array_fill_keys(self::KINDS, 0);

        foreach (range($from, $to) as $seed) {
            DB::beginTransaction();
            $home = self::make($seed);

            $overview = OverviewRule::read($home->owner, '2027-02', 'Seed '.$seed);
            $home->recountBills($overview, 'Seed '.$seed);

            foreach ($overview->months as $month) {
                foreach ($home->kindsOf($month) as $kind) {
                    $seen[$kind]++;
                }
            }

            DB::rollBack();
        }

        expect(min($seen))->toBeGreaterThan(5, json_encode($seen, JSON_THROW_ON_ERROR));
    }

    public static function make(int $seed): self
    {
        $home = new self($seed);
        CarbonImmutable::setTestNow('2026-12-17 10:00:00');
        $home->rates();
        $home->people();
        $home->costs();
        $home->money();
        $home->costMonths();
        $home->ledger();
        $home->months();
        $home->changeSince();

        return $home;
    }

    /**
     * Counts the covered part of the cards' bills in another way than `CardCover`, which the rule cannot tell to be wrong: all
     * that is covered so far is as much as it can be, and that is the least of what is paid so far and, for any month up to
     * this one, what was bought before that month and all that is paid after it. For this month it is what was bought earlier. A payment that is not known is tried as nothing
     * and as more than anything.
     */
    private function recountBills(PersonalOverview $overview, string $told): void
    {
        $views = PersonalMonths::between($this->owner, $overview->months[0]->month, array_last($overview->months)->month, [], []);
        $covered = [];

        foreach ($this->cards as $card) {
            $bought = $this->boughtBy($card);
            $before = fn (string $month): int => array_sum(array_filter($bought, fn (string $at): bool => $at < $month, ARRAY_FILTER_USE_KEY));
            [$least, $most] = array_map(function (int $unknown) use ($views, $card, $before): array {
                [$paid, $soFar, $sums] = [[], [], [0]];

                foreach ($views as $key => $view) {
                    $line = array_find($view->lines, fn (PersonalLineView $line): bool => $line->debtId === $card->id && $line->counts());
                    $paid[$key] = $line === null ? 0 : $line->base->minor ?? $unknown;
                    $from = array_map(fn (string $first): int => $before($first) + array_sum(array_filter($paid, fn (string $at): bool => $at > $first, ARRAY_FILTER_USE_KEY)), array_keys($paid));
                    $soFar[$key] = min(array_sum($paid), ...$from);
                    $sums[] = $soFar[$key];
                }

                return array_combine(array_keys($soFar), array_map(fn (int $all, int $earlier): int => $all - $earlier, array_slice($sums, 1), array_slice($sums, 0, -1)));
            }, [10 ** 15, 0]);

            foreach ($overview->months as $month) {
                $key = $month->month->format('Y-m');
                $covered[$key] = ($covered[$key] ?? 0) + ($most[$key] ?? 0);

                foreach (array_merge(...array_column($month->rows, 'entries')) as $entry) {
                    if ($entry->id === $card->id) {
                        expect($entry->covered->minor ?? 0)->toBe($most[$key], $told.' '.$key)->toBe($least[$key], $told.' '.$key);
                    }
                }
            }
        }

        foreach ($overview->months as $month) {
            if ($month->explanation instanceof Explanation) {
                expect($month->explanation->billsLeftOut->minor)->toBe($covered[$month->month->format('Y-m')], $told);
            }
        }
    }

    /**
     * What a card paid in each month, read from the tables.
     *
     * @return array<string, int> by month (`Y-m`)
     */
    private function boughtBy(PersonalDebt $card): array
    {
        $bought = [];

        foreach (PersonalExpense::query()->where('personal_debt_id', $card->id)->get() as $expense) {
            $key = $expense->spent_on->format('Y-m');
            $bought[$key] = ($bought[$key] ?? 0) + $expense->base_minor;
        }

        foreach (CardMark::query()->where('personal_debt_id', $card->id)->with('entry')->get() as $mark) {
            $key = $mark->entry->occurred_on->format('Y-m');
            $counts = $mark->entry->kind === EntryKind::Expense && $mark->entry->payer_id === $this->owner->id && ($this->stored[$key] ?? null)?->counts_ledger !== false;
            $bought[$key] = ($bought[$key] ?? 0) + ($counts ? $mark->entry->base_total_minor : 0);
        }

        return $bought;
    }

    /**
     * @return list<string>
     */
    public function kindsOf(OverviewMonth $month): array
    {
        if (! $month->explanation instanceof Explanation) {
            return [];
        }

        $key = $month->month->format('Y-m');
        $stored = $this->stored[$key] ?? null;
        $costs = $this->costMonths[$key] ?? null;
        $euro = $this->owner->personalPayments()->whereHas('prices', fn (Builder $prices) => $prices->where('currency', 'EUR'))->exists();

        return array_keys(array_filter([
            'open' => $stored?->status->value === 'open',
            'closed' => $stored?->status->value === 'closed',
            'planned' => $stored === null && ! $month->month->isFuture(),
            'coming' => $month->month->isFuture(),
            'before the upgrade' => $stored?->counts_ledger === false,
            $this->part => true,
            'changed since' => ! $month->explanation->changed->isZero(),
            'adjusted' => array_any($month->rows, fn (OverviewRow $row): bool => $row->kind->value === 'adjustment'),
            'set by hand' => $costs?->participants()->whereNotNull('override_minor')->exists() ?? false,
            'incomplete' => $month->incomplete,
            'from savings' => $costs?->lines()->where('from_savings_minor', '>', 0)->exists() ?? false,
            'by card' => ! $month->explanation->cardPurchases->isZero(),
            'bill left out' => ! $month->explanation->billsLeftOut->isZero(),
            'lent' => ! $month->explanation->lentAndRepaid->isZero(),
            'laid out' => ! $month->explanation->laidOut->isZero(),
            'paid by others' => ! $month->explanation->shareOfOthers->isZero(),
            'in euro' => $euro,
        ]));
    }

    private function chance(int $percent): bool
    {
        return $this->random->getInt(1, 100) <= $percent;
    }

    private function amount(int $most = 300000): int
    {
        return $this->random->getInt(1, $most);
    }

    /**
     * @template T
     *
     * @param  non-empty-list<T>  $choices
     * @return T
     */
    private function one(array $choices): mixed
    {
        return $choices[$this->random->getInt(0, count($choices) - 1)];
    }

    /** One month's rate is missing now and then, and the source has none. */
    private function rates(): void
    {
        Http::fake(['*' => Http::response('', 404)]);
        $lacking = $this->chance(20) ? $this->one(['2026-10-01', '2026-11-01']) : null;

        foreach (['2026-09-01', '2026-10-01', '2026-11-01', '2026-12-01', '2026-12-17'] as $day) {
            if ($day !== $lacking) {
                PersonalHome::euro($day, '1'.$this->random->getInt(0, 1).'.'.$this->random->getInt(1000, 9999));
            }
        }
    }

    private function people(): void
    {
        $this->household = Household::factory()->create(['transfer_rounding_minor' => $this->one([1, 100, 1000])]);

        foreach (['Sam', 'Alex', 'Kim'] as $index => $name) {
            $member = User::factory()->inHousehold($this->household)->create(['name' => $name]);
            MemberIncome::factory()->for($member)->create(['amount' => Money::of(2000000 + $this->amount(3000000), 'SEK'), 'valid_from' => '2026-01-01']);
            $this->members[$index] = $member;
        }

        $this->household->update(['payer_id' => $this->members[0]->id]);
        $this->part = $this->one(['payer', 'sharer', 'fixed', 'contributor']);
        $this->owner = $this->members[$this->part === 'payer' ? 0 : 1];
        $fixed = $this->part === 'fixed' ? $this->members[1] : $this->members[2];

        if ($this->part === 'fixed' || $this->chance(50)) {
            $fixed->contributions()->sole()->update(['kind' => ContributionKind::Fixed, 'amount_minor' => $this->amount(200000)]);
        }

        if ($this->part === 'contributor') {
            $this->owner->forceFill(['role' => 'contributor'])->save();
        }
    }

    private function costs(): void
    {
        $group = CostGroup::factory()->for($this->household)->create();

        foreach (range(1, $this->random->getInt(1, 3)) as $number) {
            $item = CostItem::factory()->for($this->household)->for($group, 'group')->create(['name' => 'Kostnad '.$number, 'currency' => $number === 3 ? 'EUR' : 'SEK']);
            CostItemVersion::factory()->for($item, 'item')->create(['amount_minor' => $this->amount($number === 3 ? 30000 : 1500000), 'split_rule' => $this->one([SplitRule::IncomeShare, SplitRule::Equal]), 'valid_from' => '2026-01-01']);
        }

        if ($this->chance(20)) {
            $power = CostItem::factory()->electricity()->for($this->household)->for($group, 'group')->create(['name' => 'El']);
            CostItemVersion::factory()->for($power, 'item')->create(['amount_minor' => null, 'valid_from' => '2026-01-01']);
        }
    }

    private function money(): void
    {
        PersonalHome::pay($this->owner, 2000000 + $this->amount());

        foreach (range(1, 2) as $number) {
            PersonalHome::payment(
                $this->owner,
                'Betalning '.$number,
                $this->amount(50000),
                $this->one(['2026-08', '2026-10']),
                $this->one([PaymentInterval::Month, PaymentInterval::Quarter]),
                $this->one(['SEK', 'EUR']),
                $this->one([PaymentDirection::Out, PaymentDirection::Out, PaymentDirection::In]),
            );
        }

        if ($this->chance(30)) {
            PersonalHome::debt($this->owner, from: '2026-10');
        }

        foreach (range(1, $this->random->getInt(1, 2)) as $number) {
            $this->cards[] = PersonalHome::debt($this->owner, 'Kort '.$number, DebtKind::Card, $this->one([0, 90000]), '2026-07', PersonalHome::plan('2026-07', $this->amount(30000), way: $this->one([PaymentWay::Same, PaymentWay::Full])), currency: $this->one(['SEK', 'SEK', 'EUR']));
        }

        // A card in use for good is projected a hundred years ahead each time, which would make up most of the test.
        if ($this->chance(95)) {
            $this->owner->personalDebts()->where('kind', DebtKind::Card)->update(['ended_from' => '2027-06-01']);
        }
    }

    private function costMonths(): void
    {
        foreach (['2026-10', '2026-11', '2026-12'] as $key) {
            if (! $this->chance(50)) {
                continue;
            }

            $month = resolve(MonthOpener::class)->open($this->household->refresh(), PersonalHome::month($key));
            $this->costMonths[$key] = $month;
            $line = $month->lines()->orderBy('id')->firstOrFail();

            if ($this->chance(30)) {
                $line->update(['from_savings_minor' => $this->random->getInt(0, (int) $line->base_minor)]);
            }

            if ($this->chance(30)) {
                $this->setByHand($month);
            }

            if ($month->lines()->whereNull('base_minor')->doesntExist() && $this->chance(50)) {
                $this->costMonths[$key] = resolve(MonthCloser::class)->close($month, $this->members[0]);
            }
        }
    }

    private function setByHand(CostMonth $month): void
    {
        // A month cannot be closed when it is more than what is shared.
        $shared = (int) $month->lines()->sum('base_minor') - (int) $month->lines()->sum('from_savings_minor');
        $month->participants()->where('user_id', $this->members[1]->id)->sole()->update(['override_minor' => $this->random->getInt(0, min($shared, 400000)), 'override_reason' => 'Agreed']);
    }

    /**
     * Own expenses and entries of the ledger, from before the first month to those that come. They go straight to the tables, for
     * speed: the editors have tests of their own.
     */
    private function ledger(): void
    {
        foreach (range(1, 12) as $number) {
            $day = $this->day();
            $card = $this->chance(40) ? $this->one($this->cards) : null;

            if ($number % 3 === 0) {
                PersonalExpense::factory()->for($this->owner)->create(['spent_on' => $day, 'total_minor' => $this->amount(), 'personal_debt_id' => $card?->id]);

                continue;
            }

            $entry = $this->entry($day, $this->one([EntryKind::Expense, EntryKind::Expense, EntryKind::Expense, EntryKind::Debt, EntryKind::Payment]));

            if ($card instanceof PersonalDebt) {
                // A mark that does not count, as after a change by someone else, is among them.
                CardMark::factory()->for($this->owner)->create(['ledger_entry_id' => $entry->id, 'personal_debt_id' => $card->id]);
            }
        }
    }

    private function day(): string
    {
        return $this->one(['2026-08', '2026-09', '2026-10', '2026-10', '2026-11', '2026-11', '2026-12', '2026-12', '2027-01', '2027-02']).'-'.$this->random->getInt(10, 28);
    }

    private function entry(string $day, EntryKind $kind): LedgerEntry
    {
        $euro = $this->chance(25);
        $payer = $this->one([$this->owner, $this->owner, $this->members[2], $this->owner->is($this->members[0]) ? $this->members[1] : $this->members[0]]);
        $others = array_values(array_filter($this->members, fn (User $member): bool => ! $member->is($payer)));
        $holders = $kind === EntryKind::Expense ? $this->members : [$payer->is($this->owner) ? $this->one($others) : $this->owner];

        $minor = $this->amount();
        $entry = LedgerEntry::factory()->for($this->household)->paidBy(SpendingHome::party($payer))->create([
            'kind' => $kind, 'occurred_on' => $day, 'total_minor' => $minor, 'currency' => $euro ? 'EUR' : 'SEK', 'rate' => $euro ? '11' : null,
            'base_total_minor' => $euro ? 11 * $minor : $minor,
        ]);
        $amounts = Money::of($minor, 'SEK')->allocate(array_fill(0, count($holders), '1'));
        LedgerShare::query()->insert(array_map(fn (User $member, Money $amount): array => [
            'ledger_entry_id' => $entry->id, 'party_type' => PartyType::Member->value, 'party_id' => $member->id,
            'amount_minor' => $amount->minor, 'base_amount_minor' => $euro ? 11 * $amount->minor : $amount->minor,
        ], $holders, $amounts));

        return $entry;
    }

    /**
     * September is from before the upgrade; the later ones are left out, open or closed.
     */
    private function months(): void
    {
        $editor = resolve(PersonalMonthEditor::class);

        foreach (['2026-09', '2026-10', '2026-11', '2026-12'] as $index => $key) {
            if ($index > 0 && ! $this->chance(55)) {
                continue;
            }

            CarbonImmutable::setTestNow($key.'-17 10:00:00');
            $month = $editor->open($this->owner, PersonalHome::month($key));
            CarbonImmutable::setTestNow('2026-12-17 10:00:00');

            if ($index === 0) {
                DB::table('personal_months')->where('id', $month->id)->update(['counts_ledger' => false]);
            }

            $line = $month->lines()->whereNotNull('personal_debt_id')->first();

            if ($line !== null && $this->chance(60)) {
                $editor->setLine($line, Money::of($this->amount(200000), $line->currency), null);
            }

            if ($this->chance(60)) {
                try {
                    $editor->close($month, true);
                } catch (PersonalChangeRefused) {
                    // The household's part or a rate is not known, so it stays open.
                }
            }

            $this->stored[$key] = $month->refresh();
        }
    }

    /**
     * What others can change when the person has closed their month.
     */
    private function changeSince(): void
    {
        foreach (LedgerEntry::query()->where('household_id', $this->household->id)->orderBy('id')->limit(2)->get() as $entry) {
            $entry->delete();
        }

        foreach (range(1, 3) as $ignored) {
            $this->entry($this->day(), $this->one(EntryKind::cases()));
        }

        foreach ($this->costMonths as $month) {
            if ($month->status->value === 'open' && $this->chance(40)) {
                $this->setByHand($month);
            }
        }
    }
}
