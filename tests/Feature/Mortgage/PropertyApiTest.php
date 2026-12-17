<?php

declare(strict_types=1);

use App\Audit\Audit;
use App\Households\Household;
use App\Mcp\ToolManifest;
use App\Models\User;
use App\Mortgage\Property;
use App\Mortgage\PropertyValuation;
use App\Mortgage\ValuationKind;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

beforeEach(function (): void {
    $this->household = Household::factory()->create(['name' => 'Home', 'base_currency' => 'SEK']);
    $this->sam = User::factory()->inHousehold($this->household)->create(['name' => 'Sam', 'locale' => 'en']);
    $this->alex = User::factory()->inHousehold($this->household)->create(['name' => 'Alex']);

    $this->otherHousehold = Household::factory()->create(['name' => 'Other', 'base_currency' => 'EUR']);
    $this->stranger = User::factory()->inHousehold($this->otherHousehold)->create(['name' => 'Stranger']);
    $this->foreignProperty = Property::factory()->for($this->otherHousehold)->create(['name' => 'Secret villa']);
    $this->foreignValuation = PropertyValuation::factory()->for($this->foreignProperty, 'property')->create(['amount_minor' => 777700000, 'valued_on' => '2020-01-01']);
});

/**
 * @return array<string, string>
 */
function propertyBearer(User $user, string ...$abilities): array
{
    // The test app is reused between requests; forget the user the last token resolved to.
    resolve('auth')->forgetGuards();

    return ['Authorization' => 'Bearer '.$user->createToken('t', array_values($abilities))->plainTextToken];
}

it('creates, shows and replaces the property', function (): void {
    $this->withHeaders(propertyBearer($this->sam, 'read'))
        ->getJson('/api/v1/property')
        ->assertOk()
        ->assertExactJson(['data' => null]);

    $this->withHeaders(propertyBearer($this->sam, 'update'))
        ->putJson('/api/v1/property', ['name' => 'Villa Solsidan'])
        ->assertCreated()
        ->assertJsonPath('data.name', 'Villa Solsidan');

    $this->withHeaders(propertyBearer($this->alex, 'update'))
        ->putJson('/api/v1/property', ['name' => 'Huset'])
        ->assertOk()
        ->assertJsonPath('data.name', 'Huset');

    $property = $this->household->property()->firstOrFail();

    $this->withHeaders(propertyBearer($this->sam, 'read'))
        ->getJson('/api/v1/property')
        ->assertOk()
        ->assertExactJson(['data' => ['id' => $property->id, 'name' => 'Huset']]);

    expect(Property::query()->where('household_id', $this->household->id)->count())->toBe(1)
        ->and(Property::query()->count())->toBe(2);

    // There is no way to delete the property: one per household, update only.
    $this->withHeaders(propertyBearer($this->sam, 'read', 'create', 'update', 'delete'))
        ->deleteJson('/api/v1/property')
        ->assertStatus(405);
});

it('validates the name of the property', function (): void {
    $put = fn (array $body) => $this->withHeaders(propertyBearer($this->sam, 'update'))->putJson('/api/v1/property', $body);

    $put([])->assertUnprocessable()->assertJsonValidationErrors(['name']);
    $put(['name' => ''])->assertUnprocessable()->assertJsonValidationErrors(['name']);
    $put(['name' => ['a']])->assertUnprocessable()->assertJsonValidationErrors(['name']);
    $put(['name' => str_repeat('x', 256)])->assertUnprocessable()->assertJsonValidationErrors(['name']);

    expect($this->household->property()->exists())->toBeFalse();

    // A NUL byte is removed before anything is stored.
    $put(['name' => "Vil\0la"])->assertCreated()->assertJsonPath('data.name', 'Villa');
});

it('adds valuations and flags which count for amortisation', function (): void {
    $this->withHeaders(propertyBearer($this->sam, 'update'))->putJson('/api/v1/property', ['name' => 'Huset'])->assertCreated();
    $post = fn (array $body) => $this->withHeaders(propertyBearer($this->sam, 'create'))->postJson('/api/v1/property/valuations', $body);

    $post(['valued_on' => '2020-06-15', 'amount_minor' => 350000000, 'kind' => 'purchase', 'note' => 'Köpebrev'])
        ->assertCreated()
        ->assertJsonPath('data.valued_on', '2020-06-15')
        ->assertJsonPath('data.amount.minor', 350000000)
        ->assertJsonPath('data.amount.currency', 'SEK')
        ->assertJsonPath('data.kind', 'purchase')
        ->assertJsonPath('data.counts_for_amortisation', true)
        ->assertJsonPath('data.note', 'Köpebrev');

    // The currency is always the household's base currency, whatever the body says.
    $post(['valued_on' => '2024-03-01', 'amount_minor' => 420000000, 'kind' => 'revaluation', 'currency' => 'USD'])
        ->assertCreated()
        ->assertJsonPath('data.amount.currency', 'SEK')
        ->assertJsonPath('data.counts_for_amortisation', true)
        ->assertJsonPath('data.note', null);

    $post(['valued_on' => '2026-01-10', 'amount_minor' => '450000000', 'kind' => 'estimate'])
        ->assertCreated()
        ->assertJsonPath('data.counts_for_amortisation', false);

    $valuations = PropertyValuation::query()->oldest('valued_on')->get()->filter(fn (PropertyValuation $v): bool => $v->property_id === $this->household->property()->firstOrFail()->id)->values();

    expect($valuations->pluck('currency')->unique()->all())->toBe(['SEK'])
        ->and($valuations[2]->amount_minor)->toBe(450000000)
        ->and($valuations->map(fn (PropertyValuation $v): bool => $v->counts_for_amortisation())->all())->toBe([true, true, false])
        ->and(ValuationKind::Purchase->countsForAmortisation())->toBeTrue()
        ->and(ValuationKind::Estimate->countsForAmortisation())->toBeFalse();

    $response = $this->withHeaders(propertyBearer($this->alex, 'read'))
        ->getJson('/api/v1/property/valuations')
        ->assertOk();

    expect(collect($response->json('data'))->pluck('kind')->all())->toBe(['estimate', 'revaluation', 'purchase'])
        ->and($response->getContent())->not->toContain('777700000');
});

it('lists no valuations before the property exists and refuses to add one', function (): void {
    $this->withHeaders(propertyBearer($this->sam, 'read'))
        ->getJson('/api/v1/property/valuations')
        ->assertOk()
        ->assertExactJson(['data' => []]);

    $this->withHeaders(propertyBearer($this->sam, 'create'))
        ->postJson('/api/v1/property/valuations', ['valued_on' => '2024-03-01', 'amount_minor' => 1000, 'kind' => 'purchase'])
        ->assertStatus(409);

    expect(PropertyValuation::query()->count())->toBe(1);
});

it('refuses a second valuation of the same kind on the same day', function (): void {
    $property = Property::factory()->for($this->household)->create();
    PropertyValuation::factory()->for($property, 'property')->create(['valued_on' => '2024-03-01', 'kind' => ValuationKind::Revaluation]);
    $post = fn (array $body) => $this->withHeaders(propertyBearer($this->sam, 'create'))->postJson('/api/v1/property/valuations', $body);

    $post(['valued_on' => '2024-03-01', 'amount_minor' => 5000, 'kind' => 'revaluation'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['valued_on']);

    // Another kind on the day, or the same kind on another day, is fine.
    $post(['valued_on' => '2024-03-01', 'amount_minor' => 5000, 'kind' => 'estimate'])->assertCreated();
    $post(['valued_on' => '2024-03-02', 'amount_minor' => 5000, 'kind' => 'revaluation'])->assertCreated();

    // The same day and kind in another household is no clash either.
    $this->withHeaders(propertyBearer($this->stranger, 'create'))
        ->postJson('/api/v1/property/valuations', ['valued_on' => '2024-03-01', 'amount_minor' => 5000, 'kind' => 'revaluation'])
        ->assertCreated();

    expect($property->valuations()->count())->toBe(3);
});

it('answers 409, not 500, when a double post wins the unique index', function (): void {
    $property = Property::factory()->for($this->household)->create();

    // Another request slips the same valuation in between the validation and the insert.
    PropertyValuation::creating(function (PropertyValuation $valuation) use ($property): void {
        static $slipped = false;

        if (! $slipped) {
            $slipped = true;
            DB::table('property_valuations')->insert([
                'property_id' => $property->id,
                'valued_on' => '2024-03-01',
                'amount_minor' => 1,
                'currency' => 'SEK',
                'kind' => 'purchase',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    });

    $this->withHeaders(propertyBearer($this->sam, 'create'))
        ->postJson('/api/v1/property/valuations', ['valued_on' => '2024-03-01', 'amount_minor' => 5000, 'kind' => 'purchase'])
        ->assertStatus(409)
        ->assertExactJson(['message' => 'This entry already exists.']);
});

it('validates a valuation', function (): void {
    Property::factory()->for($this->household)->create();
    $post = fn (array $body) => $this->withHeaders(propertyBearer($this->sam, 'create'))->postJson('/api/v1/property/valuations', $body);
    $valid = ['valued_on' => '2024-03-01', 'amount_minor' => 5000, 'kind' => 'revaluation'];

    $post([...$valid, 'valued_on' => '0000-01-01'])->assertUnprocessable()->assertJsonValidationErrors(['valued_on']);
    $post([...$valid, 'valued_on' => '1800-01-01'])->assertUnprocessable()->assertJsonValidationErrors(['valued_on']);
    $post([...$valid, 'valued_on' => '9999-12-31'])->assertUnprocessable()->assertJsonValidationErrors(['valued_on']);
    $post([...$valid, 'valued_on' => '2024-02-30'])->assertUnprocessable()->assertJsonValidationErrors(['valued_on']);
    $post([...$valid, 'valued_on' => 'soon'])->assertUnprocessable()->assertJsonValidationErrors(['valued_on']);
    $post([...$valid, 'valued_on' => null])->assertUnprocessable()->assertJsonValidationErrors(['valued_on']);
    $post([...$valid, 'amount_minor' => 0])->assertUnprocessable()->assertJsonValidationErrors(['amount_minor']);
    $post([...$valid, 'amount_minor' => -5])->assertUnprocessable()->assertJsonValidationErrors(['amount_minor']);
    $post([...$valid, 'amount_minor' => 12.5])->assertUnprocessable()->assertJsonValidationErrors(['amount_minor']);
    $post([...$valid, 'amount_minor' => 1_000_000_000_001])->assertUnprocessable()->assertJsonValidationErrors(['amount_minor']);
    $post([...$valid, 'amount_minor' => PHP_INT_MAX])->assertUnprocessable()->assertJsonValidationErrors(['amount_minor']);
    $post([...$valid, 'kind' => 'guess'])->assertUnprocessable()->assertJsonValidationErrors(['kind']);
    $post([...$valid, 'note' => str_repeat('n', 1001)])->assertUnprocessable()->assertJsonValidationErrors(['note']);

    expect(PropertyValuation::query()->where('property_id', $this->household->property()->firstOrFail()->id)->count())->toBe(0);

    $post([...$valid, 'amount_minor' => 1_000_000_000_000])->assertCreated();
});

it('deletes a valuation of the household and no other', function (): void {
    $property = Property::factory()->for($this->household)->create();
    $mine = PropertyValuation::factory()->for($property, 'property')->create();

    $this->withHeaders(propertyBearer($this->sam, 'delete'))
        ->deleteJson('/api/v1/property/valuations/'.$this->foreignValuation->id)
        ->assertNotFound();

    $this->withHeaders(propertyBearer($this->sam, 'delete'))
        ->deleteJson('/api/v1/property/valuations/'.$mine->id)
        ->assertNoContent();

    expect(PropertyValuation::query()->whereKey($mine->id)->exists())->toBeFalse()
        ->and(PropertyValuation::query()->whereKey($this->foreignValuation->id)->exists())->toBeTrue();

    foreach (['1e3', str_repeat('9', 19), 'abc'] as $id) {
        $this->withHeaders(propertyBearer($this->sam, 'delete'))
            ->deleteJson('/api/v1/property/valuations/'.$id)
            ->assertNotFound();
    }
});

it('does not show another households property', function (): void {
    $this->withHeaders(propertyBearer($this->sam, 'read'))
        ->getJson('/api/v1/property')
        ->assertOk()
        ->assertExactJson(['data' => null]);

    $this->withHeaders(propertyBearer($this->stranger, 'read'))
        ->getJson('/api/v1/property')
        ->assertOk()
        ->assertJsonPath('data.name', 'Secret villa');

    // An update by the household never touches the foreign property.
    $this->withHeaders(propertyBearer($this->sam, 'update'))->putJson('/api/v1/property', ['name' => 'Mine'])->assertCreated();

    expect($this->foreignProperty->fresh()->name)->toBe('Secret villa');
});

it('is audited', function (): void {
    $this->withHeaders(propertyBearer($this->sam, 'update'))->putJson('/api/v1/property', ['name' => 'Huset'])->assertCreated();
    $this->withHeaders(propertyBearer($this->sam, 'update'))->putJson('/api/v1/property', ['name' => 'Villan'])->assertOk();

    $property = $this->household->property()->firstOrFail();
    $created = Audit::query()->where('auditable_type', 'property')->where('auditable_id', $property->id)->where('event', 'created')->firstOrFail();
    $updated = Audit::query()->where('auditable_type', 'property')->where('auditable_id', $property->id)->where('event', 'updated')->firstOrFail();

    expect($created->channel)->toBe('api')
        ->and($created->household_id)->toBe($this->household->id)
        ->and($created->user_id)->toBe($this->sam->id)
        ->and($created->token_id)->not->toBeNull()
        ->and($updated->old_values)->toBe(['name' => 'Huset'])
        ->and($updated->new_values)->toBe(['name' => 'Villan']);

    $this->withHeaders(propertyBearer($this->sam, 'create'))
        ->postJson('/api/v1/property/valuations', ['valued_on' => '2024-03-01', 'amount_minor' => 5000, 'kind' => 'purchase'])
        ->assertCreated();

    $valuation = $property->valuations()->firstOrFail();
    $audit = Audit::query()->where('auditable_type', 'property_valuation')->where('auditable_id', $valuation->id)->firstOrFail();

    expect($audit->event)->toBe('created')
        ->and($audit->household_id)->toBe($this->household->id)
        ->and($audit->new_values)->toMatchArray(['property_id' => $property->id, 'valued_on' => '2024-03-01', 'amount_minor' => 5000, 'currency' => 'SEK', 'kind' => 'purchase']);

    $this->withHeaders(propertyBearer($this->sam, 'delete'))
        ->deleteJson('/api/v1/property/valuations/'.$valuation->id)
        ->assertNoContent();

    $deleted = Audit::query()->where('auditable_type', 'property_valuation')->where('auditable_id', $valuation->id)->where('event', 'deleted')->firstOrFail();

    expect($deleted->household_id)->toBe($this->household->id)
        ->and($deleted->old_values)->toMatchArray(['amount_minor' => 5000, 'valued_on' => '2024-03-01']);
});

it('requires the matching ability', function (): void {
    Property::factory()->for($this->household)->create();
    $valuation = PropertyValuation::factory()->for($this->household->property()->firstOrFail(), 'property')->create();
    $body = ['valued_on' => '2024-03-01', 'amount_minor' => 5000, 'kind' => 'purchase'];

    $this->withHeaders(propertyBearer($this->sam, 'create', 'update', 'delete'))->getJson('/api/v1/property')->assertForbidden();
    $this->withHeaders(propertyBearer($this->sam, 'read', 'create', 'delete'))->putJson('/api/v1/property', ['name' => 'X'])->assertForbidden();
    $this->withHeaders(propertyBearer($this->sam, 'create', 'update', 'delete'))->getJson('/api/v1/property/valuations')->assertForbidden();
    $this->withHeaders(propertyBearer($this->sam, 'read', 'update', 'delete'))->postJson('/api/v1/property/valuations', $body)->assertForbidden();
    $this->withHeaders(propertyBearer($this->sam, 'read', 'create', 'update'))->deleteJson('/api/v1/property/valuations/'.$valuation->id)->assertForbidden();

    // The ability is checked before the id is looked up, so a token learns nothing about which ids exist.
    $this->withHeaders(propertyBearer($this->sam, 'read', 'create', 'update'))->deleteJson('/api/v1/property/valuations/999999999')->assertForbidden();

    expect($valuation->fresh())->not->toBeNull();
});

it('is exposed as mcp tools', function (): void {
    $manifest = resolve(ToolManifest::class);

    foreach (['homechecker_property_show', 'homechecker_property_update', 'homechecker_property_valuations_list', 'homechecker_property_valuations_create', 'homechecker_property_valuations_delete'] as $name) {
        expect($manifest->tool($name))->not->toBeNull($name);
    }

    expect($manifest->tool('homechecker_property_show')['route'])->toBe('property.show')
        ->and($manifest->tool('homechecker_property_valuations_delete')['route'])->toBe('property-valuations.destroy')
        ->and($manifest->tool('homechecker_property_show')['description'])->toContain('property');
});

it('holds a property to at most a hundred valuations, counted under its lock', function (): void {
    $property = Property::factory()->for($this->household)->create();
    $max = PropertyValuation::MAX_PER_PROPERTY;

    for ($i = 0; $i < $max - 1; $i++) {
        PropertyValuation::factory()->for($property, 'property')->create(['valued_on' => CarbonImmutable::parse('2000-01-01')->addDays($i)->toDateString(), 'kind' => ValuationKind::Estimate]);
    }

    $valuation = ['amount_minor' => 450000000, 'kind' => 'estimate'];

    // The hundredth is still allowed, the hundred-and-first is not.
    $this->withHeaders(propertyBearer($this->sam, 'create'))->postJson('/api/v1/property/valuations', [...$valuation, 'valued_on' => '2026-01-01'])->assertCreated();

    $this->withHeaders(propertyBearer($this->sam, 'create'))
        ->postJson('/api/v1/property/valuations', [...$valuation, 'valued_on' => '2026-02-01'])
        ->assertUnprocessable()
        ->assertExactJson(['message' => 'A property has at most 100 valuations.']);

    expect($property->valuations()->count())->toBe(100);
});

it('locks the property before it counts its valuations', function (): void {
    Property::factory()->for($this->household)->create();
    $statements = [];
    DB::listen(function ($query) use (&$statements): void {
        $statements[] = $query->sql;
    });

    $this->withHeaders(propertyBearer($this->sam, 'create'))
        ->postJson('/api/v1/property/valuations', ['valued_on' => '2026-01-01', 'amount_minor' => 450000000, 'kind' => 'purchase'])
        ->assertCreated();

    $lock = collect($statements)->search(fn (string $sql): bool => str_contains($sql, 'from "properties"') && str_ends_with($sql, 'for update'));
    $insert = collect($statements)->search(fn (string $sql): bool => str_starts_with($sql, 'insert into "property_valuations"'));
    // The count that guards the cap is the last one before the insert (validation counts too, for the unique rule).
    $count = collect($statements)->take((int) $insert)->keys()->last(fn (int $index): bool => str_contains($statements[$index], 'count(*)') && str_contains($statements[$index], 'from "property_valuations"'));

    expect($lock)->toBeInt()
        ->and($count)->toBeInt()
        ->and($lock)->toBeLessThan($count);
});
