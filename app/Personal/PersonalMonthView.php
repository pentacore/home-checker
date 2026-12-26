<?php

declare(strict_types=1);

namespace App\Personal;

use App\Costs\MonthStatus;
use App\Households\HouseholdPart;
use App\Households\HouseholdPartState;
use App\Money\Money;
use App\Personal\Expenses\SpendingOfMonth;
use App\Personal\Expenses\Spent;
use Carbon\CarbonImmutable;
use SensitiveParameter;

/**
 * One person's month as it is shown. `left` is what comes in less what goes out that month, and `spread` the same with every
 * payment counted by its monthly part. Either is null when a part of it is not known, and never too high instead.
 *
 * `expenses` is what was spent and left the person's money, `upcoming` the part of it that is still to come, and `onCard` what a
 * card paid, which is in neither figure. `moves` is what the ledger says was lent and paid back, above zero for money in, and
 * `movesOut` the part of it that went out.
 *
 * `cardsWithoutPurchases` names the cards counted as if nothing new were bought with them, in a month to come: what is left is
 * then no more than a guess. `unknownDebts` has the ids of the debts too large to say what is paid on them.
 *
 * In a closed month everything is what was frozen, and `householdChanged` says that the household's part is another one
 * today. Its `household` says stored and closed, since it does not follow the household any more. `expenses`,
 * `moves` and `movesOut` are null when it was closed before they counted, and nothing is `upcoming`: closing counted it as paid. `ledgerChange`
 * is what the two would add to what is left if they were counted today, less what they did; null when that is nothing. `onCard`
 * is that of today.
 *
 * `countsLedger` is false in a month opened before the ledger counted: nothing of it is then in any figure.
 *
 * `alone` is what the own expenses come to without the ledger, as they are stored now: they cannot change in a closed month. It is
 * for `forContributor()`, and nobody is shown it by itself.
 */
final readonly class PersonalMonthView
{
    /**
     * @param  string  $baseCurrency  The household's currency, which every figure but those of a line as it was agreed is in.
     * @param  list<PersonalLineView>  $lines
     * @param  list<string>  $cardsWithoutPurchases
     * @param  list<string>  $unknownDebts
     */
    public function __construct(
        public CarbonImmutable $month,
        public MonthStatus $status,
        #[SensitiveParameter] public string $baseCurrency,
        public PayLine $pay,
        public HouseholdPart $household,
        #[SensitiveParameter] public array $lines,
        #[SensitiveParameter] public ?Money $left,
        #[SensitiveParameter] public ?Money $spread,
        public bool $householdChanged,
        #[SensitiveParameter] public ?Money $expenses,
        #[SensitiveParameter] public ?Money $moves,
        #[SensitiveParameter] public ?Money $movesOut,
        #[SensitiveParameter] public Money $upcoming,
        #[SensitiveParameter] public Money $onCard,
        #[SensitiveParameter] public ?Money $ledgerChange,
        public Spent $alone,
        public bool $countsLedger,
        #[SensitiveParameter] public array $cardsWithoutPurchases = [],
        #[SensitiveParameter] public array $unknownDebts = [],
    ) {}

    /**
     * A closed month from what it froze alone.
     *
     * @param  HouseholdPart  $today  The household's part as it is now, only to tell whether it has changed.
     * @param  SpendingOfMonth  $spending  What was spent in the month as it is stored now, to tell the same of the ledger.
     */
    public static function frozen(PersonalMonth $month, HouseholdPart $today, SpendingOfMonth $spending): self
    {
        $household = new HouseholdPart(
            $month->household_state ?? HouseholdPartState::NotReady,
            $month->money($month->household_minor),
            incomplete: $month->household_incomplete ?? false,
            stored: true,
            closed: true,
        );

        return new self(
            month: $month->month,
            status: MonthStatus::Closed,
            baseCurrency: $month->base_currency,
            pay: new PayLine($month->money($month->pay_minor), $month->money($month->pay_actual_minor), $month->pay_source ?? PaySource::None),
            household: $household,
            lines: array_values($month->lines->map(fn (PersonalMonthLine $line): PersonalLineView => PersonalLineView::of(
                $line,
                $month->money($line->base_minor),
                $line->rate,
                $line->rate_date,
                debtLeft: $line->debt_left_minor === null ? null : Money::of($line->debt_left_minor, $line->currency),
            ))->all()),
            left: $month->money($month->left_minor),
            spread: $month->money($month->spread_minor),
            householdChanged: $today->state !== HouseholdPartState::NotReady
                && ($today->state !== $household->state || $today->amount?->minor !== $household->amount?->minor),
            expenses: $month->money($month->expenses_minor),
            moves: $month->money($month->moves_minor),
            movesOut: $month->money($month->moves_out_minor),
            upcoming: Money::zero($month->base_currency),
            onCard: Money::of($spending->onCardMinor, $month->base_currency),
            ledgerChange: self::ledgerChange($month, $spending),
            alone: $spending->alone,
            countsLedger: $month->counts_ledger,
        );
    }

    /**
     * The month for someone the owner has not said yes to: what is left as it was before anything of the kind counted, and
     * nothing that tells of an expense, a card, a category or the ledger.
     */
    public function beforeExpenses(): self
    {
        $counted = ($this->expenses->minor ?? 0) - ($this->moves->minor ?? 0);
        $before = fn (?Money $figure): ?Money => $figure?->plus(Money::of($counted, $this->baseCurrency));

        return $this->with(
            lines: array_map(fn (PersonalLineView $line): PersonalLineView => $line->withoutCategory(), $this->lines),
            left: $before($this->left),
            spread: $before($this->spread),
            expenses: null,
            upcoming: Money::zero($this->baseCurrency),
            onCard: Money::zero($this->baseCurrency),
        );
    }

    /**
     * The month for a manager the owner has said yes to: all but what changed in the ledger after it was closed.
     */
    public function forManager(): self
    {
        return $this->with($this->lines, $this->left, $this->spread, $this->expenses, $this->upcoming, $this->onCard, $this->moves, $this->movesOut);
    }

    /**
     * The month for a contributor the owner has said yes to: the figures with everything in them, and of what is behind them the
     * own expenses alone. `ledger()` has the rest as one figure.
     */
    public function forContributor(): self
    {
        $money = fn (int $minor): Money => Money::of($minor, $this->baseCurrency);

        return $this->with(
            lines: $this->lines,
            left: $this->left,
            spread: $this->spread,
            expenses: $this->expenses instanceof Money ? $money($this->alone->moneyMinor) : null,
            // Nothing is to come in a closed month.
            upcoming: $money($this->status === MonthStatus::Closed ? 0 : $this->alone->upcomingMinor),
            onCard: $money($this->alone->onCardMinor),
        );
    }

    /**
     * What the ledger adds to what is left, below zero for money out: loans, repayments and what was laid out for shared expenses.
     * In a closed month as it was frozen, so that it tells nothing of a later change; null when it was closed before it counted.
     */
    public function ledger(): ?Money
    {
        return $this->expenses instanceof Money && $this->moves instanceof Money
            ? Money::of($this->moves->minor - $this->expenses->minor + $this->alone->moneyMinor, $this->baseCurrency)
            : null;
    }

    /**
     * The month as someone else is shown it. What is not given is left out of it, so that nothing unsaid follows along.
     *
     * @param  list<PersonalLineView>  $lines
     */
    private function with(#[SensitiveParameter] array $lines, #[SensitiveParameter] ?Money $left, #[SensitiveParameter] ?Money $spread, #[SensitiveParameter] ?Money $expenses, #[SensitiveParameter] Money $upcoming, #[SensitiveParameter] Money $onCard, #[SensitiveParameter] ?Money $moves = null, #[SensitiveParameter] ?Money $movesOut = null): self
    {
        return new self(
            month: $this->month,
            status: $this->status,
            baseCurrency: $this->baseCurrency,
            pay: $this->pay,
            household: $this->household,
            lines: array_map(fn (PersonalLineView $line): PersonalLineView => $line->forReader(), $lines),
            left: $left,
            spread: $spread,
            householdChanged: $this->householdChanged,
            expenses: $expenses,
            moves: $moves,
            movesOut: $movesOut,
            upcoming: $upcoming,
            onCard: $onCard,
            ledgerChange: null,
            alone: Spent::nothing(),
            countsLedger: $this->countsLedger,
            cardsWithoutPurchases: $this->cardsWithoutPurchases,
        );
    }

    /**
     * Own expenses cannot change in a closed month, so what differs is the ledger's. One thing comes without a change of it: a card
     * that is taken up again can make the mark of an entry count again.
     */
    private static function ledgerChange(PersonalMonth $month, SpendingOfMonth $spending): ?Money
    {
        if ($month->expenses_minor === null || $month->moves_minor === null) {
            return null;
        }

        $change = ($spending->movesMinor - $spending->expensesMinor) - ($month->moves_minor - $month->expenses_minor);

        return $change === 0 ? null : Money::of($change, $month->base_currency);
    }
}
