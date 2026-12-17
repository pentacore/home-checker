<?php

declare(strict_types=1);

use App\Audit\Audit;
use App\Costs\CostMonth;
use App\Costs\Events\CostRulesChanged;
use App\Households\Household;
use App\Mcp\ToolManifest;
use App\Models\User;
use App\Mortgage\Mortgage;
use App\Mortgage\MortgagePart;
use App\Mortgage\MortgagePartTerm;
use App\Mortgage\RateType;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

beforeEach(function (): void {
    $this->household = Household::factory()->create(['name' => 'Home', 'base_currency' => 'SEK']);
    $this->sam = User::factory()->inHousehold($this->household)->create(['name' => 'Sam', 'locale' => 'en']);
    $this->alex = User::factory()->inHousehold($this->household)->create(['name' => 'Alex']);
    $this->household->update(['payer_id' => $this->sam->id]);
    $this->mortgage = Mortgage::factory()->for($this->household)->create(['name' => 'Bolånet']);

    $this->otherHousehold = Household::factory()->create(['name' => 'Other', 'base_currency' => 'EUR']);
    $this->stranger = User::factory()->inHousehold($this->otherHousehold)->create(['name' => 'Stranger']);
    $this->foreignMortgage = Mortgage::factory()->for($this->otherHousehold)->create(['name' => 'Secret loan']);
    $this->foreignPart = MortgagePart::factory()->for($this->foreignMortgage, 'mortgage')->create(['name' => 'Secret part', 'opening_balance_minor' => 987654321]);
    $this->foreignTerm = MortgagePartTerm::factory()->for($this->foreignPart, 'part')->create(['valid_from' => '2026-08-01', 'rate' => '9.9900']);

    $this->validPart = [
        'name' => 'Bunden',
        'opening_month' => '2026-08-01',
        'opening_balance_minor' => 230000000,
        'rate_type' => 'fixed',
        'rate_binding_ends_on' => '2029-08-31',
        'rate' => '3.0500',
        'monthly_amortisation_minor' => 400000,
    ];
});

/**
 * @return array<string, string>
 */
function partBearer(User $user, string ...$abilities): array
{
    // The test app is reused between requests; forget the user the last token resolved to.
    resolve('auth')->forgetGuards();

    return ['Authorization' => 'Bearer '.$user->createToken('t', array_values($abilities))->plainTextToken];
}

it('creates the mortgage and a part with its first term', function (): void {
    Event::fake([CostRulesChanged::class]);

    $response = $this->withHeaders(partBearer($this->sam, 'create'))
        ->postJson('/api/v1/mortgage/parts', $this->validPart)
        ->assertCreated()
        ->assertJsonPath('data.name', 'Bunden')
        ->assertJsonPath('data.opening_month', '2026-08-01')
        ->assertJsonPath('data.opening_balance.minor', 230000000)
        ->assertJsonPath('data.opening_balance.currency', 'SEK')
        ->assertJsonPath('data.rate_type', 'fixed')
        ->assertJsonPath('data.rate_binding_ends_on', '2029-08-31')
        ->assertJsonPath('data.sort_order', 1)
        ->assertJsonPath('data.terms.0.valid_from', '2026-08-01')
        ->assertJsonPath('data.terms.0.rate', '3.0500')
        ->assertJsonPath('data.terms.0.monthly_amortisation.minor', 400000);

    $part = MortgagePart::query()->findOrFail($response->json('data.id'));
    $term = $part->terms()->firstOrFail();

    expect($part->mortgage_id)->toBe($this->mortgage->id)
        ->and($part->opening_balance_minor)->toBe(230000000)
        ->and($part->rate_type)->toBe(RateType::Fixed)
        ->and($term->valid_from->toDateString())->toBe('2026-08-01')
        ->and($term->rate)->toBe('3.0500')
        ->and($term->monthly_amortisation_minor)->toBe(400000)
        ->and($part->hasActuals())->toBeFalse();

    Event::assertDispatchedTimes(CostRulesChanged::class, 1);
    Event::assertDispatched(fn (CostRulesChanged $event): bool => $event->household->is($this->household) && $event->fromMonth->toDateString() === '2026-08-01');

    // A variable part takes no binding end; sort order follows the last part and a rate without decimals is stored with four.
    $this->withHeaders(partBearer($this->sam, 'create'))
        ->postJson('/api/v1/mortgage/parts', ['name' => 'Rörligt', 'opening_month' => '2026-08-01', 'opening_balance_minor' => 100000000, 'rate_type' => 'variable', 'rate' => '4', 'monthly_amortisation_minor' => 0, 'sort_order' => 7])
        ->assertCreated()
        ->assertJsonPath('data.rate_binding_ends_on', null)
        ->assertJsonPath('data.sort_order', 7)
        ->assertJsonPath('data.terms.0.rate', '4.0000');

    $this->withHeaders(partBearer($this->sam, 'create'))
        ->postJson('/api/v1/mortgage/parts', [...$this->validPart, 'name' => 'Tredje', 'rate_type' => 'variable', 'rate_binding_ends_on' => null])
        ->assertCreated()
        ->assertJsonPath('data.sort_order', 8);
});

it('refuses a part when the household has no mortgage yet', function (): void {
    $this->mortgage->delete();

    $this->withHeaders(partBearer($this->sam, 'create'))
        ->postJson('/api/v1/mortgage/parts', $this->validPart)
        ->assertStatus(409);

    expect(MortgagePart::query()->count())->toBe(1);
});

it('casts numeric strings to integers', function (): void {
    $response = $this->withHeaders(partBearer($this->sam, 'create'))
        ->postJson('/api/v1/mortgage/parts', [...$this->validPart, 'opening_balance_minor' => '230000000', 'monthly_amortisation_minor' => '400000', 'sort_order' => '3'])
        ->assertCreated()
        ->assertJsonPath('data.opening_balance.minor', 230000000)
        ->assertJsonPath('data.sort_order', 3)
        ->assertJsonPath('data.terms.0.monthly_amortisation.minor', 400000);

    expect($response->json('data.opening_balance.minor'))->toBeInt()
        ->and($response->json('data.terms.0.monthly_amortisation.minor'))->toBeInt();
});

it('validates a part', function (): void {
    $post = fn (array $body) => $this->withHeaders(partBearer($this->sam, 'create'))->postJson('/api/v1/mortgage/parts', $body);
    $valid = $this->validPart;

    $post([...$valid, 'name' => ''])->assertUnprocessable()->assertJsonValidationErrors(['name']);
    $post([...$valid, 'name' => str_repeat('x', 256)])->assertUnprocessable()->assertJsonValidationErrors(['name']);
    $post([...$valid, 'name' => ['a']])->assertUnprocessable()->assertJsonValidationErrors(['name']);
    $post([...$valid, 'opening_month' => '2026-08-02'])->assertUnprocessable()->assertJsonValidationErrors(['opening_month']);
    $post([...$valid, 'opening_month' => '0000-01-01'])->assertUnprocessable()->assertJsonValidationErrors(['opening_month']);
    $post([...$valid, 'opening_month' => '1899-12-01'])->assertUnprocessable()->assertJsonValidationErrors(['opening_month']);
    $post([...$valid, 'opening_month' => '9999-12-01'])->assertUnprocessable()->assertJsonValidationErrors(['opening_month']);
    $post([...$valid, 'opening_month' => '2026-02-31'])->assertUnprocessable()->assertJsonValidationErrors(['opening_month']);
    $post([...$valid, 'opening_month' => 'soon'])->assertUnprocessable()->assertJsonValidationErrors(['opening_month']);
    $post([...$valid, 'opening_balance_minor' => -1])->assertUnprocessable()->assertJsonValidationErrors(['opening_balance_minor']);
    $post([...$valid, 'opening_balance_minor' => 1.5])->assertUnprocessable()->assertJsonValidationErrors(['opening_balance_minor']);
    $post([...$valid, 'opening_balance_minor' => 1_000_000_000_001])->assertUnprocessable()->assertJsonValidationErrors(['opening_balance_minor']);
    $post([...$valid, 'opening_balance_minor' => PHP_INT_MAX])->assertUnprocessable()->assertJsonValidationErrors(['opening_balance_minor']);
    $post([...$valid, 'monthly_amortisation_minor' => -1])->assertUnprocessable()->assertJsonValidationErrors(['monthly_amortisation_minor']);
    $post([...$valid, 'monthly_amortisation_minor' => 1_000_000_000_001])->assertUnprocessable()->assertJsonValidationErrors(['monthly_amortisation_minor']);
    $post([...$valid, 'rate_type' => 'floating'])->assertUnprocessable()->assertJsonValidationErrors(['rate_type']);
    $post([...$valid, 'sort_order' => -1])->assertUnprocessable()->assertJsonValidationErrors(['sort_order']);
    $post([...$valid, 'sort_order' => 1_000_001])->assertUnprocessable()->assertJsonValidationErrors(['sort_order']);
    $post([...$valid, 'rate_binding_ends_on' => '2026-07-31'])->assertUnprocessable()->assertJsonValidationErrors(['rate_binding_ends_on']);
    $post([...$valid, 'rate_binding_ends_on' => '9999-01-01'])->assertUnprocessable()->assertJsonValidationErrors(['rate_binding_ends_on']);
    $post([...$valid, 'rate_binding_ends_on' => '2029-02-30'])->assertUnprocessable()->assertJsonValidationErrors(['rate_binding_ends_on']);
    $post(array_diff_key($valid, ['rate' => 1]))->assertUnprocessable()->assertJsonValidationErrors(['rate']);
    $post(array_diff_key($valid, ['monthly_amortisation_minor' => 1]))->assertUnprocessable()->assertJsonValidationErrors(['monthly_amortisation_minor']);

    expect(MortgagePart::query()->where('mortgage_id', $this->mortgage->id)->count())->toBe(0);

    // A fixed part may leave its binding end out, and a zero balance is a loan that is already paid off.
    $post([...$valid, 'rate_binding_ends_on' => null, 'opening_balance_minor' => 0, 'opening_month' => '1900-01-01'])->assertCreated();
});

it('rejects a binding end on a variable part and a rate below zero or above 100', function (): void {
    $post = fn (array $body) => $this->withHeaders(partBearer($this->sam, 'create'))->postJson('/api/v1/mortgage/parts', $body);
    $valid = $this->validPart;

    $post([...$valid, 'rate_type' => 'variable'])->assertUnprocessable()->assertJsonValidationErrors(['rate_binding_ends_on']);

    foreach (['-0.0001', '-1', '100.0001', '101', '3.05555', '3,05', 'abc', '', ' ', '1e2', '.5', '3.', '+3'] as $rate) {
        $post([...$valid, 'rate' => $rate])->assertUnprocessable()->assertJsonValidationErrors(['rate']);
    }

    // A rate is a string: a number could be a float, and floats are never money or rates.
    $post([...$valid, 'rate' => 3.05])->assertUnprocessable()->assertJsonValidationErrors(['rate']);
    $post([...$valid, 'rate' => 3])->assertUnprocessable()->assertJsonValidationErrors(['rate']);
    $post([...$valid, 'rate' => null])->assertUnprocessable()->assertJsonValidationErrors(['rate']);

    expect(MortgagePart::query()->where('mortgage_id', $this->mortgage->id)->count())->toBe(0);

    foreach (['0', '0.0000', '0.5', '100', '100.0000', '99.9999', '3.05'] as $index => $rate) {
        $post([...$valid, 'name' => 'Del '.$index, 'rate' => $rate])->assertCreated();
    }
});

it('refuses a second part of the same name and answers 409 when a double post wins the unique index', function (): void {
    MortgagePart::factory()->for($this->mortgage, 'mortgage')->create(['name' => 'Bunden']);

    $this->withHeaders(partBearer($this->sam, 'create'))
        ->postJson('/api/v1/mortgage/parts', $this->validPart)
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['name']);

    // The same name in another household is no clash.
    $this->withHeaders(partBearer($this->stranger, 'create'))
        ->postJson('/api/v1/mortgage/parts', $this->validPart)
        ->assertCreated();

    // Another request slips the same name in between the validation and the insert; nothing of the loser stays (the test's
    // own transaction takes the slipped row with it, which a real second request would keep).
    MortgagePart::creating(function (MortgagePart $part): void {
        static $slipped = false;

        if (! $slipped && $part->name === 'Rörligt') {
            $slipped = true;
            DB::table('mortgage_parts')->insert([
                'mortgage_id' => $part->mortgage_id,
                'name' => 'Rörligt',
                'opening_month' => '2026-08-01',
                'opening_balance_minor' => 1,
                'rate_type' => 'variable',
                'sort_order' => 0,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    });

    $this->withHeaders(partBearer($this->sam, 'create'))
        ->postJson('/api/v1/mortgage/parts', [...$this->validPart, 'name' => 'Rörligt', 'rate_type' => 'variable', 'rate_binding_ends_on' => null])
        ->assertStatus(409);

    expect($this->mortgage->parts()->count())->toBe(1)
        ->and(MortgagePartTerm::query()->whereHas('part', fn (Builder $query) => $query->where('mortgage_id', $this->mortgage->id))->count())->toBe(0);
});

it('creates no part when its first term cannot be saved', function (): void {
    MortgagePartTerm::creating(function (): void {
        throw new RuntimeException('disk full');
    });

    $this->withHeaders(partBearer($this->sam, 'create'))
        ->postJson('/api/v1/mortgage/parts', $this->validPart)
        ->assertServerError();

    expect($this->mortgage->parts()->count())->toBe(0);
});

it('updates the name, the rate type, the binding end and the order of a part', function (): void {
    $part = MortgagePart::factory()->for($this->mortgage, 'mortgage')->fixed('2029-08-31')->create(['name' => 'Bunden', 'opening_month' => '2026-08-01', 'opening_balance_minor' => 230000000, 'sort_order' => 1]);
    MortgagePartTerm::factory()->for($part, 'part')->create(['valid_from' => '2026-08-01']);
    $patch = fn (array $body) => $this->withHeaders(partBearer($this->sam, 'update'))->patchJson('/api/v1/mortgage/parts/'.$part->id, $body);

    $patch(['name' => 'Bunden 3 år', 'rate_binding_ends_on' => '2030-01-31', 'sort_order' => 5])
        ->assertOk()
        ->assertJsonPath('data.name', 'Bunden 3 år')
        ->assertJsonPath('data.rate_binding_ends_on', '2030-01-31')
        ->assertJsonPath('data.sort_order', 5)
        ->assertJsonPath('data.terms.0.valid_from', '2026-08-01');

    // The opening month and balance are fixed when the part is made: sending them changes nothing.
    $patch(['opening_balance_minor' => 1, 'opening_month' => '2020-01-01'])->assertOk();

    expect($part->fresh()->opening_balance_minor)->toBe(230000000)
        ->and($part->fresh()->opening_month->toDateString())->toBe('2026-08-01');

    // Variable with a binding end left is refused; the binding end must go in the same request.
    $patch(['rate_type' => 'variable'])->assertUnprocessable()->assertJsonValidationErrors(['rate_binding_ends_on']);
    $patch(['rate_type' => 'variable', 'rate_binding_ends_on' => null])->assertOk()->assertJsonPath('data.rate_type', 'variable')->assertJsonPath('data.rate_binding_ends_on', null);
    $patch(['rate_binding_ends_on' => '2031-01-31'])->assertUnprocessable()->assertJsonValidationErrors(['rate_binding_ends_on']);
    $patch(['rate_type' => 'fixed', 'rate_binding_ends_on' => '2031-01-31'])->assertOk()->assertJsonPath('data.rate_type', 'fixed');
    $patch(['rate_binding_ends_on' => '2026-07-31'])->assertUnprocessable()->assertJsonValidationErrors(['rate_binding_ends_on']);
    $patch(['name' => ''])->assertUnprocessable()->assertJsonValidationErrors(['name']);
    $patch(['sort_order' => -1])->assertUnprocessable()->assertJsonValidationErrors(['sort_order']);

    // The name is unique among the other parts, never against the part itself.
    MortgagePart::factory()->for($this->mortgage, 'mortgage')->create(['name' => 'Rörligt']);
    $patch(['name' => 'Rörligt'])->assertUnprocessable()->assertJsonValidationErrors(['name']);
    $patch(['name' => 'Bunden 3 år'])->assertOk();

    expect($part->fresh()->name)->toBe('Bunden 3 år');
});

it('adds a term and never edits an old one', function (): void {
    $part = MortgagePart::factory()->for($this->mortgage, 'mortgage')->create(['opening_month' => '2026-08-01']);
    $first = MortgagePartTerm::factory()->for($part, 'part')->create(['valid_from' => '2026-08-01', 'rate' => '3.0500', 'monthly_amortisation_minor' => 400000]);
    Event::fake([CostRulesChanged::class]);

    $this->withHeaders(partBearer($this->sam, 'create'))
        ->postJson('/api/v1/mortgage/parts/'.$part->id.'/terms', ['valid_from' => '2027-02-01', 'rate' => '2.7500', 'monthly_amortisation_minor' => '450000'])
        ->assertCreated()
        ->assertJsonPath('data.mortgage_part_id', $part->id)
        ->assertJsonPath('data.valid_from', '2027-02-01')
        ->assertJsonPath('data.rate', '2.7500')
        ->assertJsonPath('data.monthly_amortisation.minor', 450000)
        ->assertJsonPath('data.monthly_amortisation.currency', 'SEK');

    Event::assertDispatchedTimes(CostRulesChanged::class, 1);
    Event::assertDispatched(fn (CostRulesChanged $event): bool => $event->household->is($this->household) && $event->fromMonth->toDateString() === '2027-02-01');

    $terms = $part->terms()->reorder('valid_from')->get();

    expect($terms)->toHaveCount(2)
        ->and($terms[0]->rate)->toBe('3.0500')
        ->and($terms[0]->monthly_amortisation_minor)->toBe(400000)
        ->and($terms[1]->rate)->toBe('2.7500');

    $this->withHeaders(partBearer($this->alex, 'read'))
        ->getJson('/api/v1/mortgage/parts/'.$part->id.'/terms')
        ->assertOk()
        ->assertExactJson(['data' => [
            ['id' => $terms[1]->id, 'mortgage_part_id' => $part->id, 'valid_from' => '2027-02-01', 'rate' => '2.7500', 'monthly_amortisation' => ['minor' => 450000, 'currency' => 'SEK']],
            ['id' => $first->id, 'mortgage_part_id' => $part->id, 'valid_from' => '2026-08-01', 'rate' => '3.0500', 'monthly_amortisation' => ['minor' => 400000, 'currency' => 'SEK']],
        ]]);

    // There is no way to change a term: only add and delete exist, and the model refuses an edit.
    $this->withHeaders(partBearer($this->sam, 'update'))
        ->patchJson('/api/v1/mortgage/parts/'.$part->id.'/terms/'.$first->id, ['rate' => '1.0000'])
        ->assertStatus(405);
    $this->withHeaders(partBearer($this->sam, 'update'))
        ->putJson('/api/v1/mortgage/parts/'.$part->id.'/terms/'.$first->id, ['rate' => '1.0000'])
        ->assertStatus(405);

    $audits = Audit::query()->where('auditable_type', 'mortgage_part_term')->count();

    expect(fn () => $first->update(['rate' => '1.0000']))->toThrow(LogicException::class, 'never edited')
        ->and(fn () => $first->update(['valid_from' => '2026-09-01']))->toThrow(LogicException::class)
        ->and($first->fresh()->rate)->toBe('3.0500')
        ->and(Audit::query()->where('auditable_type', 'mortgage_part_term')->count())->toBe($audits)
        // Saving a term that did not change is not an edit.
        ->and($first->fresh()->save())->toBeTrue();
});

it('validates a term', function (): void {
    $part = MortgagePart::factory()->for($this->mortgage, 'mortgage')->create(['opening_month' => '2026-08-01']);
    MortgagePartTerm::factory()->for($part, 'part')->create(['valid_from' => '2026-08-01']);
    $post = fn (array $body) => $this->withHeaders(partBearer($this->sam, 'create'))->postJson('/api/v1/mortgage/parts/'.$part->id.'/terms', $body);
    $valid = ['valid_from' => '2027-02-01', 'rate' => '2.7500', 'monthly_amortisation_minor' => 450000];

    // One term per month, and none before the part opens.
    $post([...$valid, 'valid_from' => '2026-08-01'])->assertUnprocessable()->assertJsonValidationErrors(['valid_from']);
    $post([...$valid, 'valid_from' => '2026-07-01'])->assertUnprocessable()->assertJsonValidationErrors(['valid_from']);
    $post([...$valid, 'valid_from' => '2027-02-15'])->assertUnprocessable()->assertJsonValidationErrors(['valid_from']);
    $post([...$valid, 'valid_from' => '0000-01-01'])->assertUnprocessable()->assertJsonValidationErrors(['valid_from']);
    $post([...$valid, 'valid_from' => '9999-01-01'])->assertUnprocessable()->assertJsonValidationErrors(['valid_from']);
    $post([...$valid, 'valid_from' => 'soon'])->assertUnprocessable()->assertJsonValidationErrors(['valid_from']);
    $post([...$valid, 'rate' => '100.01'])->assertUnprocessable()->assertJsonValidationErrors(['rate']);
    $post([...$valid, 'rate' => '-0.5'])->assertUnprocessable()->assertJsonValidationErrors(['rate']);
    $post([...$valid, 'rate' => 2.75])->assertUnprocessable()->assertJsonValidationErrors(['rate']);
    $post([...$valid, 'monthly_amortisation_minor' => -1])->assertUnprocessable()->assertJsonValidationErrors(['monthly_amortisation_minor']);
    $post([...$valid, 'monthly_amortisation_minor' => 2_000_000_000_000])->assertUnprocessable()->assertJsonValidationErrors(['monthly_amortisation_minor']);
    $post([])->assertUnprocessable()->assertJsonValidationErrors(['valid_from', 'rate', 'monthly_amortisation_minor']);

    expect($part->terms()->count())->toBe(1);

    // The same month on another part is fine.
    $other = MortgagePart::factory()->for($this->mortgage, 'mortgage')->create(['name' => 'Annan', 'opening_month' => '2026-08-01']);
    $this->withHeaders(partBearer($this->sam, 'create'))
        ->postJson('/api/v1/mortgage/parts/'.$other->id.'/terms', [...$valid, 'valid_from' => '2026-08-01'])
        ->assertCreated();
});

it('answers 409, not 500, when a double post wins the unique index of a term', function (): void {
    $part = MortgagePart::factory()->for($this->mortgage, 'mortgage')->create(['opening_month' => '2026-08-01']);

    MortgagePartTerm::creating(function (MortgagePartTerm $term): void {
        static $slipped = false;

        if (! $slipped) {
            $slipped = true;
            DB::table('mortgage_part_terms')->insert([
                'mortgage_part_id' => $term->mortgage_part_id,
                'valid_from' => '2027-02-01',
                'rate' => '1.0000',
                'monthly_amortisation_minor' => 1,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    });

    $this->withHeaders(partBearer($this->sam, 'create'))
        ->postJson('/api/v1/mortgage/parts/'.$part->id.'/terms', ['valid_from' => '2027-02-01', 'rate' => '2.7500', 'monthly_amortisation_minor' => 450000])
        ->assertStatus(409)
        ->assertExactJson(['message' => 'This entry already exists.']);
});

it('deletes only a future term', function (): void {
    $part = MortgagePart::factory()->for($this->mortgage, 'mortgage')->create(['opening_month' => '2026-08-01']);
    $first = MortgagePartTerm::factory()->for($part, 'part')->create(['valid_from' => '2026-08-01']);
    $past = MortgagePartTerm::factory()->for($part, 'part')->create(['valid_from' => '2026-10-01']);
    $future = MortgagePartTerm::factory()->for($part, 'part')->create(['valid_from' => '2027-03-01']);
    Event::fake([CostRulesChanged::class]);
    $url = fn (MortgagePartTerm $term): string => '/api/v1/mortgage/parts/'.$part->id.'/terms/'.$term->id;

    // No month is stored yet: any term but the first can be deleted.
    expect($past->isDeletable())->toBeTrue()
        ->and($future->isDeletable())->toBeTrue();

    CostMonth::factory()->for($this->household)->create(['month' => '2026-11-01']);

    expect($past->isDeletable())->toBeFalse()
        ->and($future->isDeletable())->toBeTrue();

    $this->withHeaders(partBearer($this->sam, 'delete'))->deleteJson($url($past))->assertStatus(409);
    $this->withHeaders(partBearer($this->sam, 'delete'))->deleteJson($url($first))->assertStatus(409);

    expect($part->terms()->count())->toBe(3);
    Event::assertNotDispatched(CostRulesChanged::class);

    $this->withHeaders(partBearer($this->sam, 'delete'))->deleteJson($url($future))->assertNoContent();

    expect($part->terms()->pluck('id')->sort()->values()->all())->toBe([$first->id, $past->id]);
    Event::assertDispatchedTimes(CostRulesChanged::class, 1);
    Event::assertDispatched(fn (CostRulesChanged $event): bool => $event->fromMonth->toDateString() === '2027-03-01');
});

it('never deletes the first term of a part, even when no month is stored', function (): void {
    $part = MortgagePart::factory()->for($this->mortgage, 'mortgage')->create(['opening_month' => '2026-08-01']);
    $first = MortgagePartTerm::factory()->for($part, 'part')->create(['valid_from' => '2026-08-01']);

    $this->withHeaders(partBearer($this->sam, 'delete'))
        ->deleteJson('/api/v1/mortgage/parts/'.$part->id.'/terms/'.$first->id)
        ->assertStatus(409);

    expect($part->terms()->count())->toBe(1);
});

it('deletes a part with its terms through the model, audits each and announces it once', function (): void {
    $part = MortgagePart::factory()->for($this->mortgage, 'mortgage')->create(['opening_month' => '2026-08-01']);
    $first = MortgagePartTerm::factory()->for($part, 'part')->create(['valid_from' => '2026-08-01']);
    $second = MortgagePartTerm::factory()->for($part, 'part')->create(['valid_from' => '2027-03-01']);
    $survivor = MortgagePart::factory()->for($this->mortgage, 'mortgage')->create(['name' => 'Kvar']);
    $survivingTerm = MortgagePartTerm::factory()->for($survivor, 'part')->create();
    Event::fake([CostRulesChanged::class]);

    $this->withHeaders(partBearer($this->sam, 'delete'))
        ->deleteJson('/api/v1/mortgage/parts/'.$part->id)
        ->assertNoContent();

    $deleted = Audit::query()->where('auditable_type', 'mortgage_part_term')->where('event', 'deleted')->get();

    expect($deleted->pluck('auditable_id')->sort()->values()->all())->toBe([$first->id, $second->id])
        ->and($deleted->pluck('channel')->unique()->all())->toBe(['api'])
        ->and($deleted->pluck('household_id')->unique()->all())->toBe([$this->household->id])
        ->and(Audit::query()->where('auditable_type', 'mortgage_part')->where('auditable_id', $part->id)->where('event', 'deleted')->exists())->toBeTrue()
        ->and(MortgagePart::query()->whereKey($part->id)->exists())->toBeFalse()
        ->and(MortgagePartTerm::query()->whereKey($survivingTerm->id)->exists())->toBeTrue();

    Event::assertDispatchedTimes(CostRulesChanged::class, 1);
    Event::assertDispatched(fn (CostRulesChanged $event): bool => $event->fromMonth->toDateString() === '2026-08-01');
});

it('does not show or touch another households parts and terms', function (): void {
    $part = MortgagePart::factory()->for($this->mortgage, 'mortgage')->create(['name' => 'Mitt']);
    $term = MortgagePartTerm::factory()->for($part, 'part')->create(['valid_from' => '2026-08-01', 'rate' => '1.1100']);
    $foreign = '/api/v1/mortgage/parts/'.$this->foreignPart->id;

    $this->withHeaders(partBearer($this->sam, 'update'))->patchJson($foreign, ['name' => 'Hijacked'])->assertNotFound();
    $this->withHeaders(partBearer($this->sam, 'delete'))->deleteJson($foreign)->assertNotFound();
    $this->withHeaders(partBearer($this->sam, 'read'))->getJson($foreign.'/terms')->assertNotFound();
    $this->withHeaders(partBearer($this->sam, 'create'))->postJson($foreign.'/terms', ['valid_from' => '2027-01-01', 'rate' => '1.0000', 'monthly_amortisation_minor' => 1])->assertNotFound();
    $this->withHeaders(partBearer($this->sam, 'delete'))->deleteJson($foreign.'/terms/'.$this->foreignTerm->id)->assertNotFound();

    // A foreign term under the household's own part, and an own term under a foreign part, are 404 too.
    $this->withHeaders(partBearer($this->sam, 'delete'))->deleteJson('/api/v1/mortgage/parts/'.$part->id.'/terms/'.$this->foreignTerm->id)->assertNotFound();
    $this->withHeaders(partBearer($this->sam, 'delete'))->deleteJson($foreign.'/terms/'.$term->id)->assertNotFound();
    $this->withHeaders(partBearer($this->sam, 'delete'))->deleteJson('/api/v1/mortgage/parts/999999999')->assertNotFound();

    // Without a mortgage there is nothing to find either.
    $this->withHeaders(partBearer($this->stranger, 'update'))->patchJson('/api/v1/mortgage/parts/'.$part->id, ['name' => 'Hijacked'])->assertNotFound();

    $response = $this->withHeaders(partBearer($this->sam, 'read'))->getJson('/api/v1/mortgage/parts/'.$part->id.'/terms')->assertOk();

    expect(collect($response->json('data'))->pluck('id')->all())->toBe([$term->id])
        ->and($response->getContent())->not->toContain('9.9900')
        ->and($this->foreignPart->fresh()->name)->toBe('Secret part')
        ->and($this->foreignPart->terms()->count())->toBe(1)
        ->and($part->fresh()->name)->toBe('Mitt');
});

it('answers 404 to ids that are not plain digits', function (): void {
    $part = MortgagePart::factory()->for($this->mortgage, 'mortgage')->create();

    foreach (['1e3', str_repeat('9', 19), 'abc'] as $id) {
        $this->withHeaders(partBearer($this->sam, 'delete'))->deleteJson('/api/v1/mortgage/parts/'.$id)->assertNotFound();
        $this->withHeaders(partBearer($this->sam, 'delete'))->deleteJson('/api/v1/mortgage/parts/'.$part->id.'/terms/'.$id)->assertNotFound();
    }
});

it('is audited', function (): void {
    $this->withHeaders(partBearer($this->sam, 'create'))->postJson('/api/v1/mortgage/parts', $this->validPart)->assertCreated();

    $part = $this->mortgage->parts()->firstOrFail();
    $term = $part->terms()->firstOrFail();
    $partAudit = Audit::query()->where('auditable_type', 'mortgage_part')->where('auditable_id', $part->id)->firstOrFail();
    $termAudit = Audit::query()->where('auditable_type', 'mortgage_part_term')->where('auditable_id', $term->id)->firstOrFail();

    expect($partAudit->event)->toBe('created')
        ->and($partAudit->channel)->toBe('api')
        ->and($partAudit->household_id)->toBe($this->household->id)
        ->and($partAudit->user_id)->toBe($this->sam->id)
        ->and($partAudit->token_id)->not->toBeNull()
        ->and($partAudit->new_values)->toMatchArray(['mortgage_id' => $this->mortgage->id, 'name' => 'Bunden', 'opening_month' => '2026-08-01', 'opening_balance_minor' => 230000000, 'rate_type' => 'fixed', 'rate_binding_ends_on' => '2029-08-31'])
        ->and($termAudit->event)->toBe('created')
        ->and($termAudit->household_id)->toBe($this->household->id)
        ->and($termAudit->new_values)->toMatchArray(['mortgage_part_id' => $part->id, 'valid_from' => '2026-08-01', 'rate' => '3.0500', 'monthly_amortisation_minor' => 400000]);

    $this->withHeaders(partBearer($this->alex, 'update'))->patchJson('/api/v1/mortgage/parts/'.$part->id, ['name' => 'Bunden 3 år'])->assertOk();

    $updated = Audit::query()->where('auditable_type', 'mortgage_part')->where('auditable_id', $part->id)->where('event', 'updated')->firstOrFail();

    expect($updated->old_values)->toBe(['name' => 'Bunden'])
        ->and($updated->new_values)->toBe(['name' => 'Bunden 3 år'])
        ->and($updated->user_id)->toBe($this->alex->id);
});

it('requires the matching ability', function (): void {
    $part = MortgagePart::factory()->for($this->mortgage, 'mortgage')->create();
    $term = MortgagePartTerm::factory()->for($part, 'part')->create(['valid_from' => '2030-01-01']);
    $termBody = ['valid_from' => '2031-01-01', 'rate' => '1.0000', 'monthly_amortisation_minor' => 1];
    $parts = '/api/v1/mortgage/parts';

    $this->withHeaders(partBearer($this->sam, 'read', 'update', 'delete'))->postJson($parts, $this->validPart)->assertForbidden();
    $this->withHeaders(partBearer($this->sam, 'read', 'create', 'delete'))->patchJson($parts.'/'.$part->id, ['name' => 'X'])->assertForbidden();
    $this->withHeaders(partBearer($this->sam, 'read', 'create', 'update'))->deleteJson($parts.'/'.$part->id)->assertForbidden();
    $this->withHeaders(partBearer($this->sam, 'create', 'update', 'delete'))->getJson($parts.'/'.$part->id.'/terms')->assertForbidden();
    $this->withHeaders(partBearer($this->sam, 'read', 'update', 'delete'))->postJson($parts.'/'.$part->id.'/terms', $termBody)->assertForbidden();
    $this->withHeaders(partBearer($this->sam, 'read', 'create', 'update'))->deleteJson($parts.'/'.$part->id.'/terms/'.$term->id)->assertForbidden();

    // The ability is checked before the id is looked up, so a token learns nothing about which ids exist.
    $this->withHeaders(partBearer($this->sam, 'read', 'create'))->deleteJson($parts.'/999999999')->assertForbidden();
    $this->withHeaders(partBearer($this->sam, 'read', 'create'))->deleteJson($parts.'/'.$this->foreignPart->id.'/terms/'.$this->foreignTerm->id)->assertForbidden();

    expect($part->fresh())->not->toBeNull()
        ->and($term->fresh())->not->toBeNull()
        ->and($this->mortgage->parts()->count())->toBe(1);
});

it('is exposed as mcp tools', function (): void {
    $manifest = resolve(ToolManifest::class);
    $names = [
        'homechecker_mortgage_parts_create' => 'mortgage-parts.store',
        'homechecker_mortgage_parts_update' => 'mortgage-parts.update',
        'homechecker_mortgage_parts_delete' => 'mortgage-parts.destroy',
        'homechecker_mortgage_part_terms_list' => 'mortgage-part-terms.index',
        'homechecker_mortgage_part_terms_create' => 'mortgage-part-terms.store',
        'homechecker_mortgage_part_terms_delete' => 'mortgage-part-terms.destroy',
    ];

    foreach ($names as $name => $route) {
        expect($manifest->tool($name)['route'] ?? null)->toBe($route, $name);
    }
});

it('holds a mortgage to at most twenty parts, counted under its lock', function (): void {
    Event::fake([CostRulesChanged::class]);
    $max = MortgagePart::MAX_PER_MORTGAGE;

    for ($i = 1; $i < $max; $i++) {
        MortgagePart::factory()->for($this->mortgage, 'mortgage')->create(['name' => 'Part '.$i]);
    }

    // The twentieth is still allowed, the twenty-first is not.
    $this->withHeaders(partBearer($this->sam, 'create'))->postJson('/api/v1/mortgage/parts', $this->validPart)->assertCreated();

    $this->withHeaders(partBearer($this->sam, 'create'))
        ->postJson('/api/v1/mortgage/parts', [...$this->validPart, 'name' => 'One too many'])
        ->assertUnprocessable()
        ->assertExactJson(['message' => 'A mortgage has at most 20 loan parts.']);

    expect($this->mortgage->parts()->count())->toBe(20)
        ->and(MortgagePart::query()->where('name', 'One too many')->exists())->toBeFalse();
});

it('holds a part to at most a hundred terms, counted under its lock', function (): void {
    Event::fake([CostRulesChanged::class]);
    $part = MortgagePart::factory()->for($this->mortgage, 'mortgage')->create(['name' => 'Bunden', 'opening_month' => '2000-01-01']);
    $max = MortgagePartTerm::MAX_PER_PART;

    for ($i = 0; $i < $max - 1; $i++) {
        MortgagePartTerm::factory()->for($part, 'part')->create(['valid_from' => CarbonImmutable::parse('2000-01-01')->addMonths($i)->toDateString()]);
    }

    $term = ['rate' => '3.0000', 'monthly_amortisation_minor' => 100000];

    // The hundredth is still allowed, the hundred-and-first is not.
    $this->withHeaders(partBearer($this->sam, 'create'))->postJson('/api/v1/mortgage/parts/'.$part->id.'/terms', [...$term, 'valid_from' => '2030-01-01'])->assertCreated();

    $this->withHeaders(partBearer($this->sam, 'create'))
        ->postJson('/api/v1/mortgage/parts/'.$part->id.'/terms', [...$term, 'valid_from' => '2030-02-01'])
        ->assertUnprocessable()
        ->assertExactJson(['message' => 'A loan part has at most 100 terms.']);

    expect($part->terms()->count())->toBe(100);
});

it('locks the part before it counts its terms', function (): void {
    Event::fake([CostRulesChanged::class]);
    $part = MortgagePart::factory()->for($this->mortgage, 'mortgage')->create(['name' => 'Bunden', 'opening_month' => '2026-08-01']);
    $statements = [];
    DB::listen(function ($query) use (&$statements): void {
        $statements[] = $query->sql;
    });

    $this->withHeaders(partBearer($this->sam, 'create'))
        ->postJson('/api/v1/mortgage/parts/'.$part->id.'/terms', ['valid_from' => '2027-01-01', 'rate' => '3.0000', 'monthly_amortisation_minor' => 100000])
        ->assertCreated();

    $lock = collect($statements)->search(fn (string $sql): bool => str_contains($sql, 'from "mortgage_parts"') && str_ends_with($sql, 'for update'));
    $insert = collect($statements)->search(fn (string $sql): bool => str_starts_with($sql, 'insert into "mortgage_part_terms"'));
    // The count that guards the cap is the last one before the insert (validation counts too, for the unique rule).
    $count = collect($statements)->take((int) $insert)->keys()->last(fn (int $index): bool => str_contains($statements[$index], 'count(*)') && str_contains($statements[$index], 'from "mortgage_part_terms"'));

    expect($lock)->toBeInt()
        ->and($count)->toBeInt()
        ->and($lock)->toBeLessThan($count);
});

it('keeps a binding end before the opening month out of the database as well', function (): void {
    $part = MortgagePart::factory()->for($this->mortgage, 'mortgage')->fixed('2029-08-31')->create(['opening_month' => '2026-08-01']);

    // The same day as the opening month is allowed, the day before is not.
    DB::table('mortgage_parts')->where('id', $part->id)->update(['rate_binding_ends_on' => '2026-08-01']);

    expect(fn () => DB::table('mortgage_parts')->where('id', $part->id)->update(['rate_binding_ends_on' => '2026-07-31']))
        ->toThrow(QueryException::class, 'mortgage_parts_binding_not_before_opening');
});
