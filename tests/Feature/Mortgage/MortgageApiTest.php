<?php

declare(strict_types=1);

use App\Audit\Audit;
use App\Households\Household;
use App\Mcp\ToolManifest;
use App\Models\User;
use App\Mortgage\Mortgage;
use App\Mortgage\MortgagePart;
use App\Mortgage\MortgagePartTerm;
use App\Mortgage\RateType;

beforeEach(function (): void {
    $this->travelTo(Date::parse('2026-12-17 10:00:00'));

    $this->household = Household::factory()->create(['name' => 'Home', 'base_currency' => 'SEK']);
    $this->sam = User::factory()->inHousehold($this->household)->create(['name' => 'Sam', 'locale' => 'en']);
    $this->alex = User::factory()->inHousehold($this->household)->create(['name' => 'Alex']);

    $this->otherHousehold = Household::factory()->create(['name' => 'Other', 'base_currency' => 'EUR']);
    $this->stranger = User::factory()->inHousehold($this->otherHousehold)->create(['name' => 'Stranger']);
    $this->foreignMortgage = Mortgage::factory()->for($this->otherHousehold)->create(['name' => 'Secret loan', 'note' => 'private']);
    $this->foreignPart = MortgagePart::factory()->for($this->foreignMortgage, 'mortgage')->create(['name' => 'Secret part', 'opening_balance_minor' => 987654321]);
});

/**
 * @return array<string, string>
 */
function mortgageBearer(User $user, string ...$abilities): array
{
    // The test app is reused between requests; forget the user the last token resolved to.
    resolve('auth')->forgetGuards();

    return ['Authorization' => 'Bearer '.$user->createToken('t', array_values($abilities))->plainTextToken];
}

it('creates the mortgage and shows it', function (): void {
    $this->withHeaders(mortgageBearer($this->sam, 'read'))
        ->getJson('/api/v1/mortgage')
        ->assertOk()
        ->assertExactJson(['data' => null]);

    $this->withHeaders(mortgageBearer($this->sam, 'update'))
        ->putJson('/api/v1/mortgage', ['name' => 'Bolånet'])
        ->assertCreated()
        ->assertJsonPath('data.name', 'Bolånet')
        ->assertJsonPath('data.exempt_from_requirement', false)
        ->assertJsonPath('data.note', null)
        ->assertJsonPath('data.currency', 'SEK')
        ->assertJsonPath('data.parts', []);

    $this->withHeaders(mortgageBearer($this->alex, 'update'))
        ->putJson('/api/v1/mortgage', ['name' => 'Huslånet', 'exempt_from_requirement' => true, 'note' => 'Nyproduktion'])
        ->assertOk()
        ->assertJsonPath('data.name', 'Huslånet')
        ->assertJsonPath('data.exempt_from_requirement', true)
        ->assertJsonPath('data.note', 'Nyproduktion');

    // A key left out stays as it is; a null note clears it.
    $this->withHeaders(mortgageBearer($this->alex, 'update'))
        ->putJson('/api/v1/mortgage', ['name' => 'Huslånet', 'note' => null])
        ->assertOk()
        ->assertJsonPath('data.exempt_from_requirement', true)
        ->assertJsonPath('data.note', null);

    $mortgage = $this->household->mortgage()->firstOrFail();

    $this->withHeaders(mortgageBearer($this->sam, 'read'))
        ->getJson('/api/v1/mortgage')
        ->assertOk()
        ->assertJsonPath('data.id', $mortgage->id)
        ->assertJsonPath('data.name', 'Huslånet');

    expect(Mortgage::query()->where('household_id', $this->household->id)->count())->toBe(1)
        ->and($mortgage->exempt_from_requirement)->toBeTrue();

    // There is no way to delete the mortgage: one per household, update only.
    $this->withHeaders(mortgageBearer($this->sam, 'read', 'create', 'update', 'delete'))
        ->deleteJson('/api/v1/mortgage')
        ->assertStatus(405);
});

it('validates the mortgage', function (): void {
    $put = fn (array $body) => $this->withHeaders(mortgageBearer($this->sam, 'update'))->putJson('/api/v1/mortgage', $body);

    $put([])->assertUnprocessable()->assertJsonValidationErrors(['name']);
    $put(['name' => str_repeat('x', 256)])->assertUnprocessable()->assertJsonValidationErrors(['name']);
    $put(['name' => 'Lån', 'exempt_from_requirement' => 'maybe'])->assertUnprocessable()->assertJsonValidationErrors(['exempt_from_requirement']);
    $put(['name' => 'Lån', 'exempt_from_requirement' => null])->assertUnprocessable()->assertJsonValidationErrors(['exempt_from_requirement']);
    $put(['name' => 'Lån', 'note' => str_repeat('n', 1001)])->assertUnprocessable()->assertJsonValidationErrors(['note']);
    $put(['name' => 'Lån', 'note' => ['x']])->assertUnprocessable()->assertJsonValidationErrors(['note']);

    expect($this->household->mortgage()->exists())->toBeFalse();

    $put(['name' => "Lån\0et", 'exempt_from_requirement' => '1'])->assertCreated()->assertJsonPath('data.name', 'Lånet')->assertJsonPath('data.exempt_from_requirement', true);
});

it('shows the parts with their current term and the term history', function (): void {
    $mortgage = Mortgage::factory()->for($this->household)->create(['name' => 'Bolånet']);
    $second = MortgagePart::factory()->for($mortgage, 'mortgage')->create(['name' => 'Rörligt', 'sort_order' => 2, 'opening_month' => '2020-06-01', 'opening_balance_minor' => 80000000]);
    $first = MortgagePart::factory()->for($mortgage, 'mortgage')->fixed('2027-06-30')->create(['name' => 'Bunden', 'sort_order' => 1, 'opening_month' => '2020-06-01', 'opening_balance_minor' => 150000000]);
    MortgagePartTerm::factory()->for($first, 'part')->create(['valid_from' => '2020-06-01', 'rate' => '1.5000', 'monthly_amortisation_minor' => 200000]);
    MortgagePartTerm::factory()->for($first, 'part')->create(['valid_from' => '2024-06-01', 'rate' => '3.0500', 'monthly_amortisation_minor' => 250000]);
    MortgagePartTerm::factory()->for($first, 'part')->create(['valid_from' => '2027-01-01', 'rate' => '2.0000', 'monthly_amortisation_minor' => 250000]);
    MortgagePartTerm::factory()->for($second, 'part')->create(['valid_from' => '2028-01-01', 'rate' => '2.0000', 'monthly_amortisation_minor' => 0]);

    $response = $this->withHeaders(mortgageBearer($this->sam, 'read'))
        ->getJson('/api/v1/mortgage')
        ->assertOk()
        ->assertJsonPath('data.currency', 'SEK')
        ->assertJsonPath('data.parts.0.name', 'Bunden')
        ->assertJsonPath('data.parts.0.rate_type', 'fixed')
        ->assertJsonPath('data.parts.0.rate_binding_ends_on', '2027-06-30')
        ->assertJsonPath('data.parts.0.opening_month', '2020-06-01')
        ->assertJsonPath('data.parts.0.opening_balance.minor', 150000000)
        ->assertJsonPath('data.parts.0.opening_balance.currency', 'SEK')
        // The term in force this month (December 2026) is the one from 2024-06, not the one from 2027-01.
        ->assertJsonPath('data.parts.0.current_term.valid_from', '2024-06-01')
        ->assertJsonPath('data.parts.0.current_term.rate', '3.0500')
        ->assertJsonPath('data.parts.0.current_term.monthly_amortisation.minor', 250000)
        ->assertJsonPath('data.parts.0.terms.0.valid_from', '2027-01-01')
        ->assertJsonPath('data.parts.0.terms.2.valid_from', '2020-06-01')
        ->assertJsonPath('data.parts.1.name', 'Rörligt')
        ->assertJsonPath('data.parts.1.rate_type', 'variable')
        ->assertJsonPath('data.parts.1.rate_binding_ends_on', null)
        // Its only term starts in the future: nothing is in force yet.
        ->assertJsonPath('data.parts.1.current_term', null);

    expect($response->json('data.parts.0.terms'))->toHaveCount(3)
        ->and($response->json('data.parts.1.terms'))->toHaveCount(1)
        ->and($response->getContent())->not->toContain('987654321');
});

it('does not show another households mortgage', function (): void {
    $this->withHeaders(mortgageBearer($this->sam, 'read'))
        ->getJson('/api/v1/mortgage')
        ->assertOk()
        ->assertExactJson(['data' => null]);

    $this->withHeaders(mortgageBearer($this->stranger, 'read'))
        ->getJson('/api/v1/mortgage')
        ->assertOk()
        ->assertJsonPath('data.name', 'Secret loan')
        ->assertJsonPath('data.currency', 'EUR');

    // An update by the household makes its own mortgage and never touches the foreign one.
    $this->withHeaders(mortgageBearer($this->sam, 'update'))->putJson('/api/v1/mortgage', ['name' => 'Mine', 'note' => 'mine'])->assertCreated();

    expect($this->foreignMortgage->fresh()->name)->toBe('Secret loan')
        ->and($this->foreignMortgage->fresh()->note)->toBe('private');
});

it('is audited', function (): void {
    $this->withHeaders(mortgageBearer($this->sam, 'update'))->putJson('/api/v1/mortgage', ['name' => 'Bolånet'])->assertCreated();
    $this->withHeaders(mortgageBearer($this->sam, 'update'))->putJson('/api/v1/mortgage', ['name' => 'Huslånet', 'exempt_from_requirement' => true])->assertOk();

    $mortgage = $this->household->mortgage()->firstOrFail();
    $created = Audit::query()->where('auditable_type', 'mortgage')->where('auditable_id', $mortgage->id)->where('event', 'created')->firstOrFail();
    $updated = Audit::query()->where('auditable_type', 'mortgage')->where('auditable_id', $mortgage->id)->where('event', 'updated')->firstOrFail();

    expect($created->channel)->toBe('api')
        ->and($created->household_id)->toBe($this->household->id)
        ->and($created->user_id)->toBe($this->sam->id)
        ->and($created->new_values)->toMatchArray(['name' => 'Bolånet'])
        ->and($updated->old_values)->toMatchArray(['name' => 'Bolånet'])
        ->and($updated->new_values)->toMatchArray(['name' => 'Huslånet']);
});

it('requires the matching ability', function (): void {
    $this->withHeaders(mortgageBearer($this->sam, 'create', 'update', 'delete'))->getJson('/api/v1/mortgage')->assertForbidden();
    $this->withHeaders(mortgageBearer($this->sam, 'read', 'create', 'delete'))->putJson('/api/v1/mortgage', ['name' => 'X'])->assertForbidden();

    expect($this->household->mortgage()->exists())->toBeFalse();
});

it('is exposed as mcp tools', function (): void {
    $manifest = resolve(ToolManifest::class);

    foreach (['homechecker_mortgage_show', 'homechecker_mortgage_update'] as $name) {
        expect($manifest->tool($name))->not->toBeNull($name);
    }

    expect($manifest->tool('homechecker_mortgage_show')['route'])->toBe('mortgage.show')
        ->and($manifest->tool('homechecker_mortgage_update')['method'])->toBe('PUT')
        ->and(RateType::Fixed->value)->toBe('fixed');
});
