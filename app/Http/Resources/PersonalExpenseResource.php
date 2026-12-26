<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Money\Money;
use App\Personal\Debts\PersonalDebt;
use App\Personal\Expenses\PersonalExpense;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use SensitiveParameter;

/**
 * Something one person bought for themselves.
 *
 * @property PersonalExpense $resource
 */
final class PersonalExpenseResource extends JsonResource
{
    /**
     * @param  string  $baseCurrency  the household's currency
     */
    public function __construct(#[SensitiveParameter] PersonalExpense $resource, private readonly string $baseCurrency)
    {
        parent::__construct($resource);
    }

    /**
     * @return array{id: string, spent_on: string, description: string, total: MoneyResource, base: MoneyResource, rate: string|null, rate_date: string|null, rate_overridden: bool, category_id: int|null, card: array{id: string, name: string}|null, upcoming: bool}
     */
    public function toArray(Request $request): array
    {
        $expense = $this->resource;
        $card = $expense->card;

        return [
            'id' => $expense->id,
            /** The day as `YYYY-MM-DD`, which decides the month it counts in. */
            'spent_on' => $expense->spent_on->toDateString(),
            'description' => $expense->description,
            /** What was paid, in the currency it was paid in. */
            'total' => MoneyResource::make($expense->total),
            /** What it counts, in the household's currency. */
            'base' => MoneyResource::make(Money::of($expense->base_minor, $this->baseCurrency)),
            /** Units of the household's currency per unit of the currency of `total`; null when nothing was converted. */
            'rate' => $expense->rate,
            /** The day the rate belongs to as `YYYY-MM-DD`; null without one, and for one typed by hand. */
            'rate_date' => $expense->rate_date?->toDateString(),
            /** Whether the rate was typed by hand. */
            'rate_overridden' => $expense->rate_overridden,
            /** What the money went to, one of the household's categories; null for none. */
            'category_id' => $expense->category_id,
            /** The card that paid it, one of the person's own debts, so that it leaves their money with the bill; null for an account or cash. */
            'card' => $card instanceof PersonalDebt ? ['id' => $card->id, 'name' => $card->name] : null,
            /** Whether its day has not come. */
            'upcoming' => $expense->spent_on > CarbonImmutable::today(),
        ];
    }
}
