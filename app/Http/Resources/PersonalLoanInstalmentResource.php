<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Money\Money;
use App\Personal\Debts\LoanInstalment;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * What a loan costs each month, worked out from its original amount, interest and time.
 *
 * @property array{instalment: LoanInstalment, currency: string} $resource
 */
final class PersonalLoanInstalmentResource extends JsonResource
{
    /**
     * @return array{monthly: MoneyResource, left: MoneyResource}
     */
    public function toArray(Request $request): array
    {
        ['instalment' => $instalment, 'currency' => $currency] = $this->resource;

        return [
            /** The same amount every month that pays the loan off in the time given, with the interest in it. */
            'monthly' => MoneyResource::make(Money::of($instalment->monthlyMinor, $currency)),
            /** What is owed after the payments made, as if each was `monthly`, without interest not yet paid; all of the original amount with none made, and 0 with all. */
            'left' => MoneyResource::make(Money::of($instalment->leftMinor, $currency)),
        ];
    }
}
