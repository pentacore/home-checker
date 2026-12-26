<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Personal\Debts\PersonalDebt;
use App\Personal\Expenses\SharedExpense;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * An expense of the ledger that a person paid or has a share of, among their own expenses. All amounts are in the household's currency.
 *
 * @property SharedExpense $resource
 */
final class PersonalSharedExpenseResource extends JsonResource
{
    /**
     * @return array{id: int, occurred_on: string, description: string, category_id: int|null, paid: bool, share: MoneyResource, total: MoneyResource|null, card: array{id: string, name: string}|null, upcoming: bool, counts: bool}
     */
    public function toArray(Request $request): array
    {
        $entry = $this->resource->entry;
        $card = $this->resource->card;

        return [
            /** The id of the ledger entry. It is changed in the ledger, not here. */
            'id' => $entry->id,
            /** The day as `YYYY-MM-DD`. */
            'occurred_on' => $entry->occurredOn->toDateString(),
            'description' => $entry->description,
            /** What the money went to, one of the household's categories; null for none. It is that of the entry, the same for everyone. */
            'category_id' => $entry->categoryId,
            /** Whether the person paid it. */
            'paid' => $entry->paidByMember,
            /** The person's share of it: what counts in their overview. */
            'share' => MoneyResource::make($this->resource->share),
            /** What it came to in all, which is what left the money of whoever paid; null when the reader did not pay it. A manager who sees someone else's page is told it when that person paid. */
            'total' => $this->resource->total === null ? null : MoneyResource::make($this->resource->total),
            /** The person's card that paid it; null for an account, cash or someone else's money. */
            'card' => $card instanceof PersonalDebt ? ['id' => $card->id, 'name' => $card->name] : null,
            /** Whether its day has not come. */
            'upcoming' => $entry->occurredOn > CarbonImmutable::today(),
            /** Whether it counts in its month. False when the month was opened before the ledger counted: it is then in no total, no category and not in what is left, so never add it to them. */
            'counts' => $this->resource->counts,
        ];
    }
}
