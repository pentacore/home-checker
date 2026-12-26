<?php

declare(strict_types=1);

namespace App\Personal;

use App\Costs\MonthKey;
use App\Models\User;
use App\Personal\Debts\PersonalDebt;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Relation;

/**
 * What someone has of their own that a category can be chosen for, by name and without an amount. What has none comes first,
 * then by name; a line of a month comes by month, the latest first. It is for the owner alone.
 *
 * Income has no category worth choosing, since no overview counts it. The line of a payment or a debt goes by that one.
 */
final class ToCategorise
{
    /**
     * @return list<array{id: string, name: string, category_id: int|null}>
     */
    public static function payments(User $owner): array
    {
        return array_values($owner->personalPayments()
            ->where('direction', PaymentDirection::Out)
            ->orderByRaw('category_id IS NOT NULL')->orderByRaw('lower(name)')->orderBy('id')
            ->get(['id', 'name', 'category_id'])
            ->map(fn (PersonalPayment $payment): array => ['id' => $payment->id, 'name' => $payment->name, 'category_id' => $payment->category_id])
            ->all());
    }

    /**
     * @return list<array{id: string, name: string, category_id: int|null}>
     */
    public static function debts(User $owner): array
    {
        return array_values($owner->personalDebts()
            ->orderByRaw('category_id IS NOT NULL')->orderByRaw('lower(name)')->orderBy('id')
            ->get(['id', 'name', 'category_id'])
            ->map(fn (PersonalDebt $debt): array => ['id' => $debt->id, 'name' => $debt->name, 'category_id' => $debt->category_id])
            ->all());
    }

    /**
     * @return list<array{id: string, name: string, month: string, category_id: int|null}>
     */
    public static function lines(User $owner): array
    {
        return array_values(PersonalMonthLine::query()
            ->whereHas('month', fn (Builder $month): Builder => $month->where('user_id', $owner->id))
            ->whereNull('personal_payment_id')
            ->whereNull('personal_debt_id')
            ->where('direction', PaymentDirection::Out)
            ->with(['month' => fn (Relation $month): Relation => $month->select(['id', 'month'])])
            ->orderByRaw('category_id IS NOT NULL')
            ->orderByDesc(PersonalMonth::query()->select('month')->whereColumn('personal_months.id', 'personal_month_lines.personal_month_id'))
            ->orderByRaw('lower(name)')->orderBy('id')
            ->get(['id', 'personal_month_id', 'name', 'category_id'])
            ->map(fn (PersonalMonthLine $line): array => ['id' => $line->id, 'name' => $line->name, 'month' => MonthKey::format($line->month->month), 'category_id' => $line->category_id])
            ->all());
    }
}
