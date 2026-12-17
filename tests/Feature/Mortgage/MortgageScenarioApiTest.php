<?php

declare(strict_types=1);

use App\Audit\Audit;
use App\Households\Household;
use App\Mcp\ToolManifest;
use App\Models\User;
use App\Mortgage\Mortgage;
use App\Mortgage\MortgagePart;
use App\Mortgage\MortgageScenario;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

beforeEach(function (): void {
    $this->household = Household::factory()->create(['name' => 'Home', 'base_currency' => 'SEK']);
    $this->sam = User::factory()->inHousehold($this->household)->create(['name' => 'Sam', 'locale' => 'en']);
    $this->alex = User::factory()->inHousehold($this->household)->create(['name' => 'Alex']);
    $this->household->update(['payer_id' => $this->sam->id]);
    $this->mortgage = Mortgage::factory()->for($this->household)->create(['name' => 'Bolånet']);
    $this->part = MortgagePart::factory()->for($this->mortgage, 'mortgage')->create(['name' => 'Bunden']);

    $this->otherHousehold = Household::factory()->create(['name' => 'Other', 'base_currency' => 'EUR']);
    $this->stranger = User::factory()->inHousehold($this->otherHousehold)->create(['name' => 'Stranger']);
    $this->foreignMortgage = Mortgage::factory()->for($this->otherHousehold)->create(['name' => 'Secret loan']);
    $this->foreignPart = MortgagePart::factory()->for($this->foreignMortgage, 'mortgage')->create(['name' => 'Secret part']);
    $this->foreignScenario = MortgageScenario::factory()->for($this->foreignMortgage, 'mortgage')->create(['name' => 'Secret scenario']);
});

/**
 * @return array<string, string>
 */
function scenarioBearer(User $user, string ...$abilities): array
{
    // The test app is reused between requests; forget the user the last token resolved to.
    resolve('auth')->forgetGuards();

    return ['Authorization' => 'Bearer '.$user->createToken('t', array_values($abilities))->plainTextToken];
}

it('creates the baseline with the mortgage and refuses to delete it', function (): void {
    $this->mortgage->delete();

    $this->withHeaders(scenarioBearer($this->sam, 'update'))
        ->putJson('/api/v1/mortgage', ['name' => 'Nytt bolån'])
        ->assertCreated();

    $mortgage = $this->household->mortgage()->firstOrFail();
    $baseline = $mortgage->scenarios()->sole();

    expect($baseline->is_baseline)->toBeTrue()
        ->and($baseline->name)->toBe('Baseline')
        ->and($baseline->assumptions)->toBe([]);

    $audit = Audit::query()->where('auditable_type', 'mortgage_scenario')->where('auditable_id', $baseline->id)->firstOrFail();

    expect($audit->event)->toBe('created')
        ->and($audit->channel)->toBe('api')
        ->and($audit->household_id)->toBe($this->household->id)
        ->and($audit->user_id)->toBe($this->sam->id);

    $this->withHeaders(scenarioBearer($this->sam, 'delete'))
        ->deleteJson('/api/v1/mortgage/scenarios/'.$baseline->id)
        ->assertStatus(409)
        ->assertExactJson(['message' => 'The baseline scenario cannot be deleted.']);

    // Its assumptions (and name) can be edited, and it stays the baseline.
    $this->withHeaders(scenarioBearer($this->sam, 'update'))
        ->patchJson('/api/v1/mortgage/scenarios/'.$baseline->id, ['assumptions' => [['type' => 'valuation', 'from_month' => '2027-01-01', 'amount_minor' => 600000000]]])
        ->assertOk()
        ->assertJsonPath('data.is_baseline', true)
        ->assertJsonPath('data.assumptions.0.amount_minor', 600000000);

    expect($mortgage->scenarios()->count())->toBe(1)
        ->and($baseline->fresh()->is_baseline)->toBeTrue();
});

it('has one baseline per mortgage whichever way a mortgage is made', function (): void {
    // The factory-made mortgage of the household has its baseline too.
    expect($this->mortgage->scenarios()->where('is_baseline', true)->count())->toBe(1);

    expect(fn () => DB::transaction(fn () => DB::table('mortgage_scenarios')->insert(['mortgage_id' => $this->mortgage->id, 'name' => 'Second', 'is_baseline' => true, 'assumptions' => '[]', 'created_at' => now(), 'updated_at' => now()])))
        ->toThrow(UniqueConstraintViolationException::class);

    // The model refuses to delete it too.
    expect(fn () => $this->mortgage->baseline()->delete())->toThrow(LogicException::class);
});

it('makes a missing baseline when it is asked for, under a free name', function (): void {
    DB::table('mortgage_scenarios')->where('mortgage_id', $this->mortgage->id)->delete();
    MortgageScenario::factory()->for($this->mortgage, 'mortgage')->create(['name' => 'Baseline']);

    $this->withHeaders(scenarioBearer($this->sam, 'read'))
        ->getJson('/api/v1/mortgage/scenarios')
        ->assertOk()
        ->assertJsonPath('data.0.is_baseline', true)
        ->assertJsonPath('data.0.name', 'Baseline 2')
        ->assertJsonPath('data.1.name', 'Baseline')
        ->assertJsonPath('data.1.is_baseline', false);

    expect($this->mortgage->scenarios()->where('is_baseline', true)->count())->toBe(1);
});

it('lists the baseline first and shows nothing of another household', function (): void {
    MortgageScenario::factory()->for($this->mortgage, 'mortgage')->create(['name' => 'A early payoff']);
    MortgageScenario::factory()->for($this->mortgage, 'mortgage')->create(['name' => 'Z last']);

    $response = $this->withHeaders(scenarioBearer($this->sam, 'read'))
        ->getJson('/api/v1/mortgage/scenarios')
        ->assertOk();

    expect(array_column($response->json('data'), 'name'))->toBe(['Baseline', 'A early payoff', 'Z last'])
        ->and($response->json('data.0.is_baseline'))->toBeTrue()
        ->and($response->getContent())->not->toContain('Secret');

    $this->household->mortgage()->delete();
    $this->withHeaders(scenarioBearer($this->sam, 'read'))->getJson('/api/v1/mortgage/scenarios')->assertOk()->assertExactJson(['data' => []]);
});

it('creates a scenario with its assumptions in the shapes they are stored in', function (): void {
    $response = $this->withHeaders(scenarioBearer($this->sam, 'create'))
        ->postJson('/api/v1/mortgage/scenarios', [
            'name' => 'Rate goes up',
            'note' => 'What if the rate rises',
            'assumptions' => [
                ['type' => 'rate_change', 'from_month' => '2027-01-01', 'rate' => '4'],
                ['type' => 'rate_change', 'part_id' => (string) $this->part->id, 'from_month' => '2027-06-01', 'delta' => '-0.5'],
                ['type' => 'amortisation_change', 'part_id' => $this->part->id, 'from_month' => '2027-01-01', 'monthly_amortisation_minor' => '500000'],
                ['type' => 'lump_sum', 'part_id' => $this->part->id, 'month' => '2027-03-01', 'amount_minor' => 10000000],
                ['type' => 'valuation', 'from_month' => '2027-01-01', 'annual_growth_percent' => '3.5'],
            ],
        ])
        ->assertCreated()
        ->assertJsonPath('data.name', 'Rate goes up')
        ->assertJsonPath('data.is_baseline', false)
        ->assertJsonPath('data.note', 'What if the rate rises');

    expect($response->json('data.assumptions'))->toBe([
        ['type' => 'rate_change', 'part_id' => null, 'from_month' => '2027-01-01', 'rate' => '4.0000', 'delta' => null],
        ['type' => 'rate_change', 'part_id' => $this->part->id, 'from_month' => '2027-06-01', 'rate' => null, 'delta' => '-0.5000'],
        ['type' => 'amortisation_change', 'part_id' => $this->part->id, 'from_month' => '2027-01-01', 'monthly_amortisation_minor' => 500000],
        ['type' => 'lump_sum', 'part_id' => $this->part->id, 'month' => '2027-03-01', 'amount_minor' => 10000000],
        ['type' => 'valuation', 'from_month' => '2027-01-01', 'amount_minor' => null, 'annual_growth_percent' => '3.5000'],
    ]);

    $stored = MortgageScenario::query()->findOrFail($response->json('data.id'));

    expect($stored->mortgage_id)->toBe($this->mortgage->id)
        ->and($stored->is_baseline)->toBeFalse()
        ->and($stored->assumptions[2]['monthly_amortisation_minor'])->toBeInt();

    // A scenario with no assumptions is fine.
    $this->withHeaders(scenarioBearer($this->sam, 'create'))
        ->postJson('/api/v1/mortgage/scenarios', ['name' => 'Empty'])
        ->assertCreated()
        ->assertJsonPath('data.assumptions', []);
});

it('validates assumptions per type and part ownership', function (): void {
    $post = fn (array $assumption) => $this->withHeaders(scenarioBearer($this->sam, 'create'))
        ->postJson('/api/v1/mortgage/scenarios', ['name' => 'X', 'assumptions' => [$assumption]]);
    $part = $this->part->id;

    $bad = [
        'no type' => [[], 'assumptions.0.type'],
        'unknown type' => [['type' => 'magic'], 'assumptions.0.type'],
        'rate change without month' => [['type' => 'rate_change', 'rate' => '3'], 'assumptions.0.from_month'],
        'rate change month not the first' => [['type' => 'rate_change', 'from_month' => '2027-01-02', 'rate' => '3'], 'assumptions.0.from_month'],
        'rate change month before 1900' => [['type' => 'rate_change', 'from_month' => '1899-12-01', 'rate' => '3'], 'assumptions.0.from_month'],
        'rate change month after 2100' => [['type' => 'rate_change', 'from_month' => '2101-01-01', 'rate' => '3'], 'assumptions.0.from_month'],
        'rate change month not a date' => [['type' => 'rate_change', 'from_month' => '2027-02-31', 'rate' => '3'], 'assumptions.0.from_month'],
        'rate change with neither' => [['type' => 'rate_change', 'from_month' => '2027-01-01'], 'assumptions.0.rate'],
        'rate change with both' => [['type' => 'rate_change', 'from_month' => '2027-01-01', 'rate' => '3', 'delta' => '1'], 'assumptions.0.rate'],
        'rate above 100' => [['type' => 'rate_change', 'from_month' => '2027-01-01', 'rate' => '100.0001'], 'assumptions.0.rate'],
        'rate below 0' => [['type' => 'rate_change', 'from_month' => '2027-01-01', 'rate' => '-1'], 'assumptions.0.rate'],
        'rate with five decimals' => [['type' => 'rate_change', 'from_month' => '2027-01-01', 'rate' => '3.05555'], 'assumptions.0.rate'],
        'rate as a number' => [['type' => 'rate_change', 'from_month' => '2027-01-01', 'rate' => 3.05], 'assumptions.0.rate'],
        'delta below -100' => [['type' => 'rate_change', 'from_month' => '2027-01-01', 'delta' => '-100.0001'], 'assumptions.0.delta'],
        'delta above 100' => [['type' => 'rate_change', 'from_month' => '2027-01-01', 'delta' => '100.5'], 'assumptions.0.delta'],
        'delta in exponent form' => [['type' => 'rate_change', 'from_month' => '2027-01-01', 'delta' => '1e2'], 'assumptions.0.delta'],
        'rate change for a foreign part' => [['type' => 'rate_change', 'part_id' => $this->foreignPart->id, 'from_month' => '2027-01-01', 'rate' => '3'], 'assumptions.0.part_id'],
        'rate change for a part that does not exist' => [['type' => 'rate_change', 'part_id' => 999999999, 'from_month' => '2027-01-01', 'rate' => '3'], 'assumptions.0.part_id'],
        'rate change for a part that is not a number' => [['type' => 'rate_change', 'part_id' => 'abc', 'from_month' => '2027-01-01', 'rate' => '3'], 'assumptions.0.part_id'],
        'amortisation change without part' => [['type' => 'amortisation_change', 'from_month' => '2027-01-01', 'monthly_amortisation_minor' => 1], 'assumptions.0.part_id'],
        'amortisation change with null part' => [['type' => 'amortisation_change', 'part_id' => null, 'from_month' => '2027-01-01', 'monthly_amortisation_minor' => 1], 'assumptions.0.part_id'],
        'amortisation change without amount' => [['type' => 'amortisation_change', 'part_id' => $part, 'from_month' => '2027-01-01'], 'assumptions.0.monthly_amortisation_minor'],
        'amortisation change negative' => [['type' => 'amortisation_change', 'part_id' => $part, 'from_month' => '2027-01-01', 'monthly_amortisation_minor' => -1], 'assumptions.0.monthly_amortisation_minor'],
        'amortisation change above the cap' => [['type' => 'amortisation_change', 'part_id' => $part, 'from_month' => '2027-01-01', 'monthly_amortisation_minor' => 1_000_000_000_001], 'assumptions.0.monthly_amortisation_minor'],
        'amortisation change fractional' => [['type' => 'amortisation_change', 'part_id' => $part, 'from_month' => '2027-01-01', 'monthly_amortisation_minor' => 1.5], 'assumptions.0.monthly_amortisation_minor'],
        'amortisation change with a rate' => [['type' => 'amortisation_change', 'part_id' => $part, 'from_month' => '2027-01-01', 'monthly_amortisation_minor' => 1, 'rate' => '3'], 'assumptions.0.rate'],
        'lump sum without month' => [['type' => 'lump_sum', 'part_id' => $part, 'amount_minor' => 5], 'assumptions.0.month'],
        'lump sum with from_month instead' => [['type' => 'lump_sum', 'part_id' => $part, 'from_month' => '2027-01-01', 'amount_minor' => 5], 'assumptions.0.month'],
        'lump sum without amount' => [['type' => 'lump_sum', 'part_id' => $part, 'month' => '2027-01-01'], 'assumptions.0.amount_minor'],
        'lump sum of zero' => [['type' => 'lump_sum', 'part_id' => $part, 'month' => '2027-01-01', 'amount_minor' => 0], 'assumptions.0.amount_minor'],
        'lump sum above the cap' => [['type' => 'lump_sum', 'part_id' => $part, 'month' => '2027-01-01', 'amount_minor' => PHP_INT_MAX], 'assumptions.0.amount_minor'],
        'lump sum for a foreign part' => [['type' => 'lump_sum', 'part_id' => $this->foreignPart->id, 'month' => '2027-01-01', 'amount_minor' => 5], 'assumptions.0.part_id'],
        'valuation with neither' => [['type' => 'valuation', 'from_month' => '2027-01-01'], 'assumptions.0.amount_minor'],
        'valuation with both' => [['type' => 'valuation', 'from_month' => '2027-01-01', 'amount_minor' => 5, 'annual_growth_percent' => '1'], 'assumptions.0.amount_minor'],
        'valuation amount of zero' => [['type' => 'valuation', 'from_month' => '2027-01-01', 'amount_minor' => 0], 'assumptions.0.amount_minor'],
        'valuation growth above 100' => [['type' => 'valuation', 'from_month' => '2027-01-01', 'annual_growth_percent' => '101'], 'assumptions.0.annual_growth_percent'],
        'valuation growth below -100' => [['type' => 'valuation', 'from_month' => '2027-01-01', 'annual_growth_percent' => '-100.5'], 'assumptions.0.annual_growth_percent'],
        'valuation with a part' => [['type' => 'valuation', 'from_month' => '2027-01-01', 'amount_minor' => 5, 'part_id' => $part], 'assumptions.0.part_id'],
    ];

    foreach ($bad as $label => [$assumption, $field]) {
        $post($assumption)->assertUnprocessable()->assertJsonValidationErrors([$field], 'errors');

        expect(MortgageScenario::query()->where('name', 'X')->exists())->toBeFalse($label);
    }

    // The edges are fine.
    $post(['type' => 'rate_change', 'from_month' => '1900-01-01', 'rate' => '100.0000'])->assertCreated();
    $this->withHeaders(scenarioBearer($this->sam, 'create'))
        ->postJson('/api/v1/mortgage/scenarios', ['name' => 'Y', 'assumptions' => [
            ['type' => 'rate_change', 'from_month' => '2100-12-01', 'delta' => '-100'],
            ['type' => 'lump_sum', 'part_id' => $part, 'month' => '2027-01-01', 'amount_minor' => 1_000_000_000_000],
            ['type' => 'valuation', 'from_month' => '2027-01-01', 'annual_growth_percent' => '-100'],
        ]])
        ->assertCreated();
});

it('validates the name, the note and the size of the list', function (): void {
    $post = fn (array $body) => $this->withHeaders(scenarioBearer($this->sam, 'create'))->postJson('/api/v1/mortgage/scenarios', $body);

    $post([])->assertUnprocessable()->assertJsonValidationErrors(['name']);
    $post(['name' => ''])->assertUnprocessable()->assertJsonValidationErrors(['name']);
    $post(['name' => str_repeat('x', 256)])->assertUnprocessable()->assertJsonValidationErrors(['name']);
    $post(['name' => ['a']])->assertUnprocessable()->assertJsonValidationErrors(['name']);
    $post(['name' => 'Baseline'])->assertUnprocessable()->assertJsonValidationErrors(['name']);
    $post(['name' => 'Fine', 'note' => str_repeat('x', 1001)])->assertUnprocessable()->assertJsonValidationErrors(['note']);
    $post(['name' => 'Fine', 'assumptions' => 'none'])->assertUnprocessable()->assertJsonValidationErrors(['assumptions']);
    $post(['name' => 'Fine', 'assumptions' => ['a' => ['type' => 'valuation']]])->assertUnprocessable()->assertJsonValidationErrors(['assumptions']);
    $post(['name' => 'Fine', 'assumptions' => ['nope']])->assertUnprocessable()->assertJsonValidationErrors(['assumptions.0']);

    $entry = ['type' => 'valuation', 'from_month' => '2027-01-01', 'amount_minor' => 1];
    $post(['name' => 'Full', 'assumptions' => array_fill(0, 100, $entry)])->assertCreated();
    $post(['name' => 'Too many', 'assumptions' => array_fill(0, 101, $entry)])->assertUnprocessable()->assertJsonValidationErrors(['assumptions']);

    expect(str_repeat('x', 255))->toHaveLength(255);
    $post(['name' => str_repeat('x', 255)])->assertCreated();
});

it('refuses a scenario when the household has no mortgage yet', function (): void {
    $this->mortgage->delete();

    $this->withHeaders(scenarioBearer($this->sam, 'create'))
        ->postJson('/api/v1/mortgage/scenarios', ['name' => 'X'])
        ->assertStatus(409);
});

it('refuses a scenario beyond the most a mortgage can have', function (): void {
    $max = MortgageScenario::MAX_PER_MORTGAGE;

    for ($i = 1; $i < $max; $i++) {
        MortgageScenario::factory()->for($this->mortgage, 'mortgage')->create(['name' => 'Scenario '.$i]);
    }

    expect($this->mortgage->scenarios()->count())->toBe($max);

    $this->withHeaders(scenarioBearer($this->sam, 'create'))
        ->postJson('/api/v1/mortgage/scenarios', ['name' => 'One too many'])
        ->assertUnprocessable()
        ->assertJsonPath('message', 'A mortgage has at most 50 scenarios.');

    expect($this->mortgage->scenarios()->count())->toBe($max);
});

it('answers a name taken at the same moment with 409, not 500', function (): void {
    MortgageScenario::creating(function (MortgageScenario $scenario): void {
        static $slipped = false;

        if (! $slipped && $scenario->name === 'Race') {
            $slipped = true;
            DB::table('mortgage_scenarios')->insert(['mortgage_id' => $scenario->mortgage_id, 'name' => 'Race', 'is_baseline' => false, 'assumptions' => '[]', 'created_at' => now(), 'updated_at' => now()]);
        }
    });

    $this->withHeaders(scenarioBearer($this->sam, 'create'))
        ->postJson('/api/v1/mortgage/scenarios', ['name' => 'Race'])
        ->assertStatus(409)
        ->assertExactJson(['message' => 'This entry already exists.']);

    // Nothing of the loser stays (the test's own transaction takes the slipped row with it, which a real second request would keep).
    expect($this->mortgage->scenarios()->where('name', 'Race')->count())->toBe(0);
});

it('updates a scenario and keeps what is left out', function (): void {
    $scenario = MortgageScenario::factory()->for($this->mortgage, 'mortgage')->withAssumptions([['type' => 'valuation', 'from_month' => '2027-01-01', 'amount_minor' => 1, 'annual_growth_percent' => null]])->create(['name' => 'Old', 'note' => 'keep me']);
    $url = '/api/v1/mortgage/scenarios/'.$scenario->id;

    $this->withHeaders(scenarioBearer($this->sam, 'update'))
        ->patchJson($url, ['name' => 'New'])
        ->assertOk()
        ->assertJsonPath('data.name', 'New')
        ->assertJsonPath('data.note', 'keep me')
        ->assertJsonPath('data.assumptions.0.amount_minor', 1);

    // The same name is not a clash with itself, another scenario's name is; assumptions replace the list.
    $this->withHeaders(scenarioBearer($this->sam, 'update'))->patchJson($url, ['name' => 'New', 'note' => null, 'assumptions' => []])->assertOk()->assertJsonPath('data.note', null)->assertJsonPath('data.assumptions', []);
    $this->withHeaders(scenarioBearer($this->sam, 'update'))->patchJson($url, ['name' => 'Baseline'])->assertUnprocessable()->assertJsonValidationErrors(['name']);
    $this->withHeaders(scenarioBearer($this->sam, 'update'))->patchJson($url, ['assumptions' => [['type' => 'lump_sum', 'part_id' => $this->foreignPart->id, 'month' => '2027-01-01', 'amount_minor' => 5]]])->assertUnprocessable()->assertJsonValidationErrors(['assumptions.0.part_id']);

    $updated = Audit::query()->where('auditable_type', 'mortgage_scenario')->where('auditable_id', $scenario->id)->where('event', 'updated')->get();

    expect($updated)->toHaveCount(2)
        ->and($updated->first()->old_values)->toBe(['name' => 'Old'])
        ->and($updated->first()->new_values)->toBe(['name' => 'New'])
        ->and($updated->first()->user_id)->toBe($this->sam->id);
});

it('deletes a scenario and audits it', function (): void {
    $scenario = MortgageScenario::factory()->for($this->mortgage, 'mortgage')->create(['name' => 'Throwaway']);

    $this->withHeaders(scenarioBearer($this->alex, 'delete'))
        ->deleteJson('/api/v1/mortgage/scenarios/'.$scenario->id)
        ->assertNoContent();

    $audit = Audit::query()->where('auditable_type', 'mortgage_scenario')->where('auditable_id', $scenario->id)->where('event', 'deleted')->firstOrFail();

    expect(MortgageScenario::query()->find($scenario->id))->toBeNull()
        ->and($audit->old_values)->toMatchArray(['name' => 'Throwaway', 'is_baseline' => false])
        ->and($audit->household_id)->toBe($this->household->id)
        ->and($audit->user_id)->toBe($this->alex->id);
});

it('does not find the scenario of another household', function (): void {
    $url = '/api/v1/mortgage/scenarios/'.$this->foreignScenario->id;

    $this->withHeaders(scenarioBearer($this->sam, 'update'))->patchJson($url, ['name' => 'Mine now'])->assertNotFound();
    $this->withHeaders(scenarioBearer($this->sam, 'delete'))->deleteJson($url)->assertNotFound();
    // The household of the stranger has no way to reach Sam's scenarios either.
    $this->withHeaders(scenarioBearer($this->stranger, 'delete'))->deleteJson('/api/v1/mortgage/scenarios/'.$this->mortgage->baseline()->id)->assertNotFound();

    expect($this->foreignScenario->fresh()->name)->toBe('Secret scenario');

    $this->household->mortgage()->delete();
    $this->withHeaders(scenarioBearer($this->sam, 'delete'))->deleteJson($url)->assertNotFound();
});

it('requires the matching ability', function (): void {
    $scenario = MortgageScenario::factory()->for($this->mortgage, 'mortgage')->create();
    $base = '/api/v1/mortgage/scenarios';

    $this->withHeaders(scenarioBearer($this->sam, 'create', 'update', 'delete'))->getJson($base)->assertForbidden();
    $this->withHeaders(scenarioBearer($this->sam, 'read', 'update', 'delete'))->postJson($base, ['name' => 'X'])->assertForbidden();
    $this->withHeaders(scenarioBearer($this->sam, 'read', 'create', 'delete'))->patchJson($base.'/'.$scenario->id, ['name' => 'X'])->assertForbidden();
    $this->withHeaders(scenarioBearer($this->sam, 'read', 'create', 'update'))->deleteJson($base.'/'.$scenario->id)->assertForbidden();
    $this->withHeaders(scenarioBearer($this->sam, 'read', 'create', 'update'))->deleteJson($base.'/999999999')->assertForbidden();
    $this->withHeaders(scenarioBearer($this->sam, '*'))->getJson($base)->assertForbidden();

    expect($scenario->fresh())->not->toBeNull()
        ->and($this->mortgage->scenarios()->count())->toBe(2);
});

it('is exposed as mcp tools', function (): void {
    $manifest = resolve(ToolManifest::class);
    $names = [
        'homechecker_mortgage_scenarios_list' => 'mortgage-scenarios.index',
        'homechecker_mortgage_scenarios_create' => 'mortgage-scenarios.store',
        'homechecker_mortgage_scenarios_update' => 'mortgage-scenarios.update',
        'homechecker_mortgage_scenarios_delete' => 'mortgage-scenarios.destroy',
    ];

    foreach ($names as $name => $route) {
        expect($manifest->tool($name)['route'] ?? null)->toBe($route, $name);
    }

    $create = $manifest->tool('homechecker_mortgage_scenarios_create');

    expect($create['description'])->toContain('assumptions')
        ->and($manifest->tool('homechecker_mortgage_scenarios_delete')['annotations']['destructiveHint'] ?? null)->toBeTrue();
});
