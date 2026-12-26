<?php

declare(strict_types=1);

namespace App\Personal\Debts;

use App\Personal\Exceptions\PersonalChangeRefused;
use App\Personal\OpenMonthSync;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use SensitiveParameter;

/**
 * Debts that become part of a collected one from a month on, and the way back. The loans that take their place are marked, and
 * start in the same month: `LoanEditor` adds them and calls `move()`. All that is entered about a moved debt stays, so that
 * undoing the move brings it back.
 *
 * `undo()` is one transaction, locked and refused as `DebtEditor` says. Call `move()` and
 * `releaseAll()` inside that of the change.
 */
final readonly class DebtMoves
{
    public function __construct(private DebtChanges $changes, private OpenMonthSync $sync) {}

    /**
     * The debts that moved into a collected one, with the loans that came with them: those of `$collected->loans`, which are
     * loaded if they are not.
     *
     * @return list<array{month: CarbonImmutable, debts: list<PersonalDebt>, loans: list<DebtLoan>}> the earliest first
     */
    public function in(PersonalDebt $collected): array
    {
        $moves = [];
        $loans = $collected->loans->loadMissing('terms');

        foreach ($this->movedTo($collected)->get()->groupBy(fn (PersonalDebt $debt): string => (string) $debt->moved_from?->toDateString()) as $day => $debts) {
            $month = CarbonImmutable::parse($day);
            $moves[] = ['month' => $month, 'debts' => array_values($debts->all()), 'loans' => $this->startingWithMove($loans, $month)];
        }

        return $moves;
    }

    /**
     * The loans that came with the move of a month, as they are stored.
     *
     * @return list<DebtLoan>
     */
    public function loansFrom(PersonalDebt $collected, CarbonImmutable $month): array
    {
        return $this->startingWithMove($collected->loans()->with('terms')->get(), $month);
    }

    /**
     * The debts that can move into a collected one in their currency, each with the first month it can move from: after all that
     * is entered, paid or bought on it. `move()` refuses it before that.
     *
     * @param  list<PersonalDebt>  $debts  of one owner, with their balances
     * @return list<array{debt: PersonalDebt, from: CarbonImmutable}>
     */
    public function movable(#[SensitiveParameter] array $debts): array
    {
        $able = array_values(array_filter($debts, fn (PersonalDebt $debt): bool => $debt->kind !== DebtKind::Collected && ! $debt->isMoved()));
        $latest = $this->changes->latestEntries($able);

        return array_map(fn (PersonalDebt $debt): array => ['debt' => $debt, 'from' => ($latest[$debt->id] ?? $debt->startsFrom())->addMonth()], $able);
    }

    /**
     * Moves debts of the owner into the collected one from a month on: they have no line from then.
     *
     * @param  list<PersonalDebt>  $debts
     *
     * @throws PersonalChangeRefused when one is in another currency, collected or moved already, or something is entered or marked on it in the month or later
     * @throws ModelNotFoundException when one is gone by now, or is not that of the owner
     */
    public function move(PersonalDebt $collected, CarbonImmutable $month, #[SensitiveParameter] array $debts): void
    {
        $ids = array_map(fn (PersonalDebt $debt): string => $debt->id, $debts);

        foreach ($collected->user->personalDebts()->with('user')->orderBy('id')->findOrFail($ids) as $debt) {
            $this->refuseUnlessCanMove($collected, $month, $debt);
            $debt->update(['moved_to_id' => $collected->id, 'moved_from' => $month->toDateString()]);
            $this->sync->debt($debt);
        }
    }

    /**
     * Undoes the move of a month: brings the debts back and deletes the loans that came with them. A collected debt with no
     * other loan goes too.
     *
     * @return PersonalDebt|null the collected debt; null when it went
     *
     * @throws PersonalChangeRefused when the collected debt has a line that is closed or paid in the month or later, another loan would lack a minimum, or it would go but has a line with a note
     * @throws ModelNotFoundException when the debt is gone by now, or nothing moved into it that month
     */
    public function undo(PersonalDebt $collected, CarbonImmutable $month): ?PersonalDebt
    {
        $month = $month->startOfMonth();

        return DB::transaction(function () use ($collected, $month): ?PersonalDebt {
            $current = $this->changes->lock($collected->id);
            $debts = $this->movedTo($current)->where('moved_from', $month->toDateString())->get();
            throw_if($debts->isEmpty(), new ModelNotFoundException()->setModel(PersonalDebt::class));
            $this->changes->refuseIfSettledSince($current, $month, PersonalChangeRefused::moveIsPaid());

            // The minimum of a loan that goes may have paid interest of the others.
            $before = $this->changes->withoutMinimum($current, $month);
            $current->loans()->whereKey(array_map(fn (DebtLoan $loan): string => $loan->id, $this->loansFrom($current, $month)))->delete();
            $isLeft = $current->loans()->exists();

            if ($isLeft) {
                $this->changes->refuseWithoutMinimum($current, $month, $before);
                $this->changes->follow($current);
            } else {
                $this->sync->removeDebt($current);
            }

            $this->release($debts);

            if (! $isLeft) {
                $current->delete();
            }

            return $isLeft ? $current : null;
        });
    }

    /**
     * Before a collected debt is deleted, and after its lines are gone: brings back all that moved into it.
     */
    public function releaseAll(PersonalDebt $collected): void
    {
        $this->release($this->movedTo($collected)->get());
    }

    /**
     * @param  Collection<int, DebtLoan>  $loans  with their terms
     * @return list<DebtLoan>
     */
    private function startingWithMove(#[SensitiveParameter] Collection $loans, CarbonImmutable $month): array
    {
        return array_values($loans->filter(fn (DebtLoan $loan): bool => $loan->came_with_move && $loan->startsFrom()->equalTo($month))->all());
    }

    /**
     * @param  Collection<int, PersonalDebt>  $debts  with their owner
     */
    private function release(Collection $debts): void
    {
        foreach ($debts as $debt) {
            $debt->update(['moved_to_id' => null, 'moved_from' => null]);
            $this->sync->debt($debt);
        }
    }

    /**
     * @throws PersonalChangeRefused
     */
    private function refuseUnlessCanMove(PersonalDebt $collected, CarbonImmutable $month, PersonalDebt $debt): void
    {
        $refusal = PersonalChangeRefused::debtCannotMove();
        throw_if($debt->currency !== $collected->currency || $debt->kind === DebtKind::Collected || $debt->isMoved(), $refusal);
        throw_if($debt->balances()->where('month', '>=', $month->toDateString())->exists(), $refusal);
        throw_if($this->changes->hasPurchase($debt, $month), $refusal);
        $this->changes->refuseIfSettledSince($debt, $month, $refusal);
    }

    /**
     * @return Builder<PersonalDebt>
     */
    private function movedTo(PersonalDebt $collected): Builder
    {
        return PersonalDebt::query()->where('moved_to_id', $collected->id)->with('user')->orderBy('moved_from')->orderBy('id');
    }
}
