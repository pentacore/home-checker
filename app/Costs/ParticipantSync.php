<?php

declare(strict_types=1);

namespace App\Costs;

use App\Households\Exceptions\ContributionRefused;

/**
 * Brings the people of an open month in line with who takes part in it: people are added, removed, or given another kind
 * or fixed amount. An override stays with its person. Only a change of a contribution comes here: a cost, a reading or an
 * income changes nobody's part in a stored month, so a reopened month keeps the people it was closed with.
 */
final readonly class ParticipantSync
{
    /**
     * @param  CostMonth  $lockedOpenMonth  An open month whose row the running transaction holds.
     *
     * @throws ContributionRefused when someone who would be removed or changed has a transfer marked as received
     */
    public function sync(CostMonth $lockedOpenMonth, MonthParties $parties): void
    {
        $stored = $lockedOpenMonth->participants()->with('user')->get()->keyBy('user_id');
        $wanted = collect($parties->participants)->keyBy('userId');

        foreach ($stored as $userId => $member) {
            $participant = $wanted->get($userId);

            if (! $participant instanceof Participant) {
                $this->refuseIfReceived($lockedOpenMonth, $member);
                $member->delete();

                continue;
            }

            $member->fill(['kind' => $participant->kind, 'fixed_minor' => $participant->fixed?->minor]);

            if ($member->isDirty()) {
                $this->refuseIfReceived($lockedOpenMonth, $member);
                $member->save();
            }
        }

        foreach ($wanted->diffKeys($stored) as $participant) {
            $lockedOpenMonth->participants()->create([
                'user_id' => $participant->userId,
                'kind' => $participant->kind,
                'fixed_minor' => $participant->fixed?->minor,
            ]);
        }
    }

    private function refuseIfReceived(CostMonth $month, CostMonthMember $member): void
    {
        throw_if($member->received_at !== null, ContributionRefused::transferReceived($member->user, $month->month));
    }
}
