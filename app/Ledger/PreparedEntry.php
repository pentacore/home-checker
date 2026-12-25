<?php

declare(strict_types=1);

namespace App\Ledger;

use Carbon\CarbonImmutable;
use SensitiveParameter;

/**
 * An entry that is checked, split and converted, and not yet stored: made by `EntryRecorder::prepare()` for `write()`.
 */
final readonly class PreparedEntry
{
    /**
     * @param  array<string, mixed>  $attributes  of the entry; `category_id` is left out when nothing was said of it
     * @param  list<array{party: Party, amount_minor: int, base_amount_minor: int}>  $shares
     */
    public function __construct(
        public CarbonImmutable $occurredOn,
        public Party $payer,
        #[SensitiveParameter] public array $attributes,
        #[SensitiveParameter] public array $shares,
    ) {}

    /**
     * The same entry with this category, unless one was mentioned, or none, when it was prepared.
     */
    public function withDefaultCategory(#[SensitiveParameter] ?int $categoryId): self
    {
        return new self($this->occurredOn, $this->payer, ['category_id' => $categoryId, ...$this->attributes], $this->shares);
    }

    /**
     * Everyone the entry names, the payer first.
     *
     * @return list<Party>
     */
    public function parties(): array
    {
        return [$this->payer, ...array_map(fn (array $share): Party => $share['party'], $this->shares)];
    }
}
