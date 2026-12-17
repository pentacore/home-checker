<?php

declare(strict_types=1);

namespace App\Invoices;

use App\Costs\SplitRule;
use Carbon\CarbonImmutable;

/**
 * What a person decided when confirming an invoice: the month, the amount to put there (which may differ from what the
 * AI read), and the one place it goes. Built from the request; the confirmer trusts nothing in it that is an id.
 *
 * `amountMinor` and `currency` are what the person typed; either may be null, and the confirmer then takes what the AI
 * read from the import it has locked (a person who leaves the amount out accepts the total, in its currency). They are
 * never filled in from anything else here: what was not typed and was not read is refused.
 *
 * `target` is `line` (`lineId`, a line of the month), `item` (`itemId`, the item's line of the month), `new_item`
 * (`name`, `costGroupId` and `splitRule`: a cost made from this invoice, valid from the month) or `one_off` (`name`,
 * `splitRule` and optionally `costGroupId`: a line with no item).
 */
final readonly class ConfirmDecision
{
    /**
     * @param  CarbonImmutable  $month  The first day of the month.
     * @param  'line'|'item'|'new_item'|'one_off'  $target
     */
    public function __construct(
        public CarbonImmutable $month,
        public ?int $amountMinor,
        public ?string $currency,
        public string $target,
        public ?CarbonImmutable $occurredOn = null,
        public ?int $lineId = null,
        public ?int $itemId = null,
        public ?string $name = null,
        public ?int $costGroupId = null,
        public ?SplitRule $splitRule = null,
        public bool $reopen = false,
        public bool $closeAgain = false,
        public bool $allowDuplicate = false,
        public bool $rememberSupplier = true,
    ) {}
}
