<?php

declare(strict_types=1);

namespace App\Audit;

use App\Households\Household;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Pagination\CursorPaginator;

/**
 * The reading side of the audit trail: one household's entries, newest first, as the API lists them and the history
 * page shows them. It only reads; an entry is never edited or removed.
 */
final class AuditTrail
{
    /** How many entries one page holds. */
    public const int PAGE_SIZE = 50;

    /**
     * One page of the household's entries, newest first.
     *
     * `$filters` are the validated query of `ListAuditRequest`: `auditable_type`, `auditable_id`, `channel`, `from` and
     * `to` (days as `Y-m-d`, both ends included) narrow the entries, and `cursor` is read by the paginator itself.
     *
     * @param  array<string, mixed>  $filters
     * @return CursorPaginator<int, Audit>
     */
    public static function page(Household $household, array $filters): CursorPaginator
    {
        $from = self::day($filters['from'] ?? null);
        $to = self::day($filters['to'] ?? null);

        return Audit::query()
            ->where('household_id', $household->id)
            ->latest()
            ->orderByDesc('id')
            ->when(is_string($filters['auditable_type'] ?? null), fn ($query) => $query->where('auditable_type', $filters['auditable_type']))
            ->when(is_numeric($filters['auditable_id'] ?? null), fn ($query) => $query->where('auditable_id', (int) $filters['auditable_id']))
            ->when(is_string($filters['channel'] ?? null), fn ($query) => $query->where('channel', $filters['channel']))
            ->when($from instanceof CarbonImmutable, fn ($query) => $query->where('created_at', '>=', $from?->startOfDay()))
            ->when($to instanceof CarbonImmutable, fn ($query) => $query->where('created_at', '<=', $to?->endOfDay()))
            ->cursorPaginate(self::PAGE_SIZE)
            ->withQueryString();
    }

    /**
     * The kinds of record the household's trail has entries for, sorted, to offer as a filter.
     *
     * @return list<string>
     */
    public static function typesOf(Household $household): array
    {
        $types = Audit::query()
            ->where('household_id', $household->id)
            ->distinct()
            ->orderBy('auditable_type')
            ->pluck('auditable_type')
            ->map(fn (mixed $type): string => (string) $type)
            ->all();

        return array_values($types);
    }

    private static function day(mixed $value): ?CarbonImmutable
    {
        return is_string($value) ? CarbonImmutable::createFromFormat('!Y-m-d', $value) ?: null : null;
    }
}
