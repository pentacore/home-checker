<?php

declare(strict_types=1);

namespace App\Statistics;

use App\Costs\ContributionKind;
use App\Money\Money;

/**
 * What a closed month asked of each person who took part in it, from the figures it froze, as the month page shows them: each
 * transfer is the one set by hand when there is one, flagged, else the calculated one, and the payer carries the shared amount
 * less all the transfers, so the amounts always add up to the shared amount (`MonthSplit::$payerRemainder` is the same figure).
 *
 * @phpstan-type Person array{role: 'payer'|'share'|'fixed', amount: int, calculated: int|null, parts_unrounded: int|null, overridden: bool, override_reason: string|null}
 */
final class PersonSeries
{
    /**
     * `amount` is what the person carries of the shared amount. `calculated` is what the rules made of their transfer and
     * `parts_unrounded` the sum of their lines' frozen parts, before the transfer was rounded up; both are null for the payer,
     * who transfers nothing.
     *
     * @return array<int, Person> by member id
     */
    public static function of(ClosedMonth $month, int $sharedMinor): array
    {
        $people = [];
        $transferred = 0;

        foreach ($month->participants as $participant) {
            // Closing freezes every transfer; a person without one falls back on their own parts.
            $calculated = $participant->frozen->minor ?? $participant->fixed->minor ?? $month->parts[$participant->userId] ?? 0;
            $amount = $participant->override->minor ?? $calculated;
            $overridden = $participant->override instanceof Money;
            $transferred += $amount;

            $people[$participant->userId] = [
                'role' => $participant->kind === ContributionKind::Fixed ? 'fixed' : 'share',
                'amount' => $amount,
                'calculated' => $calculated,
                'parts_unrounded' => $month->parts[$participant->userId] ?? 0,
                'overridden' => $overridden,
                'override_reason' => $overridden ? $participant->overrideReason : null,
            ];
        }

        $people[$month->payerId] = [
            'role' => 'payer',
            'amount' => $sharedMinor - $transferred,
            'calculated' => null,
            'parts_unrounded' => null,
            'overridden' => false,
            'override_reason' => null,
        ];

        return $people;
    }
}
