<?php

declare(strict_types=1);

use App\Audit\Audit;
use App\Costs\CostGroup;
use App\Costs\CostItem;
use App\Costs\CostItemVersion;
use App\Costs\CostMonth;
use App\Costs\CostMonthLine;
use App\Costs\Exceptions\MonthInFuture;
use App\Costs\LineSource;
use App\Costs\MonthCloser;
use App\Costs\MonthOpener;
use App\Costs\MonthStatus;
use App\Costs\SplitRule;
use App\Currency\RateUnavailable;
use App\Households\Household;
use App\Households\MemberIncome;
use App\Invoices\ConfirmDecision;
use App\Invoices\Exceptions\CannotConfirm;
use App\Invoices\InvoiceConfirmer;
use App\Invoices\InvoiceImport;
use App\Invoices\InvoiceImportStatus;
use App\Invoices\InvoiceMatcher;
use App\Invoices\InvoiceReview;
use App\Invoices\SupplierMatch;
use App\Models\User;
use App\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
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
    $this->rent = CostItem::factory()->for($this->household)->for($this->group, 'group')->create(['name' => 'Avgift']);
    CostItemVersion::factory()->for($this->rent, 'item')->create(['amount_minor' => 784550, 'split_rule' => SplitRule::IncomeShare, 'valid_from' => '2026-08-01']);
});

/**
 * An import waiting for review, of what the fake extractor reads from an ordinary invoice, with the given provider fields.
 *
 * @param  array<string, mixed>  $fields
 */
function confirmerImport(array $fields = [], ?Household $household = null): InvoiceImport
{
    return InvoiceFixtures::import($household ?? Household::query()->where('name', 'Home')->firstOrFail(), [
        'status' => InvoiceImportStatus::Extracted,
        'extracted' => FakeInvoiceExtractor::invoice($fields)->toArray(),
    ]);
}

/**
 * What a person decides: the amount defaults to the invoice's ordinary 1 234,50 kr.
 *
 * @param  array<string, mixed>  $overrides  constructor arguments of the decision
 */
function confirmerDecision(string $target, array $overrides = []): ConfirmDecision
{
    // `amount` is a shorthand for what a person typed: a Money, or null to accept what was read.
    $typed = array_key_exists('amount', $overrides) ? $overrides['amount'] : Money::of(123450, 'SEK');
    unset($overrides['amount']);

    return new ConfirmDecision(...[
        'month' => CarbonImmutable::parse('2026-12-01'),
        'amountMinor' => $typed?->minor,
        'currency' => $typed?->currency,
        'target' => $target,
        ...$overrides,
    ]);
}

function confirmerMonth(string $month = '2026-12-01'): CostMonth
{
    return resolve(MonthOpener::class)->open(Household::query()->where('name', 'Home')->firstOrFail(), CarbonImmutable::parse($month));
}

function confirmerLineOf(CostMonth $month, CostItem $item): CostMonthLine
{
    return CostMonthLine::query()->where('cost_month_id', $month->id)->where('cost_item_id', $item->id)->sole();
}

/**
 * Every household table the confirmation could write, as it is stored.
 *
 * @return array<string, mixed>
 */
function confirmerSnapshot(): array
{
    $tables = ['cost_months', 'cost_month_lines', 'cost_items', 'cost_item_versions', 'supplier_matches', 'utility_readings', 'ledger_entries', 'audits'];

    return array_map(fn (string $table): array => DB::table($table)->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all(), array_combine($tables, $tables));
}

it('puts the amount on the matching line of an open month and attaches the pdf', function (): void {
    $month = confirmerMonth();
    $import = confirmerImport();
    $rentBefore = confirmerLineOf($month, $this->rent)->getAttributes();
    $itemLine = confirmerLineOf($month, $this->electricity);

    $result = resolve(InvoiceConfirmer::class)->confirm($import, confirmerDecision('item', ['itemId' => $this->electricity->id]), $this->sam);

    $line = $itemLine->refresh();
    $import->refresh();

    expect($line->actual_minor)->toBe(123450)
        ->and($line->planned_minor)->toBe(100000)
        ->and($line->base_minor)->toBe(123450)
        ->and($line->invoice_import_id)->toBe($import->id)
        ->and($line->note)->toBe('Invoice F-1001')
        ->and($line->source)->toBe(LineSource::Rule)
        ->and($import->status)->toBe(InvoiceImportStatus::Confirmed)
        ->and($import->confirmed_by)->toBe($this->sam->id)
        ->and($import->confirmed_at?->toIso8601String())->toBe(now()->toIso8601String())
        ->and($import->cost_month_line_id)->toBe($line->id)
        ->and($result->line->id)->toBe($line->id)
        ->and($result->line->invoiceId)->toBe($import->id)
        ->and($result->line->invoiceName)->toBe($import->original_name)
        ->and($result->month->toDateString())->toBe('2026-12-01')
        // Nothing else moved, and the pdf is still there for the person to open.
        ->and(confirmerLineOf($month, $this->rent)->getAttributes())->toBe($rentBefore)
        ->and(InvoiceImport::disk()->exists($import->path))->toBeTrue()
        ->and(CostMonth::query()->sole()->status)->toBe(MonthStatus::Open);
});

it('leaves everything alone until a person confirms', function (): void {
    confirmerMonth();
    $import = confirmerImport();
    $before = confirmerSnapshot();
    $review = InvoiceReview::for($import);

    // An extracted import and its review change nothing: only the import's own row is new.
    expect($review['suggested_item_id'])->toBe($this->electricity->id)
        ->and(confirmerSnapshot())->toBe($before)
        ->and(InvoiceImport::query()->whereKey($import->id)->value('status'))->toBe(InvoiceImportStatus::Extracted);
});

it('opens a planned month automatically', function (): void {
    expect(CostMonth::query()->count())->toBe(0);

    $result = resolve(InvoiceConfirmer::class)->confirm(
        confirmerImport(),
        confirmerDecision('item', ['itemId' => $this->electricity->id, 'month' => CarbonImmutable::parse('2026-11-01')]),
        $this->sam,
    );

    $month = CostMonth::query()->sole();
    $others = CostMonthLine::query()->where('cost_month_id', $month->id)->where('cost_item_id', $this->rent->id)->sole();

    expect($month->month->toDateString())->toBe('2026-11-01')
        ->and($month->status)->toBe(MonthStatus::Open)
        ->and($month->lines)->toHaveCount(2)
        ->and($result->line->actual?->minor)->toBe(123450)
        ->and($others->actual_minor)->toBeNull()
        ->and(Audit::query()->where('auditable_type', 'cost_month')->where('event', 'created')->count())->toBe(1);
});

it('refuses a month that has not begun without writing anything', function (): void {
    $import = confirmerImport();
    $before = confirmerSnapshot();

    expect(fn () => resolve(InvoiceConfirmer::class)->confirm($import, confirmerDecision('item', ['itemId' => $this->electricity->id, 'month' => CarbonImmutable::parse('2027-02-01')]), $this->sam))
        ->toThrow(MonthInFuture::class)
        ->and(confirmerSnapshot())->toBe($before)
        ->and($import->refresh()->status)->toBe(InvoiceImportStatus::Extracted);
});

it('refuses a closed month without reopen and leaves everything unchanged', function (): void {
    $month = confirmerMonth();
    resolve(MonthCloser::class)->close($month, $this->sam);
    $import = confirmerImport();
    $before = confirmerSnapshot();

    try {
        resolve(InvoiceConfirmer::class)->confirm($import, confirmerDecision('item', ['itemId' => $this->electricity->id]), $this->sam);
        $this->fail('A closed month was confirmed into.');
    } catch (CannotConfirm $cannotConfirm) {
        expect($cannotConfirm->status)->toBe(409)
            ->and($cannotConfirm->getMessage())->toContain('2026-12')->toContain('closed')->toContain('reopen');
    }

    expect(confirmerSnapshot())->toBe($before)
        ->and($month->refresh()->status)->toBe(MonthStatus::Closed)
        ->and($import->refresh()->status)->toBe(InvoiceImportStatus::Extracted)
        ->and($import->cost_month_line_id)->toBeNull();
});

it('reopens a closed month, audits it and closes again only when asked', function (): void {
    $month = confirmerMonth();
    resolve(MonthCloser::class)->close($month, $this->sam);
    $import = confirmerImport();

    $result = resolve(InvoiceConfirmer::class)->confirm($import, confirmerDecision('item', ['itemId' => $this->electricity->id, 'reopen' => true]), $this->alex);

    $month->refresh();
    $reopened = Audit::query()->where('auditable_type', 'cost_month')->where('auditable_id', $month->id)->where('event', 'reopened')->sole();
    $reason = Audit::query()->where('auditable_type', 'cost_month')->where('auditable_id', $month->id)->where('event', 'reopened_for_invoice')->sole();

    // Reopened and left open: the person closes it when they are done.
    expect($month->status)->toBe(MonthStatus::Open)
        ->and($month->closed_at)->toBeNull()
        ->and($month->shared_total_minor)->toBeNull()
        ->and($reopened->new_values['status'])->toBe('open')
        ->and($reason->new_values)->toBe(['invoice_import_id' => $import->id])
        ->and($result->line->actual?->minor)->toBe(123450);

    // A second invoice, this time with close_again.
    $second = confirmerImport(['invoice_number' => 'F-1002']);
    resolve(MonthCloser::class)->close($month, $this->sam);

    resolve(InvoiceConfirmer::class)->confirm($second, confirmerDecision('one_off', ['name' => 'Extra', 'splitRule' => SplitRule::Equal, 'reopen' => true, 'closeAgain' => true]), $this->alex);

    $month->refresh();

    expect($month->status)->toBe(MonthStatus::Closed)
        ->and($month->closed_by)->toBe($this->alex->id)
        // Frozen again, with the new line in it: 100 000 + 784 550 planned, 123 450 actual and 123 450 for the extra.
        ->and($month->shared_total_minor)->toBe(123450 + 784550 + 123450)
        // Closed three times: before, by hand before the second invoice, and by the confirmation that was asked to.
        ->and(Audit::query()->where('auditable_type', 'cost_month')->where('auditable_id', $month->id)->where('event', 'closed')->count())->toBe(3);
});

it('does not close a month that was open when it was asked to close again', function (): void {
    $month = confirmerMonth();

    resolve(InvoiceConfirmer::class)->confirm(confirmerImport(), confirmerDecision('item', ['itemId' => $this->electricity->id, 'closeAgain' => true, 'reopen' => true]), $this->sam);

    expect($month->refresh()->status)->toBe(MonthStatus::Open);
});

it('creates a new item with a version from the month', function (): void {
    $month = confirmerMonth('2026-11-01');
    $dec = confirmerMonth();
    $group = CostGroup::factory()->for($this->household)->create(['name' => 'Övrigt', 'default_split_rule' => SplitRule::Equal]);
    $import = confirmerImport(['supplier' => 'Sopor & Co AB', 'total' => '450,00']);

    $result = resolve(InvoiceConfirmer::class)->confirm($import, confirmerDecision('new_item', [
        'month' => CarbonImmutable::parse('2026-11-01'),
        'amount' => Money::of(45000, 'SEK'),
        'name' => 'Sophämtning',
        'costGroupId' => $group->id,
        'splitRule' => SplitRule::Equal,
    ]), $this->sam);

    $item = CostItem::query()->where('name', 'Sophämtning')->sole();
    $version = $item->versions()->sole();
    $line = CostMonthLine::query()->where('cost_month_id', $month->id)->where('cost_item_id', $item->id)->sole();

    expect($item->household_id)->toBe($this->household->id)
        ->and($item->cost_group_id)->toBe($group->id)
        ->and($item->currency)->toBe('SEK')
        ->and($item->utility_kind)->toBeNull()
        ->and($version->amount_minor)->toBe(45000)
        ->and($version->valid_from->toDateString())->toBe('2026-11-01')
        ->and($version->split_rule)->toBe(SplitRule::Equal)
        ->and($line->source)->toBe(LineSource::Rule)
        ->and($line->planned_minor)->toBe(45000)
        ->and($line->actual_minor)->toBe(45000)
        ->and($line->invoice_import_id)->toBe($import->id)
        ->and($result->line->itemId)->toBe($item->id)
        // The new cost is a rule like any other: the later open month plans it too, at its first amount, with no invoice.
        ->and(CostMonthLine::query()->where('cost_month_id', $dec->id)->where('cost_item_id', $item->id)->sole()->actual_minor)->toBeNull()
        // And the supplier is remembered against it.
        ->and(SupplierMatch::query()->sole()->cost_item_id)->toBe($item->id);
});

it('refuses a new item whose name or group is not available', function (): void {
    confirmerMonth();
    $foreign = CostGroup::factory()->for(Household::factory()->create())->create();
    $import = confirmerImport();
    $before = confirmerSnapshot();
    $confirm = fn (array $overrides): Closure => fn () => resolve(InvoiceConfirmer::class)->confirm($import, confirmerDecision('new_item', ['name' => 'Ny', 'costGroupId' => $this->group->id, 'splitRule' => SplitRule::Equal, ...$overrides]), $this->sam);

    expect($confirm(['name' => 'Elbolaget']))->toThrow(CannotConfirm::class)
        ->and($confirm(['costGroupId' => $foreign->id]))->toThrow(CannotConfirm::class)
        ->and(confirmerSnapshot())->toBe($before);
});

it('adds a one off line', function (): void {
    $month = confirmerMonth();
    $import = confirmerImport(['supplier' => 'Rörmokaren AB', 'total' => '2 500,00']);

    $result = resolve(InvoiceConfirmer::class)->confirm($import, confirmerDecision('one_off', [
        'amount' => Money::of(250000, 'SEK'),
        'name' => 'Rörmokare',
        'costGroupId' => $this->group->id,
        'splitRule' => SplitRule::IncomeShare,
        'occurredOn' => CarbonImmutable::parse('2026-12-09'),
    ]), $this->sam);

    $line = CostMonthLine::query()->where('cost_month_id', $month->id)->where('item_name', 'Rörmokare')->sole();

    expect($line->source)->toBe(LineSource::Import)
        ->and($line->cost_item_id)->toBeNull()
        ->and($line->group_name)->toBe('El & vatten')
        ->and($line->planned_minor)->toBe(250000)
        ->and($line->actual_minor)->toBe(250000)
        ->and($line->occurred_on->toDateString())->toBe('2026-12-09')
        ->and($line->split_rule)->toBe(SplitRule::IncomeShare)
        ->and($line->note)->toBe('Invoice F-1001')
        ->and($line->invoice_import_id)->toBe($import->id)
        ->and($result->line->source)->toBe(LineSource::Import)
        ->and($import->refresh()->cost_month_line_id)->toBe($line->id)
        // A one-off line has no cost to remember the supplier for.
        ->and(SupplierMatch::query()->count())->toBe(0)
        ->and(CostItem::query()->count())->toBe(2);
});

it('remembers the supplier for next time', function (): void {
    confirmerMonth();
    $first = confirmerImport();

    resolve(InvoiceConfirmer::class)->confirm($first, confirmerDecision('line', ['lineId' => confirmerLineOf(CostMonth::query()->sole(), $this->rent)->id]), $this->sam);

    $match = SupplierMatch::query()->sole();

    // The person chose the rent for this supplier, which beats the name match on "Elbolaget".
    expect($match->household_id)->toBe($this->household->id)
        ->and($match->supplier_key)->toBe('elbolaget exempel')
        ->and($match->cost_item_id)->toBe($this->rent->id)
        ->and((new InvoiceMatcher)->suggest($this->household, FakeInvoiceExtractor::invoice())?->id)->toBe($this->rent->id)
        ->and(Audit::query()->where('auditable_type', 'supplier_match')->where('event', 'created')->count())->toBe(1);

    // The next confirmation of the supplier changes it, and one that says no leaves it alone.
    $second = confirmerImport(['invoice_number' => 'F-1002']);
    resolve(InvoiceConfirmer::class)->confirm($second, confirmerDecision('item', ['itemId' => $this->electricity->id]), $this->sam);

    expect(SupplierMatch::query()->sole()->cost_item_id)->toBe($this->electricity->id);

    $third = confirmerImport(['invoice_number' => 'F-1003', 'period_start' => '2026-10-01', 'period_end' => '2026-10-31']);
    resolve(InvoiceConfirmer::class)->confirm($third, confirmerDecision('one_off', ['name' => 'Extra', 'splitRule' => SplitRule::Equal, 'rememberSupplier' => false]), $this->sam);
    $fourth = confirmerImport(['invoice_number' => 'F-1004']);
    $line = CostMonthLine::query()->where('cost_item_id', $this->rent->id)->sole();
    $line->update(['invoice_import_id' => null]);

    resolve(InvoiceConfirmer::class)->confirm($fourth, confirmerDecision('line', ['lineId' => $line->id, 'rememberSupplier' => false]), $this->sam);

    expect(SupplierMatch::query()->sole()->cost_item_id)->toBe($this->electricity->id);
});

it('refuses a duplicate unless allowed', function (): void {
    confirmerMonth();
    $first = confirmerImport();
    resolve(InvoiceConfirmer::class)->confirm($first, confirmerDecision('item', ['itemId' => $this->electricity->id]), $this->sam);
    $again = confirmerImport(['supplier' => 'ELBOLAGET EXEMPEL', 'invoice_number' => 'f-1001']);
    $before = confirmerSnapshot();
    $review = InvoiceReview::for($again);

    try {
        resolve(InvoiceConfirmer::class)->confirm($again, confirmerDecision('one_off', ['name' => 'Again', 'splitRule' => SplitRule::Equal]), $this->sam);
        $this->fail('A duplicate was confirmed.');
    } catch (CannotConfirm $cannotConfirm) {
        expect($cannotConfirm->status)->toBe(409)->and($cannotConfirm->getMessage())->toContain('import '.$first->id);
    }

    expect($review['duplicate_of_import'])->toBe($first->id)
        ->and($review['duplicate_line'])->toBe($first->refresh()->cost_month_line_id)
        ->and(confirmerSnapshot())->toBe($before);

    resolve(InvoiceConfirmer::class)->confirm($again, confirmerDecision('one_off', ['name' => 'Again', 'splitRule' => SplitRule::Equal, 'allowDuplicate' => true]), $this->sam);

    expect($again->refresh()->status)->toBe(InvoiceImportStatus::Confirmed);
});

it('does not take another number, another period or a discarded import for a duplicate', function (): void {
    confirmerMonth();
    $first = confirmerImport();
    resolve(InvoiceConfirmer::class)->confirm($first, confirmerDecision('item', ['itemId' => $this->electricity->id]), $this->sam);

    expect(InvoiceReview::for(confirmerImport(['invoice_number' => 'F-2000']))['duplicate_of_import'])->toBeNull()
        ->and(InvoiceReview::for(confirmerImport(['period_start' => '2026-10-01', 'period_end' => '2026-10-31']))['duplicate_of_import'])->toBeNull()
        ->and(InvoiceReview::for(confirmerImport(['supplier' => 'Another AB']))['duplicate_of_import'])->toBeNull()
        ->and(InvoiceReview::for(confirmerImport(['invoice_number' => null]))['duplicate_of_import'])->toBeNull()
        ->and(InvoiceReview::for(confirmerImport([], Household::factory()->create()))['duplicate_of_import'])->toBeNull();
});

it('refuses a second confirm and a failed or discarded import', function (): void {
    confirmerMonth();
    $import = confirmerImport();
    $decision = confirmerDecision('item', ['itemId' => $this->electricity->id]);
    resolve(InvoiceConfirmer::class)->confirm($import, $decision, $this->sam);
    $before = confirmerSnapshot();

    $refuse = function (InvoiceImport $import) use ($decision): CannotConfirm {
        try {
            resolve(InvoiceConfirmer::class)->confirm($import, $decision, $this->sam);
        } catch (CannotConfirm $cannotConfirm) {
            return $cannotConfirm;
        }

        $this->fail('An import that is not waiting for review was confirmed.');
    };

    $again = $refuse($import);
    $failed = $refuse(InvoiceFixtures::import($this->household, ['status' => InvoiceImportStatus::Failed, 'error' => 'No.']));
    $discarded = $refuse(InvoiceFixtures::import($this->household, ['status' => InvoiceImportStatus::Discarded, 'extracted' => FakeInvoiceExtractor::invoice()->toArray()]));
    $queued = $refuse(InvoiceFixtures::import($this->household));

    expect($again->status)->toBe(409)->and($again->getMessage())->toContain('already been confirmed')
        ->and($failed->status)->toBe(409)
        ->and($discarded->status)->toBe(409)
        ->and($queued->status)->toBe(409)
        ->and(confirmerSnapshot()['cost_month_lines'])->toBe($before['cost_month_lines'])
        ->and(confirmerSnapshot()['supplier_matches'])->toBe($before['supplier_matches'])
        ->and(CostMonthLine::query()->where('invoice_import_id', $import->id)->count())->toBe(1)
        ->and(confirmerLineOf(CostMonth::query()->sole(), $this->electricity)->actual_minor)->toBe(123450);
});

it('is race safe', function (): void {
    confirmerMonth();
    $import = confirmerImport();
    // What a second request holds: the import as it was loaded before the first one committed.
    $stale = InvoiceImport::query()->findOrFail($import->id);
    $decision = confirmerDecision('item', ['itemId' => $this->electricity->id]);
    $locks = [];

    DB::listen(function ($query) use (&$locks): void {
        if (str_contains($query->sql, 'from "invoice_imports"') && str_contains($query->sql, 'for update')) {
            $locks[] = $query->sql;
        }
    });

    resolve(InvoiceConfirmer::class)->confirm($import, $decision, $this->sam);
    $line = confirmerLineOf(CostMonth::query()->sole(), $this->electricity);
    $audits = Audit::query()->count();

    expect(fn () => resolve(InvoiceConfirmer::class)->confirm($stale, confirmerDecision('one_off', ['name' => 'Second', 'splitRule' => SplitRule::Equal]), $this->alex))
        ->toThrow(CannotConfirm::class)
        ->and($locks)->toHaveCount(2)
        ->and(Audit::query()->count())->toBe($audits)
        ->and(CostMonthLine::query()->where('item_name', 'Second')->exists())->toBeFalse()
        ->and($line->refresh()->invoice_import_id)->toBe($import->id)
        ->and(InvoiceImport::query()->findOrFail($import->id)->confirmed_by)->toBe($this->sam->id);
});

it('refuses a line that already has an invoice and a line or item that does not fit', function (): void {
    $month = confirmerMonth();
    $other = confirmerMonth('2026-11-01');
    $line = confirmerLineOf($month, $this->electricity);
    resolve(InvoiceConfirmer::class)->confirm(confirmerImport(), confirmerDecision('line', ['lineId' => $line->id]), $this->sam);
    $foreignMonth = CostMonth::factory()->for(Household::factory()->create())->create(['month' => '2026-12-01', 'payer_id' => $this->sam->id, 'partner_id' => $this->alex->id]);
    $foreignLine = CostMonthLine::factory()->for($foreignMonth, 'month')->create(['actual_minor' => 5]);
    $future = CostItem::factory()->for($this->household)->for($this->group, 'group')->create(['name' => 'Later']);
    CostItemVersion::factory()->for($future, 'item')->create(['amount_minor' => 1000, 'valid_from' => '2027-01-01']);
    $import = confirmerImport(['invoice_number' => 'F-2000']);
    $before = confirmerSnapshot();

    $refuse = function (ConfirmDecision $decision) use ($import) {
        try {
            resolve(InvoiceConfirmer::class)->confirm($import, $decision, $this->sam);
        } catch (CannotConfirm $cannotConfirm) {
            return $cannotConfirm;
        }

        $this->fail('The decision was accepted.');
    };

    $taken = $refuse(confirmerDecision('line', ['lineId' => $line->id]));
    $takenByItem = $refuse(confirmerDecision('item', ['itemId' => $this->electricity->id]));
    $elsewhere = $refuse(confirmerDecision('line', ['lineId' => confirmerLineOf($other, $this->rent)->id]));
    $foreign = $refuse(confirmerDecision('line', ['lineId' => $foreignLine->id]));
    $missing = $refuse(confirmerDecision('line', ['lineId' => 999999]));
    $notInForce = $refuse(confirmerDecision('item', ['itemId' => $future->id]));
    $unknownItem = $refuse(confirmerDecision('item', ['itemId' => 999999]));

    expect($taken->status)->toBe(409)->and($taken->getMessage())->toContain('already has an invoice')
        ->and($takenByItem->status)->toBe(409)
        ->and($elsewhere->status)->toBe(422)->and($elsewhere->errors)->toHaveKey('target.line_id')
        ->and($foreign->errors)->toBe($missing->errors)
        ->and($notInForce->errors)->toHaveKey('target.item_id')
        ->and($unknownItem->errors)->toHaveKey('target.item_id')
        ->and(CostMonthLine::query()->findOrFail($foreignLine->id)->actual_minor)->toBe(5);

    expect(confirmerSnapshot())->toBe($before);
});

it('rounds the deviation half up to one decimal instead of cutting it', function (): void {
    $november = confirmerMonth('2026-11-01');
    $line = confirmerLineOf($november, $this->electricity);
    $review = fn (array $fields): array => InvoiceReview::for(confirmerImport(['period_start' => '2026-12-01', 'period_end' => '2026-12-31', ...$fields]));

    $line->update(['actual_minor' => 300]);
    $up = $review(['total' => '5,00']);
    $down = $review(['total' => '1,00']);
    // 1001 / 2000 is exactly 50.05 %.
    $line->update(['actual_minor' => 2000]);
    $half = $review(['total' => '30,01']);
    $halfDown = $review(['total' => '9,99']);

    expect($up['deviation_percent'])->toBe('66.7')
        ->and($down['deviation_percent'])->toBe('-66.7')
        ->and($half['deviation_percent'])->toBe('50.1')
        ->and($halfDown['deviation_percent'])->toBe('-50.1');
});

it('flags a deviating amount in the review', function (): void {
    $november = confirmerMonth('2026-11-01');
    $line = confirmerLineOf($november, $this->electricity);
    $line->update(['actual_minor' => 100000]);

    // The invoice's month is the period's: November, so the previous month is October, which has no line.
    expect(InvoiceReview::for(confirmerImport())['previous_amount'])->toBeNull();

    $review = fn (array $fields): array => InvoiceReview::for(confirmerImport(['period_start' => '2026-12-01', 'period_end' => '2026-12-31', ...$fields]));

    $more = $review(['total' => '2 500,00']);
    $less = $review(['total' => '400,00']);
    $near = $review(['total' => '1 400,00']);
    $edge = $review(['total' => '1 500,00']);
    $foreign = $review(['total' => '25,00', 'currency' => 'EUR']);

    expect($more['suggested_item_id'])->toBe($this->electricity->id)
        ->and($more['previous_amount']?->minor)->toBe(100000)
        ->and($more['previous_amount']?->currency)->toBe('SEK')
        ->and($more['deviation_percent'])->toBe('150.0')
        ->and($more['month'])->toBe('2026-12')
        ->and($less['deviation_percent'])->toBe('-60.0')
        ->and($near['deviation_percent'])->toBeNull()
        // Exactly 50 % is not more than 50 %.
        ->and($edge['deviation_percent'])->toBeNull()
        // Another currency is not compared: no rate is guessed for a hint.
        ->and($foreign['deviation_percent'])->toBeNull();
});

it('says where the month stands in the review', function (): void {
    $status = fn (array $fields): ?string => InvoiceReview::for(confirmerImport($fields))['month_status'];

    expect($status(['period_start' => '2026-11-01', 'period_end' => '2026-11-30']))->toBe('planned')
        ->and($status(['period_start' => null, 'period_end' => null, 'issue_date' => '2026-12-03']))->toBe('planned')
        ->and($status(['period_start' => null, 'period_end' => null, 'issue_date' => null]))->toBeNull();

    $month = confirmerMonth('2026-11-01');

    expect($status(['period_start' => '2026-11-01', 'period_end' => '2026-11-30']))->toBe('open');

    resolve(MonthCloser::class)->close($month, $this->sam);

    expect($status(['period_start' => '2026-11-01', 'period_end' => '2026-11-30']))->toBe('closed')
        ->and(InvoiceReview::for(confirmerImport(['period_start' => null, 'period_end' => null, 'issue_date' => null, 'supplier' => null]))['suggested_item_id'])->toBeNull();
});

it('converts a foreign currency invoice at the line date', function (): void {
    Http::fake(['api.frankfurter.dev/*' => Http::response('{"amount":1.0,"base":"EUR","date":"2026-12-05","rates":{"SEK":11.5}}')]);
    $month = confirmerMonth();

    $result = resolve(InvoiceConfirmer::class)->confirm(
        confirmerImport(['currency' => 'EUR', 'total' => '100,00']),
        confirmerDecision('item', ['itemId' => $this->electricity->id, 'amount' => Money::of(10000, 'EUR'), 'occurredOn' => CarbonImmutable::parse('2026-12-05')]),
        $this->sam,
    );

    $line = confirmerLineOf($month, $this->electricity);

    // The line is in kronor, so the euros are put on it as kronor at the rate of its day, and the note says what they were.
    expect($line->currency)->toBe('SEK')
        ->and($line->actual_minor)->toBe(115000)
        ->and($line->base_minor)->toBe(115000)
        ->and($line->occurred_on->toDateString())->toBe('2026-12-05')
        ->and($line->note)->toBe('Invoice F-1001 (EUR 100.00)')
        ->and($result->line->actual?->minor)->toBe(115000);

    // A one-off line keeps the invoice's own currency and is converted for the month's total at its day.
    $oneOff = resolve(InvoiceConfirmer::class)->confirm(
        confirmerImport(['currency' => 'EUR', 'total' => '20,00', 'invoice_number' => 'F-2']),
        confirmerDecision('one_off', ['amount' => Money::of(2000, 'EUR'), 'name' => 'Abroad', 'splitRule' => SplitRule::Equal, 'occurredOn' => CarbonImmutable::parse('2026-12-05')]),
        $this->sam,
    );

    expect($oneOff->line->original->currency)->toBe('EUR')
        ->and($oneOff->line->actual?->minor)->toBe(2000)
        ->and($oneOff->line->base?->minor)->toBe(23000)
        ->and($oneOff->line->rate)->toBe('11.50000000');
});

it('writes nothing when the rate is not available', function (): void {
    Http::fake(['api.frankfurter.dev/*' => Http::response('', 500)]);
    $import = confirmerImport(['currency' => 'EUR', 'total' => '100,00']);
    $before = confirmerSnapshot();

    // The month is not opened, so the opening that happens first must roll back with the rest.
    expect(fn () => resolve(InvoiceConfirmer::class)->confirm($import, confirmerDecision('item', ['itemId' => $this->electricity->id, 'amount' => Money::of(10000, 'EUR'), 'month' => CarbonImmutable::parse('2026-11-01')]), $this->sam))
        ->toThrow(RateUnavailable::class)
        ->and(confirmerSnapshot())->toBe($before)
        ->and(CostMonth::query()->count())->toBe(0)
        ->and($import->refresh()->status)->toBe(InvoiceImportStatus::Extracted);
});

it('uses the amount the person corrected', function (): void {
    $month = confirmerMonth();

    resolve(InvoiceConfirmer::class)->confirm(confirmerImport(), confirmerDecision('item', ['itemId' => $this->electricity->id, 'amount' => Money::of(99900, 'SEK')]), $this->sam);

    // What the AI read stays as it read it; the line holds what the person said.
    expect(confirmerLineOf($month, $this->electricity)->actual_minor)->toBe(99900)
        ->and(InvoiceImport::query()->sole()->extractedInvoice()?->total?->minor)->toBe(123450);
});

it('appends to a note that is there and keeps the part from savings', function (): void {
    $month = confirmerMonth();
    $line = confirmerLineOf($month, $this->electricity);
    $line->update(['note' => 'Paid late', 'from_savings_minor' => 5000]);

    resolve(InvoiceConfirmer::class)->confirm(confirmerImport(), confirmerDecision('line', ['lineId' => $line->id]), $this->sam);

    expect($line->refresh()->note)->toBe("Paid late\nInvoice F-1001")
        ->and($line->from_savings_minor)->toBe(5000);
});

it('keeps the note within the limit the line api puts on it, so the next edit still works', function (): void {
    Http::fake(['api.frankfurter.dev/*' => Http::response('{"amount":1.0,"base":"EUR","date":"2026-12-01","rates":{"SEK":11.5}}')]);
    $month = confirmerMonth();
    $line = confirmerLineOf($month, $this->electricity);
    $existing = str_repeat('Paid late. ', 80);
    $line->update(['note' => $existing]);
    $number = str_repeat('Å', 255);

    resolve(InvoiceConfirmer::class)->confirm(confirmerImport(['invoice_number' => $number, 'currency' => 'EUR', 'total' => '100,00']), confirmerDecision('line', ['lineId' => $line->id, 'amount' => Money::of(10000, 'EUR')]), $this->sam);

    $note = (string) $line->refresh()->note;

    // The existing text is kept whole, the invoice number is cut with an ellipsis, and the original amount stays whole.
    expect(mb_strlen($note))->toBeLessThanOrEqual(1000)
        ->and($note)->toStartWith($existing."\nInvoice ÅÅ")
        ->and($note)->toContain('…')
        ->and($note)->toEndWith(' (EUR 100.00)');

    $this->withHeaders(InvoiceFixtures::bearer($this->sam, 'update'))
        ->patchJson('/api/v1/months/2026-12/lines/'.$line->id, ['note' => $note])
        ->assertOk();
});

it('leaves a note that has no room for the invoice as it is, and the line still holds the link', function (): void {
    $month = confirmerMonth();
    $line = confirmerLineOf($month, $this->electricity);
    $existing = str_repeat('x', 997);
    $line->update(['note' => $existing]);

    resolve(InvoiceConfirmer::class)->confirm(confirmerImport(), confirmerDecision('line', ['lineId' => $line->id]), $this->sam);

    expect($line->refresh()->note)->toBe($existing)
        ->and($line->invoice_import_id)->not->toBeNull();
});

it('writes only audited models', function (): void {
    $month = confirmerMonth();
    $before = Audit::query()->count();

    resolve(InvoiceConfirmer::class)->confirm(confirmerImport(), confirmerDecision('item', ['itemId' => $this->electricity->id]), $this->sam);

    $types = Audit::query()->where('id', '>', Audit::query()->orderBy('id')->skip($before)->value('id') - 1)->pluck('auditable_type')->unique()->sort()->values()->all();

    // The line, the supplier it remembered and the import: every household write left its row.
    expect(array_diff($types, ['cost_month_line', 'supplier_match', 'invoice_import']))->toBe([])
        ->and($types)->toContain('cost_month_line')->toContain('invoice_import')
        ->and(Audit::query()->where('auditable_type', 'cost_month_line')->where('auditable_id', confirmerLineOf($month, $this->electricity)->id)->where('event', 'updated')->latest('id')->first()?->new_values)
        ->toMatchArray(['actual_minor' => 123450, 'note' => 'Invoice F-1001']);
});

it('takes the amount and currency from the import it has locked, not from the one the request found', function (): void {
    $month = confirmerMonth();
    $before = null;
    // What the request saw: still queued. By the time the confirmer has the lock the job has read the invoice.
    $flip = function (array $fields) use (&$before): InvoiceImport {
        $stale = InvoiceFixtures::import($this->household);
        DB::table('invoice_imports')->where('id', $stale->id)->update(['status' => 'extracted', 'extracted' => json_encode(FakeInvoiceExtractor::invoice($fields)->toArray())]);
        $before = confirmerSnapshot();

        return $stale;
    };
    $nothing = ['amountMinor' => null, 'currency' => null, 'itemId' => $this->electricity->id];

    // No amount typed and none read: refused, not booked as zero.
    $noTotal = $flip(['total' => null]);

    try {
        resolve(InvoiceConfirmer::class)->confirm($noTotal, confirmerDecision('item', $nothing), $this->sam);
        $this->fail('An invoice with no total was booked.');
    } catch (CannotConfirm $cannotConfirm) {
        expect($cannotConfirm->status)->toBe(422)->and($cannotConfirm->errors)->toHaveKey('amount_minor');
    }

    expect(confirmerSnapshot())->toBe($before);

    // An amount typed with no currency and none read: refused, not booked in kronor.
    $noCurrency = $flip(['total' => null, 'currency' => null]);

    try {
        resolve(InvoiceConfirmer::class)->confirm($noCurrency, confirmerDecision('item', [...$nothing, 'amountMinor' => 5000]), $this->sam);
        $this->fail('An amount without a currency was booked.');
    } catch (CannotConfirm $cannotConfirm) {
        expect($cannotConfirm->errors)->toHaveKey('currency');
    }

    // A credit note's total is a magnitude: it is not taken as an amount.
    $credit = $flip(['document_type' => 'credit_note', 'total' => '-300,00']);

    expect(fn () => resolve(InvoiceConfirmer::class)->confirm($credit, confirmerDecision('item', $nothing), $this->sam))->toThrow(CannotConfirm::class)
        ->and(confirmerSnapshot())->toBe($before);

    // The currency read is the one an amount typed without one is in; no 'SEK' is assumed.
    Http::fake(['api.frankfurter.dev/*' => Http::response('{"amount":1.0,"base":"EUR","date":"2026-12-01","rates":{"SEK":11.5}}')]);
    $euros = $flip(['currency' => 'EUR', 'total' => '100,00']);

    resolve(InvoiceConfirmer::class)->confirm($euros, confirmerDecision('item', [...$nothing, 'amountMinor' => 10000]), $this->sam);

    expect(confirmerLineOf($month, $this->electricity)->actual_minor)->toBe(115000)
        ->and(confirmerLineOf($month, $this->electricity)->note)->toBe('Invoice F-1001 (EUR 100.00)');

    // And with nothing typed at all, the locked total is booked in its own currency.
    $other = confirmerMonth('2026-11-01');
    $plain = $flip(['currency' => 'EUR', 'total' => '20,00', 'invoice_number' => 'F-9']);

    $result = resolve(InvoiceConfirmer::class)->confirm($plain, confirmerDecision('one_off', ['amount' => null, 'name' => 'Abroad', 'splitRule' => SplitRule::Equal, 'month' => CarbonImmutable::parse('2026-11-01')]), $this->sam);

    expect($result->line->original)->toEqual(Money::of(2000, 'EUR'))
        ->and($other->refresh()->lines()->where('item_name', 'Abroad')->sole()->currency)->toBe('EUR');
});

it('refuses a bare confirm of an import that was not read, as a conflict', function (): void {
    confirmerMonth();
    $queued = InvoiceFixtures::import($this->household);
    $before = confirmerSnapshot();

    try {
        resolve(InvoiceConfirmer::class)->confirm($queued, confirmerDecision('item', ['amountMinor' => null, 'currency' => null, 'itemId' => $this->electricity->id]), $this->sam);
        $this->fail('A queued import was confirmed.');
    } catch (CannotConfirm $cannotConfirm) {
        expect($cannotConfirm->status)->toBe(409);
    }

    expect(confirmerSnapshot())->toBe($before);
});

it('deletes the remembered suppliers of a cost through the model, so the deletion is audited', function (): void {
    $item = CostItem::factory()->for($this->household)->for($this->group, 'group')->create(['name' => 'Soptunna']);
    $match = SupplierMatch::factory()->for($this->household)->create(['cost_item_id' => $item->id, 'supplier_key' => 'sopor']);

    $this->withHeaders(InvoiceFixtures::bearer($this->sam, 'delete'))->deleteJson('/api/v1/cost-items/'.$item->id)->assertNoContent();

    $audit = Audit::query()->where('auditable_type', 'supplier_match')->where('auditable_id', $match->id)->where('event', 'deleted')->sole();

    expect(SupplierMatch::query()->count())->toBe(0)
        ->and($audit->channel)->toBe('api')
        ->and($audit->user_id)->toBe($this->sam->id)
        ->and($audit->old_values['supplier_key'])->toBe('sopor');
});

it('keeps the amount of an invoiced line when a utility reading is saved later', function (): void {
    $elec = CostItem::factory()->for($this->household)->for($this->group, 'group')->electricity()->create(['name' => 'Elnät']);
    CostItemVersion::factory()->for($elec, 'item')->create(['split_rule' => SplitRule::Equal, 'valid_from' => '2026-08-01']);
    $month = confirmerMonth();
    $line = confirmerLineOf($month, $elec);
    $import = confirmerImport(['supplier' => 'Elnät AB']);

    resolve(InvoiceConfirmer::class)->confirm($import, confirmerDecision('item', ['itemId' => $elec->id, 'amount' => Money::of(55500, 'SEK')]), $this->sam);

    // A reading for the month arrives afterwards. The invoice stays the line's amount, its link and its note.
    $this->withHeaders(InvoiceFixtures::bearer($this->sam, 'update'))
        ->putJson('/api/v1/cost-items/'.$elec->id.'/readings/2026-12', ['inputs' => ['spot_ore' => '66.79', 'variable_ore' => '7.01', 'markup_ore' => '6.9', 'kwh' => '192.404', 'grid_fee_minor' => 25000]])
        ->assertCreated();

    expect($line->refresh()->actual_minor)->toBe(55500)
        ->and($line->invoice_import_id)->toBe($import->id)
        ->and($line->note)->toBe('Invoice F-1001');
});
