<?php

declare(strict_types=1);

namespace App\Statistics;

use App\Money\Money;

/**
 * What a closed month asked of the payer and of those who transfer to them, from the figures it froze, as the month page shows
 * them: each transfer is the one set by hand when there is one, flagged, else the calculated one, and the payer carries the
 * shared amount less the transfers, so the two always add up to the shared amount (`MonthSplit::$payerRemainder` is the same
 * figure).
 */
final class PersonSeries
{
    /**
     * `transfer` is what everyone but the payer transfers, `payer_part` what the payer carries of the shared amount: they add up
     * to it. `calculated` is what the rules made of the transfers and `parts_unrounded` the sum of the lines' frozen parts, before
     * a transfer was rounded up.
     *
     * @return array{payer_part: int, transfer: int, calculated: int, parts_unrounded: int, overridden: bool, override_reason: string|null}
     */
    public static function of(ClosedMonth $month, int $sharedMinor): array
    {
        $calculated = 0;
        $transfer = 0;
        $reasons = [];

        foreach ($month->participants as $participant) {
            // Closing freezes every transfer; a person without one falls back on their own parts.
            $frozen = $participant->frozen->minor ?? $participant->fixed->minor ?? $month->parts[$participant->userId] ?? 0;
            $calculated += $frozen;
            $transfer += $participant->override->minor ?? $frozen;

            if ($participant->override instanceof Money) {
                $reasons[] = $participant->overrideReason;
            }
        }

        return [
            'payer_part' => $sharedMinor - $transfer,
            'transfer' => $transfer,
            'calculated' => $calculated,
            'parts_unrounded' => array_sum($month->parts),
            'overridden' => $reasons !== [],
            'override_reason' => $reasons[0] ?? null,
        ];
    }
}
