<?php

declare(strict_types=1);

namespace App\Personal\Debts;

use App\Costs\MonthKey;
use App\Money\CurrencyMismatch;
use App\Money\Money;
use App\Personal\Exceptions\PersonalChangeRefused;
use App\Personal\PersonalLimits;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use SensitiveParameter;

/**
 * The only way to change what was owed on a debt before it was followed. Only the history goes by it, so no line follows and a
 * closed month does not hinder it.
 *
 * Each change is one transaction, locked as `DebtEditor` says, with the same care for what is logged.
 */
final readonly class OlderBalances
{
    /** Ten years, counted from the present month. The text of `PersonalChangeRefused::olderTooFarBack()` says the same. */
    public const int MOST_MONTHS_BACK = 120;

    public function __construct(private DebtChanges $changes) {}

    /**
     * Sets what was owed in some months, in place of what was entered for the same ones. All are stored, or none.
     *
     * @param  non-empty-array<string, Money>  $balances  by month (`Y-m`)
     * @return bool whether any was added, and not only put in place of another
     *
     * @throws CurrencyMismatch when an amount is not in the currency of the debt
     * @throws PersonalChangeRefused when the debt is new, no loan of a collected one can have been owed before, or a month is not before the debt or too far back
     * @throws ModelNotFoundException when the debt is gone by now
     */
    public function put(PersonalDebt $debt, #[SensitiveParameter] array $balances): bool
    {
        $months = [];

        foreach ($balances as $key => $balance) {
            $months[$key] = MonthKey::parse($key);
            PersonalLimits::assertMonth($months[$key]);
            PersonalLimits::assertAmount($balance);
        }

        return DB::transaction(function () use ($debt, $balances, $months): bool {
            $current = $this->changes->lock($debt->id);
            $this->refuseUnlessTakesOlder($current);
            $first = $current->startsFrom();
            $earliest = CarbonImmutable::now()->startOfMonth()->subMonths(self::MOST_MONTHS_BACK);
            $places = array_flip(array_keys($balances));
            $rows = [];

            foreach ($balances as $key => $balance) {
                throw_if($balance->currency !== $current->currency, CurrencyMismatch::between($current->currency, $balance->currency));
                throw_if($months[$key] >= $first, PersonalChangeRefused::olderNotBefore($places[$key]));
                throw_if($months[$key] < $earliest, PersonalChangeRefused::olderTooFarBack($places[$key]));
                $rows[] = ['month' => $months[$key]->toDateString(), 'balance_minor' => $balance->minor];
            }

            $isAdded = $current->olderBalances()->whereIn('month', array_column($rows, 'month'))->count() < count($rows);
            $current->olderBalances()->upsert($rows, ['personal_debt_id', 'month'], ['balance_minor']);

            return $isAdded;
        });
    }

    /**
     * @throws ModelNotFoundException when the balance is gone by now
     */
    public function remove(OlderBalance $balance): void
    {
        DB::transaction(function () use ($balance): void {
            $this->changes->lockOf('olderBalances', $balance->id)->olderBalances()->findOrFail($balance->id)->delete();
        });
    }

    /**
     * On a collected debt they are what its first loans were owed before, but not those that came with a move, whose debts have
     * their own.
     *
     * @throws PersonalChangeRefused
     */
    private function refuseUnlessTakesOlder(PersonalDebt $debt): void
    {
        throw_if($debt->is_new, PersonalChangeRefused::newDebtHasOlder());

        if ($debt->kind === DebtKind::Collected && $debt->loansWithOlder()->isEmpty()) {
            throw $debt->firstLoans()->contains('is_new', true) ? PersonalChangeRefused::newDebtHasOlder() : PersonalChangeRefused::nothingOlderHere();
        }
    }
}
