<?php

declare(strict_types=1);

namespace App\Statistics;

/**
 * What a closed month asked of each of the two people, from the figures it froze, as the month page shows them: the partner
 * carries the transfer (the one set by hand when there is one, flagged, else the calculated one) and the payer the shared amount
 * less that transfer, so the two always add up to the shared amount (`MonthTotals::payerRemainder` is the same figure).
 */
final class PersonSeries
{
    /**
     * `partner_part` is what the partner transfers, `payer_part` what the payer carries of the shared amount: they add up to it.
     * `transfer` is the same figure as `partner_part`, under the name the month page gives it, `transfer_calculated` what the
     * rules made of it and `partner_parts_unrounded` the sum of the lines' frozen partner parts, before the transfer was rounded up.
     *
     * @return array{payer_part: int, partner_part: int, transfer: int, transfer_calculated: int, partner_parts_unrounded: int, transfer_overridden: bool, transfer_override_reason: string|null}
     */
    public static function of(ClosedMonth $month, int $sharedMinor, int $partnerPartsMinor): array
    {
        $calculated = $month->calculatedTransferMinor ?? $partnerPartsMinor;
        $transfer = $month->overrideMinor ?? $calculated;

        return [
            'payer_part' => $sharedMinor - $transfer,
            'partner_part' => $transfer,
            'transfer' => $transfer,
            'transfer_calculated' => $calculated,
            'partner_parts_unrounded' => $partnerPartsMinor,
            'transfer_overridden' => $month->overrideMinor !== null,
            'transfer_override_reason' => $month->overrideMinor === null ? null : $month->overrideReason,
        ];
    }
}
