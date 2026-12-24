<?php

declare(strict_types=1);

use App\Costs\CostGroup;
use App\Costs\CostItem;
use App\Costs\CostItemVersion;
use App\Costs\CostMonth;
use App\Costs\CostMonthLine;
use App\Costs\MonthOpener;
use App\Households\Household;
use App\Households\MemberIncome;
use App\Models\User;
use App\Money\Money;
use Carbon\CarbonImmutable;

beforeEach(function (): void {
    $this->travelTo('2026-12-17 10:00:00');

    $this->household = Household::factory()->create(['name' => 'Home', 'transfer_rounding_minor' => 10000]);
    $this->sam = User::factory()->inHousehold($this->household)->create(['name' => 'Sam', 'locale' => 'en']);
    $this->alex = User::factory()->inHousehold($this->household)->create(['name' => 'Alex', 'locale' => 'sv']);
    $this->household->update(['payer_id' => $this->sam->id]);
    MemberIncome::factory()->for($this->sam)->create(['amount' => Money::of(3800000, 'SEK'), 'valid_from' => '2026-08-01']);
    MemberIncome::factory()->for($this->alex)->create(['amount' => Money::of(2100000, 'SEK'), 'valid_from' => '2026-08-01']);

    $this->utilities = CostGroup::factory()->for($this->household)->create(['name' => 'El & vatten']);
    $this->electricity = CostItem::factory()->for($this->household)->for($this->utilities, 'group')->electricity()->create(['name' => 'El']);
    CostItemVersion::factory()->for($this->electricity, 'item')->create(['valid_from' => '2026-08-01']);
    $this->inputs = ['spot_ore' => '66.79', 'variable_ore' => '7.01', 'markup_ore' => '6.9', 'kwh' => '192.404', 'grid_fee_minor' => 25000];
});

/**
 * @return array<string, string>
 */
function flowBearer(User $user, string ...$abilities): array
{
    // The test app is reused between requests; forget the user the last token resolved to.
    resolve('auth')->forgetGuards();

    return ['Authorization' => 'Bearer '.$user->createToken('t', array_values($abilities))->plainTextToken];
}

it('takes the bank mark off a line when a reading sets its actual', function (): void {
    $month = resolve(MonthOpener::class)->open($this->household, CarbonImmutable::parse('2026-12-01'));
    $line = CostMonthLine::query()->where('cost_month_id', $month->id)->sole();
    $line->setActualFromMortgage(1);
    $line->save();

    expect($line->fresh()->actual_from_mortgage)->toBeTrue();

    $this->withHeaders(flowBearer($this->sam, 'update'))
        ->putJson('/api/v1/cost-items/'.$this->electricity->id.'/readings/2026-12', ['inputs' => $this->inputs])
        ->assertSuccessful();

    expect($line->fresh()->actual_from_mortgage)->toBeFalse()
        ->and($line->fresh()->actual_minor)->not->toBe(1);
});

it('puts a saved utility reading into the open months line', function (): void {
    $month = resolve(MonthOpener::class)->open($this->household, CarbonImmutable::parse('2026-12-01'));
    $line = CostMonthLine::query()->where('cost_month_id', $month->id)->sole();

    // Nothing is known yet: no reading, no estimate.
    expect($line->actual_minor)->toBeNull()
        ->and($line->planned_minor)->toBe(0);

    $this->withHeaders(flowBearer($this->sam, 'read'))
        ->getJson('/api/v1/months/2026-12')
        ->assertJsonPath('data.lines.0.basis', 'no_data');

    $this->withHeaders(flowBearer($this->sam, 'update'))
        ->putJson('/api/v1/cost-items/'.$this->electricity->id.'/readings/2026-12', ['inputs' => $this->inputs])
        ->assertCreated()
        ->assertJsonPath('data.total', ['minor' => 44400, 'currency' => 'SEK']);

    expect($line->fresh()?->actual_minor)->toBe(44400)
        ->and($line->fresh()?->base_minor)->toBe(44400);

    $this->withHeaders(flowBearer($this->sam, 'read'))
        ->getJson('/api/v1/months/2026-12')
        ->assertOk()
        ->assertJsonPath('data.lines.0.actual', ['minor' => 44400, 'currency' => 'SEK'])
        ->assertJsonPath('data.lines.0.base', ['minor' => 44400, 'currency' => 'SEK'])
        ->assertJsonPath('data.lines.0.basis', 'rule')
        ->assertJsonPath('data.totals.total', ['minor' => 44400, 'currency' => 'SEK']);

    // A replaced reading replaces the actual.
    $this->withHeaders(flowBearer($this->alex, 'update'))
        ->putJson('/api/v1/cost-items/'.$this->electricity->id.'/readings/2026-12', ['inputs' => [...$this->inputs, 'grid_fee_minor' => 30000]])
        ->assertOk();

    expect($line->fresh()?->actual_minor)->toBe(49400);
});

it('leaves a closed month and other months alone', function (): void {
    $november = CostMonth::factory()->for($this->household)->closed()->create(['month' => '2026-11-01']);
    $closed = CostMonthLine::factory()->for($november, 'month')->forItem($this->electricity)->create(['planned_minor' => 30000, 'base_minor' => 30000]);
    $december = resolve(MonthOpener::class)->open($this->household, CarbonImmutable::parse('2026-12-01'));

    // The guard refuses first, so the closed month keeps its line as it was.
    $this->withHeaders(flowBearer($this->sam, 'update'))
        ->putJson('/api/v1/cost-items/'.$this->electricity->id.'/readings/2026-11', ['inputs' => $this->inputs])
        ->assertConflict();

    // A reading for a month that is not stored changes no stored line.
    $this->withHeaders(flowBearer($this->sam, 'update'))
        ->putJson('/api/v1/cost-items/'.$this->electricity->id.'/readings/2026-10', ['inputs' => $this->inputs])
        ->assertCreated();

    expect($closed->fresh()?->actual_minor)->toBeNull()
        ->and($closed->fresh()?->planned_minor)->toBe(30000)
        ->and(CostMonthLine::query()->where('cost_month_id', $december->id)->sole()->actual_minor)->toBeNull();
});

it('refreshes the estimate of the later open months when a reading is saved', function (): void {
    $before = CostMonth::factory()->for($this->household)->create(['month' => '2026-08-01']);
    $beforeLine = CostMonthLine::factory()->for($before, 'month')->forItem($this->electricity)->create(['planned_minor' => 0, 'base_minor' => 0]);
    $december = resolve(MonthOpener::class)->open($this->household, CarbonImmutable::parse('2026-12-01'));
    $line = CostMonthLine::query()->where('cost_month_id', $december->id)->sole();

    expect($line->planned_minor)->toBe(0);

    // The reading of November is what December estimates from.
    $this->withHeaders(flowBearer($this->sam, 'update'))
        ->putJson('/api/v1/cost-items/'.$this->electricity->id.'/readings/2026-11', ['inputs' => $this->inputs])
        ->assertCreated();

    expect($line->fresh()?->planned_minor)->toBe(44400)
        ->and($line->fresh()?->base_minor)->toBe(44400)
        ->and($line->fresh()?->actual_minor)->toBeNull();

    $this->withHeaders(flowBearer($this->sam, 'read'))
        ->getJson('/api/v1/months/2026-12')
        ->assertOk()
        ->assertJsonPath('data.lines.0.basis', 'estimate')
        ->assertJsonPath('data.lines.0.planned', ['minor' => 44400, 'currency' => 'SEK']);

    // A month before the reading cannot depend on it.
    expect($beforeLine->fresh()?->planned_minor)->toBe(0);
});

it('leaves closed months and lines with an actual alone when it refreshes the later months', function (): void {
    $october = CostMonth::factory()->for($this->household)->closed()->create(['month' => '2026-10-01']);
    $closed = CostMonthLine::factory()->for($october, 'month')->forItem($this->electricity)->create(['planned_minor' => 30000, 'base_minor' => 30000]);
    $november = CostMonth::factory()->for($this->household)->create(['month' => '2026-11-01']);
    $settled = CostMonthLine::factory()->for($november, 'month')->forItem($this->electricity)->create(['planned_minor' => 30000, 'actual_minor' => 55000, 'base_minor' => 55000]);
    $december = resolve(MonthOpener::class)->open($this->household, CarbonImmutable::parse('2026-12-01'));

    $this->withHeaders(flowBearer($this->sam, 'update'))
        ->putJson('/api/v1/cost-items/'.$this->electricity->id.'/readings/2026-09', ['inputs' => $this->inputs])
        ->assertCreated();

    expect($closed->fresh()?->planned_minor)->toBe(30000)
        ->and($closed->fresh()?->actual_minor)->toBeNull()
        ->and($settled->fresh()?->planned_minor)->toBe(30000)
        ->and($settled->fresh()?->actual_minor)->toBe(55000)
        ->and(CostMonthLine::query()->where('cost_month_id', $december->id)->sole()->planned_minor)->toBe(44400);
});
