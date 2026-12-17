<?php

declare(strict_types=1);

namespace App\Invoices;

use App\Money\Money;
use Carbon\CarbonImmutable;
use InvalidArgumentException;
use Throwable;

/**
 * What an AI read from an invoice, after the normaliser has had it. Every field is optional: one that is absent on the
 * document, or that could not be trusted, is null, and `flags` says why (`total_missing`, `currency_unknown`,
 * `date_out_of_range`, `total_not_positive`, `amount_ambiguous`, `period_reversed`, `due_before_issue`). Nothing here is a decision; a person reviews it before it is used.
 *
 * `kwh`, `pricePerKwhOre` and `quantity` are decimal strings, never floats. `raw` is the provider's answer (the known
 * fields only, as it gave them), kept for audit.
 */
final readonly class ExtractedInvoice
{
    public const array DOCUMENT_TYPES = ['invoice', 'credit_note', 'reminder', 'other'];

    /**
     * @param  list<string>  $flags
     */
    public function __construct(
        public ?string $supplier,
        public string $documentType,
        public ?string $invoiceNumber,
        public ?CarbonImmutable $periodStart,
        public ?CarbonImmutable $periodEnd,
        public ?CarbonImmutable $issueDate,
        public ?CarbonImmutable $dueDate,
        public ?Money $total,
        public ?Money $vat,
        public ?string $kwh,
        public ?string $pricePerKwhOre,
        public ?Money $gridFee,
        public ?string $quantity,
        public ?string $unit,
        public array $flags,
        public string $raw,
    ) {}

    /**
     * The first day of the month the invoice is for: the one its period starts in, else the one it was issued in; null
     * when it has neither date.
     */
    public function month(): ?CarbonImmutable
    {
        return ($this->periodStart ?? $this->issueDate)?->startOfMonth();
    }

    /**
     * The JSON shape it is stored in: dates as `YYYY-MM-DD`, money as `{minor, currency}`.
     *
     * @return array{
     *     supplier: ?string,
     *     document_type: string,
     *     invoice_number: ?string,
     *     period_start: ?string,
     *     period_end: ?string,
     *     issue_date: ?string,
     *     due_date: ?string,
     *     total: ?array{minor: int, currency: string},
     *     vat: ?array{minor: int, currency: string},
     *     kwh: ?string,
     *     price_per_kwh_ore: ?string,
     *     grid_fee: ?array{minor: int, currency: string},
     *     quantity: ?string,
     *     unit: ?string,
     *     flags: list<string>,
     *     raw: string,
     * }
     */
    public function toArray(): array
    {
        return [
            'supplier' => $this->supplier,
            'document_type' => $this->documentType,
            'invoice_number' => $this->invoiceNumber,
            'period_start' => $this->periodStart?->toDateString(),
            'period_end' => $this->periodEnd?->toDateString(),
            'issue_date' => $this->issueDate?->toDateString(),
            'due_date' => $this->dueDate?->toDateString(),
            'total' => $this->moneyToArray($this->total),
            'vat' => $this->moneyToArray($this->vat),
            'kwh' => $this->kwh,
            'price_per_kwh_ore' => $this->pricePerKwhOre,
            'grid_fee' => $this->moneyToArray($this->gridFee),
            'quantity' => $this->quantity,
            'unit' => $this->unit,
            'flags' => $this->flags,
            'raw' => $this->raw,
        ];
    }

    /**
     * Read what `toArray()` wrote. A missing key is an empty field, so an older stored shape still loads.
     *
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        $documentType = self::text($data['document_type'] ?? null);

        return new self(
            supplier: self::text($data['supplier'] ?? null),
            documentType: in_array($documentType, self::DOCUMENT_TYPES, true) ? $documentType : 'other',
            invoiceNumber: self::text($data['invoice_number'] ?? null),
            periodStart: self::date($data['period_start'] ?? null),
            periodEnd: self::date($data['period_end'] ?? null),
            issueDate: self::date($data['issue_date'] ?? null),
            dueDate: self::date($data['due_date'] ?? null),
            total: self::money($data['total'] ?? null),
            vat: self::money($data['vat'] ?? null),
            kwh: self::text($data['kwh'] ?? null),
            pricePerKwhOre: self::text($data['price_per_kwh_ore'] ?? null),
            gridFee: self::money($data['grid_fee'] ?? null),
            quantity: self::text($data['quantity'] ?? null),
            unit: self::text($data['unit'] ?? null),
            flags: self::flags($data['flags'] ?? null),
            raw: self::text($data['raw'] ?? null) ?? '{}',
        );
    }

    /**
     * @return ?array{minor: int, currency: string}
     */
    private function moneyToArray(?Money $money): ?array
    {
        return $money instanceof Money ? ['minor' => $money->minor, 'currency' => $money->currency] : null;
    }

    private static function money(mixed $value): ?Money
    {
        if (! is_array($value) || ! is_int($value['minor'] ?? null) || ! is_string($value['currency'] ?? null)) {
            return null;
        }

        try {
            return Money::of($value['minor'], $value['currency']);
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    /**
     * A malformed stored date is an empty one: loading a stored import must never throw.
     */
    private static function date(mixed $value): ?CarbonImmutable
    {
        if (! is_string($value)) {
            return null;
        }

        try {
            $date = CarbonImmutable::createFromFormat('!Y-m-d', $value);
        } catch (Throwable) {
            return null;
        }

        return $date instanceof CarbonImmutable && $date->format('Y-m-d') === $value ? $date : null;
    }

    private static function text(mixed $value): ?string
    {
        return is_string($value) ? $value : null;
    }

    /**
     * @return list<string>
     */
    private static function flags(mixed $value): array
    {
        return is_array($value) ? array_values(array_filter($value, is_string(...))) : [];
    }
}
