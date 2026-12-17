<?php

declare(strict_types=1);

use App\Audit\Audit;
use App\Costs\CostGroup;
use App\Costs\CostItem;
use App\Costs\CostItemVersion;
use App\Costs\CostMonth;
use App\Costs\CostMonthLine;
use App\Costs\Events\CostRulesChanged;
use App\Costs\LineEditor;
use App\Costs\MonthCloser;
use App\Costs\MonthOpener;
use App\Costs\MonthPlanner;
use App\Costs\MonthStatus;
use App\Costs\SplitRule;
use App\Households\Household;
use App\Households\MemberIncome;
use App\Invoices\InvoiceImport;
use App\Models\User;
use App\Money\Money;
use App\Mortgage\Mortgage;
use App\Mortgage\MortgageActual;
use App\Mortgage\MortgagePart;
use App\Mortgage\MortgagePartTerm;
use App\Mortgage\MortgagePayments;
use App\Mortgage\MortgageScenario;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

beforeEach(function (): void {
    $this->travelTo('2026-12-17 10:00:00');

    $this->household = Household::factory()->create(['name' => 'Home', 'base_currency' => 'SEK', 'partner_rounding_minor' => 10000]);
    $this->sam = User::factory()->inHousehold($this->household)->create(['name' => 'Sam', 'locale' => 'en']);
    $this->alex = User::factory()->inHousehold($this->household)->create(['name' => 'Alex']);
    $this->household->update(['payer_id' => $this->sam->id]);
    MemberIncome::factory()->for($this->sam)->create(['amount' => Money::of(3800000, 'SEK'), 'valid_from' => '2026-08-01']);
    MemberIncome::factory()->for($this->alex)->create(['amount' => Money::of(2100000, 'SEK'), 'valid_from' => '2026-08-01']);

    $this->housing = CostGroup::factory()->for($this->household)->create(['name' => 'Boende']);
    $this->loan = CostItem::factory()->for($this->household)->for($this->housing, 'group')->create(['name' => 'Lån']);
    CostItemVersion::factory()->for($this->loan, 'item')->create(['amount_minor' => 1000000, 'split_rule' => SplitRule::IncomeShare, 'valid_from' => '2026-08-01']);

    $this->mortgage = Mortgage::factory()->for($this->household)->create(['name' => 'Bolånet']);
    $this->part = MortgagePart::factory()->for($this->mortgage, 'mortgage')->create(['name' => 'Bunden', 'opening_month' => '2026-08-01', 'opening_balance_minor' => 230000000, 'sort_order' => 1]);
    $this->term = MortgagePartTerm::factory()->for($this->part, 'part')->create(['valid_from' => '2026-08-01', 'rate' => '3.0500', 'monthly_amortisation_minor' => 400000]);

    $this->otherHousehold = Household::factory()->create(['name' => 'Other', 'base_currency' => 'EUR']);
    $this->stranger = User::factory()->inHousehold($this->otherHousehold)->create(['name' => 'Stranger']);
    $this->foreignMortgage = Mortgage::factory()->for($this->otherHousehold)->create(['name' => 'Secret loan']);
});

/**
 * @return array<string, string>
 */
function loanBearer(User $user, string ...$abilities): array
{
    // The test app is reused between requests; forget the user the last token resolved to.
    resolve('auth')->forgetGuards();

    return ['Authorization' => 'Bearer '.$user->createToken('t', array_values($abilities))->plainTextToken];
}

function loanMonth(string $month): CostMonth
{
    // The test's own household by key: `first()` without an order may return the other household (no payer), depending on
    // where the rows landed in the table, which made this file fail now and then in a parallel run.
    return resolve(MonthOpener::class)->open(Household::query()->findOrFail(test()->household->id), CarbonImmutable::parse($month.'-01'));
}

function loanLine(CostMonth $month, string $name = 'Lån'): CostMonthLine
{
    return CostMonthLine::query()->where('cost_month_id', $month->id)->where('item_name', $name)->firstOrFail();
}

/**
 * Links the loan to the mortgage the way a client does.
 */
function linkLoan(mixed $test, ?int $mortgageId = null): void
{
    $test->withHeaders(loanBearer($test->sam, 'update'))
        ->patchJson('/api/v1/cost-items/'.$test->loan->id, ['mortgage_id' => $mortgageId ?? $test->mortgage->id])
        ->assertOk();
}

function secondPart(mixed $test): MortgagePart
{
    $part = MortgagePart::factory()->for($test->mortgage, 'mortgage')->create(['name' => 'Rörligt', 'opening_month' => '2026-08-01', 'opening_balance_minor' => 100000000, 'sort_order' => 2]);
    MortgagePartTerm::factory()->for($part, 'part')->create(['valid_from' => '2026-08-01', 'rate' => '4.0000', 'monthly_amortisation_minor' => 100000]);

    return $part;
}

it('plans a linked item from the baseline projection', function (): void {
    $august = loanMonth('2026-08');
    $september = loanMonth('2026-09');

    expect(loanLine($august)->planned_minor)->toBe(1000000);

    linkLoan($this);

    // 2 300 000 kr at 3.05 %: 584 583 öre of interest in August and 583 567 in September, 400 000 amortisation each.
    $line = loanLine($august);

    expect($line->planned_minor)->toBe(984583)
        ->and($line->base_minor)->toBe(984583)
        ->and($line->actual_minor)->toBeNull()
        ->and($line->planned_from_mortgage)->toBeTrue()
        ->and($line->split_rule)->toBe(SplitRule::IncomeShare)
        ->and(loanLine($september)->planned_minor)->toBe(983567);

    $this->withHeaders(loanBearer($this->sam, 'read'))->getJson('/api/v1/months/2026-08')
        ->assertOk()
        ->assertJsonPath('data.lines.0.name', 'Lån')
        ->assertJsonPath('data.lines.0.basis', 'mortgage')
        ->assertJsonPath('data.lines.0.planned.minor', 984583)
        ->assertJsonPath('data.totals.total.minor', 984583);

    // The next months are planned the same way, and so are those that are not stored.
    $planned = MonthPlanner::for($this->household)->plan(CarbonImmutable::parse('2026-10-01'));

    expect($planned->lines)->toHaveCount(1)
        ->and($planned->lines[0]->basis)->toBe('mortgage')
        ->and($planned->lines[0]->original->minor)->toBe(982550)
        ->and($planned->lines[0]->base?->minor)->toBe(982550);
});

it('adds up the parts and leaves the item untouched', function (): void {
    secondPart($this);
    linkLoan($this);

    $august = loanMonth('2026-08');

    // 100 000 000 at 4 % is 333 333 öre of interest, and 100 000 amortised on top of the first part's 984 583.
    expect(loanLine($august)->planned_minor)->toBe(984583 + 333333 + 100000)
        ->and(MortgagePayments::plannedFor($this->mortgage, CarbonImmutable::parse('2026-08-01'))?->minor)->toBe(984583 + 333333 + 100000)
        ->and($this->loan->fresh()->versions()->count())->toBe(1);
});

it('falls back to the items versions where the mortgage has nothing', function (): void {
    $this->part->update(['opening_month' => '2026-09-01']);
    $this->term->delete();
    MortgagePartTerm::factory()->for($this->part, 'part')->create(['valid_from' => '2026-09-01', 'rate' => '3.0500', 'monthly_amortisation_minor' => 400000]);

    $august = loanMonth('2026-08');
    $september = loanMonth('2026-09');
    linkLoan($this);

    // Before the first month of the mortgage the item's own version plans the amount.
    expect(loanLine($august)->planned_minor)->toBe(1000000)
        ->and(loanLine($august)->planned_from_mortgage)->toBeFalse()
        ->and(loanLine($september)->planned_minor)->toBe(984583)
        ->and(MortgagePayments::plannedFor($this->mortgage, CarbonImmutable::parse('2026-08-01')))->toBeNull();

    $planned = MonthPlanner::for($this->household)->plan(CarbonImmutable::parse('2026-08-01'));

    expect($planned->lines[0]->basis)->toBe('rule')
        ->and($planned->lines[0]->original->minor)->toBe(1000000);
});

it('falls back again after the payoff', function (): void {
    $small = MortgagePart::factory()->for($this->mortgage, 'mortgage')->create(['name' => 'Liten', 'opening_month' => '2026-08-01', 'opening_balance_minor' => 0]);
    $this->part->update(['opening_balance_minor' => 800000]);
    linkLoan($this);

    // 800 000 öre with 400 000 amortised a month: paid off after two months (2 033 and 1 017 öre of interest).
    $payments = MortgagePayments::forMortgage($this->mortgage->fresh());

    expect($small->opening_balance_minor)->toBe(0)
        ->and($payments->plannedIn(CarbonImmutable::parse('2026-08-01'))?->minor)->toBe(400000 + 2033)
        ->and($payments->plannedIn(CarbonImmutable::parse('2026-09-01'))?->minor)->toBe(400000 + 1017)
        ->and($payments->plannedIn(CarbonImmutable::parse('2026-10-01')))->toBeNull();

    $planned = MonthPlanner::for($this->household)->plan(CarbonImmutable::parse('2026-11-01'));

    expect($planned->lines[0]->basis)->toBe('rule')
        ->and($planned->lines[0]->original->minor)->toBe(1000000);
});

it('refreshes open months when a term changes', function (): void {
    linkLoan($this);
    $august = loanMonth('2026-08');
    $september = loanMonth('2026-09');

    $this->withHeaders(loanBearer($this->sam, 'create'))
        ->postJson('/api/v1/mortgage/parts/'.$this->part->id.'/terms', ['valid_from' => '2026-09-01', 'rate' => '4.0000', 'monthly_amortisation_minor' => 400000])
        ->assertCreated();

    // 229 600 000 at 4 % is 765 333 öre of interest in September; August keeps its own term.
    expect(loanLine($september)->planned_minor)->toBe(765333 + 400000)
        ->and(loanLine($august)->planned_minor)->toBe(984583);

    $this->withHeaders(loanBearer($this->sam, 'delete'))
        ->deleteJson('/api/v1/mortgage/parts/'.$this->part->id.'/terms/'.$this->part->terms()->where('valid_from', '2026-09-01')->firstOrFail()->id)
        ->assertConflict();
});

it('plans the months after a saved actual on the balance it gave', function (): void {
    linkLoan($this);
    $august = loanMonth('2026-08');
    $september = loanMonth('2026-09');

    $this->withHeaders(loanBearer($this->sam, 'update'))
        ->putJson('/api/v1/mortgage/parts/'.$this->part->id.'/actuals/2026-08', ['interest_minor' => 600000, 'amortisation_minor' => 1000000])
        ->assertCreated();

    // 229 000 000 left: 582 042 öre of interest and 400 000 amortised in September, and August is what the bank said.
    expect(loanLine($september)->planned_minor)->toBe(582042 + 400000)
        ->and(loanLine($september)->actual_minor)->toBeNull()
        ->and(loanLine($august)->planned_minor)->toBe(1600000)
        ->and(loanLine($august)->actual_minor)->toBe(1600000);

    // Taking the actual away plans September on the calculated balance again, and August goes back to its calculation: the
    // line took the bank's sum itself, so it gives it back.
    $this->withHeaders(loanBearer($this->sam, 'delete'))->deleteJson('/api/v1/mortgage/parts/'.$this->part->id.'/actuals/2026-08')->assertNoContent();

    expect(loanLine($september)->planned_minor)->toBe(983567)
        ->and(loanLine($august)->actual_minor)->toBeNull()
        ->and(loanLine($august)->planned_minor)->toBe(984583)
        ->and(loanLine($august)->actual_from_mortgage)->toBeFalse();
});

it('sets the open months line actual when every part has an actual', function (): void {
    $second = secondPart($this);
    linkLoan($this);
    $august = loanMonth('2026-08');

    $this->withHeaders(loanBearer($this->sam, 'update'))->putJson('/api/v1/mortgage/parts/'.$this->part->id.'/actuals/2026-08', ['interest_minor' => 590000, 'amortisation_minor' => 400000])->assertCreated();
    $this->withHeaders(loanBearer($this->sam, 'update'))->putJson('/api/v1/mortgage/parts/'.$second->id.'/actuals/2026-08', ['interest_minor' => 340000, 'amortisation_minor' => 100000])->assertCreated();

    $line = loanLine($august);

    expect($line->actual_minor)->toBe(1430000)
        ->and($line->planned_minor)->toBe(1430000)
        ->and($line->base_minor)->toBe(1430000)
        ->and($line->effective()->minor)->toBe(1430000);

    $this->withHeaders(loanBearer($this->sam, 'read'))->getJson('/api/v1/months/2026-08')
        ->assertOk()
        ->assertJsonPath('data.lines.0.actual.minor', 1430000)
        ->assertJsonPath('data.totals.total.minor', 1430000);

    $audit = Audit::query()->where('auditable_type', 'cost_month_line')->where('auditable_id', $line->id)->where('event', 'updated')->latest('id')->firstOrFail();

    expect($audit->new_values)->toMatchArray(['actual_minor' => 1430000])
        ->and($audit->channel)->toBe('api');
});

it('waits for the last part before setting the actual', function (): void {
    $second = secondPart($this);
    linkLoan($this);
    $august = loanMonth('2026-08');

    $this->withHeaders(loanBearer($this->sam, 'update'))->putJson('/api/v1/mortgage/parts/'.$this->part->id.'/actuals/2026-08', ['interest_minor' => 590000, 'amortisation_minor' => 400000])->assertCreated();

    // One part reported, the other not: the line is still the plan (with the reported part's figures in it).
    expect(loanLine($august)->actual_minor)->toBeNull()
        ->and(loanLine($august)->planned_from_mortgage)->toBeTrue();

    $this->withHeaders(loanBearer($this->sam, 'update'))->putJson('/api/v1/mortgage/parts/'.$second->id.'/actuals/2026-08', ['interest_minor' => 340000, 'amortisation_minor' => 100000])->assertCreated();

    expect(loanLine($august)->actual_minor)->toBe(1430000);
});

it('gives a month that opens after the actuals the bank amount at once', function (): void {
    linkLoan($this);

    $this->withHeaders(loanBearer($this->sam, 'update'))->putJson('/api/v1/mortgage/parts/'.$this->part->id.'/actuals/2026-08', ['interest_minor' => 590000, 'amortisation_minor' => 400000])->assertCreated();

    $line = loanLine(loanMonth('2026-08'));

    expect($line->actual_minor)->toBe(990000)
        ->and($line->planned_minor)->toBe(990000);
});

it('never touches a closed month or a line that has an actual', function (): void {
    linkLoan($this);
    $august = loanMonth('2026-08');
    $september = loanMonth('2026-09');
    $october = loanMonth('2026-10');
    $november = loanMonth('2026-11');

    // August closes with its plan, September has an amount someone typed, October has an invoice, November is untouched.
    loanLine($september)->update(['actual_minor' => 970000, 'base_minor' => 970000]);
    $import = InvoiceImport::factory()->for($this->household)->create();
    loanLine($october)->update(['invoice_import_id' => $import->id]);
    resolve(MonthCloser::class)->close($august, $this->sam);
    $closed = loanLine($august)->fresh()->getAttributes();

    $this->withHeaders(loanBearer($this->sam, 'update'))->putJson('/api/v1/mortgage/parts/'.$this->part->id.'/actuals/2026-08', ['interest_minor' => 1, 'amortisation_minor' => 1])->assertCreated();
    $this->withHeaders(loanBearer($this->sam, 'update'))->putJson('/api/v1/mortgage/parts/'.$this->part->id.'/actuals/2026-09', ['interest_minor' => 1, 'amortisation_minor' => 1])->assertCreated();
    $this->withHeaders(loanBearer($this->sam, 'update'))->putJson('/api/v1/mortgage/parts/'.$this->part->id.'/actuals/2026-10', ['interest_minor' => 1, 'amortisation_minor' => 1])->assertCreated();
    $this->withHeaders(loanBearer($this->sam, 'update'))->putJson('/api/v1/mortgage/parts/'.$this->part->id.'/actuals/2026-11', ['interest_minor' => 1, 'amortisation_minor' => 1])->assertCreated();
    $this->withHeaders(loanBearer($this->sam, 'create'))->postJson('/api/v1/mortgage/parts/'.$this->part->id.'/terms', ['valid_from' => '2027-01-01', 'rate' => '1.0000', 'monthly_amortisation_minor' => 1])->assertCreated();

    expect(CostMonth::query()->whereKey($august->id)->firstOrFail()->status)->toBe(MonthStatus::Closed)
        ->and(loanLine($august)->fresh()->getAttributes())->toBe($closed)
        ->and(loanLine($august)->actual_minor)->toBeNull()
        ->and(loanLine($september)->actual_minor)->toBe(970000)
        ->and(loanLine($september)->planned_minor)->toBe(983567)
        // The invoice's line keeps no actual of the bank's; it is planned as the projection says, which is the bank's figure.
        ->and(loanLine($october)->actual_minor)->toBeNull()
        ->and(loanLine($october)->planned_minor)->toBe(2)
        ->and(loanLine($november)->actual_minor)->toBe(2)
        ->and(loanLine($november)->planned_minor)->toBe(2);

    // Replacing an actual of the closed month changes the mortgage's data only.
    $this->withHeaders(loanBearer($this->sam, 'update'))->putJson('/api/v1/mortgage/parts/'.$this->part->id.'/actuals/2026-08', ['interest_minor' => 5, 'amortisation_minor' => 5])->assertOk();

    expect(loanLine($august)->fresh()->getAttributes())->toBe($closed)
        ->and(MortgageActual::query()->where('month', '2026-08-01')->firstOrFail()->interest_minor)->toBe(5);
});

it('leaves a line alone whose savings are above the bank amount', function (): void {
    linkLoan($this);
    $august = loanMonth('2026-08');
    loanLine($august)->update(['from_savings_minor' => 900000]);

    $this->withHeaders(loanBearer($this->sam, 'update'))->putJson('/api/v1/mortgage/parts/'.$this->part->id.'/actuals/2026-08', ['interest_minor' => 1, 'amortisation_minor' => 1])->assertCreated();

    expect(loanLine($august)->actual_minor)->toBeNull()
        ->and(MortgageActual::query()->count())->toBe(1);
});

it('restores the items versions when unlinked', function (): void {
    linkLoan($this);
    $august = loanMonth('2026-08');
    $september = loanMonth('2026-09');
    $october = loanMonth('2026-10');
    loanLine($october)->update(['actual_minor' => 960000, 'base_minor' => 960000]);

    $this->withHeaders(loanBearer($this->sam, 'update'))->patchJson('/api/v1/cost-items/'.$this->loan->id, ['mortgage_id' => null])
        ->assertOk()
        ->assertJsonPath('data.mortgage_id', null);

    expect(loanLine($august)->planned_minor)->toBe(1000000)
        ->and(loanLine($august)->planned_from_mortgage)->toBeFalse()
        ->and(loanLine($september)->planned_minor)->toBe(1000000)
        ->and(loanLine($october)->actual_minor)->toBe(960000)
        ->and($this->loan->fresh()->mortgage_id)->toBeNull()
        ->and($this->loan->versions()->count())->toBe(1);

    $this->withHeaders(loanBearer($this->sam, 'read'))->getJson('/api/v1/months/2026-08')->assertJsonPath('data.lines.0.basis', 'rule');

    $planned = MonthPlanner::for($this->household)->plan(CarbonImmutable::parse('2026-11-01'));

    expect($planned->lines[0]->original->minor)->toBe(1000000)
        ->and($planned->lines[0]->basis)->toBe('rule');
});

it('announces a change of the link from the first month of the mortgage', function (): void {
    $this->part->update(['opening_month' => '2026-05-01']);
    Event::fake([CostRulesChanged::class]);

    linkLoan($this);
    $this->withHeaders(loanBearer($this->sam, 'update'))->patchJson('/api/v1/cost-items/'.$this->loan->id, ['mortgage_id' => null])->assertOk();
    // A change that is not the link announces nothing.
    $this->withHeaders(loanBearer($this->sam, 'update'))->patchJson('/api/v1/cost-items/'.$this->loan->id, ['mortgage_id' => null, 'name' => 'Bolån'])->assertOk();

    Event::assertDispatchedTimes(CostRulesChanged::class, 2);
    Event::assertDispatched(fn (CostRulesChanged $event): bool => $event->fromMonth->toDateString() === '2026-05-01');
});

it('rejects linking a utility or a foreign currency item', function (): void {
    $electricity = CostItem::factory()->for($this->household)->for($this->housing, 'group')->electricity()->create(['name' => 'El']);
    $euro = CostItem::factory()->for($this->household)->for($this->housing, 'group')->create(['name' => 'Euro loan', 'currency' => 'EUR']);
    $other = CostItem::factory()->for($this->household)->for($this->housing, 'group')->create(['name' => 'Other loan']);
    $patch = fn (CostItem $item, mixed $mortgageId) => $this->withHeaders(loanBearer($this->sam, 'update'))->patchJson('/api/v1/cost-items/'.$item->id, ['mortgage_id' => $mortgageId]);

    $patch($electricity, $this->mortgage->id)->assertUnprocessable()->assertJsonValidationErrors('mortgage_id');
    $patch($euro, $this->mortgage->id)->assertUnprocessable()->assertJsonValidationErrors('mortgage_id');
    // The mortgage of another household, one that does not exist, and what is no id at all.
    $patch($this->loan, $this->foreignMortgage->id)->assertUnprocessable()->assertJsonValidationErrors('mortgage_id');
    $patch($this->loan, 999999999)->assertUnprocessable()->assertJsonValidationErrors('mortgage_id');

    foreach ([0, -1, 5.5, '+5', 'x', true, [1]] as $bad) {
        $patch($this->loan, $bad)->assertUnprocessable()->assertJsonValidationErrors('mortgage_id');
    }

    // One message for one problem: a utility given an id that fails its own rules is told about the id alone.
    $patch($electricity, $this->foreignMortgage->id)->assertUnprocessable()->assertJsonCount(1, 'errors.mortgage_id');
    $patch($electricity, 999999999)->assertUnprocessable()->assertJsonCount(1, 'errors.mortgage_id');
    $patch($electricity, $this->mortgage->id)->assertUnprocessable()->assertJsonPath('errors.mortgage_id', ['A utility cannot be the loan line: its amount follows readings.']);

    // The mortgage has one Loan line: a second item would count the payment twice.
    $patch($this->loan, $this->mortgage->id)->assertOk();
    $patch($other, $this->mortgage->id)->assertUnprocessable()->assertJsonValidationErrors('mortgage_id');
    // The item that has it may be sent it again.
    $patch($this->loan, $this->mortgage->id)->assertOk();

    expect($electricity->fresh()->mortgage_id)->toBeNull()
        ->and($euro->fresh()->mortgage_id)->toBeNull()
        ->and($other->fresh()->mortgage_id)->toBeNull()
        ->and($this->loan->fresh()->mortgage_id)->toBe($this->mortgage->id);
});

it('keeps the mortgage when the linked item is deleted', function (): void {
    linkLoan($this);
    $this->loan->versions()->delete();

    $this->withHeaders(loanBearer($this->sam, 'delete'))->deleteJson('/api/v1/cost-items/'.$this->loan->id)->assertNoContent();

    expect(Mortgage::query()->whereKey($this->mortgage->id)->exists())->toBeTrue()
        ->and($this->mortgage->parts()->count())->toBe(1);
});

it('never touches another households items', function (): void {
    $strangerGroup = CostGroup::factory()->for($this->otherHousehold)->create(['name' => 'Boende']);
    $strangerItem = CostItem::factory()->for($this->otherHousehold)->for($strangerGroup, 'group')->create(['name' => 'Lån']);

    $this->withHeaders(loanBearer($this->sam, 'update'))->patchJson('/api/v1/cost-items/'.$strangerItem->id, ['mortgage_id' => $this->mortgage->id])->assertNotFound();
    $this->withHeaders(loanBearer($this->stranger, 'update'))->patchJson('/api/v1/cost-items/'.$strangerItem->id, ['mortgage_id' => $this->mortgage->id])->assertUnprocessable();

    expect($strangerItem->fresh()->mortgage_id)->toBeNull();
});

it('computes the mortgage payments once however many months are planned', function (): void {
    linkLoan($this);

    DB::enableQueryLog();
    $planner = MonthPlanner::for($this->household);
    $afterLoad = count(DB::getQueryLog());
    $actualsLoaded = collect(DB::getQueryLog())->filter(fn (array $query): bool => str_contains($query['query'], 'from "mortgage_actuals"'))->count();

    foreach (range(0, 35) as $offset) {
        $planner->plan(CarbonImmutable::parse('2026-08-01')->addMonthsNoOverflow($offset));
    }

    expect(count(DB::getQueryLog()))->toBe($afterLoad)
        ->and($actualsLoaded)->toBe(1);
    DB::disableQueryLog();
});

it('computes the mortgage payments once for all the open months it refreshes', function (): void {
    linkLoan($this);
    loanMonth('2026-08');
    loanMonth('2026-09');
    loanMonth('2026-10');
    loanMonth('2026-11');

    DB::enableQueryLog();
    MortgagePartTerm::factory()->for($this->part, 'part')->create(['valid_from' => '2026-09-01', 'rate' => '2.0000', 'monthly_amortisation_minor' => 400000]);
    $loaded = collect(DB::getQueryLog())->filter(fn (array $query): bool => str_contains($query['query'], 'from "mortgage_actuals"'))->count();
    DB::disableQueryLog();

    expect($loaded)->toBe(1)
        ->and(loanLine(CostMonth::query()->where('month', '2026-11-01')->firstOrFail())->planned_minor)->toBeLessThan(984583);
});

it('does not read the mortgage for a household with no linked item', function (): void {
    DB::enableQueryLog();
    MonthPlanner::for($this->household);
    $loaded = collect(DB::getQueryLog())->filter(fn (array $query): bool => str_contains($query['query'], 'mortgage'))->count();
    DB::disableQueryLog();

    expect($loaded)->toBe(0);
});

it('takes the lock of the household before it deletes a rule, and checks again under it', function (): void {
    // A term that starts after every stored month can go; the check and the delete are one locked transaction.
    $later = MortgagePartTerm::factory()->for($this->part, 'part')->create(['valid_from' => '2027-03-01', 'rate' => '2.0000', 'monthly_amortisation_minor' => 1]);
    $version = CostItemVersion::factory()->for($this->loan, 'item')->create(['amount_minor' => 1100000, 'valid_from' => '2027-03-01']);
    $queries = [];
    DB::listen(function ($query) use (&$queries): void {
        $queries[] = $query->sql;
    });

    $this->withHeaders(loanBearer($this->sam, 'delete'))->deleteJson('/api/v1/mortgage/parts/'.$this->part->id.'/terms/'.$later->id)->assertNoContent();
    $this->withHeaders(loanBearer($this->sam, 'delete'))->deleteJson('/api/v1/cost-items/'.$this->loan->id.'/versions/'.$version->id)->assertNoContent();

    $locks = collect($queries)->filter(fn (string $sql): bool => str_contains($sql, 'from "households"') && str_contains($sql, 'for update'));

    expect($locks)->toHaveCount(2);
});

it('refuses to delete a rule a month opened on in the meantime', function (): void {
    $later = MortgagePartTerm::factory()->for($this->part, 'part')->create(['valid_from' => '2026-12-01', 'rate' => '2.0000', 'monthly_amortisation_minor' => 1]);
    $injected = false;

    // A month is stored after the request was routed and before it holds the lock: the check under the lock sees it.
    DB::listen(function ($query) use (&$injected): void {
        if (! $injected && str_contains($query->sql, 'from "households"') && str_contains($query->sql, 'for update')) {
            $injected = true;
            DB::table('cost_months')->insert(['household_id' => $this->household->id, 'month' => '2026-12-01', 'status' => 'open', 'payer_id' => $this->sam->id, 'partner_id' => $this->alex->id, 'opened_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        }
    });

    $this->withHeaders(loanBearer($this->sam, 'delete'))->deleteJson('/api/v1/mortgage/parts/'.$this->part->id.'/terms/'.$later->id)->assertConflict();

    expect($injected)->toBeTrue()
        ->and(MortgagePartTerm::query()->whereKey($later->id)->exists())->toBeTrue();
});

it('refuses to delete a cost version a month opened on in the meantime', function (): void {
    $version = CostItemVersion::factory()->for($this->loan, 'item')->create(['amount_minor' => 1100000, 'valid_from' => '2026-12-01']);
    $injected = false;

    DB::listen(function ($query) use (&$injected): void {
        if (! $injected && str_contains($query->sql, 'from "households"') && str_contains($query->sql, 'for update')) {
            $injected = true;
            DB::table('cost_months')->insert(['household_id' => $this->household->id, 'month' => '2026-12-01', 'status' => 'open', 'payer_id' => $this->sam->id, 'partner_id' => $this->alex->id, 'opened_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        }
    });

    $this->withHeaders(loanBearer($this->sam, 'delete'))->deleteJson('/api/v1/cost-items/'.$this->loan->id.'/versions/'.$version->id)->assertConflict();

    expect($injected)->toBeTrue()
        ->and(CostItemVersion::query()->whereKey($version->id)->exists())->toBeTrue();
});

it('opens a month on the rules as they stand under the lock', function (): void {
    linkLoan($this);
    $later = MortgagePartTerm::factory()->for($this->part, 'part')->create(['valid_from' => '2026-12-01', 'rate' => '9.0000', 'monthly_amortisation_minor' => 400000]);
    $deleted = false;

    // Another request deletes the term after the month's lines were worked out and before the month is saved: the opener
    // takes the household's lock, looks again, and the line rests on the term that is left.
    DB::listen(function ($query) use ($later, &$deleted): void {
        if (! $deleted && str_contains($query->sql, 'from "households"') && str_contains($query->sql, 'for key share')) {
            $deleted = true;
            DB::table('mortgage_part_terms')->where('id', $later->id)->delete();
        }
    });

    $december = loanMonth('2026-12');
    $expected = MortgagePayments::plannedFor($this->mortgage->fresh(), CarbonImmutable::parse('2026-12-01'));

    expect($deleted)->toBeTrue()
        ->and(loanLine($december)->planned_minor)->toBe($expected?->minor)
        ->and($expected?->minor)->toBeLessThan(990000);
});

function putActual(mixed $test, MortgagePart $part, string $month, int $interest, int $amortisation = 400000)
{
    return $test->withHeaders(loanBearer($test->sam, 'update'))->putJson('/api/v1/mortgage/parts/'.$part->id.'/actuals/'.$month, ['interest_minor' => $interest, 'amortisation_minor' => $amortisation]);
}

it('moves a line the bank figures set when the actual is corrected', function (): void {
    linkLoan($this);
    $august = loanMonth('2026-08');

    putActual($this, $this->part, '2026-08', 590000)->assertCreated();

    expect(loanLine($august)->actual_minor)->toBe(990000)
        ->and(loanLine($august)->actual_from_mortgage)->toBeTrue();

    putActual($this, $this->part, '2026-08', 591000)->assertOk();

    $line = loanLine($august);
    $audit = Audit::query()->where('auditable_type', 'cost_month_line')->where('auditable_id', $line->id)->where('event', 'updated')->latest('id')->firstOrFail();

    expect($line->actual_minor)->toBe(991000)
        ->and($line->planned_minor)->toBe(991000)
        ->and($line->base_minor)->toBe(991000)
        ->and($line->actual_from_mortgage)->toBeTrue()
        ->and($audit->new_values)->toMatchArray(['actual_minor' => 991000])
        ->and($audit->channel)->toBe('api');

    $this->withHeaders(loanBearer($this->sam, 'read'))->getJson('/api/v1/months/2026-08')
        ->assertJsonPath('data.lines.0.actual.minor', 991000)
        ->assertJsonPath('data.lines.0.actual_from_mortgage', true)
        ->assertJsonPath('data.totals.total.minor', 991000);
});

it('shows on the month line whether its actual is the bank figures, and only then', function (): void {
    linkLoan($this);
    $august = loanMonth('2026-08');
    $read = fn (string $month) => $this->withHeaders(loanBearer($this->sam, 'read'))->getJson('/api/v1/months/'.$month)->assertOk();

    // Planned from the mortgage but with no bank figure yet, and a month that is only planned: not marked.
    $read('2026-08')->assertJsonPath('data.lines.0.actual_from_mortgage', false);
    $read('2026-10')->assertJsonPath('data.lines.0.actual_from_mortgage', false);

    putActual($this, $this->part, '2026-08', 590000)->assertCreated();
    $read('2026-08')->assertJsonPath('data.lines.0.actual_from_mortgage', true);

    // A person's own amount takes the mark away.
    $this->withHeaders(loanBearer($this->sam, 'update'))->patchJson('/api/v1/months/2026-08/lines/'.loanLine($august)->id, ['actual_minor' => 990000])->assertOk();
    $read('2026-08')->assertJsonPath('data.lines.0.actual_from_mortgage', false);
});

it('gives the line back to the calculation when the actual is deleted', function (): void {
    $second = secondPart($this);
    linkLoan($this);
    $august = loanMonth('2026-08');
    putActual($this, $this->part, '2026-08', 590000)->assertCreated();
    putActual($this, $second, '2026-08', 340000, 100000)->assertCreated();

    expect(loanLine($august)->actual_minor)->toBe(1430000);

    // One part no longer has an actual: not every part has reported, so the line is the calculation again.
    $this->withHeaders(loanBearer($this->sam, 'delete'))->deleteJson('/api/v1/mortgage/parts/'.$second->id.'/actuals/2026-08')->assertNoContent();

    $line = loanLine($august);

    // The first part's bank figures are still in the calculation.
    expect($line->actual_minor)->toBeNull()
        ->and($line->actual_from_mortgage)->toBeFalse()
        ->and($line->planned_minor)->toBe(990000 + 333333 + 100000)
        ->and($line->base_minor)->toBe(990000 + 333333 + 100000);
});

it('never overwrites an amount a person typed, even one equal to the bank sum', function (): void {
    linkLoan($this);
    $august = loanMonth('2026-08');
    $this->withHeaders(loanBearer($this->sam, 'update'))->patchJson('/api/v1/months/2026-08/lines/'.loanLine($august)->id, ['actual_minor' => 990000])->assertOk();

    putActual($this, $this->part, '2026-08', 590000)->assertCreated();

    expect(loanLine($august)->actual_minor)->toBe(990000)
        ->and(loanLine($august)->actual_from_mortgage)->toBeFalse();

    putActual($this, $this->part, '2026-08', 595000)->assertOk();
    $this->withHeaders(loanBearer($this->sam, 'delete'))->deleteJson('/api/v1/mortgage/parts/'.$this->part->id.'/actuals/2026-08')->assertNoContent();

    expect(loanLine($august)->actual_minor)->toBe(990000)
        ->and(loanLine($august)->actual_from_mortgage)->toBeFalse();
});

it('lets a person edit take a line from the bank figures for good', function (): void {
    linkLoan($this);
    $august = loanMonth('2026-08');
    putActual($this, $this->part, '2026-08', 590000)->assertCreated();

    expect(loanLine($august)->actual_from_mortgage)->toBeTrue();

    // Typing the very same amount is still the person's own.
    $this->withHeaders(loanBearer($this->sam, 'update'))->patchJson('/api/v1/months/2026-08/lines/'.loanLine($august)->id, ['actual_minor' => 990000])->assertOk();

    expect(loanLine($august)->actual_from_mortgage)->toBeFalse();

    putActual($this, $this->part, '2026-08', 600000)->assertOk();

    expect(loanLine($august)->actual_minor)->toBe(990000);

    // Clearing the amount is a person's edit too: the line goes back to its plan and stays out of the bank's hands until the
    // next saved actual (which every active part has reported, so it takes the line again).
    $this->withHeaders(loanBearer($this->sam, 'update'))->patchJson('/api/v1/months/2026-08/lines/'.loanLine($august)->id, ['actual_minor' => null])->assertOk();

    expect(loanLine($august)->actual_from_mortgage)->toBeFalse();
});

it('never moves a line the bank figures set once its month is closed', function (): void {
    linkLoan($this);
    $august = loanMonth('2026-08');
    putActual($this, $this->part, '2026-08', 590000)->assertCreated();
    resolve(MonthCloser::class)->close($august, $this->sam);
    $closed = loanLine($august)->fresh()->getAttributes();

    putActual($this, $this->part, '2026-08', 595000)->assertOk();
    $this->withHeaders(loanBearer($this->sam, 'delete'))->deleteJson('/api/v1/mortgage/parts/'.$this->part->id.'/actuals/2026-08')->assertNoContent();

    expect(loanLine($august)->fresh()->getAttributes())->toBe($closed)
        ->and(loanLine($august)->actual_minor)->toBe(990000)
        ->and(loanLine($august)->actual_from_mortgage)->toBeTrue();
});

it('clears the mark when an invoice or a utility reading sets the actual', function (): void {
    linkLoan($this);
    $august = loanMonth('2026-08');
    putActual($this, $this->part, '2026-08', 590000)->assertCreated();
    $line = loanLine($august);

    // An invoice is confirmed through the line editor with an actual and the invoice.
    $import = InvoiceImport::factory()->for($this->household)->create();
    resolve(LineEditor::class)->update($line, ['actual_minor' => 970000, 'invoice_import_id' => $import->id]);

    expect(loanLine($august)->actual_from_mortgage)->toBeFalse()
        ->and(loanLine($august)->actual_minor)->toBe(970000);

    putActual($this, $this->part, '2026-08', 600000)->assertOk();

    expect(loanLine($august)->actual_minor)->toBe(970000);

    // A reading reaches its line by the listener, which writes the model directly.
    $electricity = CostItem::factory()->for($this->household)->for($this->housing, 'group')->electricity()->create(['name' => 'El']);
    CostItemVersion::factory()->for($electricity, 'item')->create(['amount_minor' => null, 'valid_from' => '2026-08-01']);
    $september = loanMonth('2026-09');
    $power = loanLine($september, 'El');
    DB::table('cost_month_lines')->where('id', $power->id)->update(['actual_from_mortgage' => true]);

    $this->withHeaders(loanBearer($this->sam, 'update'))
        ->putJson('/api/v1/cost-items/'.$electricity->id.'/readings/2026-09', ['inputs' => ['spot_ore' => '66.79', 'variable_ore' => '7.01', 'markup_ore' => '6.9', 'kwh' => '192.404', 'grid_fee_minor' => 25000]])
        ->assertCreated();

    expect(loanLine($september, 'El')->actual_minor)->not->toBeNull()
        ->and(loanLine($september, 'El')->actual_from_mortgage)->toBeFalse();
});

it('clears the mark on any write of the actual that does not come from the mortgage', function (): void {
    linkLoan($this);
    $august = loanMonth('2026-08');
    putActual($this, $this->part, '2026-08', 590000)->assertCreated();
    $line = loanLine($august);

    $line->update(['actual_minor' => 5]);

    expect($line->fresh()->actual_from_mortgage)->toBeFalse();
});

it('takes a line from the plan to the bank figures when the item is linked after every part has reported', function (): void {
    $august = loanMonth('2026-08');
    putActual($this, $this->part, '2026-08', 590000)->assertCreated();

    expect(loanLine($august)->actual_minor)->toBeNull();

    linkLoan($this);

    $line = loanLine($august);

    expect($line->planned_minor)->toBe(990000)
        ->and($line->actual_minor)->toBe(990000)
        ->and($line->actual_from_mortgage)->toBeTrue()
        ->and($line->planned_from_mortgage)->toBeTrue();
});

it('plans the open months again when the baseline scenarios assumptions change', function (): void {
    linkLoan($this);
    $august = loanMonth('2026-08');
    $september = loanMonth('2026-09');
    $baseline = $this->mortgage->baseline();
    $update = fn (MortgageScenario $scenario, array $assumptions) => $this->withHeaders(loanBearer($this->sam, 'update'))
        ->patchJson('/api/v1/mortgage/scenarios/'.$scenario->id, ['assumptions' => $assumptions]);

    $update($baseline, [['type' => 'rate_change', 'from_month' => '2026-09-01', 'rate' => '4.0000']])->assertOk();

    // 229 600 000 at 4 % is 765 333 öre of interest in September; August is before the change.
    expect(loanLine($september)->planned_minor)->toBe(765333 + 400000)
        ->and(loanLine($august)->planned_minor)->toBe(984583);

    // Taking the assumption away plans September on the term again: the old assumption's month is where the refresh starts.
    $update($baseline, [])->assertOk();

    expect(loanLine($september)->planned_minor)->toBe(983567);
});

it('announces a baseline change from the earliest month of the old and new assumptions, and a scenario change not at all', function (): void {
    $baseline = $this->mortgage->baseline();
    $other = MortgageScenario::factory()->for($this->mortgage, 'mortgage')->create(['name' => 'What if']);
    $update = fn (MortgageScenario $scenario, array $body) => $this->withHeaders(loanBearer($this->sam, 'update'))->patchJson('/api/v1/mortgage/scenarios/'.$scenario->id, $body);
    $baseline->update(['assumptions' => [['type' => 'rate_change', 'part_id' => null, 'from_month' => '2026-10-01', 'rate' => '4.0000', 'delta' => null]]]);
    Event::fake([CostRulesChanged::class]);

    $update($baseline, ['assumptions' => [['type' => 'lump_sum', 'part_id' => $this->part->id, 'month' => '2026-11-01', 'amount_minor' => 100]]])->assertOk();

    Event::assertDispatchedTimes(CostRulesChanged::class, 1);
    Event::assertDispatched(fn (CostRulesChanged $event): bool => $event->fromMonth->toDateString() === '2026-10-01');

    // A name is no assumption, a valuation changes no payment, and another scenario is nothing the forecast follows.
    $update($baseline, ['name' => 'Base'])->assertOk();
    $update($baseline, ['assumptions' => [['type' => 'lump_sum', 'part_id' => $this->part->id, 'month' => '2026-11-01', 'amount_minor' => 100], ['type' => 'valuation', 'from_month' => '2026-05-01', 'amount_minor' => 5000000000]]])->assertOk();
    $update($other, ['assumptions' => [['type' => 'rate_change', 'from_month' => '2026-02-01', 'rate' => '1']]])->assertOk();

    Event::assertDispatchedTimes(CostRulesChanged::class, 1);
});

it('counts a repeated assumption: a second identical lump sum, and taking it away again, plan the months from its month', function (): void {
    $baseline = $this->mortgage->baseline();
    $lumpSum = ['type' => 'lump_sum', 'part_id' => $this->part->id, 'month' => '2026-11-01', 'amount_minor' => 1000000];
    $rate = ['type' => 'rate_change', 'from_month' => '2026-10-01', 'rate' => '4.0000'];
    $update = fn (array $assumptions) => $this->withHeaders(loanBearer($this->sam, 'update'))->patchJson('/api/v1/mortgage/scenarios/'.$baseline->id, ['assumptions' => $assumptions]);
    $update([$rate, $lumpSum])->assertOk();
    Event::fake([CostRulesChanged::class]);

    // A second lump sum like the first pays as much again, so the months from November plan differently.
    $update([$rate, $lumpSum, $lumpSum])->assertOk();

    Event::assertDispatchedTimes(CostRulesChanged::class, 1);
    Event::assertDispatched(fn (CostRulesChanged $event): bool => $event->fromMonth->toDateString() === '2026-11-01');

    $update([$rate, $lumpSum])->assertOk();

    Event::assertDispatchedTimes(CostRulesChanged::class, 2);

    // The same list in another order is no change.
    $update([$lumpSum, $rate])->assertOk();

    Event::assertDispatchedTimes(CostRulesChanged::class, 2);
});

it('compares only the valid stored assumptions, and a stored one that is not valid any more is no 500', function (): void {
    $baseline = $this->mortgage->baseline();
    $lumpSum = ['type' => 'lump_sum', 'part_id' => $this->part->id, 'month' => '2026-11-01', 'amount_minor' => 1000000];
    DB::table('mortgage_scenarios')->where('id', $baseline->id)->update(['assumptions' => json_encode([['type' => 'nonsense', 'month' => 'never'], $lumpSum])]);
    Event::fake([CostRulesChanged::class]);

    // The garbage entry is dropped, as the projector drops it; the lump sum is the same, so nothing plans again.
    $this->withHeaders(loanBearer($this->sam, 'update'))
        ->patchJson('/api/v1/mortgage/scenarios/'.$baseline->id, ['assumptions' => [$lumpSum]])
        ->assertOk();

    Event::assertNotDispatched(CostRulesChanged::class);
});
