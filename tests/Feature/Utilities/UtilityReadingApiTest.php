<?php

declare(strict_types=1);

use App\Audit\Audit;
use App\Costs\CostGroup;
use App\Costs\CostItem;
use App\Costs\CostMonth;
use App\Households\Household;
use App\Mcp\ToolManifest;
use App\Models\User;
use App\Money\Money;
use App\Utilities\Events\UtilityReadingSaved;
use App\Utilities\UtilityReading;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\Middleware\TrimStrings;
use Illuminate\Support\Facades\Event;

beforeEach(function (): void {
    $this->household = Household::factory()->create(['name' => 'Home']);
    $this->sam = User::factory()->inHousehold($this->household)->create(['name' => 'Sam', 'locale' => 'en']);
    $this->alex = User::factory()->inHousehold($this->household)->create(['name' => 'Alex']);
    $this->household->update(['payer_id' => $this->sam->id]);
    $this->utilities = CostGroup::factory()->for($this->household)->create(['name' => 'El & vatten']);
    $this->electricity = CostItem::factory()->for($this->household)->for($this->utilities, 'group')->electricity()->create(['name' => 'El']);
    $this->water = CostItem::factory()->for($this->household)->for($this->utilities, 'group')->metered()->create(['name' => 'Vatten']);
    $this->rent = CostItem::factory()->for($this->household)->for($this->utilities, 'group')->create(['name' => 'Hyra']);

    $this->otherHousehold = Household::factory()->create(['name' => 'Other']);
    $this->stranger = User::factory()->inHousehold($this->otherHousehold)->create(['name' => 'Stranger']);
    $foreignGroup = CostGroup::factory()->for($this->otherHousehold)->create(['name' => 'Foreign']);
    $this->foreignItem = CostItem::factory()->for($this->otherHousehold)->for($foreignGroup, 'group')->electricity()->create(['name' => 'Secret']);

    $this->electricityInputs = ['spot_ore' => '66.79', 'variable_ore' => '7.01', 'markup_ore' => '6.9', 'kwh' => '192.404', 'grid_fee_minor' => 25000];
    $this->waterInputs = ['unit_price_minor' => 10960, 'quantity' => '12.5'];
});

/**
 * @return array<string, string>
 */
function readingBearer(User $user, string ...$abilities): array
{
    // The test app is reused between requests; forget the user the last token resolved to.
    resolve('auth')->forgetGuards();

    return ['Authorization' => 'Bearer '.$user->createToken('t', array_values($abilities))->plainTextToken];
}

function readingUrl(CostItem $item, string $month): string
{
    return '/api/v1/cost-items/'.$item->id.'/readings/'.$month;
}

it('stores a reading with its computed total and replaces it', function (): void {
    $this->withHeaders(readingBearer($this->sam, 'update'))
        ->putJson(readingUrl($this->electricity, '2026-08'), ['inputs' => $this->electricityInputs])
        ->assertCreated()
        ->assertJsonPath('data.cost_item_id', $this->electricity->id)
        ->assertJsonPath('data.month', '2026-08-01')
        ->assertJsonPath('data.inputs', $this->electricityInputs)
        ->assertJsonPath('data.total', ['minor' => 44400, 'currency' => 'SEK']);

    $reading = UtilityReading::query()->firstOrFail();

    expect($reading->month->toDateString())->toBe('2026-08-01')
        ->and($reading->total_minor)->toBe(44400)
        ->and($reading->currency)->toBe('SEK')
        ->and($reading->inputs)->toBe($this->electricityInputs);

    $replacement = ['spot_ore' => '87.25', 'variable_ore' => '8.58', 'markup_ore' => '6.9', 'kwh' => '323.63', 'grid_fee_minor' => 39800];

    $this->withHeaders(readingBearer($this->alex, 'update'))
        ->putJson(readingUrl($this->electricity, '2026-08'), ['inputs' => $replacement])
        ->assertOk()
        ->assertJsonPath('data.id', $reading->id)
        ->assertJsonPath('data.total.minor', 81400)
        ->assertJsonPath('data.inputs.spot_ore', '87.25');

    expect(UtilityReading::query()->count())->toBe(1)
        ->and($reading->fresh()?->total_minor)->toBe(81400);

    // A metered item multiplies price by quantity, in its own currency.
    $euro = CostItem::factory()->for($this->household)->for($this->utilities, 'group')->metered()->create(['name' => 'Gas', 'currency' => 'EUR']);

    $this->withHeaders(readingBearer($this->sam, 'update'))
        ->putJson(readingUrl($this->water, '2026-08'), ['inputs' => $this->waterInputs])
        ->assertCreated()
        ->assertJsonPath('data.total', ['minor' => 137000, 'currency' => 'SEK']);

    $this->withHeaders(readingBearer($this->sam, 'update'))
        ->putJson(readingUrl($euro, '2026-08'), ['inputs' => ['unit_price_minor' => 100, 'quantity' => '0.5']])
        ->assertCreated()
        ->assertJsonPath('data.total', ['minor' => 50, 'currency' => 'EUR']);

    $this->withHeaders(readingBearer($this->sam, 'read'))
        ->getJson('/api/v1/cost-items/'.$this->electricity->id.'/readings')
        ->assertOk()
        ->assertJsonCount(1, 'data');
});

it('lists the readings of an item with the latest month first', function (): void {
    UtilityReading::factory()->for($this->electricity, 'item')->create(['month' => '2026-06-01']);
    UtilityReading::factory()->for($this->electricity, 'item')->create(['month' => '2026-08-01']);
    UtilityReading::factory()->for($this->electricity, 'item')->create(['month' => '2026-07-01']);
    UtilityReading::factory()->for($this->water, 'item')->create(['month' => '2026-08-01']);

    $response = $this->withHeaders(readingBearer($this->alex, 'read'))
        ->getJson('/api/v1/cost-items/'.$this->electricity->id.'/readings')
        ->assertOk();

    expect(collect($response->json('data'))->pluck('month')->all())->toBe(['2026-08-01', '2026-07-01', '2026-06-01'])
        ->and($response->json('data.0.total'))->toBe(['minor' => 44400, 'currency' => 'SEK'])
        ->and($response->json('data.0.inputs'))->toBe($this->electricityInputs);
});

it('says what the electricity cost before the grid fee and what was paid per kWh', function (): void {
    UtilityReading::factory()->for($this->electricity, 'item')->create(['month' => '2026-08-01']);
    UtilityReading::factory()->for($this->electricity, 'item')->create([
        'month' => '2026-07-01',
        'inputs' => [...$this->electricityInputs, 'kwh' => '0'],
        'total' => Money::of(25000, 'SEK'),
    ]);

    $this->withHeaders(readingBearer($this->sam, 'read'))
        ->getJson('/api/v1/cost-items/'.$this->electricity->id.'/readings')
        ->assertOk()
        ->assertJsonPath('data.0.electricity_total', ['minor' => 19400, 'currency' => 'SEK'])
        ->assertJsonPath('data.0.paid_ore_per_kwh', '230.76')
        // Nothing was used, so there is a grid fee but no price per kWh.
        ->assertJsonPath('data.1.electricity_total', ['minor' => 0, 'currency' => 'SEK'])
        ->assertJsonPath('data.1.paid_ore_per_kwh', null);

    $this->withHeaders(readingBearer($this->sam, 'update'))
        ->putJson(readingUrl($this->water, '2026-08'), ['inputs' => $this->waterInputs])
        ->assertCreated()
        ->assertJsonPath('data.electricity_total', null)
        ->assertJsonPath('data.paid_ore_per_kwh', null);
});

it('keeps the total of a saved reading', function (): void {
    $this->withHeaders(readingBearer($this->sam, 'update'))
        ->putJson(readingUrl($this->electricity, '2026-08'), ['inputs' => $this->electricityInputs])
        ->assertCreated();

    // The stored total is what was computed at save time; reading it back never recomputes it.
    UtilityReading::query()->update(['total_minor' => 1]);

    $this->withHeaders(readingBearer($this->sam, 'read'))
        ->getJson('/api/v1/cost-items/'.$this->electricity->id.'/readings')
        ->assertJsonPath('data.0.total.minor', 1);
});

it('rejects inputs of the wrong kind', function (): void {
    $put = fn (CostItem $item, array $inputs) => $this->withHeaders(readingBearer($this->sam, 'update'))
        ->putJson(readingUrl($item, '2026-08'), ['inputs' => $inputs]);

    $put($this->electricity, $this->waterInputs)
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['inputs.spot_ore', 'inputs.unit_price_minor', 'inputs.quantity']);

    $put($this->water, $this->electricityInputs)
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['inputs.unit_price_minor', 'inputs.quantity', 'inputs.spot_ore']);

    // Extra keys of the other kind are refused even when the right ones are there.
    $put($this->water, [...$this->waterInputs, 'kwh' => '1'])->assertUnprocessable()->assertJsonValidationErrors(['inputs.kwh']);

    $this->withHeaders(readingBearer($this->sam, 'update'))
        ->putJson(readingUrl($this->electricity, '2026-08'), [])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['inputs']);

    expect(UtilityReading::query()->count())->toBe(0);
});

it('answers 422, not 500, to a decimal with a trailing newline', function (): void {
    // Laravel trims input before validation; without that the rule itself must still refuse the newline.
    $this->withoutMiddleware(TrimStrings::class);

    $this->withHeaders(readingBearer($this->sam, 'update'))
        ->putJson(readingUrl($this->electricity, '2026-08'), ['inputs' => [...$this->electricityInputs, 'kwh' => "192.404\n"]])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['inputs.kwh']);

    expect(UtilityReading::query()->count())->toBe(0);
});

it('validates the decimals and amounts of the inputs', function (): void {
    $put = fn (array $inputs) => $this->withHeaders(readingBearer($this->sam, 'update'))
        ->putJson(readingUrl($this->electricity, '2026-08'), ['inputs' => $inputs]);

    $put([...$this->electricityInputs, 'kwh' => 192.404])->assertUnprocessable()->assertJsonValidationErrors(['inputs.kwh']);
    $put([...$this->electricityInputs, 'kwh' => '192.4041'])->assertUnprocessable()->assertJsonValidationErrors(['inputs.kwh']);
    $put([...$this->electricityInputs, 'kwh' => '1234567890'])->assertUnprocessable()->assertJsonValidationErrors(['inputs.kwh']);
    $put([...$this->electricityInputs, 'kwh' => '-1'])->assertUnprocessable()->assertJsonValidationErrors(['inputs.kwh']);
    $put([...$this->electricityInputs, 'kwh' => '1,5'])->assertUnprocessable()->assertJsonValidationErrors(['inputs.kwh']);
    $put([...$this->electricityInputs, 'spot_ore' => '-0.5'])->assertUnprocessable()->assertJsonValidationErrors(['inputs.spot_ore']);
    $put([...$this->electricityInputs, 'markup_ore' => '1e3'])->assertUnprocessable()->assertJsonValidationErrors(['inputs.markup_ore']);
    $put([...$this->electricityInputs, 'grid_fee_minor' => -1])->assertUnprocessable()->assertJsonValidationErrors(['inputs.grid_fee_minor']);
    $put([...$this->electricityInputs, 'grid_fee_minor' => 25.5])->assertUnprocessable()->assertJsonValidationErrors(['inputs.grid_fee_minor']);
    $put([...$this->electricityInputs, 'grid_fee_minor' => PHP_INT_MAX])->assertUnprocessable()->assertJsonValidationErrors(['inputs.grid_fee_minor']);

    $putWater = fn (array $inputs) => $this->withHeaders(readingBearer($this->sam, 'update'))
        ->putJson(readingUrl($this->water, '2026-08'), ['inputs' => $inputs]);

    $putWater([...$this->waterInputs, 'quantity' => '12.5555'])->assertUnprocessable()->assertJsonValidationErrors(['inputs.quantity']);
    $putWater([...$this->waterInputs, 'quantity' => 12.5])->assertUnprocessable()->assertJsonValidationErrors(['inputs.quantity']);
    $putWater([...$this->waterInputs, 'unit_price_minor' => -1])->assertUnprocessable()->assertJsonValidationErrors(['inputs.unit_price_minor']);

    expect(UtilityReading::query()->count())->toBe(0);

    // The edges are fine: zero usage, the longest kWh, three decimals.
    $put([...$this->electricityInputs, 'kwh' => '0'])->assertCreated()->assertJsonPath('data.total.minor', 25000);
    $put([...$this->electricityInputs, 'kwh' => '999999999.999'])->assertOk();
    $putWater([...$this->waterInputs, 'quantity' => '0.001'])->assertCreated()->assertJsonPath('data.total.minor', 11);
});

it('rejects an item that is not a utility', function (): void {
    $this->withHeaders(readingBearer($this->sam, 'update'))
        ->putJson(readingUrl($this->rent, '2026-08'), ['inputs' => $this->electricityInputs])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['inputs'])
        ->assertJsonPath('errors.inputs.0', fn (string $message): bool => str_contains($message, 'not a utility'));

    expect(UtilityReading::query()->count())->toBe(0);
});

it('rejects a future month', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-09-15 12:00:00'));

    $put = fn (string $month) => $this->withHeaders(readingBearer($this->sam, 'update'))
        ->putJson(readingUrl($this->electricity, $month), ['inputs' => $this->electricityInputs]);

    $put('2026-10')->assertUnprocessable()->assertJsonValidationErrors(['month']);
    $put('2027-01')->assertUnprocessable()->assertJsonValidationErrors(['month']);

    expect(UtilityReading::query()->count())->toBe(0);

    // The current month and any earlier one are fine.
    $put('2026-09')->assertCreated();
    $put('2026-08')->assertCreated();
    $put('2019-03')->assertCreated();
});

it('answers 404 to a month that is not a YYYY-MM', function (): void {
    foreach (['2026-13', '2026-00', '2026-8', '2026-08-01', 'august', '26-08', '0000-01', '2026-1e'] as $month) {
        $this->withHeaders(readingBearer($this->sam, 'update'))
            ->putJson(readingUrl($this->electricity, $month), ['inputs' => $this->electricityInputs])
            ->assertNotFound();
    }

    expect(UtilityReading::query()->count())->toBe(0);
});

it('does not show or touch another households readings', function (): void {
    UtilityReading::factory()->for($this->foreignItem, 'item')->totalling(777700)->create();

    $this->withHeaders(readingBearer($this->sam, 'read'))
        ->getJson('/api/v1/cost-items/'.$this->foreignItem->id.'/readings')
        ->assertNotFound();

    $this->withHeaders(readingBearer($this->sam, 'update'))
        ->putJson(readingUrl($this->foreignItem, '2026-08'), ['inputs' => $this->electricityInputs])
        ->assertNotFound();

    $this->withHeaders(readingBearer($this->sam, 'update'))
        ->putJson(readingUrl($this->foreignItem, '2099-01'), [])
        ->assertNotFound();

    expect($this->foreignItem->readings()->count())->toBe(1)
        ->and($this->foreignItem->readings()->firstOrFail()->total_minor)->toBe(777700);
});

it('answers 403 before 404 to a token without the ability', function (): void {
    $this->withHeaders(readingBearer($this->sam, 'read', 'create', 'delete'))
        ->putJson(readingUrl($this->electricity, '2026-08'), ['inputs' => $this->electricityInputs])
        ->assertForbidden();

    $this->withHeaders(readingBearer($this->sam, 'read', 'create', 'delete'))
        ->putJson(readingUrl($this->foreignItem, '2026-08'), [])
        ->assertForbidden();

    $this->withHeaders(readingBearer($this->sam, 'update'))
        ->getJson('/api/v1/cost-items/999999999/readings')
        ->assertForbidden();

    expect(UtilityReading::query()->count())->toBe(0);
});

it('answers 404 to item ids that are not plain digits', function (): void {
    $this->withHeaders(readingBearer($this->sam, 'update'))
        ->putJson('/api/v1/cost-items/1e3/readings/2026-08', ['inputs' => $this->electricityInputs])
        ->assertNotFound();

    $this->withHeaders(readingBearer($this->sam, 'read'))
        ->getJson('/api/v1/cost-items/'.str_repeat('9', 19).'/readings')
        ->assertNotFound();
});

it('is audited', function (): void {
    $this->withHeaders(readingBearer($this->sam, 'update'))
        ->putJson(readingUrl($this->electricity, '2026-08'), ['inputs' => $this->electricityInputs])
        ->assertCreated();

    $created = Audit::query()->where('auditable_type', 'utility_reading')->latest('id')->firstOrFail();

    expect($created->event)->toBe('created')
        ->and($created->channel)->toBe('api')
        ->and($created->household_id)->toBe($this->household->id)
        ->and($created->user_id)->toBe($this->sam->id)
        ->and($created->token_id)->not->toBeNull()
        ->and($created->new_values)->toMatchArray([
            'cost_item_id' => $this->electricity->id,
            'month' => '2026-08-01',
            'total_minor' => 44400,
            'currency' => 'SEK',
        ]);

    $this->withHeaders(readingBearer($this->alex, 'update'))
        ->putJson(readingUrl($this->electricity, '2026-08'), ['inputs' => [...$this->electricityInputs, 'kwh' => '200']])
        ->assertOk();

    $updated = Audit::query()->where('auditable_type', 'utility_reading')->latest('id')->firstOrFail();

    expect($updated->event)->toBe('updated')
        ->and($updated->user_id)->toBe($this->alex->id)
        ->and($updated->old_values)->toHaveKey('total_minor', 44400)
        ->and($updated->new_values)->toHaveKey('total_minor')
        ->and($updated->new_values['total_minor'])->not->toBe(44400)
        // The month did not change, so it is not in the trail of the update.
        ->and($updated->new_values)->not->toHaveKey('month');

    // A refused request leaves no trace.
    $before = Audit::query()->count();

    $this->withHeaders(readingBearer($this->sam, 'update'))
        ->putJson(readingUrl($this->electricity, '2026-08'), ['inputs' => $this->waterInputs])
        ->assertUnprocessable();

    expect(Audit::query()->count())->toBe($before);
});

it('audits the month of a reading as a plain date', function (): void {
    $reading = UtilityReading::factory()->for($this->electricity, 'item')->create(['month' => CarbonImmutable::parse('2026-08-01 00:00:00')]);

    $created = Audit::query()->where('auditable_type', 'utility_reading')->where('auditable_id', $reading->id)->firstOrFail();

    expect($created->new_values['month'])->toBe('2026-08-01');

    $reading->update(['month' => CarbonImmutable::parse('2026-09-01 00:00:00')]);

    $updated = Audit::query()->where('auditable_type', 'utility_reading')->where('auditable_id', $reading->id)->latest('id')->firstOrFail();

    expect($updated->old_values['month'])->toBe('2026-08-01')
        ->and($updated->new_values['month'])->toBe('2026-09-01');

    $reading->delete();

    $deleted = Audit::query()->where('auditable_type', 'utility_reading')->where('auditable_id', $reading->id)->latest('id')->firstOrFail();

    expect($deleted->event)->toBe('deleted')
        ->and($deleted->old_values['month'])->toBe('2026-09-01');
});

it('audits the readings that go with a deleted item', function (): void {
    $reading = UtilityReading::factory()->for($this->electricity, 'item')->create();

    $this->withHeaders(readingBearer($this->sam, 'delete'))
        ->deleteJson('/api/v1/cost-items/'.$this->electricity->id)
        ->assertNoContent();

    $deleted = Audit::query()->where('auditable_type', 'utility_reading')->where('event', 'deleted')->firstOrFail();

    expect($deleted->auditable_id)->toBe($reading->id)
        ->and($deleted->household_id)->toBe($this->household->id)
        ->and(UtilityReading::query()->count())->toBe(0);
});

it('dispatches UtilityReadingSaved', function (): void {
    Event::fake([UtilityReadingSaved::class]);

    $this->withHeaders(readingBearer($this->sam, 'update'))
        ->putJson(readingUrl($this->electricity, '2026-08'), ['inputs' => $this->electricityInputs])
        ->assertCreated();

    Event::assertDispatchedTimes(UtilityReadingSaved::class, 1);
    Event::assertDispatched(fn (UtilityReadingSaved $event): bool => $event->reading->cost_item_id === $this->electricity->id && $event->reading->month->toDateString() === '2026-08-01');

    $this->withHeaders(readingBearer($this->sam, 'update'))
        ->putJson(readingUrl($this->electricity, '2026-08'), ['inputs' => $this->electricityInputs])
        ->assertOk();

    Event::assertDispatchedTimes(UtilityReadingSaved::class, 2);

    // A refused request announces nothing.
    $this->withHeaders(readingBearer($this->sam, 'update'))
        ->putJson(readingUrl($this->rent, '2026-08'), ['inputs' => $this->electricityInputs])
        ->assertUnprocessable();

    Event::assertDispatchedTimes(UtilityReadingSaved::class, 2);
});

it('refuses a reading for a closed month with 409 and accepts one for an open month', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-12-17 12:00:00'));
    $closed = CostMonth::factory()->for($this->household)->closed()->create(['month' => '2026-08-01']);
    CostMonth::factory()->for($this->household)->create(['month' => '2026-09-01']);
    // Another household's closed month is none of this household's business.
    CostMonth::factory()->for($this->otherHousehold)->closed()->create(['month' => '2026-10-01', 'payer_id' => $this->stranger->id, 'partner_id' => $this->stranger->id]);
    Event::fake([UtilityReadingSaved::class]);

    $this->withHeaders(readingBearer($this->sam, 'update'))
        ->putJson(readingUrl($this->electricity, '2026-08'), ['inputs' => $this->electricityInputs])
        ->assertConflict()
        ->assertExactJson(['message' => 'The month 2026-08 is closed. Reopen it before changing it.']);

    $this->withHeaders(readingBearer($this->alex, 'update'))
        ->putJson(readingUrl($this->electricity, '2026-08'), ['inputs' => $this->electricityInputs])
        ->assertConflict()
        ->assertJsonPath('message', 'Månaden 2026-08 är stängd. Öppna den igen innan du ändrar den.');

    expect(UtilityReading::query()->count())->toBe(0);
    Event::assertNotDispatched(UtilityReadingSaved::class);

    $this->withHeaders(readingBearer($this->sam, 'update'))
        ->putJson(readingUrl($this->electricity, '2026-09'), ['inputs' => $this->electricityInputs])
        ->assertCreated();
    $this->withHeaders(readingBearer($this->sam, 'update'))
        ->putJson(readingUrl($this->electricity, '2026-10'), ['inputs' => $this->electricityInputs])
        ->assertCreated();

    // Reopened, the month takes its reading again.
    $closed->update(['status' => 'open', 'closed_at' => null, 'closed_by' => null]);

    $this->withHeaders(readingBearer($this->sam, 'update'))
        ->putJson(readingUrl($this->electricity, '2026-08'), ['inputs' => $this->electricityInputs])
        ->assertCreated();
});

it('has an MCP tool for each reading route', function (): void {
    $manifest = resolve(ToolManifest::class);

    expect($manifest->tool('homechecker_utility_readings_list'))->not->toBeNull()
        ->and($manifest->tool('homechecker_utility_readings_update'))->not->toBeNull();
});
