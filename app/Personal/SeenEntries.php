<?php

declare(strict_types=1);

namespace App\Personal;

use App\Ledger\MemberEntries;
use App\Ledger\MemberEntry;
use App\Models\User;
use Carbon\CarbonImmutable;

/**
 * Which entries of the ledger someone may read who does not see the household's ledger: those they paid or have a share of.
 * Anything about another one is for them a part of a sum, without its text, its category or how many there are.
 */
final readonly class SeenEntries
{
    /**
     * @param  array<int, bool>  $entries  by id, whether the reader paid it
     */
    private function __construct(private array $entries) {}

    public static function by(User $reader, CarbonImmutable $from, CarbonImmutable $to): self
    {
        $entries = [];

        foreach (MemberEntries::of($reader, $from, $to) as $entry) {
            $entries[$entry->id] = $entry->paidByMember;
        }

        return new self($entries);
    }

    public function has(MemberEntry $entry): bool
    {
        return isset($this->entries[$entry->id]);
    }

    /**
     * Whether the reader paid it, and so knows what it came to.
     */
    public function paid(MemberEntry $entry): bool
    {
        return $this->entries[$entry->id] ?? false;
    }
}
