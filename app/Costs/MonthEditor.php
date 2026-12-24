<?php

declare(strict_types=1);

namespace App\Costs;

use App\Costs\Exceptions\MonthIsClosed;
use App\Models\User;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Changes what a month says about one person's transfer: the override with its reason, and whether it was received.
 *
 * Under the month's row lock, like every change to it. The override is for an open month only, and never larger than
 * what the month shares; marking the transfer as received is allowed in any state, since it happens after a month
 * closes. A request that asks for both on a closed month is refused as a whole.
 */
final readonly class MonthEditor
{
    /**
     * @param  array{override?: array{amount_minor: int, reason: string}|null, received?: bool}  $changes
     *
     * @throws ModelNotFoundException when the member does not take part in the month
     * @throws MonthIsClosed when an override is asked of a closed month
     * @throws ValidationException when the override is above the shared amount of the month
     * @throws Exceptions\MonthCannotBePlanned when the month splits by income and a member has no income in force then
     */
    public function update(CostMonth $month, User $member, array $changes): CostMonth
    {
        return DB::transaction(function () use ($month, $member, $changes): CostMonth {
            $locked = array_key_exists('override', $changes) ? MonthLock::open($month) : MonthLock::acquire($month);
            $participant = $locked->participants()->where('user_id', $member->id)->firstOrFail();

            if (array_key_exists('override', $changes)) {
                $override = $changes['override'];

                if ($override !== null) {
                    $shared = StoredMonthView::of($locked->load(StoredMonthView::RELATIONS))->split->shared;

                    if ($override['amount_minor'] > $shared->minor) {
                        // The field of the request the API takes the override in.
                        throw ValidationException::withMessages(['transfer_override.amount_minor' => __('The transfer cannot be larger than the shared amount of the month.')]);
                    }
                }

                $participant->override_minor = $override['amount_minor'] ?? null;
                $participant->override_reason = $override['reason'] ?? null;
            }

            if (array_key_exists('received', $changes)) {
                $participant->received_at = $changes['received'] ? ($participant->received_at ?? now()->toImmutable()) : null;
            }

            $participant->save();

            return $locked->load(StoredMonthView::RELATIONS);
        });
    }
}
