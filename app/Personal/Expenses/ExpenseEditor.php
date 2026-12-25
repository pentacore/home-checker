<?php

declare(strict_types=1);

namespace App\Personal\Expenses;

use App\Costs\Exceptions\MonthIsClosed;
use App\Currency\BaseAmount;
use App\Currency\RateUnavailable;
use App\Ledger\LedgerEntry;
use App\Models\User;
use App\Money\AmountTooLarge;
use App\Money\Money;
use App\Personal\ClosedMonths;
use App\Personal\Debts\PersonalDebt;
use App\Personal\Exceptions\PersonalChangeRefused;
use App\Personal\OwnerLock;
use App\Personal\PersonalCategory;
use App\Personal\PersonalLimits;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use SensitiveParameter;

/**
 * The only way to write down, change and delete a person's own expenses.
 *
 * Each change is one transaction that first locks the owner's row in `users` and then the months it is about, and goes by the
 * rows as they are stored. A rate is fetched before that. It writes and locks nothing of the household. An expense belongs to
 * the month of its day, opened or not, and in a closed one only its category can be changed. Whatever is refused leaves
 * nothing behind. Texts and amounts are kept out of messages and traces as in `PaymentEditor`.
 *
 * @phpstan-type ExpenseChanges array{spent_on?: CarbonImmutable, description?: string, total?: Money, rate?: string|null, category_id?: int|null, card?: PersonalDebt|null}
 */
final readonly class ExpenseEditor
{
    /** The most expenses a person can have in a month. The text of `PersonalChangeRefused::tooManyExpenses()` has the same number. */
    public const int LIMIT = 1000;

    /** The first day an expense can be from, as for an entry of the ledger. */
    private const string FIRST_DAY = '2000-01-01';

    /**
     * @throws PersonalChangeRefused when no rate can be had, the amount, the category or the card does not fit, or the month is full
     * @throws MonthIsClosed when its month is closed
     * @throws ModelNotFoundException when the card is not one of the person's own
     */
    public function create(User $owner, #[SensitiveParameter] ExpenseDraft $draft): PersonalExpense
    {
        $this->assertFits($draft->spentOn, $draft->description, $draft->total);
        $base = $this->convert($owner, $draft->total, $draft->spentOn, $draft->rate);

        return DB::transaction(function () use ($owner, $draft, $base): PersonalExpense {
            $current = OwnerLock::acquire(User::query()->whereKey($owner->id));
            ClosedMonths::refuse($current, $draft->spentOn);
            $this->refuseIfFull($current, $draft->spentOn);
            PersonalCategory::refuseUnlessUsable($current, $draft->categoryId);

            return $current->personalExpenses()->create([
                'spent_on' => $draft->spentOn->toDateString(),
                'description' => $draft->description,
                'total' => $draft->total,
                ...$this->converted($base),
                'category_id' => $draft->categoryId,
                'personal_debt_id' => $this->usableCard($current, $draft->card, $draft->spentOn)?->id,
            ]);
        });
    }

    /**
     * Changes the given fields and leaves the others as they are stored: what another request changed in the meantime is not put
     * back. `rate` null means that of the day. When `rate` is not mentioned, one typed by hand stays as long as the currency does,
     * and one that was fetched is only fetched again for another day or currency.
     *
     * @param  ExpenseChanges  $changes
     *
     * @throws PersonalChangeRefused as `create()`, but the category it has already can be a removed one
     * @throws MonthIsClosed when the month it is in or moves to is closed, and more than the category changes
     * @throws ModelNotFoundException when the expense is gone by now, or the card is not one of the person's own
     */
    public function change(PersonalExpense $expense, #[SensitiveParameter] array $changes): void
    {
        do {
            $read = PersonalExpense::query()->with('user')->findOrFail($expense->id);
            $day = $changes['spent_on'] ?? $read->spent_on;
            $total = $changes['total'] ?? $read->total;
            $this->assertFits($day, $changes['description'] ?? $read->description, $total);
            $base = $this->convertAgain($read, $total, $day, $changes);
        } while (! $this->store($read, $day, $total, $base, $changes));
    }

    /**
     * @throws MonthIsClosed when its month is closed
     * @throws ModelNotFoundException when the expense is gone by now
     */
    public function delete(PersonalExpense $expense): void
    {
        DB::transaction(function () use ($expense): void {
            $current = $this->lock($expense->id);
            ClosedMonths::refuse($current->user, $current->spent_on);

            $current->delete();
        });
    }

    /**
     * Stores a change that was worked out from an expense as it was read. False, and nothing is stored, when the amount, the day
     * or the rate it was worked out from has changed since.
     *
     * @param  ExpenseChanges  $changes
     */
    private function store(PersonalExpense $read, CarbonImmutable $day, #[SensitiveParameter] Money $total, #[SensitiveParameter] BaseAmount $base, #[SensitiveParameter] array $changes): bool
    {
        return DB::transaction(function () use ($read, $day, $total, $base, $changes): bool {
            $current = $this->lock($read->id);
            $basis = ['spent_on', 'total_minor', 'currency', 'rate', 'rate_date', 'rate_overridden'];

            if ($current->only($basis) != $read->only($basis)) {
                return false;
            }

            [$owner, $before, $categoryBefore] = [$current->user, $current->spent_on, $current->category_id];
            $current->fill([
                'spent_on' => $day->toDateString(),
                'description' => $changes['description'] ?? $current->description,
                'total' => $total,
                ...$this->converted($base),
                'category_id' => array_key_exists('category_id', $changes) ? $changes['category_id'] : $current->category_id,
                'personal_debt_id' => array_key_exists('card', $changes) ? $changes['card']?->id : $current->personal_debt_id,
            ]);
            $moves = ! $before->isSameMonth($day);

            if (array_diff_key($current->getDirty(), ['category_id' => true]) !== []) {
                ClosedMonths::refuse($owner, $before, $day);
            }

            if ($moves) {
                $this->refuseIfFull($owner, $day);
            }

            PersonalCategory::refuseUnlessUsable($owner, $current->category_id, $categoryBefore);

            if ($moves || $current->isDirty('personal_debt_id')) {
                $this->usableCard($owner, array_key_exists('card', $changes) ? $changes['card'] : $current->card, $day);
            }

            $current->save();

            return true;
        });
    }

    /**
     * The expense as it is stored, with its owner, whose row is locked.
     */
    private function lock(string $id): PersonalExpense
    {
        $owner = OwnerLock::acquire(User::query()->whereHas('personalExpenses', fn (Builder $expenses): Builder => $expenses->whereKey($id)));

        return $owner->personalExpenses()->findOrFail($id)->setRelation('user', $owner);
    }

    /**
     * What a changed expense counts, with the rate it has as long as nothing says otherwise.
     *
     * @param  ExpenseChanges  $changes
     */
    private function convertAgain(PersonalExpense $read, #[SensitiveParameter] Money $total, CarbonImmutable $day, #[SensitiveParameter] array $changes): BaseAmount
    {
        $typed = $changes['rate'] ?? null;

        if ($typed !== null || $read->rate === null || $total->currency !== $read->currency) {
            return $this->convert($read->user, $total, $day, $typed);
        }

        if ($read->rate_overridden) {
            return $this->convert($read->user, $total, $day, array_key_exists('rate', $changes) ? null : $read->rate);
        }

        if (! $day->isSameDay($read->spent_on)) {
            return $this->convert($read->user, $total, $day, null);
        }

        return new BaseAmount($this->convert($read->user, $total, $day, $read->rate)->minor, $read->rate, $read->rate_date, false);
    }

    /**
     * @param  ?string  $rate  typed by hand; null for that of the day, which may be fetched
     *
     * @throws PersonalChangeRefused
     */
    private function convert(User $owner, #[SensitiveParameter] Money $total, CarbonImmutable $day, #[SensitiveParameter] ?string $rate): BaseAmount
    {
        $currency = $owner->householdOrFail()->base_currency;
        throw_if($rate !== null && $total->currency === $currency, PersonalChangeRefused::rateForBaseCurrency());

        try {
            $base = BaseAmount::of($total, $currency, $day, $rate);
        } catch (RateUnavailable) {
            // Its own message has the day and the currency, and is logged.
            throw PersonalChangeRefused::expenseRateUnavailable();
        } catch (InvalidArgumentException) {
            throw PersonalChangeRefused::rateNotUsable();
        } catch (AmountTooLarge) {
            throw PersonalChangeRefused::expenseTooLarge();
        }

        throw_if($base->minor <= 0, PersonalChangeRefused::expenseTooSmall());
        throw_if($base->minor > LedgerEntry::MAX_MINOR, PersonalChangeRefused::expenseTooLarge());

        return $base;
    }

    /**
     * @return array{rate: string|null, rate_date: string|null, rate_overridden: bool, base_minor: int}
     */
    private function converted(#[SensitiveParameter] BaseAmount $base): array
    {
        return ['rate' => $base->rate, 'rate_date' => $base->rateDate?->toDateString(), 'rate_overridden' => $base->overridden, 'base_minor' => $base->minor];
    }

    /**
     * The card as it is stored, when it can have paid something that day.
     *
     * @throws PersonalChangeRefused when it is not a card in use that month
     * @throws ModelNotFoundException when it is not one of the person's own
     */
    private function usableCard(User $owner, #[SensitiveParameter] ?PersonalDebt $card, CarbonImmutable $day): ?PersonalDebt
    {
        if (! $card instanceof PersonalDebt) {
            return null;
        }

        $stored = $owner->personalDebts()->findOrFail($card->id);
        throw_unless($stored->isCardInUseIn($day), PersonalChangeRefused::cardNotInUse());

        return $stored;
    }

    /**
     * @throws PersonalChangeRefused when there is no room for one more expense in the month of the day
     */
    private function refuseIfFull(User $owner, CarbonImmutable $day): void
    {
        $inMonth = $owner->personalExpenses()->whereBetween('spent_on', [$day->startOfMonth()->toDateString(), $day->endOfMonth()->toDateString()])->count();

        throw_if($inMonth >= self::LIMIT, PersonalChangeRefused::tooManyExpenses());
    }

    /**
     * What the table is not for is the caller's mistake, stopped before the database, whose errors repeat the row in the logs.
     *
     * @throws InvalidArgumentException
     */
    private function assertFits(CarbonImmutable $day, #[SensitiveParameter] string $description, #[SensitiveParameter] Money $total): void
    {
        $lastDay = CarbonImmutable::now()->addYear()->toDateString();
        throw_if($day->toDateString() < self::FIRST_DAY || $day->toDateString() > $lastDay, InvalidArgumentException::class, 'The day is before 2000 or more than a year ahead.');
        throw_if($description === '', InvalidArgumentException::class, 'The description is empty.');
        PersonalLimits::assertTexts($description, null);
        PersonalLimits::assertAmount($total);
        throw_if($total->minor === 0 || $total->minor > LedgerEntry::MAX_MINOR, InvalidArgumentException::class, 'The amount is zero or too large.');
    }
}
