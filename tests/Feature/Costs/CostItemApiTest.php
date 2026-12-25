<?php

declare(strict_types=1);

use App\Audit\Audit;
use App\Costs\CostGroup;
use App\Costs\CostItem;
use App\Costs\CostMonth;
use App\Costs\CostMonthLine;
use App\Costs\Events\CostRulesChanged;
use App\Households\Household;
use App\Mcp\ToolManifest;
use App\Models\User;
use App\Utilities\UtilityKind;
use Illuminate\Foundation\Http\Middleware\TrimStrings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

beforeEach(function (): void {
    $this->household = Household::factory()->create(['name' => 'Home']);
    $this->sam = User::factory()->inHousehold($this->household)->create(['name' => 'Sam', 'locale' => 'en']);
    $this->alex = User::factory()->inHousehold($this->household)->create(['name' => 'Alex']);
    $this->household->update(['payer_id' => $this->sam->id]);
    $this->housing = CostGroup::factory()->for($this->household)->create(['name' => 'Boende']);
    $this->utilities = CostGroup::factory()->for($this->household)->create(['name' => 'El & vatten']);

    // The first version every new item is made with: `amount_minor` is for a fixed cost only, a utility takes none.
    $this->firstVersion = ['amount_minor' => 1000000, 'valid_from' => '2026-08-01'];

    $this->otherHousehold = Household::factory()->create(['name' => 'Other']);
    $this->stranger = User::factory()->inHousehold($this->otherHousehold)->create(['name' => 'Stranger']);
    $this->foreignGroup = CostGroup::factory()->for($this->otherHousehold)->create(['name' => 'Foreign']);
});

/**
 * @return array<string, string>
 */
function itemBearer(User $user, string ...$abilities): array
{
    // The test app is reused between requests; forget the user the last token resolved to.
    resolve('auth')->forgetGuards();

    return ['Authorization' => 'Bearer '.$user->createToken('t', array_values($abilities))->plainTextToken];
}

it('creates an item in one of the households groups', function (): void {
    $this->withHeaders(itemBearer($this->sam, 'create'))
        ->postJson('/api/v1/cost-items', ['name' => 'Hyra', 'cost_group_id' => $this->housing->id, 'currency' => 'SEK', ...$this->firstVersion])
        ->assertCreated()
        ->assertJsonPath('data.name', 'Hyra')
        ->assertJsonPath('data.cost_group_id', $this->housing->id)
        ->assertJsonPath('data.currency', 'SEK')
        ->assertJsonPath('data.utility_kind', null)
        ->assertJsonPath('data.utility_unit', null)
        ->assertJsonPath('data.last_month', null)
        ->assertJsonPath('data.versions.0.amount.minor', 1000000);

    $item = CostItem::query()->firstOrFail();

    expect($item->household_id)->toBe($this->household->id)
        ->and($item->cost_group_id)->toBe($this->housing->id)
        ->and($item->versions()->count())->toBe(1);

    $this->withHeaders(itemBearer($this->alex, 'read'))
        ->getJson('/api/v1/cost-items')
        ->assertOk()
        ->assertExactJson(['data' => [
            ['id' => $item->id, 'name' => 'Hyra', 'cost_group_id' => $this->housing->id, 'category_id' => null, 'currency' => 'SEK', 'utility_kind' => null, 'utility_unit' => null, 'paid_month_after' => false, 'last_month' => null, 'mortgage_id' => null],
        ]]);

    $this->withHeaders(itemBearer($this->alex, 'read'))
        ->getJson('/api/v1/cost-items/'.$item->id)
        ->assertOk()
        ->assertJsonPath('data.id', $item->id);

    $manifest = resolve(ToolManifest::class);

    foreach (['list', 'show', 'create', 'update', 'delete'] as $verb) {
        expect($manifest->tool('homechecker_cost_items_'.$verb))->not->toBeNull();
    }
});

it('refuses a group of another household, a duplicate name and a currency that is not a code', function (): void {
    CostItem::factory()->for($this->household)->for($this->housing, 'group')->create(['name' => 'Hyra']);
    CostItem::factory()->for($this->otherHousehold)->for($this->foreignGroup, 'group')->create(['name' => 'Bil']);

    $this->withHeaders(itemBearer($this->sam, 'create'))
        ->postJson('/api/v1/cost-items', ['name' => 'Bredband', 'cost_group_id' => $this->foreignGroup->id, 'currency' => 'SEK'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['cost_group_id']);

    $this->withHeaders(itemBearer($this->sam, 'create'))
        ->postJson('/api/v1/cost-items', ['name' => 'Hyra', 'cost_group_id' => $this->housing->id, 'currency' => 'SEK'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['name']);

    $this->withHeaders(itemBearer($this->sam, 'create'))
        ->postJson('/api/v1/cost-items', ['name' => 'Bil', 'cost_group_id' => $this->housing->id, 'currency' => 'sek'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['currency']);

    expect(CostItem::query()->where('household_id', $this->household->id)->count())->toBe(1);
});

it('refuses a code that is no currency for an item', function (): void {
    $this->withHeaders(itemBearer($this->sam, 'create'))
        ->postJson('/api/v1/cost-items', ['name' => 'Bil', 'cost_group_id' => $this->housing->id, 'currency' => 'XYZ', ...$this->firstVersion])
        ->assertUnprocessable()
        ->assertJsonPath('errors.currency.0', 'Unknown currency code.');

    expect(CostItem::query()->where('name', 'Bil')->exists())->toBeFalse();
});

it('answers 422, not 500, to a currency with a trailing newline', function (): void {
    // Laravel trims input before validation; without that the rule itself must still refuse the newline.
    $this->withoutMiddleware(TrimStrings::class);

    $this->withHeaders(itemBearer($this->sam, 'create'))
        ->postJson('/api/v1/cost-items', ['name' => 'Bil', 'cost_group_id' => $this->housing->id, 'currency' => "SEK\n", ...$this->firstVersion])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['currency']);

    expect(CostItem::query()->count())->toBe(0);
});

it('answers 422, not 500, to a first month in the year 0000', function (): void {
    $this->withHeaders(itemBearer($this->sam, 'create'))
        ->postJson('/api/v1/cost-items', ['name' => 'Bil', 'cost_group_id' => $this->housing->id, 'currency' => 'SEK', 'amount_minor' => 1000, 'valid_from' => '0000-01-01'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['valid_from']);

    expect(CostItem::query()->count())->toBe(0);
});

it('answers 422, not 500, to a last month in the year 0000', function (): void {
    $item = CostItem::factory()->for($this->household)->for($this->housing, 'group')->create(['name' => 'Hyra']);

    $this->withHeaders(itemBearer($this->sam, 'update'))
        ->patchJson('/api/v1/cost-items/'.$item->id, ['last_month' => '0000-01-01'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['last_month']);
});

it('answers 409 when an item is inserted by a concurrent request after validation', function (): void {
    CostItem::creating(function (CostItem $item): void {
        DB::table('cost_items')->insert([
            'household_id' => $item->household_id,
            'cost_group_id' => $item->cost_group_id,
            'name' => $item->name,
            'currency' => 'SEK',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    });

    $response = $this->withHeaders(itemBearer($this->sam, 'create'))
        ->postJson('/api/v1/cost-items', ['name' => 'Hyra', 'cost_group_id' => $this->housing->id, 'currency' => 'SEK', ...$this->firstVersion])
        ->assertStatus(409)
        ->assertExactJson(['message' => 'This entry already exists.']);

    expect($response->getContent())->not->toContain('SQLSTATE')->not->toContain('cost_items');
});

it('rejects a metered item without a unit and an electricity item with one', function (): void {
    $this->withHeaders(itemBearer($this->sam, 'create'))
        ->postJson('/api/v1/cost-items', ['name' => 'Vatten', 'cost_group_id' => $this->utilities->id, 'currency' => 'SEK', 'utility_kind' => 'metered'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['utility_unit']);

    $this->withHeaders(itemBearer($this->sam, 'create'))
        ->postJson('/api/v1/cost-items', ['name' => 'El', 'cost_group_id' => $this->utilities->id, 'currency' => 'SEK', 'utility_kind' => 'electricity', 'utility_unit' => 'kWh'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['utility_unit']);

    $this->withHeaders(itemBearer($this->sam, 'create'))
        ->postJson('/api/v1/cost-items', ['name' => 'Hyra', 'cost_group_id' => $this->housing->id, 'currency' => 'SEK', 'utility_unit' => 'm³'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['utility_unit']);

    $this->withHeaders(itemBearer($this->sam, 'create'))
        ->postJson('/api/v1/cost-items', ['name' => 'Gas', 'cost_group_id' => $this->utilities->id, 'currency' => 'SEK', 'utility_kind' => 'gas'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['utility_kind']);

    expect(CostItem::query()->count())->toBe(0);

    $this->withHeaders(itemBearer($this->sam, 'create'))
        ->postJson('/api/v1/cost-items', ['name' => 'Vatten', 'cost_group_id' => $this->utilities->id, 'currency' => 'SEK', 'utility_kind' => 'metered', 'utility_unit' => 'm³', 'valid_from' => '2026-08-01'])
        ->assertCreated()
        ->assertJsonPath('data.utility_kind', 'metered')
        ->assertJsonPath('data.utility_unit', 'm³');

    $this->withHeaders(itemBearer($this->sam, 'create'))
        ->postJson('/api/v1/cost-items', ['name' => 'El', 'cost_group_id' => $this->utilities->id, 'currency' => 'SEK', 'utility_kind' => 'electricity', 'valid_from' => '2026-08-01'])
        ->assertCreated()
        ->assertJsonPath('data.utility_kind', 'electricity')
        ->assertJsonPath('data.utility_unit', null);

    expect(CostItem::query()->where('name', 'Vatten')->firstOrFail()->utility_kind)->toBe(UtilityKind::Metered);
});

it('changes name, group and last month but never currency or utility kind', function (): void {
    Event::fake([CostRulesChanged::class]);
    $item = CostItem::factory()->for($this->household)->for($this->housing, 'group')->create(['name' => 'Hyra', 'currency' => 'SEK']);

    $this->withHeaders(itemBearer($this->alex, 'update'))
        ->patchJson('/api/v1/cost-items/'.$item->id, [
            'name' => 'Lägenhet',
            'cost_group_id' => $this->utilities->id,
            'last_month' => '2027-03-01',
            'currency' => 'EUR',
            'utility_kind' => 'electricity',
            'utility_unit' => 'kWh',
        ])
        ->assertOk()
        ->assertJsonPath('data.name', 'Lägenhet')
        ->assertJsonPath('data.cost_group_id', $this->utilities->id)
        ->assertJsonPath('data.last_month', '2027-03-01')
        ->assertJsonPath('data.currency', 'SEK')
        ->assertJsonPath('data.utility_kind', null);

    $item = $item->fresh();

    expect($item->currency)->toBe('SEK')
        ->and($item->utility_kind)->toBeNull()
        ->and($item->utility_unit)->toBeNull()
        ->and($item->last_month?->toDateString())->toBe('2027-03-01');

    // Only the fields sent change.
    $this->withHeaders(itemBearer($this->alex, 'update'))
        ->patchJson('/api/v1/cost-items/'.$item->id, ['name' => 'Bostad'])
        ->assertOk()
        ->assertJsonPath('data.last_month', '2027-03-01')
        ->assertJsonPath('data.cost_group_id', $this->utilities->id);

    // An explicit null takes the end date away.
    $this->withHeaders(itemBearer($this->alex, 'update'))
        ->patchJson('/api/v1/cost-items/'.$item->id, ['last_month' => null])
        ->assertOk()
        ->assertJsonPath('data.last_month', null);

    expect($item->fresh()->last_month)->toBeNull();
});

it('validates the changes to an item', function (): void {
    $item = CostItem::factory()->for($this->household)->for($this->housing, 'group')->create(['name' => 'Hyra']);
    CostItem::factory()->for($this->household)->for($this->housing, 'group')->create(['name' => 'Bil']);

    $this->withHeaders(itemBearer($this->sam, 'update'))
        ->patchJson('/api/v1/cost-items/'.$item->id, ['last_month' => '2027-03-15'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['last_month']);

    $this->withHeaders(itemBearer($this->sam, 'update'))
        ->patchJson('/api/v1/cost-items/'.$item->id, ['last_month' => 'soon'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['last_month']);

    $this->withHeaders(itemBearer($this->sam, 'update'))
        ->patchJson('/api/v1/cost-items/'.$item->id, ['name' => 'Bil'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['name']);

    $this->withHeaders(itemBearer($this->sam, 'update'))
        ->patchJson('/api/v1/cost-items/'.$item->id, ['cost_group_id' => $this->foreignGroup->id])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['cost_group_id']);

    // Keeping its own name is not a duplicate.
    $this->withHeaders(itemBearer($this->sam, 'update'))
        ->patchJson('/api/v1/cost-items/'.$item->id, ['name' => 'Hyra'])
        ->assertOk();
});

it('announces a changed last month to the rules, from the first month it touches', function (): void {
    Event::fake([CostRulesChanged::class]);
    $item = CostItem::factory()->for($this->household)->for($this->housing, 'group')->create(['name' => 'Hyra']);
    $update = fn (array $body) => $this->withHeaders(itemBearer($this->sam, 'update'))
        ->patchJson('/api/v1/cost-items/'.$item->id, $body)
        ->assertOk();

    $update(['name' => 'Bostad']);
    Event::assertNotDispatched(CostRulesChanged::class);

    // From no end to March 2027: the lines after March go away.
    $update(['last_month' => '2027-03-01']);
    Event::assertDispatched(fn (CostRulesChanged $event): bool => $event->household->is($this->household) && $event->fromMonth->toDateString() === '2027-04-01');

    // From March to January: the months after January are affected.
    $update(['last_month' => '2027-01-01']);
    Event::assertDispatched(fn (CostRulesChanged $event): bool => $event->fromMonth->toDateString() === '2027-02-01');

    // From January to later than March: the months after January again, they were empty and now are not.
    $update(['last_month' => '2027-06-01']);
    Event::assertDispatchedTimes(CostRulesChanged::class, 3);

    // Taking the end away.
    $update(['last_month' => null]);
    Event::assertDispatched(fn (CostRulesChanged $event): bool => $event->fromMonth->toDateString() === '2027-07-01');

    // The same value again changes nothing.
    $update(['last_month' => null]);
    Event::assertDispatchedTimes(CostRulesChanged::class, 4);
});

it('refuses to delete an item that has month lines', function (): void {
    $used = CostItem::factory()->for($this->household)->for($this->housing, 'group')->create(['name' => 'Hyra']);
    $unused = CostItem::factory()->for($this->household)->for($this->housing, 'group')->create(['name' => 'Bil']);
    CostMonthLine::factory()->for(CostMonth::factory()->for($this->household)->create(), 'month')->forItem($used)->create();

    $this->withHeaders(itemBearer($this->sam, 'read'))
        ->deleteJson('/api/v1/cost-items/'.$used->id)
        ->assertForbidden();

    $this->withHeaders(itemBearer($this->sam, 'delete'))
        ->deleteJson('/api/v1/cost-items/'.$used->id)
        ->assertConflict()
        ->assertJsonStructure(['message']);

    $this->withHeaders(itemBearer($this->sam, 'delete'))
        ->deleteJson('/api/v1/cost-items/'.$unused->id)
        ->assertNoContent();

    expect(CostItem::query()->whereKey($used->id)->exists())->toBeTrue()
        ->and(CostItem::query()->whereKey($unused->id)->exists())->toBeFalse();
});

it('does not show another households items', function (): void {
    $mine = CostItem::factory()->for($this->household)->for($this->housing, 'group')->create(['name' => 'Hyra']);
    $foreign = CostItem::factory()->for($this->otherHousehold)->for($this->foreignGroup, 'group')->create(['name' => 'Secret']);

    $response = $this->withHeaders(itemBearer($this->sam, 'read'))
        ->getJson('/api/v1/cost-items')
        ->assertOk();

    expect(collect($response->json('data'))->pluck('id')->all())->toBe([$mine->id])
        ->and($response->getContent())->not->toContain('Secret');

    $this->withHeaders(itemBearer($this->sam, 'read'))->getJson('/api/v1/cost-items/'.$foreign->id)->assertNotFound();
    $this->withHeaders(itemBearer($this->sam, 'update'))->patchJson('/api/v1/cost-items/'.$foreign->id, ['name' => 'Mine now'])->assertNotFound();
    $this->withHeaders(itemBearer($this->sam, 'delete'))->deleteJson('/api/v1/cost-items/'.$foreign->id)->assertNotFound();

    expect($foreign->fresh()->name)->toBe('Secret');
});

it('is audited with the channel', function (): void {
    $this->withHeaders(itemBearer($this->sam, 'create'))
        ->postJson('/api/v1/cost-items', ['name' => 'Hyra', 'cost_group_id' => $this->housing->id, 'currency' => 'SEK', ...$this->firstVersion])
        ->assertCreated();

    $created = Audit::query()->where('auditable_type', 'cost_item')->latest('id')->firstOrFail();

    expect($created->event)->toBe('created')
        ->and($created->channel)->toBe('api')
        ->and($created->household_id)->toBe($this->household->id)
        ->and($created->user_id)->toBe($this->sam->id)
        ->and($created->token_id)->not->toBeNull()
        ->and($created->new_values)->toMatchArray(['name' => 'Hyra', 'cost_group_id' => $this->housing->id, 'currency' => 'SEK']);

    $item = CostItem::query()->firstOrFail();

    $this->withHeaders(itemBearer($this->sam, 'update'))
        ->patchJson('/api/v1/cost-items/'.$item->id, ['last_month' => '2027-03-01'])
        ->assertOk();

    $this->withHeaders(itemBearer($this->sam, 'update'))
        ->patchJson('/api/v1/cost-items/'.$item->id, ['last_month' => '2027-05-01'])
        ->assertOk();

    $updated = Audit::query()->where('auditable_type', 'cost_item')->latest('id')->firstOrFail();

    expect($updated->event)->toBe('updated')
        ->and($updated->old_values)->toBe(['last_month' => '2027-03-01'])
        ->and($updated->new_values)->toBe(['last_month' => '2027-05-01']);

    $first = Audit::query()->where('auditable_type', 'cost_item')->where('event', 'updated')->oldest('id')->firstOrFail();

    expect($first->old_values)->toBe(['last_month' => null])
        ->and($first->new_values)->toBe(['last_month' => '2027-03-01']);
});
