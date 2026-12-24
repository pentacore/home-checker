<?php

declare(strict_types=1);

namespace App\Costs;

use App\Costs\Exceptions\MonthCannotBePlanned;
use App\Households\Exceptions\ContributionRefused;

/**
 * Brings the people of an open month in line with who takes part in it: people are added, removed, or given another kind
 * or fixed amount. An override stays with its person. Only a change of a contribution comes here: a cost, a reading or an
 * income changes nobody's part in a stored month, so a reopened month keeps the people it was closed with.
 *
 * What one person contributes also moves what everyone on a share transfers. A transfer that is marked as received stays
 * at its amount: a change of the people that would move it is refused.
 */
final readonly class ParticipantSync
{
    /**
     * @param  CostMonth  $lockedOpenMonth  An open month whose row the running transaction holds.
     *
     * @throws ContributionRefused when someone who would be removed or changed, or whose amount would, has a transfer marked as received
     * @throws MonthCannotBePlanned when the month has a received transfer and could not be split any more
     */
    public function sync(CostMonth $lockedOpenMonth, MonthParties $parties): void
    {
        $stored = $lockedOpenMonth->participants()->with('user')->get()->keyBy('user_id');
        $wanted = collect($parties->participants)->keyBy('userId');
        $received = $stored->filter(fn (CostMonthMember $member): bool => $member->kind === ContributionKind::Share && $member->received_at !== null);
        $before = $received->isEmpty() ? [] : $this->amountsBefore($lockedOpenMonth);
        $changed = false;

        foreach ($stored as $userId => $member) {
            $participant = $wanted->get($userId);

            if (! $participant instanceof Participant) {
                $this->refuseIfReceived($lockedOpenMonth, $member);
                $member->delete();
                $changed = true;

                continue;
            }

            $member->fill(['kind' => $participant->kind, 'fixed_minor' => $participant->fixed?->minor]);

            if ($member->isDirty()) {
                $this->refuseIfReceived($lockedOpenMonth, $member);
                $member->save();
                $changed = true;
            }
        }

        foreach ($wanted->diffKeys($stored) as $participant) {
            $lockedOpenMonth->participants()->create([
                'user_id' => $participant->userId,
                'kind' => $participant->kind,
                'fixed_minor' => $participant->fixed?->minor,
            ]);
            $changed = true;
        }

        if (! $changed || $before === []) {
            return;
        }

        $after = $this->amounts($lockedOpenMonth);

        foreach ($received as $userId => $member) {
            throw_if($after[$userId] !== $before[$userId], ContributionRefused::receivedAmountChanges($member->user, $lockedOpenMonth->month));
        }
    }

    /**
     * The amounts to hold the received transfers to; none when the month cannot be split as it is, since it shows no
     * amounts then and the change may be what mends it.
     *
     * @return array<int, int>
     */
    private function amountsBefore(CostMonth $month): array
    {
        try {
            return $this->amounts($month);
        } catch (MonthCannotBePlanned) {
            return [];
        }
    }

    /**
     * What each person of the month transfers, by user id, with the people as they are stored now.
     *
     * @return array<int, int>
     *
     * @throws MonthCannotBePlanned when the month cannot be split
     */
    private function amounts(CostMonth $month): array
    {
        return array_column(
            array_map(
                fn (MemberTransfer $transfer): array => ['id' => $transfer->userId, 'minor' => $transfer->effective->minor],
                StoredMonthView::of($month->load(StoredMonthView::RELATIONS))->split->transfers,
            ),
            'minor',
            'id',
        );
    }

    private function refuseIfReceived(CostMonth $month, CostMonthMember $member): void
    {
        throw_if($member->received_at !== null, ContributionRefused::transferReceived($member->user, $month->month));
    }
}
