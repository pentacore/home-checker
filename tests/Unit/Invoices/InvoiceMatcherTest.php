<?php

declare(strict_types=1);

use App\Costs\CostGroup;
use App\Costs\CostItem;
use App\Costs\CostItemVersion;
use App\Households\Household;
use App\Invoices\InvoiceMatcher;
use App\Invoices\SupplierMatch;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\FakeInvoiceExtractor;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    $this->household = Household::factory()->create();
    $this->group = CostGroup::factory()->for($this->household)->create();
});

/**
 * An item of the household with a version in force from August.
 */
function matcherItem(string $name, ?string $lastMonth = null): CostItem
{
    $household = Household::query()->firstOrFail();
    $item = CostItem::factory()->for($household)->for(CostGroup::query()->firstOrFail(), 'group')->create(['name' => $name, 'last_month' => $lastMonth]);
    CostItemVersion::factory()->for($item, 'item')->create(['amount_minor' => 100000, 'valid_from' => '2026-08-01']);

    return $item;
}

it('normalises supplier names', function (string $name, string $key): void {
    expect(InvoiceMatcher::supplierKey($name))->toBe($key);
})->with([
    'legal suffix' => ['Vattenfall Eldistribution AB', 'vattenfall eldistribution'],
    'already normal' => ['vattenfall eldistribution', 'vattenfall eldistribution'],
    'accents folded' => ['Östersunds Bredbånd & Kraft HB', 'ostersunds bredband kraft'],
    'punctuation and spacing' => ["  Telia,  Sverige (AB)\t", 'telia sverige'],
    'foreign suffixes' => ['Acme Ltd', 'acme'],
    'german suffix' => ['Stadtwerke GmbH', 'stadtwerke'],
    'only a suffix' => ['AB', ''],
    'public company' => ['Vattenfall AB (publ)', 'vattenfall'],
    'plain company' => ['Vattenfall AB', 'vattenfall'],
    'limited partnership' => ['Elbolaget KB', 'elbolaget'],
    'long form' => ['Elbolaget Aktiebolag', 'elbolaget'],
    'finnish suffix' => ['Fortum Oy', 'fortum'],
    'norwegian suffix' => ['Hafslund AS', 'hafslund'],
    'economic association' => ['Brf Utsikten Ek för', 'brf utsikten'],
    'nothing' => ['', ''],
]);

it('keeps a key within a column', function (): void {
    expect(mb_strlen(InvoiceMatcher::supplierKey(str_repeat('a', 400))))->toBe(255);
});

it('prefers a remembered match over a name match', function (): void {
    $byName = matcherItem('Vattenfall');
    $remembered = matcherItem('Elnät');
    SupplierMatch::factory()->for($this->household)->create(['supplier_key' => 'vattenfall eldistribution', 'cost_item_id' => $remembered->id]);
    $invoice = FakeInvoiceExtractor::invoice(['supplier' => 'Vattenfall Eldistribution AB']);

    expect((new InvoiceMatcher)->suggest($this->household, $invoice)?->id)->toBe($remembered->id)
        ->and($byName->id)->not->toBe($remembered->id);
});

it('suggests an item whose name is part of the supplier, or the other way round', function (): void {
    $vattenfall = matcherItem('Vattenfall');
    $long = matcherItem('Telia Sverige Bredband Fiber');
    $matcher = new InvoiceMatcher;

    expect($matcher->suggest($this->household, FakeInvoiceExtractor::invoice(['supplier' => 'Vattenfall Eldistribution AB']))?->id)->toBe($vattenfall->id)
        ->and($matcher->suggest($this->household, FakeInvoiceExtractor::invoice(['supplier' => 'Telia Sverige']))?->id)->toBe($long->id);
});

it('prefers the most specific name', function (): void {
    matcherItem('Telia');
    $specific = matcherItem('Telia Bredband');

    expect((new InvoiceMatcher)->suggest($this->household, FakeInvoiceExtractor::invoice(['supplier' => 'Telia Bredband AB']))?->id)->toBe($specific->id);
});

it('suggests nothing when nothing fits', function (): void {
    matcherItem('Avgift');
    matcherItem('El');
    $matcher = new InvoiceMatcher;

    expect($matcher->suggest($this->household, FakeInvoiceExtractor::invoice(['supplier' => 'Elbolaget Exempel AB'])))->toBeNull()
        ->and($matcher->suggest($this->household, FakeInvoiceExtractor::invoice(['supplier' => null])))->toBeNull()
        ->and($matcher->suggest($this->household, FakeInvoiceExtractor::invoice(['supplier' => 'AB'])))->toBeNull();
});

it('ignores an item that has ended and a remembered match of another household', function (): void {
    $ended = matcherItem('Vattenfall', '2026-09-01');
    $other = Household::factory()->create();
    $otherItem = CostItem::factory()->for($other)->for(CostGroup::factory()->for($other)->create(), 'group')->create(['name' => 'Foreign']);
    SupplierMatch::factory()->for($other)->create(['supplier_key' => 'vattenfall eldistribution', 'cost_item_id' => $otherItem->id]);
    $invoice = FakeInvoiceExtractor::invoice(['supplier' => 'Vattenfall Eldistribution AB']);

    // The invoice is for November, after the item's last month.
    expect($ended->last_month?->toDateString())->toBe('2026-09-01')
        ->and((new InvoiceMatcher)->suggest($this->household, $invoice))->toBeNull();
});

it('does not match by containment on a name or key that says too little', function (): void {
    matcherItem('Elnät El');
    matcherItem('E');
    $matcher = new InvoiceMatcher;

    // "el" is a whole word of the item "elnat el", and "e" of nothing worth matching: neither is enough on its own.
    expect($matcher->suggest($this->household, FakeInvoiceExtractor::invoice(['supplier' => 'El AB'])))->toBeNull()
        ->and($matcher->suggest($this->household, FakeInvoiceExtractor::invoice(['supplier' => 'E'])))->toBeNull()
        ->and($matcher->suggest($this->household, FakeInvoiceExtractor::invoice(['supplier' => 'AB HB'])))->toBeNull()
        ->and($matcher->suggest($this->household, FakeInvoiceExtractor::invoice(['supplier' => '...'])))->toBeNull();
});

it('counts letters and digits, not spaces, when it judges a name too short', function (): void {
    $eon = matcherItem('E.ON Energi');
    $matcher = new InvoiceMatcher;

    // "e on" is three letters: short, but enough to be a company's name as a whole word.
    expect(InvoiceMatcher::supplierKey('E.ON AB'))->toBe('e on')
        ->and($matcher->suggest($this->household, FakeInvoiceExtractor::invoice(['supplier' => 'E.ON AB']))?->id)->toBe($eon->id)
        ->and($matcher->suggest($this->household, FakeInvoiceExtractor::invoice(['supplier' => 'E ON']))?->id)->toBe($eon->id)
        ->and($matcher->suggest($this->household, FakeInvoiceExtractor::invoice(['supplier' => 'E O'])))->toBeNull();
});

it('still suggests what a person remembered for a short supplier name', function (): void {
    $item = matcherItem('Elnät');
    SupplierMatch::factory()->for($this->household)->create(['supplier_key' => 'el', 'cost_item_id' => $item->id]);

    expect((new InvoiceMatcher)->suggest($this->household, FakeInvoiceExtractor::invoice(['supplier' => 'El AB']))?->id)->toBe($item->id);
});

/**
 * Runs the migration that moves a supplier remembered under an older key form to the current one.
 */
function rekeySuppliers(): void
{
    (require database_path('migrations/2026_12_20_150000_rekey_remembered_suppliers.php'))->up();
}

it('finds a supplier remembered under the key form from before the legal suffixes grew', function (): void {
    $item = matcherItem('Elnät');
    matcherItem('Vattenfall');
    SupplierMatch::factory()->for($item, 'item')->create(['supplier_key' => 'vattenfall publ']);
    $invoice = FakeInvoiceExtractor::invoice(['supplier' => 'Vattenfall AB (publ)', 'issue_date' => '2026-08-10']);

    expect(resolve(InvoiceMatcher::class)->suggest($this->household, $invoice)?->name)->toBe('Vattenfall');

    rekeySuppliers();

    expect(resolve(InvoiceMatcher::class)->suggest($this->household, $invoice)?->name)->toBe('Elnät')
        ->and(SupplierMatch::query()->pluck('supplier_key')->all())->toBe(['vattenfall']);
});

it('keeps the newer match when the old and the new key both exist, and drops a key of only legal forms', function (): void {
    $old = matcherItem('Elnät');
    $new = matcherItem('Elhandel');
    SupplierMatch::factory()->for($old, 'item')->create(['supplier_key' => 'fortum oy']);
    SupplierMatch::factory()->for($new, 'item')->create(['supplier_key' => 'fortum']);
    SupplierMatch::factory()->for($old, 'item')->create(['supplier_key' => 'ek for']);
    SupplierMatch::factory()->for($old, 'item')->create(['supplier_key' => 'telia sverige']);

    rekeySuppliers();
    rekeySuppliers();

    expect(SupplierMatch::query()->orderBy('supplier_key')->pluck('cost_item_id', 'supplier_key')->all())
        ->toBe(['fortum' => $new->id, 'telia sverige' => $old->id]);
});
