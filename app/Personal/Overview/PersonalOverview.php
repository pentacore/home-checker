<?php

declare(strict_types=1);

namespace App\Personal\Overview;

use App\Costs\MonthStatus;
use App\Households\HouseholdPart;
use App\Households\HouseholdPartLine;
use App\Households\HouseholdParts;
use App\Households\HouseholdPartState;
use App\Ledger\MemberEntry;
use App\Models\User;
use App\Money\Money;
use App\Personal\Debts\PersonalDebt;
use App\Personal\Expenses\CardPurchases;
use App\Personal\Expenses\MonthSpending;
use App\Personal\Expenses\SpendingOfMonth;
use App\Personal\PaymentDirection;
use App\Personal\PersonalLineView;
use App\Personal\PersonalMonths;
use App\Personal\PersonalMonthView;
use App\Personal\SeenEntries;
use Carbon\CarbonImmutable;
use SensitiveParameter;

/**
 * Where one person's money went, by category, for twelve months: their own expenses and their shares of what is in the ledger,
 * their payments and debts, and their part of the household's costs. It is what was one's own, where Kvar is money that comes
 * and goes; each month's `Explanation` has the difference to the öre.
 *
 * It is always worked out from what is stored now, also for a closed month, whose own lines alone are frozen. A purchase
 * by card counts when it is made, and the bill only for what is not such purchases (`CardBills`). The household's lines are
 * those its part was worked out from.
 *
 * Nothing is written or locked, and the queries are the same few whatever there is in the months. It does not ask who is
 * looking: that is for whoever calls it.
 */
final readonly class PersonalOverview
{
    public const int MONTHS = 12;

    /**
     * @param  list<OverviewMonth>  $months  the earliest first
     * @param  bool  $hidesLedger  whether it is for someone who may not see all of the ledger or the household's costs
     */
    private function __construct(#[SensitiveParameter] public array $months, #[SensitiveParameter] public string $baseCurrency, public bool $hidesLedger) {}

    /**
     * The months that end with the one a date is in.
     *
     * @param  SeenEntries|null  $seen  What the reader may see of the ledger; null for all of it. Otherwise the rest is one row without entries, the household is one too, and nothing is said of what is covered by a card's bill or how the total came about.
     */
    public static function of(User $owner, CarbonImmutable $month, ?SeenEntries $seen = null): self
    {
        $last = $month->startOfMonth();
        $months = [];

        foreach (range(self::MONTHS - 1, 0) as $back) {
            $months[$last->subMonths($back)->format('Y-m')] = $last->subMonths($back);
        }

        $read = MonthSpending::for($owner, $last->subMonths(self::MONTHS - 1), $last);
        $spending = array_map($read->in(...), $months);
        $started = PersonalMonths::firstOpened($owner);
        $known = array_filter($months, fn (CarbonImmutable $month): bool => $started instanceof CarbonImmutable && $month >= $started);
        $parts = HouseholdParts::of($owner, array_values($known), withLines: ! $seen instanceof SeenEntries);
        $views = [];
        $bills = CardBills::of([], []);

        if ($known !== []) {
            $purchases = CardPurchases::of($owner, $last);
            $from = $last->subMonths(self::MONTHS - 1);
            // What a bill covers takes every payment since the first purchase to know.
            $views = PersonalMonths::between($owner, $from->min(CardPurchases::firstMonth($purchases) ?? $from), $last, $parts, $spending);
            $bills = CardBills::of($purchases, $views, self::moves($owner));
        }

        $baseCurrency = $owner->householdOrFail()->base_currency;

        return new self(array_map(
            fn (CarbonImmutable $month, string $key): OverviewMonth => isset($known[$key])
                ? self::month($views[$key], $spending[$key], $parts[$key], $bills, $seen)
                : self::beforeStart($month, $spending[$key], $baseCurrency, $seen),
            $months,
            array_keys($months),
        ), $baseCurrency, $seen instanceof SeenEntries);
    }

    /**
     * The debts that became part of another, with that one and the first month (`Y-m`).
     *
     * @return array<string, array{to: string, from: string}> by the id of the debt
     */
    private static function moves(User $owner): array
    {
        return $owner->personalDebts()->whereNotNull('moved_to_id')->get(['id', 'moved_to_id', 'moved_from'])
            ->mapWithKeys(fn (PersonalDebt $debt): array => [$debt->id => ['to' => (string) $debt->moved_to_id, 'from' => (string) $debt->moved_from?->format('Y-m')]])
            ->all();
    }

    /**
     * A month there is nothing to know of but what was written down.
     */
    private static function beforeStart(CarbonImmutable $month, SpendingOfMonth $spending, #[SensitiveParameter] string $baseCurrency, ?SeenEntries $seen): OverviewMonth
    {
        return new OverviewMonth(
            $month,
            self::rows(self::spent($spending, $baseCurrency, $seen), $baseCurrency),
            total: null,
            missing: [Missing::BeforeStart],
            incomplete: false,
            withoutFigure: [],
            running: self::isRunning($month),
            explanation: null,
            sharesUnknown: false,
            countsLedger: $spending->countsLedger,
        );
    }

    private static function month(PersonalMonthView $view, SpendingOfMonth $spending, HouseholdPart $part, CardBills $bills, ?SeenEntries $seen): OverviewMonth
    {
        $base = $view->baseCurrency;
        $key = $view->month->format('Y-m');
        $placed = [...self::spent($spending, $base, $seen), ...self::household($part, $base)];
        $missing = $part->state === HouseholdPartState::NotReady ? [Missing::Household] : [];
        $linesOut = 0;
        $billsLeftOut = 0;

        foreach ($view->lines as $line) {
            if ($line->direction !== PaymentDirection::Out || ! $line->counts()) {
                continue;
            }

            if (! $line->base instanceof Money) {
                $missing[] = Missing::Rate;

                continue;
            }

            $covered = $line->debtId === null ? 0 : $bills->coveredIn($line->debtId, $key);

            if ($covered === null) {
                $missing = [...$missing, ...$bills->missingFor((string) $line->debtId, $key)];

                continue;
            }

            $linesOut += $line->base->minor;
            $billsLeftOut += $covered;
            $placed[] = self::labelled($line->categoryId, self::entryOf($line, $line->base->minor - $covered, $seen instanceof SeenEntries ? 0 : $covered, $view));
        }

        if ($view->unknownDebts !== []) {
            $missing[] = Missing::Debt;
        }

        $rows = self::rows($placed, $base);
        $missing = array_values(array_unique($missing, SORT_REGULAR));
        // A transfer that is settled is not incomplete itself, but the costs behind it are.
        $withoutFigure = self::namesWithoutFigure($part);

        return new OverviewMonth(
            $view->month,
            $rows,
            $missing === [] ? Money::of(array_sum(array_map(fn (OverviewRow $row): int => $row->amount->minor, $rows)), $base) : null,
            $missing,
            incomplete: $missing === [] && ($part->incomplete || $withoutFigure !== []),
            withoutFigure: $missing === [] ? $withoutFigure : [],
            running: self::isRunning($view->month),
            explanation: $missing === [] && ! $seen instanceof SeenEntries ? self::explain($view, $spending, $part, $linesOut, $billsLeftOut) : null,
            sharesUnknown: $part->sharesUnknown,
            countsLedger: $spending->countsLedger,
        );
    }

    /**
     * What left Kvar is read from the month as Kvar has it, frozen when it is closed, and everything else as it is now.
     */
    private static function explain(PersonalMonthView $view, SpendingOfMonth $spending, HouseholdPart $part, #[SensitiveParameter] int $linesOut, #[SensitiveParameter] int $billsLeftOut): Explanation
    {
        $money = fn (int $minor): Money => Money::of($minor, $view->baseCurrency);
        $laidOut = 0;
        $shareOfOthers = 0;

        foreach ($spending->shared as $entry) {
            if ($entry->paidByMember) {
                $laidOut += $entry->totalMinor - $entry->shareMinor;
            } else {
                $shareOfOthers += $entry->shareMinor;
            }
        }

        // The sums are null in a month closed before they counted.
        $counted = ($view->household->amount->minor ?? 0) + ($view->expenses->minor ?? 0) + ($view->movesOut->minor ?? 0);
        $today = ($part->amount->minor ?? 0) + $spending->expensesMinor + $spending->movesOutMinor;

        return new Explanation(
            out: $money($linesOut + $counted),
            laidOut: $money($laidOut),
            lentAndRepaid: $money($spending->movesOutMinor),
            shareOfOthers: $money($shareOfOthers),
            cardPurchases: $money($spending->onCardMinor),
            billsLeftOut: $money($billsLeftOut),
            changed: $money($today - $counted),
        );
    }

    /**
     * The person's own expenses, and their shares of the shared ones. One the reader may not see gives its amount alone.
     *
     * @return list<array{RowKind, int|null, OverviewEntry}>
     */
    private static function spent(SpendingOfMonth $spending, #[SensitiveParameter] string $baseCurrency, ?SeenEntries $seen): array
    {
        $placed = [];

        foreach ($spending->own as $expense) {
            $placed[] = self::labelled($expense->category_id, new OverviewEntry($expense->spent_on, $expense->description, Money::of($expense->base_minor, $baseCurrency), 'expense', $expense->id, calculated: false));
        }

        foreach (array_filter($spending->shared, fn (MemberEntry $entry): bool => $entry->shareMinor !== 0) as $entry) {
            if ($seen instanceof SeenEntries && ! $seen->has($entry)) {
                $placed[] = [RowKind::Ledger, null, new OverviewEntry(null, '', Money::of($entry->shareMinor, $baseCurrency), 'ledger', null, calculated: false)];

                continue;
            }

            $placed[] = self::labelled($entry->categoryId, new OverviewEntry($entry->occurredOn, $entry->description, Money::of($entry->shareMinor, $baseCurrency), 'ledger', $entry->id, calculated: false));
        }

        return $placed;
    }

    /**
     * The household's part: a share of each cost and what the part differs from them by, or the whole of it when there are none.
     *
     * @return list<array{RowKind, int|null, OverviewEntry}>
     */
    private static function household(HouseholdPart $part, #[SensitiveParameter] string $baseCurrency): array
    {
        if (! $part->amount instanceof Money) {
            return [];
        }

        $entry = fn (string $name, Money $amount): OverviewEntry => new OverviewEntry(null, $name, $amount, 'household', null, calculated: ! $part->stored);

        if ($part->lines === null) {
            return [[RowKind::Household, null, $entry(__('The household'), $part->amount)]];
        }

        $shares = array_values(array_filter($part->lines, fn (HouseholdPartLine $line): bool => ! $line->share->isZero()));
        $rest = $part->amount->minor - array_sum(array_map(fn (HouseholdPartLine $line): int => $line->share->minor, $shares));

        return [
            ...array_map(fn (HouseholdPartLine $line): array => self::labelled($line->categoryId, $entry($line->name, $line->share)), $shares),
            [RowKind::Adjustment, null, $entry(__('Rounding and adjustment'), Money::of($rest, $baseCurrency))],
        ];
    }

    private static function entryOf(PersonalLineView $line, #[SensitiveParameter] int $minor, #[SensitiveParameter] int $covered, PersonalMonthView $view): OverviewEntry
    {
        [$source, $id] = match (true) {
            $line->paymentId !== null => ['payment', $line->paymentId],
            $line->debtId !== null => ['debt', $line->debtId],
            default => ['line', $line->id],
        };

        return new OverviewEntry(
            null,
            $line->name,
            Money::of($minor, $view->baseCurrency),
            $source,
            $id,
            calculated: $view->status === MonthStatus::Planned,
            covered: $covered === 0 ? null : Money::of($covered, $view->baseCurrency),
        );
    }

    /**
     * @return array{RowKind, int|null, OverviewEntry}
     */
    private static function labelled(#[SensitiveParameter] ?int $categoryId, OverviewEntry $entry): array
    {
        return [$categoryId === null ? RowKind::Uncategorised : RowKind::Category, $categoryId, $entry];
    }

    /**
     * @param  list<array{RowKind, int|null, OverviewEntry}>  $placed
     * @return list<OverviewRow>
     */
    private static function rows(#[SensitiveParameter] array $placed, #[SensitiveParameter] string $baseCurrency): array
    {
        $grouped = [];

        foreach ($placed as [$kind, $categoryId, $entry]) {
            $grouped[$kind->value.$categoryId][] = [$kind, $categoryId, $entry];
        }

        $rows = [];

        foreach ($grouped as $group) {
            $entries = array_column($group, 2);
            $minor = array_sum(array_map(fn (OverviewEntry $entry): int => $entry->amount->minor, $entries));

            if ($minor !== 0) {
                usort($entries, fn (OverviewEntry $a, OverviewEntry $b): int => [! $a->day instanceof CarbonImmutable, $a->day, $b->amount->minor] <=> [! $b->day instanceof CarbonImmutable, $b->day, $a->amount->minor]);
                // How many there are of what cannot be seen is not said either.
                $rows[] = new OverviewRow($group[0][0], $group[0][1], Money::of($minor, $baseCurrency), $group[0][0] === RowKind::Ledger ? [] : $entries);
            }
        }

        usort($rows, fn (OverviewRow $a, OverviewRow $b): int => [$a->kind->place(), $b->amount->minor, $a->categoryId] <=> [$b->kind->place(), $a->amount->minor, $b->categoryId]);

        return $rows;
    }

    /**
     * @return list<string>
     */
    private static function namesWithoutFigure(HouseholdPart $part): array
    {
        return array_values(array_map(fn (HouseholdPartLine $line): string => $line->name, array_filter($part->lines ?? [], fn (HouseholdPartLine $line): bool => $line->lacksFigure)));
    }

    private static function isRunning(CarbonImmutable $month): bool
    {
        return $month->isSameMonth(CarbonImmutable::now());
    }
}
