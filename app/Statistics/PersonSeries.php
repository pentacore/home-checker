<?php

declare(strict_types=1);

namespace App\Statistics;

/**
 * What a closed month asked of each of the two people, from the figures it froze: the partner's parts of the lines
 * and the transfer, which is the one set by hand when there is one (flagged) and the calculated one otherwise.
 */
final class PersonSeries
{
    /**
     * `partner_part` is the sum of the lines' frozen partner parts, `payer_part` what is left of the shared amount, `transfer`
     * what the partner transfers (the override when set), `transfer_calculated` what the rules made of it.
     *
     * @return array{payer_part: int, partner_part: int, transfer: int, transfer_calculated: int, transfer_overridden: bool, transfer_override_reason: string|null}
     */
    public static function of(ClosedMonth $month, int $sharedMinor, int $partnerPartMinor): array
    {
        $calculated = $month->calculatedTransferMinor ?? $partnerPartMinor;

        return [
            'payer_part' => $sharedMinor - $partnerPartMinor,
            'partner_part' => $partnerPartMinor,
            'transfer' => $month->overrideMinor ?? $calculated,
            'transfer_calculated' => $calculated,
            'transfer_overridden' => $month->overrideMinor !== null,
            'transfer_override_reason' => $month->overrideMinor === null ? null : $month->overrideReason,
        ];
    }
}
