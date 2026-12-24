<?php

declare(strict_types=1);

namespace App\Households;

use App\Costs\ContributionKind;
use App\Costs\Exceptions\MonthCannotBePlanned;
use App\Costs\HouseholdParticipants;
use App\Costs\MonthKey;
use App\Households\Exceptions\ContributionRefused;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Changes who pays the household's bills, for the months opened from now on: a stored month keeps its payer and its
 * people. The old payer gets a share from the first month after the stored ones, so nobody silently stops contributing,
 * and what they had planned for later while it was dormant goes. One who has nothing before that, like the first member of
 * a household, gets the share from the start: an earlier month can still be opened. The new payer's contribution becomes dormant as it is.
 */
final readonly class PayerChanger
{
    /**
     * Decided under a lock that no month can open past, so that the share starts right after the latest stored month.
     *
     * @throws ValidationException when the new payer is not an active manager of the household
     * @throws ContributionRefused when the old or the new payer has no income in force from then on
     * @throws MonthCannotBePlanned when someone else on a share has none, or the incomes add up to zero then
     */
    public function change(Household $household, User $newPayer): void
    {
        DB::transaction(function () use ($household, $newPayer): void {
            $locked = Household::lockAgainstOpening($household->id);

            if ($locked->payer_id === $newPayer->id) {
                return;
            }

            $payer = $locked->members()->find($newPayer->id);

            if (! $payer instanceof User || ! $payer->isManager() || ! $payer->isActive()) {
                // The field of the request the API takes the payer in.
                throw ValidationException::withMessages(['payer_id' => __('The payer must be an active manager of the household.')]);
            }

            $latest = $locked->costMonths()->orderByDesc('month')->first();
            $from = $latest === null ? CarbonImmutable::now()->startOfMonth() : $latest->month->addMonth();
            $old = $locked->payer;

            if ($old instanceof User) {
                $hasEarlier = $old->contributions()->where('valid_from', '<', $from->toDateString())->exists();
                $start = $hasEarlier ? $from : CarbonImmutable::parse(MonthKey::FIRST_DAY);

                MemberContribution::deleteAfter($old, $start);
                MemberContribution::put($old, $start, ContributionKind::Share, null, $locked->base_currency);
            }

            // With nobody else on a share the payer carries everything, and no income is needed.
            $parties = HouseholdParticipants::for($locked)->inMonth($from, $payer);

            if ($parties->sharers()->count() > 1) {
                foreach (array_filter([$old, $payer]) as $person) {
                    throw_unless($person->hasIncomeOn($from), ContributionRefused::noIncome($person, $from));
                }

                // Everyone has an income, but the month can also not be split when they add up to zero.
                $parties->incomeShares($parties->incomes(), $from);
            }

            $locked->update(['payer_id' => $payer->id]);
        });
    }
}
