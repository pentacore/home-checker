<?php

declare(strict_types=1);

namespace App\Ledger;

use Carbon\CarbonImmutable;

/**
 * An entry of the ledger as one member has a part in it: whether they paid it, and what they hold of it. Both sums are in
 * the household's base currency.
 */
final readonly class MemberEntry
{
    public function __construct(
        public int $id,
        public EntryKind $kind,
        public CarbonImmutable $occurredOn,
        public string $description,
        public ?int $categoryId,
        public bool $paidByMember,
        public int $totalMinor,
        public int $shareMinor,
    ) {}
}
