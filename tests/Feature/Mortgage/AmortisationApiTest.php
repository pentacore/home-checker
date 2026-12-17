<?php

declare(strict_types=1);

use App\Audit\Audit;
use App\Households\Household;
use App\Mcp\ToolManifest;
use App\Models\User;
use App\Mortgage\AmortisationRule;
use App\Mortgage\AmortisationRuleDefaults;
use App\Mortgage\Mortgage;
use App\Mortgage\MortgagePart;
use App\Mortgage\MortgagePartTerm;
use App\Mortgage\Property;
use App\Mortgage\PropertyValuation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

beforeEach(function (): void {
    $this->travelTo('2026-12-17 10:00:00');
    $this->household = Household::factory()->create(['name' => 'Home', 'base_currency' => 'SEK']);
    $this->sam = User::factory()->inHousehold($this->household)->create(['name' => 'Sam', 'locale' => 'en']);
    $this->alex = User::factory()->inHousehold($this->household)->create(['name' => 'Alex']);
    AmortisationRuleDefaults::seed($this->household);

    $this->otherHousehold = Household::factory()->create(['name' => 'Other', 'base_currency' => 'EUR']);
    $this->stranger = User::factory()->inHousehold($this->otherHousehold)->create(['name' => 'Stranger']);
    AmortisationRuleDefaults::seed($this->otherHousehold);
    $this->foreignRule = AmortisationRule::query()->where('household_id', $this->otherHousehold->id)->where('valid_from', '2026-04-01')->where('ltv_over_percent', '70.00')->firstOrFail();

    $this->rule = ['valid_from' => '2027-01-01', 'ltv_over_percent' => '60', 'required_percent' => '1.5', 'source' => 'A future change'];
});

/**
 * @return array<string, string>
 */
function amortisationBearer(User $user, string ...$abilities): array
{
    // The test app is reused between requests; forget the user the last token resolved to.
    resolve('auth')->forgetGuards();

    return ['Authorization' => 'Bearer '.$user->createToken('t', array_values($abilities))->plainTextToken];
}

it('seeds the rules for a household', function (): void {
    $rules = AmortisationRule::query()->where('household_id', $this->household->id)->orderBy('valid_from')->orderBy('ltv_over_percent')->get();

    expect($rules)->toHaveCount(6)
        ->and($rules->map(fn (AmortisationRule $rule): array => [$rule->valid_from->toDateString(), $rule->ltv_over_percent, $rule->required_percent, $rule->source])->all())->toBe([
            ['2016-06-01', '0.00', '0.00', 'FFFS 2016:16'],
            ['2016-06-01', '50.00', '1.00', 'FFFS 2016:16'],
            ['2016-06-01', '70.00', '2.00', 'FFFS 2016:16'],
            ['2026-04-01', '0.00', '0.00', 'Lag (2026:226) 7 §'],
            ['2026-04-01', '50.00', '1.00', 'Lag (2026:226) 7 §'],
            ['2026-04-01', '70.00', '2.00', 'Lag (2026:226) 7 §'],
        ]);

    // Seeding again changes nothing, and does not bring back what a household deleted.
    AmortisationRule::query()->where('household_id', $this->household->id)->where('valid_from', '2016-06-01')->get()->each->delete();
    AmortisationRuleDefaults::seed($this->household);

    expect(AmortisationRule::query()->where('household_id', $this->household->id)->count())->toBe(3);

    // A household that has any row is not seeded again.
    AmortisationRule::query()->where('household_id', $this->household->id)->get()->each->delete();
    $this->household->amortisationRules()->create(['valid_from' => '2030-01-01', 'ltv_over_percent' => '0', 'required_percent' => '0', 'source' => 'Mine']);
    AmortisationRuleDefaults::seed($this->household);

    expect(AmortisationRule::query()->where('household_id', $this->household->id)->count())->toBe(1);
});

it('is seeded for a household created by add-member, once', function (): void {
    $this->artisan('homechecker:add-member', ['name' => 'Anna', 'email' => 'anna@example.test'])
        ->expectsQuestion('Password', 'correct-horse-battery')
        ->assertSuccessful();

    $household = User::query()->where('email', 'anna@example.test')->firstOrFail()->household;

    expect(AmortisationRule::query()->where('household_id', $household->id)->count())->toBe(6)
        ->and(Audit::query()->where('auditable_type', 'amortisation_rule')->where('household_id', $household->id)->where('channel', 'cli')->count())->toBe(6);

    // A second member joining the household does not seed again.
    $this->artisan('homechecker:add-member', ['name' => 'Bo', 'email' => 'bo@example.test', '--household' => $household->id])
        ->expectsQuestion('Password', 'correct-horse-battery')
        ->assertSuccessful();

    expect(AmortisationRule::query()->where('household_id', $household->id)->count())->toBe(6);
});

it('gives a household that already exists both generations when the table is created', function (): void {
    $empty = Household::factory()->create();

    // Back to before the migration: the table goes and the migration runs again.
    Schema::drop('amortisation_rules');
    (require database_path('migrations/2026_12_20_140000_create_amortisation_rules_table.php'))->up();

    $rules = DB::table('amortisation_rules')->orderBy('household_id')->orderBy('valid_from')->orderBy('ltv_over_percent')->get();

    expect($rules)->toHaveCount(3 * 6)
        ->and($rules->where('household_id', $empty->id)->map(fn (object $row): string => $row->valid_from.'|'.$row->ltv_over_percent.'|'.$row->required_percent.'|'.$row->source)->values()->all())->toBe([
            '2016-06-01|0.00|0.00|FFFS 2016:16',
            '2016-06-01|50.00|1.00|FFFS 2016:16',
            '2016-06-01|70.00|2.00|FFFS 2016:16',
            '2026-04-01|0.00|0.00|Lag (2026:226) 7 §',
            '2026-04-01|50.00|1.00|Lag (2026:226) 7 §',
            '2026-04-01|70.00|2.00|Lag (2026:226) 7 §',
        ]);
});

it('lists the rules of the household only', function (): void {
    $response = $this->withHeaders(amortisationBearer($this->sam, 'read'))
        ->getJson('/api/v1/amortisation/rules')
        ->assertOk();

    expect($response->json('data'))->toHaveCount(6)
        ->and($response->json('data.0'))->toBe(['id' => $response->json('data.0.id'), 'valid_from' => '2026-04-01', 'ltv_over_percent' => '0.00', 'required_percent' => '0.00', 'source' => 'Lag (2026:226) 7 §'])
        ->and(collect($response->json('data'))->pluck('id')->contains($this->foreignRule->id))->toBeFalse()
        ->and($response->json('data.5.valid_from'))->toBe('2016-06-01')
        ->and($response->json('data.5.ltv_over_percent'))->toBe('70.00');
});

it('adds and deletes a rule row and audits it', function (): void {
    $created = $this->withHeaders(amortisationBearer($this->sam, 'create'))
        ->postJson('/api/v1/amortisation/rules', $this->rule)
        ->assertCreated()
        ->assertJsonPath('data.valid_from', '2027-01-01')
        ->assertJsonPath('data.ltv_over_percent', '60.00')
        ->assertJsonPath('data.required_percent', '1.50')
        ->assertJsonPath('data.source', 'A future change');

    $id = $created->json('data.id');
    $audit = Audit::query()->where('auditable_type', 'amortisation_rule')->where('auditable_id', $id)->where('event', 'created')->firstOrFail();

    expect($audit->channel)->toBe('api')
        ->and($audit->household_id)->toBe($this->household->id)
        ->and($audit->user_id)->toBe($this->sam->id)
        ->and($audit->token_id)->not->toBeNull()
        ->and($audit->new_values)->toMatchArray(['household_id' => $this->household->id, 'valid_from' => '2027-01-01', 'ltv_over_percent' => '60.00', 'required_percent' => '1.50', 'source' => 'A future change']);

    $this->withHeaders(amortisationBearer($this->alex, 'delete'))
        ->deleteJson('/api/v1/amortisation/rules/'.$id)
        ->assertNoContent();

    $deleted = Audit::query()->where('auditable_type', 'amortisation_rule')->where('auditable_id', $id)->where('event', 'deleted')->firstOrFail();

    expect(AmortisationRule::query()->find($id))->toBeNull()
        ->and($deleted->household_id)->toBe($this->household->id)
        ->and($deleted->user_id)->toBe($this->alex->id)
        ->and($deleted->old_values)->toMatchArray(['valid_from' => '2027-01-01', 'ltv_over_percent' => '60.00']);

    // A second delete is a 404, and writes no second audit row.
    $this->withHeaders(amortisationBearer($this->alex, 'delete'))->deleteJson('/api/v1/amortisation/rules/'.$id)->assertNotFound();

    expect(Audit::query()->where('auditable_type', 'amortisation_rule')->where('auditable_id', $id)->where('event', 'deleted')->count())->toBe(1);
});

it('finds a rule gone when two deletes meet', function (): void {
    $rule = $this->household->amortisationRules()->firstOrFail();

    // The other delete lands after the rule is looked up for the route and before this one takes the row's lock.
    AmortisationRule::retrieved(function (AmortisationRule $retrieved) use ($rule): void {
        static $deleted = false;

        if (! $deleted && $retrieved->id === $rule->id) {
            $deleted = true;
            DB::table('amortisation_rules')->where('id', $rule->id)->delete();
        }
    });

    $this->withHeaders(amortisationBearer($this->sam, 'delete'))->deleteJson('/api/v1/amortisation/rules/'.$rule->id)->assertNotFound();

    expect(Audit::query()->where('auditable_type', 'amortisation_rule')->where('auditable_id', $rule->id)->where('event', 'deleted')->count())->toBe(0);
});

it('never edits a rule row', function (): void {
    $rule = $this->household->amortisationRules()->firstOrFail();
    $stored = $rule->required_percent;
    $url = '/api/v1/amortisation/rules/'.$rule->id;

    $this->withHeaders(amortisationBearer($this->sam, 'read', 'create', 'update', 'delete'))
        ->putJson($url, ['required_percent' => '9'])->assertStatus(405);
    $this->withHeaders(amortisationBearer($this->sam, 'read', 'create', 'update', 'delete'))
        ->patchJson($url, ['required_percent' => '9'])->assertStatus(405);

    expect(fn () => $rule->update(['required_percent' => '9']))->toThrow(LogicException::class)
        ->and($rule->fresh()->required_percent)->toBe($stored);
});

it('does not show or delete the rule of another household', function (): void {
    $url = '/api/v1/amortisation/rules/'.$this->foreignRule->id;

    $this->withHeaders(amortisationBearer($this->sam, 'delete'))->deleteJson($url)->assertNotFound();

    foreach (['abc', '0x1', '1.5', '-1', '1234567890123456789'] as $bad) {
        $this->withHeaders(amortisationBearer($this->sam, 'delete'))->deleteJson('/api/v1/amortisation/rules/'.$bad)->assertNotFound();
    }

    expect($this->foreignRule->fresh())->not->toBeNull();
});

it('refuses a rule that is not valid', function (array $change, string $field): void {
    $response = $this->withHeaders(amortisationBearer($this->sam, 'create'))
        ->postJson('/api/v1/amortisation/rules', [...$this->rule, ...$change]);

    $response->assertUnprocessable()->assertJsonValidationErrors([$field]);

    expect(AmortisationRule::query()->where('household_id', $this->household->id)->count())->toBe(6);
})->with([
    'date not a date' => [['valid_from' => '2027-02-30'], 'valid_from'],
    'date before 1900' => [['valid_from' => '1899-12-31'], 'valid_from'],
    'date after 2100' => [['valid_from' => '2101-01-01'], 'valid_from'],
    'date with time' => [['valid_from' => '2027-01-01 10:00:00'], 'valid_from'],
    'date missing' => [['valid_from' => null], 'valid_from'],
    'threshold a float' => [['ltv_over_percent' => 60.5], 'ltv_over_percent'],
    'threshold above 100' => [['ltv_over_percent' => '100.01'], 'ltv_over_percent'],
    'threshold negative' => [['ltv_over_percent' => '-1'], 'ltv_over_percent'],
    'threshold three decimals' => [['ltv_over_percent' => '60.005'], 'ltv_over_percent'],
    'threshold exponent' => [['ltv_over_percent' => '6e1'], 'ltv_over_percent'],
    'threshold text' => [['ltv_over_percent' => 'abc'], 'ltv_over_percent'],
    'date text' => [['valid_from' => 'tomorrow'], 'valid_from'],
    'percent above 100' => [['required_percent' => '100.5'], 'required_percent'],
    'percent negative' => [['required_percent' => '-0.5'], 'required_percent'],
    'percent a number' => [['required_percent' => 1], 'required_percent'],
    'percent missing' => [['required_percent' => null], 'required_percent'],
    'source missing' => [['source' => null], 'source'],
    'source too long' => [['source' => str_repeat('x', 256)], 'source'],
    'source an array' => [['source' => ['x']], 'source'],
]);

it('accepts the edges of what a rule can be', function (): void {
    foreach ([['1900-01-01', '0', '0'], ['2100-12-31', '100', '100'], ['2027-05-17', '50.5', '0.25']] as [$date, $threshold, $percent]) {
        $this->withHeaders(amortisationBearer($this->sam, 'create'))
            ->postJson('/api/v1/amortisation/rules', ['valid_from' => $date, 'ltv_over_percent' => $threshold, 'required_percent' => $percent, 'source' => 'Edge'])
            ->assertCreated();
    }

    expect(AmortisationRule::query()->where('household_id', $this->household->id)->where('source', 'Edge')->count())->toBe(3);
});

it('refuses a second row for the same day and edge', function (): void {
    $this->withHeaders(amortisationBearer($this->sam, 'create'))->postJson('/api/v1/amortisation/rules', $this->rule)->assertCreated();

    // "60.00" is the same edge as "60".
    $this->withHeaders(amortisationBearer($this->sam, 'create'))
        ->postJson('/api/v1/amortisation/rules', [...$this->rule, 'ltv_over_percent' => '60.00', 'required_percent' => '3'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['ltv_over_percent']);

    // Another day, another edge and another household are all fine.
    $this->withHeaders(amortisationBearer($this->sam, 'create'))->postJson('/api/v1/amortisation/rules', [...$this->rule, 'valid_from' => '2027-01-02'])->assertCreated();
    $this->withHeaders(amortisationBearer($this->sam, 'create'))->postJson('/api/v1/amortisation/rules', [...$this->rule, 'ltv_over_percent' => '61'])->assertCreated();
    $this->withHeaders(amortisationBearer($this->stranger, 'create'))->postJson('/api/v1/amortisation/rules', $this->rule)->assertCreated();
});

it('answers a lost race on the unique index with a 409', function (): void {
    $this->withHeaders(amortisationBearer($this->sam, 'create'))->postJson('/api/v1/amortisation/rules', $this->rule)->assertCreated();

    // Validation passes (the first look finds nothing) and the insert loses: the global handler makes it a 409.
    AmortisationRule::creating(function (AmortisationRule $rule): void {
        static $slipped = false;

        if ($slipped) {
            return;
        }

        $slipped = true;
        DB::table('amortisation_rules')->insert([
            'household_id' => $rule->household_id, 'valid_from' => '2027-02-01', 'ltv_over_percent' => '60.00', 'required_percent' => '1.00',
            'source' => 'Raced', 'created_at' => now(), 'updated_at' => now(),
        ]);
    });

    $this->withHeaders(amortisationBearer($this->sam, 'create'))
        ->postJson('/api/v1/amortisation/rules', [...$this->rule, 'valid_from' => '2027-02-01'])
        ->assertConflict();
});

it('holds a household to at most two hundred rows', function (): void {
    $now = now();
    $rows = [];
    for ($i = 0; $i < 193; $i++) {
        $rows[] = ['household_id' => $this->household->id, 'valid_from' => '2040-01-01', 'ltv_over_percent' => sprintf('%d.%02d', intdiv($i, 100), $i % 100), 'required_percent' => '1.00', 'source' => 'Bulk', 'created_at' => $now, 'updated_at' => $now];
    }
    DB::table('amortisation_rules')->insert($rows);

    $this->withHeaders(amortisationBearer($this->sam, 'create'))->postJson('/api/v1/amortisation/rules', $this->rule)->assertCreated();
    $this->withHeaders(amortisationBearer($this->sam, 'create'))->postJson('/api/v1/amortisation/rules', [...$this->rule, 'valid_from' => '2027-01-02'])->assertUnprocessable();

    expect(AmortisationRule::query()->where('household_id', $this->household->id)->count())->toBe(AmortisationRule::MAX_PER_HOUSEHOLD);
});

it('returns the status', function (): void {
    $property = Property::factory()->for($this->household)->create();
    PropertyValuation::factory()->for($property, 'property')->create(['valued_on' => '2026-12-01', 'amount_minor' => 500000000, 'kind' => 'purchase']);
    $mortgage = Mortgage::factory()->for($this->household)->create();
    $part = MortgagePart::factory()->for($mortgage, 'mortgage')->create(['opening_month' => '2026-12-01', 'opening_balance_minor' => 360000000]);
    MortgagePartTerm::factory()->for($part, 'part')->create(['valid_from' => '2026-12-01', 'rate' => '3.0000', 'monthly_amortisation_minor' => 500000]);

    $response = $this->withHeaders(amortisationBearer($this->sam, 'read'))
        ->getJson('/api/v1/amortisation/status')
        ->assertOk();

    expect($response->json('data'))->toBe([
        'exempt' => false,
        'valuation' => ['minor' => 500000000, 'currency' => 'SEK'],
        'valuation_date' => '2026-12-01',
        'current_credit' => ['minor' => 360000000, 'currency' => 'SEK'],
        'ltv_percent' => '72.00',
        'peak_credit' => ['minor' => 360000000, 'currency' => 'SEK'],
        'required_percent' => '2.00',
        'required_yearly' => ['minor' => 7200000, 'currency' => 'SEK'],
        'planned_yearly' => ['minor' => 6000000, 'currency' => 'SEK'],
        'shortfall_yearly' => ['minor' => 1200000, 'currency' => 'SEK'],
        'crossings' => [['month' => '2028-08', 'threshold' => '70.00', 'new_required_percent' => '1.00'], ['month' => '2045-04', 'threshold' => '50.00', 'new_required_percent' => '0.00']],
        'warnings' => ['below_requirement'],
    ]);
});

it('returns a status with nothing in it before there is a valuation', function (): void {
    $mortgage = Mortgage::factory()->for($this->household)->create();

    $this->withHeaders(amortisationBearer($this->sam, 'read'))
        ->getJson('/api/v1/amortisation/status')
        ->assertOk()
        ->assertJsonPath('data.valuation', null)
        ->assertJsonPath('data.valuation_date', null)
        ->assertJsonPath('data.ltv_percent', null)
        ->assertJsonPath('data.peak_credit', null)
        ->assertJsonPath('data.current_credit.minor', 0)
        ->assertJsonPath('data.warnings', ['no_valuation'])
        ->assertJsonPath('data.crossings', []);

    expect($mortgage->exists)->toBeTrue();
});

it('has no status before the mortgage exists', function (): void {
    $this->withHeaders(amortisationBearer($this->sam, 'read'))->getJson('/api/v1/amortisation/status')->assertNotFound();
});

it('does not write when the status is read', function (): void {
    Mortgage::factory()->for($this->household)->create();
    $audits = Audit::query()->count();
    $rules = AmortisationRule::query()->count();

    $this->withHeaders(amortisationBearer($this->sam, 'read'))->getJson('/api/v1/amortisation/status')->assertOk();

    expect(Audit::query()->count())->toBe($audits)
        ->and(AmortisationRule::query()->count())->toBe($rules);
});

it('applies a rule added for a later day from that day only', function (): void {
    $property = Property::factory()->for($this->household)->create();
    PropertyValuation::factory()->for($property, 'property')->create(['valued_on' => '2024-03-01', 'amount_minor' => 500000000, 'kind' => 'purchase']);
    $mortgage = Mortgage::factory()->for($this->household)->create();
    $part = MortgagePart::factory()->for($mortgage, 'mortgage')->create(['opening_month' => '2024-03-01', 'opening_balance_minor' => 400000000]);
    MortgagePartTerm::factory()->for($part, 'part')->create(['valid_from' => '2024-03-01', 'rate' => '3.0000', 'monthly_amortisation_minor' => 0]);

    foreach ([['0', '0'], ['70', '4']] as [$threshold, $percent]) {
        $this->withHeaders(amortisationBearer($this->sam, 'create'))
            ->postJson('/api/v1/amortisation/rules', ['valid_from' => '2027-01-01', 'ltv_over_percent' => $threshold, 'required_percent' => $percent, 'source' => 'Prospective'])
            ->assertCreated();
    }

    $status = fn () => $this->withHeaders(amortisationBearer($this->sam, 'read'))->getJson('/api/v1/amortisation/status')->assertOk();

    expect($status()->json('data.required_percent'))->toBe('2.00');

    $this->travelTo('2027-01-01 08:00:00');

    expect($status()->json('data.required_percent'))->toBe('4.00')
        ->and($status()->json('data.required_yearly.minor'))->toBe(16000000);
});

it('flags a generation that was posted one band at a time', function (): void {
    $property = Property::factory()->for($this->household)->create();
    PropertyValuation::factory()->for($property, 'property')->create(['valued_on' => '2024-03-01', 'amount_minor' => 500000000, 'kind' => 'purchase']);
    $mortgage = Mortgage::factory()->for($this->household)->create();
    $part = MortgagePart::factory()->for($mortgage, 'mortgage')->create(['opening_month' => '2026-12-01', 'opening_balance_minor' => 300000000]);
    MortgagePartTerm::factory()->for($part, 'part')->create(['valid_from' => '2026-12-01', 'rate' => '3.0000', 'monthly_amortisation_minor' => 300000]);
    $status = fn () => $this->withHeaders(amortisationBearer($this->sam, 'read'))->getJson('/api/v1/amortisation/status')->assertOk();

    expect($status()->json('data.required_percent'))->toBe('1.00')
        ->and($status()->json('data.warnings'))->toBe([]);

    $this->withHeaders(amortisationBearer($this->sam, 'create'))
        ->postJson('/api/v1/amortisation/rules', ['valid_from' => '2026-12-01', 'ltv_over_percent' => '70', 'required_percent' => '3', 'source' => 'Half done'])
        ->assertCreated();

    expect($status()->json('data.required_percent'))->toBe('0.00')
        ->and($status()->json('data.warnings'))->toBe(['no_band']);

    foreach ([['0', '0'], ['50', '2']] as [$edge, $percent]) {
        $this->withHeaders(amortisationBearer($this->sam, 'create'))
            ->postJson('/api/v1/amortisation/rules', ['valid_from' => '2026-12-01', 'ltv_over_percent' => $edge, 'required_percent' => $percent, 'source' => 'Done'])
            ->assertCreated();
    }

    expect($status()->json('data.required_percent'))->toBe('2.00')
        ->and($status()->json('data.warnings'))->not->toContain('no_band');
});

it('requires the matching ability', function (): void {
    $rule = $this->household->amortisationRules()->firstOrFail();
    Mortgage::factory()->for($this->household)->create();

    $this->withHeaders(amortisationBearer($this->sam, 'create', 'update', 'delete'))->getJson('/api/v1/amortisation/rules')->assertForbidden();
    $this->withHeaders(amortisationBearer($this->sam, 'read', 'update', 'delete'))->postJson('/api/v1/amortisation/rules', $this->rule)->assertForbidden();
    $this->withHeaders(amortisationBearer($this->sam, 'read', 'create', 'update'))->deleteJson('/api/v1/amortisation/rules/'.$rule->id)->assertForbidden();
    $this->withHeaders(amortisationBearer($this->sam, 'create', 'update', 'delete'))->getJson('/api/v1/amortisation/status')->assertForbidden();
    $this->withHeaders(amortisationBearer($this->sam, '*'))->getJson('/api/v1/amortisation/status')->assertForbidden();

    // The ability is checked before the id is looked up, so a token learns nothing about which ids exist.
    $this->withHeaders(amortisationBearer($this->sam, 'read', 'create', 'update'))->deleteJson('/api/v1/amortisation/rules/999999999')->assertForbidden();

    expect($rule->fresh())->not->toBeNull();
});

it('is exposed as mcp tools', function (): void {
    $manifest = resolve(ToolManifest::class);
    $names = [
        'homechecker_amortisation_rules_list' => 'amortisation-rules.index',
        'homechecker_amortisation_rules_create' => 'amortisation-rules.store',
        'homechecker_amortisation_rules_delete' => 'amortisation-rules.destroy',
        'homechecker_amortisation_status_show' => 'amortisation-status.show',
    ];

    foreach ($names as $name => $route) {
        expect($manifest->tool($name)['route'] ?? null)->toBe($route, $name);
    }

    expect($manifest->tool('homechecker_amortisation_status_show')['description'])->toContain('not a lender')
        ->and($manifest->tool('homechecker_amortisation_rules_delete')['annotations']['destructiveHint'] ?? null)->toBeTrue()
        ->and($manifest->tool('homechecker_amortisation_status_show')['annotations']['readOnlyHint'] ?? null)->toBeTrue();

    $token = $this->sam->createToken('t', ['read'])->plainTextToken;
    $response = $this->postJson('/mcp', [
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => 'tools/call',
        'params' => ['name' => 'homechecker_amortisation_rules_list', 'arguments' => []],
    ], ['Authorization' => 'Bearer '.$token])->assertOk();

    expect($response->json('result.isError'))->toBeFalse()
        ->and(json_decode((string) $response->json('result.content.0.text'), true)['data'])->toHaveCount(6);
});
