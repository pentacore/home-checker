<?php

declare(strict_types=1);

namespace App\Statistics;

use App\Households\Household;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * Who the member ids of a statistic stand for, in one place for the API and the page: the household's members by id,
 * deactivated ones included, and its payer today.
 */
final readonly class HouseholdParties
{
    /**
     * @param  Collection<int, User>  $members  The members, the lowest id first, with `id` and `name`.
     */
    private function __construct(
        public Collection $members,
        public ?int $payerId,
    ) {}

    public static function of(Household $household): self
    {
        return new self($household->members()->orderBy('id')->get(['id', 'name']), $household->payer_id);
    }

    /**
     * The people with these ids in the order a statistic lists them: today's payer first, then by id.
     *
     * @param  list<int>  $ids
     * @return list<array{member_id: int, name: string}>
     */
    public function people(array $ids): array
    {
        $names = $this->members->pluck('name', 'id');
        usort($ids, fn (int $a, int $b): int => [$a !== $this->payerId, $a] <=> [$b !== $this->payerId, $b]);

        return array_map(fn (int $id): array => ['member_id' => $id, 'name' => (string) ($names[$id] ?? '')], $ids);
    }
}
