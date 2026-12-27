<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Costs\MonthKey;
use App\Money\Money;
use App\Personal\Debts\HistoryPoint;
use App\Personal\Debts\HistoryPointKind;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * What is owed after one month, on the line of a debt, a loan or all debts.
 *
 * @property array{point: HistoryPoint, currency: string} $resource
 */
final class PersonalHistoryPointResource extends JsonResource
{
    /**
     * @return array{month: string, owed: MoneyResource, kind: HistoryPointKind, missing: list<string>}
     */
    public function toArray(Request $request): array
    {
        $point = $this->resource['point'];

        return [
            /** The month as `YYYY-MM`. */
            'month' => MonthKey::format($point->month),
            /** What is owed after the month; for an older balance, what was owed before its payment. */
            'owed' => MoneyResource::make(Money::of($point->minor, $this->resource['currency'])),
            /** `known`; `between` when a debt is on the straight line between two balances that were entered; `partial` when one that was there has no figure, so that more was owed; `coming` for the forecast. */
            'kind' => $point->kind,
            /** The names of the debts, or loans added later, that were there and have no figure that month: say so with it. */
            'missing' => $point->missing,
        ];
    }
}
