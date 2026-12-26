<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Costs\MonthKey;
use App\Money\Money;
use App\Personal\Overview\Explanation;
use App\Personal\Overview\Missing;
use App\Personal\Overview\OverviewEntry;
use App\Personal\Overview\OverviewMonth;
use App\Personal\Overview\OverviewRow;
use App\Personal\Overview\PersonalOverview;
use App\Personal\Overview\RowKind;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Where one person's money went, by category, in twelve months.
 *
 * @property PersonalOverview $resource
 */
final class PersonalOverviewResource extends JsonResource
{
    /**
     * @return array{base_currency: string, months: list<array{month: string, running: bool, total: MoneyResource|null, missing: list<Missing>, incomplete: bool, without_figure: list<string>, shares_unknown: bool, counts_ledger: bool, explanation?: array{out: MoneyResource, laid_out: MoneyResource, lent_and_repaid: MoneyResource, share_of_others: MoneyResource, card_purchases: MoneyResource, bills_left_out: MoneyResource, changed: MoneyResource}|null, rows: list<array{kind: RowKind, category_id: int|null, amount: MoneyResource, entries?: list<array{day: string|null, name: string, amount: MoneyResource, source: 'expense'|'ledger'|'payment'|'debt'|'line'|'household', id: int|string|null, calculated: bool, covered?: MoneyResource|null}>}>}>}
     */
    public function toArray(Request $request): array
    {
        $overview = $this->resource;
        $asked = array_key_last($overview->months);

        return [
            /** The household's currency, which every amount is in. */
            'base_currency' => $overview->baseCurrency,
            /** Twelve months, the earliest first and the asked one last. */
            'months' => array_map(fn (OverviewMonth $month, int $index): array => [
                /** The month as `YYYY-MM`. */
                'month' => MonthKey::format($month->month),
                /** Whether it is the present month, which is not over: never compare it with another. */
                'running' => $month->running,
                /** What the rows come to; null as long as something is `missing`. */
                'total' => $month->total instanceof Money ? MoneyResource::make($month->total) : null,
                /** Why there is no total: `household` when the person's part of the household's costs is not known, `rate` when an exchange rate cannot be had, `debt` when a debt is too large to say what is paid on it, `before_start` for a month before the first the person opened. The rows are then only what is known. Empty when nothing is missing. */
                'missing' => $month->missing,
                /** Whether a cost of the household has no figure yet and counts as zero in the total: say so beside it, and never compare the month with another. */
                'incomplete' => $month->incomplete,
                /** The names of the costs that `incomplete` is about, for those who see the household's costs. */
                'without_figure' => $month->withoutFigure,
                /** Whether the household is one row because its costs cannot be shared out yet. */
                'shares_unknown' => $month->sharesUnknown,
                /** Whether the ledger counts in the month. False in one that was opened before the ledger counted: shared expenses, loans and repayments are then in no figure of it, so say so beside them, and never compare it with a month where the ledger counts. */
                'counts_ledger' => $month->countsLedger,
                /** Why the total is not what left the person's money: total = `out` - `laid_out` - `lent_and_repaid` + `share_of_others` + `card_purchases` - `bills_left_out` + `changed`. `out` is everything that lowered what is left, `laid_out` what others hold of what the person paid, `lent_and_repaid` loans given and repayments made, `share_of_others` the person's share of what others paid, `card_purchases` what cards paid, `bills_left_out` the part of the cards' bills that is those purchases, and `changed` what a closed month did not have in it. In a month opened before the ledger counted, every part of the ledger is left out of them. Null without a total. Left out for a contributor who reads someone else's page. */
                ...($overview->hidesLedger ? [] : ['explanation' => $month->explanation instanceof Explanation ? $this->explanation($month->explanation) : null]),
                /** The largest first, then what has no category, then the adjustment. A month opened before the ledger counted has no shares of it here. */
                'rows' => array_map(fn (OverviewRow $row): array => $this->row($row, withEntries: $index === $asked), $month->rows),
            ], $overview->months, array_keys($overview->months)),
        ];
    }

    /**
     * @return array{out: MoneyResource, laid_out: MoneyResource, lent_and_repaid: MoneyResource, share_of_others: MoneyResource, card_purchases: MoneyResource, bills_left_out: MoneyResource, changed: MoneyResource}
     */
    private function explanation(Explanation $explanation): array
    {
        return [
            'out' => MoneyResource::make($explanation->out),
            'laid_out' => MoneyResource::make($explanation->laidOut),
            'lent_and_repaid' => MoneyResource::make($explanation->lentAndRepaid),
            'share_of_others' => MoneyResource::make($explanation->shareOfOthers),
            'card_purchases' => MoneyResource::make($explanation->cardPurchases),
            'bills_left_out' => MoneyResource::make($explanation->billsLeftOut),
            'changed' => MoneyResource::make($explanation->changed),
        ];
    }

    /**
     * @return array{kind: RowKind, category_id: int|null, amount: MoneyResource, entries?: list<array{day: string|null, name: string, amount: MoneyResource, source: 'expense'|'ledger'|'payment'|'debt'|'line'|'household', id: int|string|null, calculated: bool, covered?: MoneyResource|null}>}
     */
    private function row(OverviewRow $row, bool $withEntries): array
    {
        return [
            /** `category` for one of the household's categories, `uncategorised` for what has none, `household` for the person's part of the household's costs as one sum, `adjustment` for what their shares of the costs and that part differ by, and `ledger` for the shares of what a contributor may not read. */
            'kind' => $row->kind,
            /** The category; null for any other `kind`. */
            'category_id' => $row->categoryId,
            /** What the row comes to; it can be below zero for what is the household's. */
            'amount' => MoneyResource::make($row->amount),
            /** What the row is made of, by day and then what has no day. Only there in the last month, the one that was asked for; always empty for `ledger`. */
            ...($withEntries ? ['entries' => array_map($this->entry(...), $row->entries)] : []),
        ];
    }

    /**
     * @return array{day: string|null, name: string, amount: MoneyResource, source: 'expense'|'ledger'|'payment'|'debt'|'line'|'household', id: int|string|null, calculated: bool, covered?: MoneyResource|null}
     */
    private function entry(OverviewEntry $entry): array
    {
        return [
            /** The day as `YYYY-MM-DD`; null for what has none. */
            'day' => $entry->day?->toDateString(),
            'name' => $entry->name,
            /** What it counts in the row. */
            'amount' => MoneyResource::make($entry->amount),
            /** What it is: `expense`, `ledger` for a share of an entry, `payment`, `debt`, `line` for one added to the month by itself, or `household`. */
            'source' => $entry->source,
            /** The id of that; null for what is the household's. */
            'id' => $entry->id,
            /** Whether it is worked out for a month that is not opened. */
            'calculated' => $entry->calculated,
            /** For the bill of a card: the part of it that is purchases written down already, which `amount` is without. Null for anything else. Left out for a contributor who reads someone else's page. */
            ...($this->resource->hidesLedger ? [] : ['covered' => $entry->covered instanceof Money ? MoneyResource::make($entry->covered) : null]),
        ];
    }
}
