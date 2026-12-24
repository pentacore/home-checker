<?php

declare(strict_types=1);

namespace App\Audit;

use App\Costs\CostMonth;
use App\Costs\CostMonthMember;
use App\Costs\MonthKey;
use App\Households\Household;
use App\Households\MemberContribution;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Database\Query\Builder;
use Illuminate\Support\Collection;

/**
 * Whose a transfer or a contribution in the audit trail is, and for which month: the record's own id says nothing to a
 * person, and an entry names only the columns that changed.
 */
final class AuditSubjects
{
    private const string TRANSFER = 'cost_month_member';

    private const string CONTRIBUTION = 'member_contribution';

    /**
     * One subject for each transfer and contribution among the entries. A record that is gone is described by the entry
     * of its deletion, which holds all its columns.
     *
     * @param  iterable<Audit>  $audits  Entries of the household.
     * @return list<array{type: string, id: int, member_id: int, month: string}>
     */
    public static function of(Household $household, iterable $audits): array
    {
        $ids = collect($audits)->groupBy('auditable_type')->map(fn (Collection $entries): array => $entries->pluck('auditable_id')->unique()->values()->all());
        $transfers = $ids->get(self::TRANSFER, []);
        $contributions = $ids->get(self::CONTRIBUTION, []);

        if ($transfers === [] && $contributions === []) {
            return [];
        }

        $deleted = Audit::query()
            ->where('household_id', $household->id)
            ->where('event', 'deleted')
            ->where(fn (Builder $query) => $query
                ->where(fn (Builder $query) => $query->where('auditable_type', self::TRANSFER)->whereIn('auditable_id', $transfers))
                ->orWhere(fn (Builder $query) => $query->where('auditable_type', self::CONTRIBUTION)->whereIn('auditable_id', $contributions)))
            ->get()
            ->groupBy('auditable_type');
        $columns = fn (string $type): array => $deleted->get($type, collect())->mapWithKeys(fn (Audit $audit): array => [$audit->auditable_id => $audit->old_values])->all();

        $transferRows = CostMonthMember::query()->whereKey($transfers)->get()->mapWithKeys(fn (CostMonthMember $row): array => [$row->id => $row->only(['user_id', 'cost_month_id'])])->all() + $columns(self::TRANSFER);
        $contributionRows = MemberContribution::query()->whereKey($contributions)->get()->mapWithKeys(fn (MemberContribution $row): array => [$row->id => ['user_id' => $row->user_id, 'valid_from' => $row->valid_from->toDateString()]])->all() + $columns(self::CONTRIBUTION);
        $months = $household->costMonths()->whereKey(array_column($transferRows, 'cost_month_id'))->get()->mapWithKeys(fn (CostMonth $month): array => [$month->id => MonthKey::format($month->month)]);

        $subjects = [];

        foreach ($transferRows as $id => $row) {
            if (isset($row['user_id'], $row['cost_month_id'], $months[$row['cost_month_id']])) {
                $subjects[] = ['type' => self::TRANSFER, 'id' => (int) $id, 'member_id' => (int) $row['user_id'], 'month' => $months[$row['cost_month_id']]];
            }
        }

        foreach ($contributionRows as $id => $row) {
            if (isset($row['user_id'], $row['valid_from'])) {
                $subjects[] = ['type' => self::CONTRIBUTION, 'id' => (int) $id, 'member_id' => (int) $row['user_id'], 'month' => MonthKey::format(CarbonImmutable::parse((string) $row['valid_from']))];
            }
        }

        return $subjects;
    }
}
