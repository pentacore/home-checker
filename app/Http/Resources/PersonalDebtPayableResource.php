<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Costs\MonthKey;
use App\Money\Money;
use App\Personal\Debts\DebtPayable;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * What can be chosen as paid on a debt in one of its owner's open months. Only for the owner.
 *
 * @property array{payable: DebtPayable, currency: string} $resource
 */
final class PersonalDebtPayableResource extends JsonResource
{
    /**
     * @return array{month: string, due: bool, note: string|null, planned: MoneyResource, actual: MoneyResource|null, all: MoneyResource, lowest: MoneyResource|null, interest_waits: bool}
     */
    public function toArray(Request $request): array
    {
        $payable = $this->resource['payable'];
        $money = fn (int $minor): MoneyResource => MoneyResource::make(Money::of($minor, $this->resource['currency']));

        return [
            /** The open month as `YYYY-MM`. */
            'month' => MonthKey::format($payable->month),
            /** Whether a payment is planned that month. When not, what is paid is an extra payment. */
            'due' => $payable->due,
            /** The owner's note on the debt's line that month. */
            'note' => $payable->note,
            /** What is paid by the plan; 0 when `due` is false. */
            'planned' => $money($payable->plannedMinor),
            /** What was really paid; null when nothing is entered, and 0 when nothing was paid. */
            'actual' => $payable->actualMinor === null ? null : $money($payable->actualMinor),
            /** What pays all of it: what is owed with the interest and fee of the month, for a card the bill. */
            'all' => $money($payable->allMinor),
            /** For a collected debt, what the minimums of its loans come to that month. Null for any other debt, and while a loan that owes something has none. */
            'lowest' => $payable->lowestMinor === null ? null : $money($payable->lowestMinor),
            /** Whether the interest so far is not in `all`, because no payment is due: it is paid with the next one, so say so when all is paid. */
            'interest_waits' => $payable->interestWaits,
        ];
    }
}
