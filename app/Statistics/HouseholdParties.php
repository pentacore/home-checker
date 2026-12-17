<?php

declare(strict_types=1);

namespace App\Statistics;

use App\Households\Household;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * Who the payer and partner ids of a statistic stand for, in one place for the API and the page: the household's members by
 * id, its payer, and its partner. The partner is the other member, and only when there are exactly two members and the payer
 * is one of them; otherwise it is null (the split figures then name no partner).
 */
final readonly class HouseholdParties
{
    /**
     * @param  Collection<int, User>  $members  The members, the lowest id first, with `id` and `name`.
     */
    private function __construct(
        public Collection $members,
        public ?int $payerId,
        public ?int $partnerId,
    ) {}

    public static function of(Household $household): self
    {
        $members = $household->members()->orderBy('id')->get(['id', 'name']);
        $ids = $members->pluck('id');
        $payerId = $household->payer_id;
        $partnerId = $payerId !== null && $ids->count() === 2 && $ids->contains($payerId)
            ? $ids->first(fn (int $id): bool => $id !== $payerId)
            : null;

        return new self($members, $payerId, $partnerId);
    }
}
