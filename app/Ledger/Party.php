<?php

declare(strict_types=1);

namespace App\Ledger;

use App\Ledger\Exceptions\InvalidLedgerEntry;

/**
 * A person in the ledger: a member or a contact, by id. Whether the id belongs to the household is the recorder's check.
 */
final readonly class Party
{
    private function __construct(
        public PartyType $type,
        public int $id,
    ) {}

    public static function of(PartyType $type, int $id): self
    {
        return new self($type, $id);
    }

    /**
     * The party a key such as `member:3` names.
     *
     * @throws InvalidLedgerEntry when the key is not a party type and a positive id joined by a colon
     */
    public static function fromKey(string $key): self
    {
        if (preg_match('/^([a-z]+):([1-9]\d{0,17})$/', $key, $matches) !== 1) {
            throw InvalidLedgerEntry::invalidParty($key);
        }

        $type = PartyType::tryFrom($matches[1]) ?? throw InvalidLedgerEntry::invalidParty($key);

        return new self($type, (int) $matches[2]);
    }

    /**
     * A string that names the party and no other (`member:3`), used as a map key.
     */
    public function key(): string
    {
        return $this->type->value.':'.$this->id;
    }

    public function equals(self $other): bool
    {
        return $this->type === $other->type && $this->id === $other->id;
    }
}
