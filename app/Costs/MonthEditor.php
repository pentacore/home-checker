<?php

declare(strict_types=1);

namespace App\Costs;

use App\Costs\Exceptions\MonthIsClosed;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Changes what a month says about the transfer: the override with its reason, and whether it was received.
 *
 * Under the month's row lock, like every change to it. The override is for an open month only, and never larger than
 * what the month shares, so the payer's remainder is never negative; marking the transfer as received is allowed in any
 * state, since it happens after a month closes. A request that asks for both on a closed month is refused as a whole.
 */
final readonly class MonthEditor
{
    /**
     * @param  array{transfer_override?: array{amount_minor: int, reason: string}|null, transfer_received?: bool}  $changes
     *
     * @throws MonthIsClosed when an override is asked of a closed month
     * @throws ValidationException when the override is above the shared amount of the month
     * @throws Exceptions\MonthCannotBePlanned when the month splits by income and a member has no income in force then
     */
    public function update(CostMonth $month, array $changes): CostMonth
    {
        return DB::transaction(function () use ($month, $changes): CostMonth {
            $locked = array_key_exists('transfer_override', $changes) ? MonthLock::open($month) : MonthLock::acquire($month);

            if (array_key_exists('transfer_override', $changes)) {
                $override = $changes['transfer_override'];

                if ($override !== null) {
                    $shared = StoredMonthView::of($locked->load('lines.item'))->totals->shared;

                    if ($override['amount_minor'] > $shared->minor) {
                        throw ValidationException::withMessages(['transfer_override.amount_minor' => __('The transfer cannot be larger than the shared amount of the month.')]);
                    }
                }

                $locked->transfer_override_minor = $override['amount_minor'] ?? null;
                $locked->transfer_override_reason = $override['reason'] ?? null;
            }

            if (array_key_exists('transfer_received', $changes)) {
                $locked->transfer_received_at = $changes['transfer_received'] ? ($locked->transfer_received_at ?? now()) : null;
            }

            $locked->save();

            return $locked->load(['payer', 'partner', 'lines.item']);
        });
    }
}
