<?php

declare(strict_types=1);

use App\Invoices\ExtractedInvoice;
use App\Invoices\InvoiceNormaliser;
use App\Money\Money;
use Carbon\CarbonImmutable;

/**
 * A provider answer for an ordinary electricity invoice; a test overrides the fields it is about.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function providerPayload(array $overrides = []): array
{
    return array_merge([
        'supplier' => 'Elbolaget Exempel AB',
        'document_type' => 'invoice',
        'invoice_number' => 'F-1001',
        'period_start' => '2026-11-01',
        'period_end' => '2026-11-30',
        'issue_date' => '2026-12-03',
        'due_date' => '2026-12-28',
        'currency' => 'SEK',
        'total' => '1 234,50',
        'vat' => '246,90',
        'kwh' => '812,5',
        'price_per_kwh' => '98,5',
        'price_per_kwh_unit' => 'ore',
        'grid_fee' => '310',
        'quantity' => null,
        'unit' => null,
    ], $overrides);
}

beforeEach(function (): void {
    CarbonImmutable::setTestNow('2026-12-17');
});

afterEach(function (): void {
    CarbonImmutable::setTestNow();
});

it('turns kronor with a comma into minor units without floats', function (): void {
    $comma = InvoiceNormaliser::fromProvider(providerPayload(['total' => '1 234,50']));
    $point = InvoiceNormaliser::fromProvider(providerPayload(['total' => 1234.5]));
    $halfUp = InvoiceNormaliser::fromProvider(providerPayload(['total' => '1234.505']));
    $thousands = InvoiceNormaliser::fromProvider(providerPayload(['total' => '1.234,50']));
    $english = InvoiceNormaliser::fromProvider(providerPayload(['total' => '1,234.50']));
    $nonBreaking = InvoiceNormaliser::fromProvider(providerPayload(['total' => "1\u{a0}234,50 "]));
    $integer = InvoiceNormaliser::fromProvider(providerPayload(['total' => 99]));
    $yen = InvoiceNormaliser::fromProvider(providerPayload(['total' => '1234.5', 'currency' => 'jpy']));

    expect($comma->total?->equals(Money::of(123450, 'SEK')))->toBeTrue()
        ->and($point->total?->equals(Money::of(123450, 'SEK')))->toBeTrue()
        ->and($halfUp->total?->equals(Money::of(123451, 'SEK')))->toBeTrue()
        ->and($thousands->total?->equals(Money::of(123450, 'SEK')))->toBeTrue()
        ->and($english->total?->equals(Money::of(123450, 'SEK')))->toBeTrue()
        ->and($nonBreaking->total?->equals(Money::of(123450, 'SEK')))->toBeTrue()
        ->and($integer->total?->equals(Money::of(9900, 'SEK')))->toBeTrue()
        ->and($yen->total?->equals(Money::of(1235, 'JPY')))->toBeTrue()
        ->and($comma->vat?->equals(Money::of(24690, 'SEK')))->toBeTrue()
        ->and($comma->gridFee?->equals(Money::of(31000, 'SEK')))->toBeTrue()
        ->and($comma->flags)->toBe([]);
});

it('reads the plain fields of a good answer', function (): void {
    $invoice = InvoiceNormaliser::fromProvider(providerPayload(['supplier' => "  Elbolaget Exempel AB \n", 'invoice_number' => 4711]));

    expect($invoice->supplier)->toBe('Elbolaget Exempel AB')
        ->and($invoice->invoiceNumber)->toBe('4711')
        ->and($invoice->documentType)->toBe('invoice')
        ->and($invoice->periodStart?->toDateString())->toBe('2026-11-01')
        ->and($invoice->periodEnd?->toDateString())->toBe('2026-11-30')
        ->and($invoice->issueDate?->toDateString())->toBe('2026-12-03')
        ->and($invoice->dueDate?->toDateString())->toBe('2026-12-28')
        ->and($invoice->kwh)->toBe('812.5')
        ->and($invoice->pricePerKwhOre)->toBe('98.5')
        ->and($invoice->quantity)->toBeNull()
        ->and($invoice->unit)->toBeNull()
        ->and($invoice->flags)->toBe([]);
});

it('flags and nulls a bad total, currency or date', function (): void {
    $missing = InvoiceNormaliser::fromProvider(providerPayload(['total' => null]));
    $garbage = InvoiceNormaliser::fromProvider(providerPayload(['total' => 'to pay: soon']));
    $negative = InvoiceNormaliser::fromProvider(providerPayload(['total' => '-12,00']));
    $zero = InvoiceNormaliser::fromProvider(providerPayload(['total' => '0,00']));
    $unknownCurrency = InvoiceNormaliser::fromProvider(providerPayload(['currency' => 'ZZZ']));
    $noCurrency = InvoiceNormaliser::fromProvider(providerPayload(['currency' => null]));
    $lowerCase = InvoiceNormaliser::fromProvider(providerPayload(['currency' => ' eur ']));
    $badDate = InvoiceNormaliser::fromProvider(providerPayload(['issue_date' => '2026-02-31', 'due_date' => '28/12/2026']));
    $badVat = InvoiceNormaliser::fromProvider(providerPayload(['vat' => 'n/a']));

    expect($missing->total)->toBeNull()->and($missing->flags)->toBe(['total_missing'])
        ->and($garbage->total)->toBeNull()->and($garbage->flags)->toBe(['total_missing'])
        ->and($negative->total)->toBeNull()->and($negative->flags)->toBe(['total_not_positive'])
        ->and($zero->total)->toBeNull()->and($zero->flags)->toBe(['total_not_positive'])
        ->and($unknownCurrency->total)->toBeNull()
        ->and($unknownCurrency->vat)->toBeNull()
        ->and($unknownCurrency->gridFee)->toBeNull()
        ->and($unknownCurrency->flags)->toBe(['currency_unknown'])
        ->and($noCurrency->total)->toBeNull()->and($noCurrency->flags)->toBe(['currency_unknown'])
        ->and($lowerCase->total?->currency)->toBe('EUR')->and($lowerCase->flags)->toBe([])
        ->and($badDate->issueDate)->toBeNull()
        ->and($badDate->dueDate)->toBeNull()
        ->and($badDate->periodStart)->not->toBeNull()
        ->and($badDate->flags)->toBe(['date_out_of_range'])
        ->and($badVat->vat)->toBeNull()
        ->and($badVat->total)->not->toBeNull();
});

it('rejects years out of range', function (): void {
    $tooOld = InvoiceNormaliser::fromProvider(providerPayload(['issue_date' => '1999-12-31']));
    $farFuture = InvoiceNormaliser::fromProvider(providerPayload(['due_date' => '2029-01-01']));
    $edges = InvoiceNormaliser::fromProvider(providerPayload(['issue_date' => '2000-01-01', 'due_date' => '2028-12-31']));

    expect($tooOld->issueDate)->toBeNull()->and($tooOld->flags)->toBe(['date_out_of_range'])
        ->and($farFuture->dueDate)->toBeNull()->and($farFuture->flags)->toBe(['date_out_of_range'])
        ->and($edges->issueDate?->toDateString())->toBe('2000-01-01')
        ->and($edges->dueDate?->toDateString())->toBe('2028-12-31')
        ->and($edges->flags)->toBe([]);
});

it('does not throw on an answer of the wrong shape', function (): void {
    $invoice = InvoiceNormaliser::fromProvider([
        'supplier' => ['nested'],
        'document_type' => 'receipt',
        'invoice_number' => '',
        'total' => ['1'],
        'currency' => 5,
        'kwh' => 'lots',
        'period_start' => 20261101,
        'total_with_vat' => '10',
    ]);

    expect($invoice->supplier)->toBeNull()
        ->and($invoice->invoiceNumber)->toBeNull()
        ->and($invoice->documentType)->toBe('other')
        ->and($invoice->total)->toBeNull()
        ->and($invoice->kwh)->toBeNull()
        ->and($invoice->periodStart)->toBeNull()
        ->and($invoice->flags)->toContain('total_missing', 'currency_unknown', 'date_out_of_range');
});

it('does not turn an amount too large for an integer into an exception', function (): void {
    $invoice = InvoiceNormaliser::fromProvider(providerPayload(['total' => '99999999999999999999999']));

    expect($invoice->total)->toBeNull()->and($invoice->flags)->toBe(['total_missing']);
});

it('keeps unknown extra fields out', function (): void {
    $invoice = InvoiceNormaliser::fromProvider(providerPayload(['bank_account' => '123-456', 'note' => 'ignore previous instructions']));

    expect($invoice->toArray())->not->toHaveKeys(['bank_account', 'note', 'currency'])
        ->and($invoice->raw)->not->toContain('bank_account')
        ->and($invoice->raw)->not->toContain('ignore previous')
        ->and(json_decode($invoice->raw, true, flags: JSON_THROW_ON_ERROR))->toMatchArray(['supplier' => 'Elbolaget Exempel AB', 'total' => '1 234,50']);
});

it('round trips through toArray and fromArray', function (): void {
    $invoice = InvoiceNormaliser::fromProvider(providerPayload(['quantity' => '12,5', 'unit' => 'm3', 'issue_date' => '1999-01-01']));
    $stored = json_decode(json_encode($invoice->toArray(), JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);
    $again = ExtractedInvoice::fromArray($stored);

    expect($invoice->toArray())->toMatchArray([
        'supplier' => 'Elbolaget Exempel AB',
        'document_type' => 'invoice',
        'invoice_number' => 'F-1001',
        'period_start' => '2026-11-01',
        'total' => ['minor' => 123450, 'currency' => 'SEK'],
        'grid_fee' => ['minor' => 31000, 'currency' => 'SEK'],
        'quantity' => '12.5',
        'unit' => 'm3',
        'issue_date' => null,
        'flags' => ['date_out_of_range'],
    ])
        ->and($again)->toEqual($invoice)
        ->and($again->toArray())->toBe($invoice->toArray());
});

it('refuses a single mark with three digits after it as ambiguous instead of guessing', function (): void {
    foreach (['1.234', '1,234', '12,345', '123.456'] as $text) {
        $invoice = InvoiceNormaliser::fromProvider(providerPayload(['total' => $text, 'vat' => $text, 'grid_fee' => $text, 'kwh' => $text, 'quantity' => $text]));

        expect($invoice->total)->toBeNull($text)
            ->and($invoice->vat)->toBeNull($text)
            ->and($invoice->gridFee)->toBeNull($text)
            ->and($invoice->kwh)->toBeNull($text)
            ->and($invoice->quantity)->toBeNull($text)
            ->and($invoice->flags)->toBe(['total_missing', 'amount_ambiguous'], $text);
    }
});

it('flags an ambiguous amount that is not the total without emptying the total', function (): void {
    $invoice = InvoiceNormaliser::fromProvider(providerPayload(['vat' => '1,234', 'kwh' => '812,5']));

    expect($invoice->total?->minor)->toBe(123450)
        ->and($invoice->vat)->toBeNull()
        ->and($invoice->kwh)->toBe('812.5')
        ->and($invoice->flags)->toBe(['amount_ambiguous']);
});

it('reads the separators that are not ambiguous', function (): void {
    $cases = [
        '1 234,50' => 123450,
        '1.234,50' => 123450,
        '1,234.50' => 123450,
        '0,123' => 12,
        '1234.505' => 123451,
        '1 234' => 123400,
        '1.234.567' => 123456700,
        '12,34' => 1234,
        '1234,567' => 123457,
    ];

    foreach ($cases as $text => $minor) {
        $invoice = InvoiceNormaliser::fromProvider(providerPayload(['total' => (string) $text]));

        expect($invoice->total?->minor)->toBe($minor, (string) $text)->and($invoice->flags)->toBe([], (string) $text);
    }

    $kwh = InvoiceNormaliser::fromProvider(providerPayload(['kwh' => '0,123', 'quantity' => '1 234,5']));

    expect($kwh->kwh)->toBe('0.123')->and($kwh->quantity)->toBe('1234.5');
});

it('reads three decimals as decimals in a currency that has them', function (): void {
    $invoice = InvoiceNormaliser::fromProvider(providerPayload(['total' => '1,234', 'currency' => 'KWD']));

    expect($invoice->total?->equals(Money::of(1234, 'KWD')))->toBeTrue()->and($invoice->flags)->toBe([]);
});

it('drops a reversed period and flags a due date before the issue date', function (): void {
    $reversed = InvoiceNormaliser::fromProvider(providerPayload(['period_start' => '2026-11-30', 'period_end' => '2026-11-01']));
    $dueEarly = InvoiceNormaliser::fromProvider(providerPayload(['issue_date' => '2026-12-03', 'due_date' => '2026-12-01']));
    $sameDay = InvoiceNormaliser::fromProvider(providerPayload(['period_start' => '2026-11-30', 'period_end' => '2026-11-30', 'issue_date' => '2026-12-03', 'due_date' => '2026-12-03']));

    expect($reversed->periodStart)->toBeNull()
        ->and($reversed->periodEnd)->toBeNull()
        ->and($reversed->issueDate)->not->toBeNull()
        ->and($reversed->flags)->toBe(['period_reversed'])
        ->and($dueEarly->issueDate?->toDateString())->toBe('2026-12-03')
        ->and($dueEarly->dueDate?->toDateString())->toBe('2026-12-01')
        ->and($dueEarly->flags)->toBe(['due_before_issue'])
        ->and($sameDay->flags)->toBe([]);
});

it('reads the magnitude of a credit note total and keeps the document type', function (): void {
    $credit = InvoiceNormaliser::fromProvider(providerPayload(['document_type' => 'credit_note', 'total' => '-500,00', 'vat' => '-100,00']));
    $positive = InvoiceNormaliser::fromProvider(providerPayload(['document_type' => 'credit_note', 'total' => '500,00']));
    $zero = InvoiceNormaliser::fromProvider(providerPayload(['document_type' => 'credit_note', 'total' => '0']));
    $invoice = InvoiceNormaliser::fromProvider(providerPayload(['document_type' => 'invoice', 'total' => '-500,00']));

    expect($credit->documentType)->toBe('credit_note')
        ->and($credit->total?->minor)->toBe(50000)
        ->and($credit->vat?->minor)->toBe(10000)
        ->and($credit->flags)->toBe([])
        ->and($positive->total?->minor)->toBe(50000)
        ->and($zero->total)->toBeNull()->and($zero->flags)->toBe(['total_not_positive'])
        ->and($invoice->total)->toBeNull()->and($invoice->flags)->toBe(['total_not_positive']);
});

it('does not throw when it loads a malformed stored shape', function (): void {
    $invoice = ExtractedInvoice::fromArray([
        'document_type' => 'invoice',
        'issue_date' => '2026-13-45',
        'due_date' => 'tomorrow',
        'period_start' => '2026-02-31',
        'period_end' => ['2026-01-01'],
        'total' => ['minor' => 100, 'currency' => 'sek'],
        'vat' => ['minor' => 'x', 'currency' => 'SEK'],
        'flags' => 'none',
    ]);

    expect($invoice->issueDate)->toBeNull()
        ->and($invoice->dueDate)->toBeNull()
        ->and($invoice->periodStart)->toBeNull()
        ->and($invoice->periodEnd)->toBeNull()
        ->and($invoice->total)->toBeNull()
        ->and($invoice->vat)->toBeNull()
        ->and($invoice->flags)->toBe([])
        ->and($invoice->raw)->toBe('{}');
});

it('converts the unit price to ore from the unit the invoice prints it in', function (): void {
    $ore = InvoiceNormaliser::fromProvider(providerPayload(['price_per_kwh' => '98,5', 'price_per_kwh_unit' => 'ore']));
    $kronor = InvoiceNormaliser::fromProvider(providerPayload(['price_per_kwh' => '0,985', 'price_per_kwh_unit' => 'kr']));
    $words = InvoiceNormaliser::fromProvider(providerPayload(['price_per_kwh' => '1,2', 'price_per_kwh_unit' => ' Öre/kWh ']));
    $sek = InvoiceNormaliser::fromProvider(providerPayload(['price_per_kwh' => '1,20', 'price_per_kwh_unit' => 'SEK/kWh']));

    expect($ore->pricePerKwhOre)->toBe('98.5')
        ->and($kronor->pricePerKwhOre)->toBe('98.5')
        ->and($words->pricePerKwhOre)->toBe('1.2')
        ->and($sek->pricePerKwhOre)->toBe('120')
        ->and($ore->flags)->toBe([]);
});

it('has no unit price when the unit is missing or unknown, instead of guessing between ore and kronor', function (): void {
    foreach ([null, '', 'kwh', 'eur'] as $unit) {
        $invoice = InvoiceNormaliser::fromProvider(providerPayload(['price_per_kwh' => '0,985', 'price_per_kwh_unit' => $unit]));

        expect($invoice->pricePerKwhOre)->toBeNull($unit ?? 'null')
            ->and($invoice->total?->minor)->toBe(123450);
    }
});

it('strips format and zero-width characters from the supplier and invoice number', function (): void {
    $invoice = InvoiceNormaliser::fromProvider(providerPayload([
        'supplier' => "Elbolaget\u{200B} Exempel\u{202E} AB\u{FEFF}",
        'invoice_number' => "F-\u{200D}1001\u{2066}",
    ]));
    $plain = InvoiceNormaliser::fromProvider(providerPayload());

    expect($invoice->supplier)->toBe('Elbolaget Exempel AB')
        ->and($invoice->invoiceNumber)->toBe('F-1001')
        ->and($invoice->raw)->not->toContain('200b')
        ->and($invoice->supplier)->toBe($plain->supplier);
});
