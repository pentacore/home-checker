<?php

declare(strict_types=1);

namespace App\Ledger;

use App\Households\Household;

/**
 * The names of the parties of a household, loaded once (the members and the contacts, two queries) so a list of
 * entries shows who paid and who shares without a query for each row.
 */
final readonly class PartyNames
{
    /**
     * @param  array<string, string>  $names  The name of each party by `Party::key()`.
     */
    private function __construct(private array $names) {}

    public static function for(Household $household): self
    {
        $names = [];

        foreach ($household->members()->pluck('name', 'id') as $id => $name) {
            $names[Party::of(PartyType::Member, (int) $id)->key()] = (string) $name;
        }

        foreach ($household->contacts()->pluck('name', 'id') as $id => $name) {
            $names[Party::of(PartyType::Contact, (int) $id)->key()] = (string) $name;
        }

        return new self($names);
    }

    /**
     * The name of the party; `?` for one that is not in the household, which no entry can name.
     */
    public function name(Party $party): string
    {
        return $this->names[$party->key()] ?? '?';
    }

    /**
     * The party as the API shows it.
     *
     * @return array{type: 'member'|'contact', id: int, name: string}
     */
    public function describe(Party $party): array
    {
        return ['type' => $party->type->value, 'id' => $party->id, 'name' => $this->name($party)];
    }
}
