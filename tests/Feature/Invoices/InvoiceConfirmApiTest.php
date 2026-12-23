<?php

declare(strict_types=1);

use App\Audit\Audit;
use App\Costs\CostGroup;
use App\Costs\CostItem;
use App\Costs\CostItemVersion;
use App\Costs\CostMonth;
use App\Costs\CostMonthLine;
use App\Costs\MonthCloser;
use App\Costs\MonthOpener;
use App\Costs\SplitRule;
use App\Households\Household;
use App\Households\MemberIncome;
use App\Invoices\InvoiceImport;
use App\Invoices\InvoiceImportStatus;
use App\Mcp\ToolManifest;
use App\Models\User;
use App\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\FakeInvoiceExtractor;
use Tests\Support\InvoiceFixtures;

beforeEach(function (): void {
    $this->travelTo('2026-12-17 10:00:00');
    Storage::fake('local');

    $this->household = Household::factory()->create(['name' => 'Home', 'partner_rounding_minor' => 10000]);
    $this->sam = User::factory()->inHousehold($this->household)->create(['name' => 'Sam', 'locale' => 'en']);
    $this->alex = User::factory()->inHousehold($this->household)->create(['name' => 'Alex', 'locale' => 'en']);
    $this->household->update(['payer_id' => $this->sam->id]);
    MemberIncome::factory()->for($this->sam)->create(['amount' => Money::of(3800000, 'SEK'), 'valid_from' => '2026-08-01']);
    MemberIncome::factory()->for($this->alex)->create(['amount' => Money::of(2100000, 'SEK'), 'valid_from' => '2026-08-01']);

    $this->group = CostGroup::factory()->for($this->household)->create(['name' => 'El & vatten']);
    $this->electricity = CostItem::factory()->for($this->household)->for($this->group, 'group')->create(['name' => 'Elbolaget']);
    CostItemVersion::factory()->for($this->electricity, 'item')->create(['amount_minor' => 100000, 'split_rule' => SplitRule::Equal, 'valid_from' => '2026-08-01']);

    $this->otherHousehold = Household::factory()->create(['name' => 'Other']);
    $this->stranger = User::factory()->inHousehold($this->otherHousehold)->create(['name' => 'Stranger', 'locale' => 'en']);
    $strangerPartner = User::factory()->inHousehold($this->otherHousehold)->create(['name' => 'Stranger partner']);
    $this->otherHousehold->update(['payer_id' => $this->stranger->id]);
    $this->foreignGroup = CostGroup::factory()->for($this->otherHousehold)->create(['name' => 'Foreign']);
    $this->foreignItem = CostItem::factory()->for($this->otherHousehold)->for($this->foreignGroup, 'group')->create(['name' => 'Foreign item']);
    $this->foreignMonth = CostMonth::factory()->for($this->otherHousehold)->create(['month' => '2026-12-01', 'payer_id' => $this->stranger->id, 'partner_id' => $strangerPartner->id]);
    $this->foreignLine = CostMonthLine::factory()->for($this->foreignMonth, 'month')->create(['item_name' => 'Secret', 'planned_minor' => 1000, 'base_minor' => 1000]);

    $this->import = InvoiceFixtures::import($this->household, ['original_name' => 'el november.pdf', 'status' => InvoiceImportStatus::Extracted, 'extracted' => FakeInvoiceExtractor::invoice()->toArray()]);
    $this->december = resolve(MonthOpener::class)->open($this->household, CarbonImmutable::parse('2026-12-01'));
    $this->electricityLine = CostMonthLine::query()->where('cost_month_id', $this->december->id)->where('cost_item_id', $this->electricity->id)->sole();
});

/**
 * @return array<string, mixed>
 */
function confirmBody(array $overrides = []): array
{
    return [
        'month' => '2026-12',
        'target' => ['type' => 'item', 'item_id' => Household::query()->where('name', 'Home')->firstOrFail()->costItems()->where('name', 'Elbolaget')->value('id')],
        ...$overrides,
    ];
}

function confirmUrl(InvoiceImport|int $import): string
{
    return '/api/v1/invoice-imports/'.($import instanceof InvoiceImport ? $import->id : $import).'/confirm';
}

it('confirms through the api and the line carries the invoice link', function (): void {
    $response = $this->withHeaders(InvoiceFixtures::bearer($this->sam, 'create', 'update'))
        ->postJson(confirmUrl($this->import), confirmBody())
        ->assertOk()
        ->assertJsonPath('data.id', $this->import->id)
        ->assertJsonPath('data.status', 'confirmed')
        ->assertJsonPath('data.month', '2026-12')
        ->assertJsonPath('data.cost_month_line_id', $this->electricityLine->id)
        ->assertJsonPath('data.confirmed_at', now()->toIso8601String())
        ->assertJsonPath('data.line.id', $this->electricityLine->id)
        ->assertJsonPath('data.line.name', 'Elbolaget')
        ->assertJsonPath('data.line.source', 'rule')
        ->assertJsonPath('data.line.planned', ['minor' => 100000, 'currency' => 'SEK'])
        ->assertJsonPath('data.line.actual', ['minor' => 123450, 'currency' => 'SEK'])
        ->assertJsonPath('data.line.note', 'Invoice F-1001')
        ->assertJsonPath('data.line.invoice', ['id' => $this->import->id, 'original_name' => 'el november.pdf']);

    expect($response->json('data'))->not->toHaveKey('review');

    // The way back from the month to the invoice, and from the invoice to its pdf.
    $month = $this->withHeaders(InvoiceFixtures::bearer($this->sam, 'read'))->getJson('/api/v1/months/2026-12')->assertOk();
    $line = collect($month->json('data.lines'))->firstWhere('id', $this->electricityLine->id);

    expect($line['invoice'])->toBe(['id' => $this->import->id, 'original_name' => 'el november.pdf'])
        ->and(collect($month->json('data.lines'))->where('invoice', '!=', null))->toHaveCount(1);

    $this->withHeaders(InvoiceFixtures::bearer($this->sam, 'read'))->getJson('/api/v1/invoice-imports/'.$line['invoice']['id'].'/file')->assertOk();

    $this->withHeaders(InvoiceFixtures::bearer($this->sam, 'read'))->getJson('/api/v1/invoice-imports/'.$this->import->id)
        ->assertOk()
        ->assertJsonPath('data.status', 'confirmed')
        ->assertJsonPath('data.review', null)
        ->assertJsonPath('data.cost_month_line_id', $this->electricityLine->id);

    $audit = Audit::query()->where('auditable_type', 'cost_month_line')->where('auditable_id', $this->electricityLine->id)->where('event', 'updated')->latest('id')->firstOrFail();

    expect($audit->channel)->toBe('api')
        ->and($audit->user_id)->toBe($this->sam->id)
        ->and($audit->old_values['actual_minor'] ?? null)->toBeNull()
        ->and($audit->new_values['invoice_import_id'])->toBe($this->import->id);
});

it('takes the bank mark off a line when an invoice sets its actual', function (): void {
    // A line whose actual the mortgage set: an invoice amount is not the bank's to move any more.
    $this->electricityLine->setActualFromMortgage(77700);
    $this->electricityLine->save();

    expect($this->electricityLine->fresh()->actual_from_mortgage)->toBeTrue();

    $this->withHeaders(InvoiceFixtures::bearer($this->sam, 'create', 'update'))->postJson(confirmUrl($this->import), confirmBody())->assertOk();

    expect($this->electricityLine->fresh()->actual_from_mortgage)->toBeFalse()
        ->and($this->electricityLine->fresh()->invoice_import_id)->toBe($this->import->id);
});

it('shows the review of an import that waits for review', function (): void {
    $this->electricityLine->update(['actual_minor' => 100000]);
    $november = InvoiceFixtures::import($this->household, ['status' => InvoiceImportStatus::Extracted, 'extracted' => FakeInvoiceExtractor::invoice(['period_start' => '2027-01-01', 'period_end' => '2027-01-31', 'total' => '2 500,00'])->toArray()]);

    $this->withHeaders(InvoiceFixtures::bearer($this->sam, 'read'))->getJson('/api/v1/invoice-imports/'.$this->import->id)
        ->assertOk()
        ->assertJsonPath('data.review', [
            'suggested_item_id' => $this->electricity->id,
            'month' => '2026-11',
            'duplicate_of_import' => null,
            'duplicate_line' => null,
            'previous_amount' => null,
            'deviation_percent' => null,
            'month_status' => 'planned',
        ]);

    // An invoice for the month after December compares with the December line.
    $this->withHeaders(InvoiceFixtures::bearer($this->sam, 'read'))->getJson('/api/v1/invoice-imports/'.$november->id)
        ->assertOk()
        ->assertJsonPath('data.review.month', '2027-01')
        ->assertJsonPath('data.review.previous_amount', ['minor' => 100000, 'currency' => 'SEK'])
        ->assertJsonPath('data.review.deviation_percent', '150.0');

    // The list does not work the review out for every import.
    $this->withHeaders(InvoiceFixtures::bearer($this->sam, 'read'))->getJson('/api/v1/invoice-imports')->assertOk()->assertJsonMissingPath('data.0.review');
});

it('answers 409 to a second confirm and changes nothing', function (): void {
    $headers = InvoiceFixtures::bearer($this->sam, 'create', 'update');
    $this->withHeaders($headers)->postJson(confirmUrl($this->import), confirmBody())->assertOk();
    $audits = Audit::query()->count();
    $line = $this->electricityLine->refresh()->getAttributes();

    $this->withHeaders(InvoiceFixtures::bearer($this->sam, 'create', 'update'))->postJson(confirmUrl($this->import), confirmBody(['target' => ['type' => 'one_off', 'name' => 'Again', 'split_rule' => 'equal'], 'allow_duplicate' => true]))
        ->assertStatus(409)
        ->assertExactJson(['message' => 'This invoice has already been confirmed.']);

    expect(Audit::query()->count())->toBe($audits)
        ->and($this->electricityLine->refresh()->getAttributes())->toBe($line)
        ->and(CostMonthLine::query()->where('item_name', 'Again')->exists())->toBeFalse();

    foreach ([InvoiceImportStatus::Failed, InvoiceImportStatus::Discarded, InvoiceImportStatus::Queued] as $status) {
        $other = InvoiceFixtures::import($this->household, ['status' => $status]);

        $this->withHeaders(InvoiceFixtures::bearer($this->sam, 'create', 'update'))->postJson(confirmUrl($other), confirmBody())->assertStatus(409);
    }
});

it('refuses a closed month with a message, and reopens it when asked', function (): void {
    resolve(MonthCloser::class)->close($this->december, $this->sam);

    $this->withHeaders(InvoiceFixtures::bearer($this->sam, 'create', 'update'))->postJson(confirmUrl($this->import), confirmBody())
        ->assertStatus(409)
        ->assertJsonPath('message', 'The month 2026-12 is closed. Confirm with reopen set to reopen it for this invoice.');

    expect($this->december->refresh()->status->value)->toBe('closed')
        ->and($this->import->refresh()->status)->toBe(InvoiceImportStatus::Extracted);

    $this->withHeaders(InvoiceFixtures::bearer($this->sam, 'create', 'update'))->postJson(confirmUrl($this->import), confirmBody(['reopen' => true, 'close_again' => true]))
        ->assertOk()
        ->assertJsonPath('data.line.actual.minor', 123450);

    expect($this->december->refresh()->status->value)->toBe('closed')
        ->and(Audit::query()->where('auditable_type', 'cost_month')->where('event', 'reopened')->sole()->channel)->toBe('api');
});

it('opens a planned month and books a new cost from the invoice', function (): void {
    $this->withHeaders(InvoiceFixtures::bearer($this->sam, 'create', 'update'))
        ->postJson(confirmUrl($this->import), [
            'month' => '2026-11',
            'amount_minor' => '45000',
            'currency' => 'SEK',
            'occurred_on' => '2026-11-20',
            'remember_supplier' => false,
            'target' => ['type' => 'new_item', 'name' => 'Sophämtning', 'cost_group_id' => (string) $this->group->id, 'split_rule' => 'equal'],
        ])
        ->assertOk()
        ->assertJsonPath('data.month', '2026-11')
        ->assertJsonPath('data.line.name', 'Sophämtning')
        ->assertJsonPath('data.line.actual', ['minor' => 45000, 'currency' => 'SEK'])
        ->assertJsonPath('data.line.occurred_on', '2026-11-20')
        ->assertJsonPath('data.line.invoice.id', $this->import->id);

    expect(CostMonth::query()->where('household_id', $this->household->id)->where('month', '2026-11-01')->exists())->toBeTrue()
        ->and(CostItem::query()->where('name', 'Sophämtning')->sole()->versions()->sole()->valid_from->toDateString())->toBe('2026-11-01')
        ->and(DB::table('supplier_matches')->count())->toBe(0);
});

it('requires both the create and the update ability', function (): void {
    $before = DB::table('cost_month_lines')->orderBy('id')->get()->all();

    foreach (['create' => ['read', 'update', 'delete'], 'update' => ['read', 'create', 'delete']] as $missing => $abilities) {
        $this->withHeaders(InvoiceFixtures::bearer($this->sam, ...$abilities))
            ->postJson(confirmUrl($this->import), confirmBody())
            ->assertForbidden()
            ->assertExactJson(['message' => 'This token does not have the "'.$missing.'" ability.']);
    }

    resolve('auth')->forgetGuards();
    $this->withoutHeader('Authorization')->postJson(confirmUrl($this->import), confirmBody())->assertUnauthorized();

    expect(DB::table('cost_month_lines')->orderBy('id')->get()->all())->toEqual($before)
        ->and($this->import->refresh()->status)->toBe(InvoiceImportStatus::Extracted);
});

it('scopes to the household', function (): void {
    $before = [DB::table('cost_month_lines')->orderBy('id')->get()->all(), DB::table('supplier_matches')->count(), DB::table('cost_items')->count()];

    // Another household's import is not there.
    $this->withHeaders(InvoiceFixtures::bearer($this->stranger, 'create', 'update'))->postJson(confirmUrl($this->import), confirmBody())->assertNotFound()->assertExactJson(['message' => 'Not found.']);
    $foreignImport = InvoiceFixtures::import($this->otherHousehold, ['status' => InvoiceImportStatus::Extracted, 'extracted' => FakeInvoiceExtractor::invoice()->toArray()]);
    $this->withHeaders(InvoiceFixtures::bearer($this->sam, 'create', 'update'))->postJson(confirmUrl($foreignImport), confirmBody())->assertNotFound();

    // Another household's line, item and group are refused as if they did not exist.
    $headers = fn (): array => InvoiceFixtures::bearer($this->sam, 'create', 'update');
    $this->withHeaders($headers())->postJson(confirmUrl($this->import), confirmBody(['target' => ['type' => 'line', 'line_id' => $this->foreignLine->id]]))->assertUnprocessable()->assertJsonValidationErrors('target.line_id');
    $this->withHeaders($headers())->postJson(confirmUrl($this->import), confirmBody(['target' => ['type' => 'line', 'line_id' => 999999]]))->assertUnprocessable()->assertJsonValidationErrors('target.line_id');
    $this->withHeaders($headers())->postJson(confirmUrl($this->import), confirmBody(['target' => ['type' => 'item', 'item_id' => $this->foreignItem->id]]))->assertUnprocessable()->assertJsonValidationErrors('target.item_id');
    $this->withHeaders($headers())->postJson(confirmUrl($this->import), confirmBody(['target' => ['type' => 'new_item', 'name' => 'X', 'cost_group_id' => $this->foreignGroup->id, 'split_rule' => 'equal']]))->assertUnprocessable()->assertJsonValidationErrors('target.cost_group_id');
    $this->withHeaders($headers())->postJson(confirmUrl($this->import), confirmBody(['target' => ['type' => 'one_off', 'name' => 'X', 'cost_group_id' => $this->foreignGroup->id, 'split_rule' => 'equal']]))->assertUnprocessable()->assertJsonValidationErrors('target.cost_group_id');

    expect(DB::table('cost_month_lines')->orderBy('id')->get()->all())->toEqual($before[0])
        ->and(DB::table('supplier_matches')->count())->toBe($before[1])
        ->and(DB::table('cost_items')->count())->toBe($before[2])
        ->and($this->foreignLine->refresh()->actual_minor)->toBeNull()
        ->and($this->import->refresh()->status)->toBe(InvoiceImportStatus::Extracted);
});

it('refuses what is not acceptable with a 422 and never a 500', function (array $body, string $field): void {
    $before = DB::table('cost_month_lines')->orderBy('id')->get()->all();

    $this->withHeaders(InvoiceFixtures::bearer($this->sam, 'create', 'update'))
        ->postJson(confirmUrl($this->import), $body)
        ->assertUnprocessable()
        ->assertJsonValidationErrors($field);

    expect(DB::table('cost_month_lines')->orderBy('id')->get()->all())->toEqual($before)
        ->and($this->import->refresh()->status)->toBe(InvoiceImportStatus::Extracted);
})->with([
    'no month' => [['target' => ['type' => 'one_off', 'name' => 'x', 'split_rule' => 'equal']], 'month'],
    'month year zero' => [['month' => '0000-01', 'target' => ['type' => 'one_off', 'name' => 'x', 'split_rule' => 'equal']], 'month'],
    'month 13' => [['month' => '2026-13', 'target' => ['type' => 'one_off', 'name' => 'x', 'split_rule' => 'equal']], 'month'],
    'month as a day' => [['month' => '2026-12-01', 'target' => ['type' => 'one_off', 'name' => 'x', 'split_rule' => 'equal']], 'month'],
    'month as an array' => [['month' => ['2026-12'], 'target' => ['type' => 'one_off', 'name' => 'x', 'split_rule' => 'equal']], 'month'],
    'no target' => [['month' => '2026-12'], 'target'],
    'target as text' => [['month' => '2026-12', 'target' => 'line'], 'target'],
    'unknown target' => [['month' => '2026-12', 'target' => ['type' => 'everything']], 'target.type'],
    'target with a stray key' => [['month' => '2026-12', 'target' => ['type' => 'line', 'line_id' => 1, 'item_id' => 2]], 'target'],
    'line without an id' => [['month' => '2026-12', 'target' => ['type' => 'line']], 'target.line_id'],
    'line id as text' => [['month' => '2026-12', 'target' => ['type' => 'line', 'line_id' => 'abc']], 'target.line_id'],
    'line id too large' => [['month' => '2026-12', 'target' => ['type' => 'line', 'line_id' => '99999999999999999999']], 'target.line_id'],
    'line id as an array' => [['month' => '2026-12', 'target' => ['type' => 'line', 'line_id' => [1]]], 'target.line_id'],
    'item without an id' => [['month' => '2026-12', 'target' => ['type' => 'item']], 'target.item_id'],
    'new item without a name' => [['month' => '2026-12', 'target' => ['type' => 'new_item', 'cost_group_id' => 1, 'split_rule' => 'equal']], 'target.name'],
    'new item with a name in use' => [['month' => '2026-12', 'target' => ['type' => 'new_item', 'name' => 'Elbolaget', 'cost_group_id' => 1, 'split_rule' => 'equal']], 'target.name'],
    'new item without a group' => [['month' => '2026-12', 'target' => ['type' => 'new_item', 'name' => 'New', 'split_rule' => 'equal']], 'target.cost_group_id'],
    'item id too large' => [['month' => '2026-12', 'target' => ['type' => 'item', 'item_id' => '99999999999999999999']], 'target.item_id'],
    'item id as a huge number' => [['month' => '2026-12', 'target' => ['type' => 'item', 'item_id' => 9_223_372_036_854_775_807]], 'target.item_id'],
    'group id too large' => [['month' => '2026-12', 'target' => ['type' => 'new_item', 'name' => 'New', 'cost_group_id' => '99999999999999999999', 'split_rule' => 'equal']], 'target.cost_group_id'],
    'group id as a huge number' => [['month' => '2026-12', 'target' => ['type' => 'one_off', 'name' => 'New', 'cost_group_id' => 9_223_372_036_854_775_807, 'split_rule' => 'equal']], 'target.cost_group_id'],
    'group id zero' => [['month' => '2026-12', 'target' => ['type' => 'one_off', 'name' => 'New', 'cost_group_id' => 0, 'split_rule' => 'equal']], 'target.cost_group_id'],
    'new item without a split' => [['month' => '2026-12', 'target' => ['type' => 'new_item', 'name' => 'New', 'cost_group_id' => 1]], 'target.split_rule'],
    'one off with a bad split' => [['month' => '2026-12', 'target' => ['type' => 'one_off', 'name' => 'x', 'split_rule' => 'third']], 'target.split_rule'],
    'one off with a name too long' => [['month' => '2026-12', 'target' => ['type' => 'one_off', 'name' => str_repeat('x', 256), 'split_rule' => 'equal']], 'target.name'],
    'amount below zero' => [['month' => '2026-12', 'amount_minor' => -1, 'target' => ['type' => 'one_off', 'name' => 'x', 'split_rule' => 'equal']], 'amount_minor'],
    'amount a fraction' => [['month' => '2026-12', 'amount_minor' => 1.5, 'target' => ['type' => 'one_off', 'name' => 'x', 'split_rule' => 'equal']], 'amount_minor'],
    'amount above the limit' => [['month' => '2026-12', 'amount_minor' => 1_000_000_000_001, 'target' => ['type' => 'one_off', 'name' => 'x', 'split_rule' => 'equal']], 'amount_minor'],
    'amount as a huge string' => [['month' => '2026-12', 'amount_minor' => '99999999999999999999999', 'target' => ['type' => 'one_off', 'name' => 'x', 'split_rule' => 'equal']], 'amount_minor'],
    'amount in exponent form' => [['month' => '2026-12', 'amount_minor' => '1e12', 'target' => ['type' => 'one_off', 'name' => 'x', 'split_rule' => 'equal']], 'amount_minor'],
    'amount as an array' => [['month' => '2026-12', 'amount_minor' => [1], 'target' => ['type' => 'one_off', 'name' => 'x', 'split_rule' => 'equal']], 'amount_minor'],
    'currency in lower case' => [['month' => '2026-12', 'currency' => 'sek', 'target' => ['type' => 'one_off', 'name' => 'x', 'split_rule' => 'equal']], 'currency'],
    'currency that does not exist' => [['month' => '2026-12', 'amount_minor' => 100, 'currency' => 'XYZ', 'target' => ['type' => 'one_off', 'name' => 'x', 'split_rule' => 'equal']], 'currency'],
    'currency changed without an amount' => [['month' => '2026-12', 'currency' => 'EUR', 'target' => ['type' => 'one_off', 'name' => 'x', 'split_rule' => 'equal']], 'currency'],
    'day in year zero' => [['month' => '2026-12', 'occurred_on' => '0000-12-05', 'target' => ['type' => 'one_off', 'name' => 'x', 'split_rule' => 'equal']], 'occurred_on'],
    'day outside the month' => [['month' => '2026-12', 'occurred_on' => '2026-11-30', 'target' => ['type' => 'one_off', 'name' => 'x', 'split_rule' => 'equal']], 'occurred_on'],
    'day that does not exist' => [['month' => '2026-12', 'occurred_on' => '2026-12-32', 'target' => ['type' => 'one_off', 'name' => 'x', 'split_rule' => 'equal']], 'occurred_on'],
    'reopen as text' => [['month' => '2026-12', 'reopen' => 'maybe', 'target' => ['type' => 'one_off', 'name' => 'x', 'split_rule' => 'equal']], 'reopen'],
    'close again as a list' => [['month' => '2026-12', 'close_again' => [true], 'target' => ['type' => 'one_off', 'name' => 'x', 'split_rule' => 'equal']], 'close_again'],
]);

it('needs an amount when the ai read none, and for a credit note', function (): void {
    $noTotal = InvoiceFixtures::import($this->household, ['status' => InvoiceImportStatus::Extracted, 'extracted' => FakeInvoiceExtractor::invoice(['total' => null])->toArray()]);
    $credit = InvoiceFixtures::import($this->household, ['status' => InvoiceImportStatus::Extracted, 'extracted' => FakeInvoiceExtractor::invoice(['document_type' => 'credit_note', 'total' => '-300,00'])->toArray()]);
    $unreadable = InvoiceFixtures::import($this->household, ['status' => InvoiceImportStatus::Extracted, 'extracted' => ['total' => 'x']]);

    foreach ([$noTotal, $credit, $unreadable] as $import) {
        $this->withHeaders(InvoiceFixtures::bearer($this->sam, 'create', 'update'))->postJson(confirmUrl($import), confirmBody())->assertUnprocessable()->assertJsonValidationErrors('amount_minor');
    }

    // Without a total there is no currency to default to either.
    $this->withHeaders(InvoiceFixtures::bearer($this->sam, 'create', 'update'))->postJson(confirmUrl($noTotal), confirmBody(['amount_minor' => 5000]))->assertUnprocessable()->assertJsonValidationErrors('currency');

    // A person who gives the amount of a credit note decides what the line should count.
    $this->withHeaders(InvoiceFixtures::bearer($this->sam, 'create', 'update'))->postJson(confirmUrl($credit), confirmBody(['amount_minor' => 70000, 'currency' => 'SEK']))
        ->assertOk()
        ->assertJsonPath('data.line.actual.minor', 70000);
});

it('casts whole numbers that arrive as text', function (): void {
    $this->withHeaders(InvoiceFixtures::bearer($this->sam, 'create', 'update'))
        ->postJson(confirmUrl($this->import), confirmBody(['amount_minor' => '99900', 'target' => ['type' => 'line', 'line_id' => (string) $this->electricityLine->id], 'reopen' => '0', 'allow_duplicate' => 1]))
        ->assertOk()
        ->assertJsonPath('data.line.actual', ['minor' => 99900, 'currency' => 'SEK']);
});

it('refuses a line that has an invoice already, and a cost that is not in force', function (): void {
    $future = CostItem::factory()->for($this->household)->for($this->group, 'group')->create(['name' => 'Later']);
    CostItemVersion::factory()->for($future, 'item')->create(['amount_minor' => 1000, 'valid_from' => '2027-01-01']);
    $this->withHeaders(InvoiceFixtures::bearer($this->sam, 'create', 'update'))->postJson(confirmUrl($this->import), confirmBody())->assertOk();
    $second = InvoiceFixtures::import($this->household, ['status' => InvoiceImportStatus::Extracted, 'extracted' => FakeInvoiceExtractor::invoice(['invoice_number' => 'F-1002'])->toArray()]);

    $this->withHeaders(InvoiceFixtures::bearer($this->sam, 'create', 'update'))->postJson(confirmUrl($second), confirmBody())
        ->assertStatus(409)
        ->assertJsonPath('message', 'That line already has an invoice (import '.$this->import->id.'). Choose another line, or add this invoice as a one-off line.');
    $this->withHeaders(InvoiceFixtures::bearer($this->sam, 'create', 'update'))->postJson(confirmUrl($second), confirmBody(['target' => ['type' => 'item', 'item_id' => $future->id]]))
        ->assertUnprocessable()
        ->assertJsonPath('errors', ['target.item_id' => ['The cost is not in force in that month.']]);

    expect($second->refresh()->status)->toBe(InvoiceImportStatus::Extracted);
});

it('refuses a duplicate until it is allowed', function (): void {
    $this->withHeaders(InvoiceFixtures::bearer($this->sam, 'create', 'update'))->postJson(confirmUrl($this->import), confirmBody())->assertOk();
    $again = InvoiceFixtures::import($this->household, ['status' => InvoiceImportStatus::Extracted, 'extracted' => FakeInvoiceExtractor::invoice()->toArray()]);
    $oneOff = ['target' => ['type' => 'one_off', 'name' => 'Again', 'split_rule' => 'equal']];

    $this->withHeaders(InvoiceFixtures::bearer($this->sam, 'read'))->getJson('/api/v1/invoice-imports/'.$again->id)
        ->assertJsonPath('data.review.duplicate_of_import', $this->import->id)
        ->assertJsonPath('data.review.duplicate_line', $this->electricityLine->id);
    $this->withHeaders(InvoiceFixtures::bearer($this->sam, 'create', 'update'))->postJson(confirmUrl($again), confirmBody($oneOff))->assertStatus(409);
    $this->withHeaders(InvoiceFixtures::bearer($this->sam, 'create', 'update'))->postJson(confirmUrl($again), confirmBody([...$oneOff, 'allow_duplicate' => true]))->assertOk();
});

it('is an mcp tool that books an invoice and reports a refusal as a tool error', function (): void {
    $tool = resolve(ToolManifest::class)->tool('homechecker_invoice_imports_confirm');

    expect($tool)->not->toBeNull()
        ->and($tool['route'])->toBe('invoice-imports.confirm')
        ->and($tool['annotations']['openWorldHint'])->toBeTrue()
        ->and($tool['annotations']['readOnlyHint'])->toBeFalse()
        ->and($tool['description'])->toContain('only thing that turns an invoice into costs')
        ->and($tool['description'])->toContain('needs both the `create` and the `update` ability');

    $call = fn (array $arguments, string ...$abilities) => $this->postJson('/mcp', [
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => 'tools/call',
        'params' => ['name' => 'homechecker_invoice_imports_confirm', 'arguments' => $arguments],
    ], InvoiceFixtures::bearer($this->sam, ...$abilities))->assertOk();
    $text = fn ($response): array => json_decode((string) $response->json('result.content.0.text'), true);

    $forbidden = $call(['import' => $this->import->id, 'body' => confirmBody()], 'read', 'update');
    $booked = $call(['import' => $this->import->id, 'body' => confirmBody()], 'create', 'update');
    $again = $call(['import' => $this->import->id, 'body' => confirmBody()], 'create', 'update');

    expect($forbidden->json('result.isError'))->toBeTrue()
        ->and($text($forbidden)['status'])->toBe(403)
        ->and($booked->json('result.isError'))->toBeFalse()
        ->and($text($booked)['data']['line']['invoice']['id'])->toBe($this->import->id)
        ->and($again->json('result.isError'))->toBeTrue()
        ->and($text($again)['status'])->toBe(409)
        ->and(Audit::query()->where('auditable_type', 'invoice_import')->where('event', 'updated')->latest('id')->firstOrFail()->tool)->toBe('homechecker_invoice_imports_confirm');
});
