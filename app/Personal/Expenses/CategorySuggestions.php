<?php

declare(strict_types=1);

namespace App\Personal\Expenses;

use App\Categories\Category;
use App\Ledger\EntryKind;
use App\Ledger\EntryQuery;
use App\Ledger\LedgerEntry;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The category that was last used for each text, so that the form can suggest it. It reads the person's own expenses and the
 * entries of the ledger they can see, and nothing else: a suggestion must not tell what someone else bought.
 */
final class CategorySuggestions
{
    private const int MOST = 200;

    /** What makes two texts the same: neither capitals nor the space around them count. */
    private const string SAME_TEXT = 'lower(trim(description))';

    /**
     * The latest texts that have a category that can still be chosen, the newest first and each once.
     *
     * @return list<array{description: string, category_id: int}>
     */
    public static function for(User $user): array
    {
        return array_values(self::latest($user->personalExpenses()->getQuery(), 'spent_on')
            ->concat(self::latest(EntryQuery::seenBy($user)->where('kind', EntryKind::Expense), 'occurred_on'))
            ->sortByDesc('day')
            ->unique(fn (array $text): string => mb_strtolower($text['description']))
            ->take(self::MOST)
            ->map(fn (array $text): array => ['description' => $text['description'], 'category_id' => $text['category_id']])
            ->all());
    }

    /**
     * @param  Builder<PersonalExpense>|Builder<LedgerEntry>  $purchases
     * @param  literal-string  $day
     * @return Collection<int, array{description: string, category_id: int, day: string}>
     */
    private static function latest(Builder $purchases, string $day): Collection
    {
        $ofEach = $purchases
            ->whereIn('category_id', Category::query()->whereNull('removed_at')->select('id'))
            ->selectRaw('distinct on ('.self::SAME_TEXT.") trim(description) as description, category_id, {$day} as day, id as newest")
            ->orderByRaw(self::SAME_TEXT.", {$day} desc, id desc");

        return DB::query()->fromSub($ofEach, 'texts')
            ->orderByDesc('day')->orderByDesc('newest')->limit(self::MOST)->get()
            ->map(fn (object $text): array => ['description' => (string) $text->description, 'category_id' => (int) $text->category_id, 'day' => (string) $text->day]);
    }
}
