<?php

declare(strict_types=1);

namespace App\Costs;

use App\Costs\Exceptions\MonthAlreadyExists;
use App\Costs\Exceptions\MonthCannotBePlanned;
use App\Costs\Exceptions\MonthInFuture;
use App\Households\Household;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Opens a month: stores it with the people who take part and a line for every cost the rules make in it, so amounts can
 * be entered.
 *
 * Everything that may take a while, the rates, is fetched before the transaction. The unique index on the household and
 * the month is what lets a month open at most once whoever races: the loser gets `MonthAlreadyExists`.
 */
final readonly class MonthOpener
{
    public function __construct(private LineConverter $converter) {}

    /**
     * @param  CarbonImmutable  $month  Any day in the month to open.
     *
     * @throws MonthInFuture when the month has not begun
     * @throws MonthAlreadyExists when the household has already opened it
     * @throws MonthCannotBePlanned when the household has no payer, or has several sharers and one has no income in force then
     */
    public function open(Household $household, CarbonImmutable $month): CostMonth
    {
        $first = $month->startOfMonth();

        throw_if($first->greaterThan(CarbonImmutable::now()->startOfMonth()), MonthInFuture::for($first));
        throw_if($household->costMonths()->where('month', $first->toDateString())->exists(), MonthAlreadyExists::for($first));

        $parties = $this->partiesOf($household, $first);

        $stored = new CostMonth([
            'month' => $first,
            'status' => MonthStatus::Open,
            'opened_at' => now(),
        ]);
        $stored->household_id = $household->id;
        $stored->setRelation('household', $household);

        $amounts = MonthAmounts::for($household)->forMonth($first);
        $lines = $this->linesOf($amounts, $stored, $first);

        try {
            DB::transaction(function () use ($household, $stored, $first, $parties, $amounts, &$lines): void {
                // A rule that is deleted at this moment (a cost version, a mortgage term) is deleted under the household's lock,
                // after it has seen that no stored month rests on it. Taking a shared lock first makes this month either
                // visible to that check or built on the rules as they stand once the delete is done: the lines are worked out
                // again when the rules are not what the first look found. A change of a contribution or of the payer takes the same lock
                // (`Household::lockAgainstOpening`), so who takes part is read again under this one too.
                $locked = Household::query()->whereKey($household->id)->lock('for key share')->firstOrFail();
                $current = MonthAmounts::for($household)->forMonth($first);

                if ($this->signature($current) !== $this->signature($amounts)) {
                    $lines = $this->linesOf($current, $stored, $first);
                }

                $people = HouseholdParticipants::for($locked)->inMonth($first);

                if ($people->payer->id !== $parties->payer->id || $people->participants != $parties->participants) {
                    $people = $this->partiesOf($locked, $first);
                }

                $stored->payer_id = $people->payer->id;
                $stored->save();
                $stored->participants()->saveMany(array_map(
                    fn (Participant $participant): CostMonthMember => new CostMonthMember([
                        'user_id' => $participant->userId,
                        'kind' => $participant->kind,
                        'fixed_minor' => $participant->fixed?->minor,
                    ]),
                    $people->participants,
                ));
                $stored->lines()->saveMany($lines);
            });
        } catch (UniqueConstraintViolationException) {
            throw MonthAlreadyExists::for($first);
        }

        return $stored->load(['participants', 'lines']);
    }

    /**
     * Who the month is opened for. It is only opened when it can also be shown: with several sharers its split needs an
     * income for each of them.
     *
     * @throws MonthCannotBePlanned
     */
    private function partiesOf(Household $household, CarbonImmutable $first): MonthParties
    {
        $parties = HouseholdParticipants::for($household)->inMonth($first);
        $parties->incomeShares($parties->incomes(), $first);

        return $parties;
    }

    /**
     * The lines a month opens with: one for each amount, converted to the base currency.
     *
     * @param  list<PlannedAmount>  $amounts
     * @return list<CostMonthLine>
     */
    private function linesOf(array $amounts, CostMonth $stored, CarbonImmutable $first): array
    {
        $lines = [];

        foreach ($amounts as $position => $amount) {
            $line = CostMonthLine::forPlannedAmount($amount, $first, $position);
            $line->setRelation('month', $stored);
            $this->converter->convert($line);
            $lines[] = $line;
        }

        return $lines;
    }

    /**
     * What a month's lines are made of, to tell whether the rules changed between two looks.
     *
     * @param  list<PlannedAmount>  $amounts
     * @return list<array{int, int, string, string, string, int|null}>
     */
    private function signature(array $amounts): array
    {
        return array_map(
            fn (PlannedAmount $amount): array => [$amount->item->id, $amount->original->minor, $amount->original->currency, $amount->splitRule->value, $amount->basis, $amount->actual?->minor],
            $amounts,
        );
    }
}
