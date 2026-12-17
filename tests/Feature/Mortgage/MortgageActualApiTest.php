<?php

declare(strict_types=1);

use App\Audit\Audit;
use App\Costs\Events\CostRulesChanged;
use App\Households\Household;
use App\Mcp\ToolManifest;
use App\Models\User;
use App\Mortgage\Events\MortgageActualSaved;
use App\Mortgage\Mortgage;
use App\Mortgage\MortgageActual;
use App\Mortgage\MortgagePart;
use App\Mortgage\MortgagePartTerm;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

beforeEach(function (): void {
    $this->travelTo('2026-12-17 10:00:00');

    $this->household = Household::factory()->create(['name' => 'Home', 'base_currency' => 'SEK']);
    $this->sam = User::factory()->inHousehold($this->household)->create(['name' => 'Sam', 'locale' => 'en']);
    $this->alex = User::factory()->inHousehold($this->household)->create(['name' => 'Alex']);
    $this->household->update(['payer_id' => $this->sam->id]);
    $this->mortgage = Mortgage::factory()->for($this->household)->create(['name' => 'Bolånet']);
    $this->part = MortgagePart::factory()->for($this->mortgage, 'mortgage')->create(['name' => 'Bunden', 'opening_month' => '2026-08-01', 'opening_balance_minor' => 230000000]);
    MortgagePartTerm::factory()->for($this->part, 'part')->create(['valid_from' => '2026-08-01', 'rate' => '3.0500', 'monthly_amortisation_minor' => 400000]);

    $this->otherHousehold = Household::factory()->create(['name' => 'Other', 'base_currency' => 'EUR']);
    $this->stranger = User::factory()->inHousehold($this->otherHousehold)->create(['name' => 'Stranger']);
    $this->foreignMortgage = Mortgage::factory()->for($this->otherHousehold)->create(['name' => 'Secret loan']);
    $this->foreignPart = MortgagePart::factory()->for($this->foreignMortgage, 'mortgage')->create(['name' => 'Secret part']);
    $this->foreignActual = MortgageActual::factory()->for($this->foreignPart, 'part')->create(['month' => '2026-08-01', 'interest_minor' => 111, 'amortisation_minor' => 222]);

    $this->body = ['interest_minor' => 590000, 'amortisation_minor' => 410000, 'note' => 'From the bank statement'];
});

/**
 * @return array<string, string>
 */
function actualBearer(User $user, string ...$abilities): array
{
    // The test app is reused between requests; forget the user the last token resolved to.
    resolve('auth')->forgetGuards();

    return ['Authorization' => 'Bearer '.$user->createToken('t', array_values($abilities))->plainTextToken];
}

it('stores an actual and replaces it', function (): void {
    $url = '/api/v1/mortgage/parts/'.$this->part->id.'/actuals/2026-08';

    $this->withHeaders(actualBearer($this->sam, 'update'))->putJson($url, $this->body)
        ->assertCreated()
        ->assertJsonPath('data.mortgage_part_id', $this->part->id)
        ->assertJsonPath('data.month', '2026-08')
        ->assertJsonPath('data.interest', ['minor' => 590000, 'currency' => 'SEK'])
        ->assertJsonPath('data.amortisation', ['minor' => 410000, 'currency' => 'SEK'])
        ->assertJsonPath('data.payment.minor', 1000000)
        ->assertJsonPath('data.note', 'From the bank statement');

    $this->withHeaders(actualBearer($this->alex, 'update'))->putJson($url, ['interest_minor' => 591000, 'amortisation_minor' => 410000])
        ->assertOk()
        ->assertJsonPath('data.interest.minor', 591000)
        ->assertJsonPath('data.note', null);

    $actual = MortgageActual::query()->where('mortgage_part_id', $this->part->id)->get();

    expect($actual)->toHaveCount(1)
        ->and($actual->first()->month->toDateString())->toBe('2026-08-01')
        ->and($actual->first()->interest_minor)->toBe(591000)
        ->and($actual->first()->amortisation_minor)->toBe(410000)
        ->and($actual->first()->note)->toBeNull();

    $this->withHeaders(actualBearer($this->sam, 'update'))->putJson('/api/v1/mortgage/parts/'.$this->part->id.'/actuals/2026-09', ['interest_minor' => 0, 'amortisation_minor' => 0])->assertCreated();
    $this->withHeaders(actualBearer($this->sam, 'read'))->getJson('/api/v1/mortgage/parts/'.$this->part->id.'/actuals')
        ->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('data.0.month', '2026-09')
        ->assertJsonPath('data.1.month', '2026-08');
});

it('deletes an actual', function (): void {
    Event::fake([CostRulesChanged::class]);
    MortgageActual::factory()->for($this->part, 'part')->create(['month' => '2026-08-01']);

    $this->withHeaders(actualBearer($this->sam, 'delete'))->deleteJson('/api/v1/mortgage/parts/'.$this->part->id.'/actuals/2026-08')->assertNoContent();
    $this->withHeaders(actualBearer($this->sam, 'delete'))->deleteJson('/api/v1/mortgage/parts/'.$this->part->id.'/actuals/2026-08')->assertNotFound();

    expect(MortgageActual::query()->where('mortgage_part_id', $this->part->id)->count())->toBe(0);
    // Later months were planned on the balance the actual gave, so the open months from its month on plan again.
    Event::assertDispatched(fn (CostRulesChanged $event): bool => $event->fromMonth->toDateString() === '2026-08-01' && $event->household->is($this->household));
});

it('announces a saved actual', function (): void {
    Event::fake([MortgageActualSaved::class]);

    $this->withHeaders(actualBearer($this->sam, 'update'))->putJson('/api/v1/mortgage/parts/'.$this->part->id.'/actuals/2026-08', $this->body)->assertCreated();
    $this->withHeaders(actualBearer($this->sam, 'update'))->putJson('/api/v1/mortgage/parts/'.$this->part->id.'/actuals/2026-08', $this->body)->assertOk();

    Event::assertDispatchedTimes(MortgageActualSaved::class, 2);
});

it('rejects a future month and negative amounts', function (): void {
    $url = '/api/v1/mortgage/parts/'.$this->part->id.'/actuals/';
    $bearer = actualBearer($this->sam, 'update');

    // A month that has not begun.
    $this->withHeaders($bearer)->putJson($url.'2027-01', $this->body)->assertUnprocessable()->assertJsonValidationErrors('month');
    // Before the part opened, and outside the years the mortgage holds.
    $this->withHeaders($bearer)->putJson($url.'2026-07', $this->body)->assertUnprocessable()->assertJsonValidationErrors('month');
    $this->withHeaders($bearer)->putJson($url.'1899-12', $this->body)->assertUnprocessable()->assertJsonValidationErrors('month');
    $this->withHeaders($bearer)->putJson($url.'2101-01', $this->body)->assertUnprocessable()->assertJsonValidationErrors('month');
    // The current month is fine.
    $this->withHeaders($bearer)->putJson($url.'2026-12', $this->body)->assertCreated();

    foreach ([-1, 1_000_000_000_001, 5.5, '+5', ' 5x', '1e2', true, null, [5]] as $bad) {
        $this->withHeaders($bearer)->putJson($url.'2026-08', ['interest_minor' => $bad, 'amortisation_minor' => 1])->assertUnprocessable()->assertJsonValidationErrors('interest_minor');
        $this->withHeaders($bearer)->putJson($url.'2026-08', ['interest_minor' => 1, 'amortisation_minor' => $bad])->assertUnprocessable()->assertJsonValidationErrors('amortisation_minor');
    }

    // An integer that is written as a float is no integer.
    $this->withHeaders($bearer)->call('PUT', $url.'2026-08', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_AUTHORIZATION' => $bearer['Authorization']], '{"interest_minor":5.0,"amortisation_minor":1}')->assertUnprocessable();
    $this->withHeaders($bearer)->putJson($url.'2026-08', ['amortisation_minor' => 1])->assertUnprocessable()->assertJsonValidationErrors('interest_minor');
    $this->withHeaders($bearer)->putJson($url.'2026-08', [...$this->body, 'note' => str_repeat('x', 1001)])->assertUnprocessable()->assertJsonValidationErrors('note');
    $this->withHeaders($bearer)->putJson($url.'2026-08', ['interest_minor' => 1_000_000_000_000, 'amortisation_minor' => 0])->assertCreated();

    // A month that is not a month at all is not found, and never a server error.
    foreach (['2026-13', '2026-8', '2026-08-01', '0999-01', 'abc', '2026-00'] as $bad) {
        $this->withHeaders($bearer)->putJson($url.$bad, $this->body)->assertNotFound();
    }

    expect(MortgageActual::query()->where('mortgage_part_id', $this->part->id)->orderBy('month')->pluck('month')->map(fn ($month): string => $month->toDateString())->all())->toBe(['2026-08-01', '2026-12-01']);
});

it('does not reach a part of another household', function (): void {
    $bearer = actualBearer($this->sam, 'read', 'update', 'delete');
    $url = '/api/v1/mortgage/parts/'.$this->foreignPart->id.'/actuals';

    $this->withHeaders($bearer)->getJson($url)->assertNotFound();
    $this->withHeaders($bearer)->putJson($url.'/2026-08', $this->body)->assertNotFound();
    $this->withHeaders($bearer)->deleteJson($url.'/2026-08')->assertNotFound();

    expect($this->foreignActual->fresh()->interest_minor)->toBe(111)
        ->and(MortgageActual::query()->count())->toBe(1);
});

it('carries the balance forward from an actual in the projection', function (): void {
    // The bank amortised 1 000 000 öre more than planned in August: the balance after it is 229 000 000.
    $this->withHeaders(actualBearer($this->sam, 'update'))
        ->putJson('/api/v1/mortgage/parts/'.$this->part->id.'/actuals/2026-08', ['interest_minor' => 600000, 'amortisation_minor' => 1000000])
        ->assertCreated();

    $this->withHeaders(actualBearer($this->sam, 'read'))->getJson('/api/v1/mortgage/projection?until=2026-09&parts=1')
        ->assertOk()
        ->assertJsonPath('data.months.0.month', '2026-08')
        ->assertJsonPath('data.months.0.interest.minor', 600000)
        ->assertJsonPath('data.months.0.amortisation.minor', 1000000)
        ->assertJsonPath('data.months.0.balance.minor', 229000000)
        // 229 000 000 x 3.05 % / 12 = 582 041.67, so 582 042 öre, then the planned 400 000.
        ->assertJsonPath('data.months.1.interest.minor', 582042)
        ->assertJsonPath('data.months.1.balance.minor', 228600000);
});

it('refuses to delete a part that has actuals', function (): void {
    MortgageActual::factory()->for($this->part, 'part')->create(['month' => '2026-08-01']);

    expect($this->part->hasActuals())->toBeTrue();

    $this->withHeaders(actualBearer($this->sam, 'delete'))->deleteJson('/api/v1/mortgage/parts/'.$this->part->id)
        ->assertConflict()
        ->assertJsonPath('message', 'A part the bank has reported actuals for cannot be deleted.');

    expect(MortgagePart::query()->whereKey($this->part->id)->exists())->toBeTrue();

    $this->withHeaders(actualBearer($this->sam, 'delete'))->deleteJson('/api/v1/mortgage/parts/'.$this->part->id.'/actuals/2026-08')->assertNoContent();
    $this->withHeaders(actualBearer($this->sam, 'delete'))->deleteJson('/api/v1/mortgage/parts/'.$this->part->id)->assertNoContent();
});

it('takes the lock of the part before it looks for the months actual', function (): void {
    $queries = [];
    DB::listen(function ($query) use (&$queries): void {
        $queries[] = $query->sql;
    });

    $this->withHeaders(actualBearer($this->sam, 'update'))->putJson('/api/v1/mortgage/parts/'.$this->part->id.'/actuals/2026-08', $this->body)->assertCreated();
    $this->withHeaders(actualBearer($this->sam, 'update'))->putJson('/api/v1/mortgage/parts/'.$this->part->id.'/actuals/2026-08', $this->body)->assertOk();

    $locks = collect($queries)->filter(fn (string $sql): bool => str_contains($sql, 'from "mortgage_parts"') && str_contains($sql, 'for update'));

    // One lock per request, so two puts of one month run one after the other and the second replaces the first.
    expect($locks)->toHaveCount(2)
        ->and(MortgageActual::query()->where('mortgage_part_id', $this->part->id)->count())->toBe(1);
});

it('answers 409, not 500, when a put loses the unique index to another request', function (): void {
    // Only the index is left to decide when the lock was not enough (a row slipped in between the look and the insert).
    MortgageActual::creating(function (MortgageActual $actual): void {
        static $slipped = false;

        if ($slipped) {
            return;
        }

        $slipped = true;
        DB::table('mortgage_actuals')->insert(['mortgage_part_id' => $actual->mortgage_part_id, 'month' => $actual->month->toDateString(), 'interest_minor' => 1, 'amortisation_minor' => 1, 'created_at' => now(), 'updated_at' => now()]);
    });

    $this->withHeaders(actualBearer($this->sam, 'update'))->putJson('/api/v1/mortgage/parts/'.$this->part->id.'/actuals/2026-09', $this->body)->assertConflict();
});

it('is audited', function (): void {
    $url = '/api/v1/mortgage/parts/'.$this->part->id.'/actuals/2026-08';

    $this->withHeaders(actualBearer($this->sam, 'update'))->putJson($url, $this->body)->assertCreated();
    $this->withHeaders(actualBearer($this->alex, 'update'))->putJson($url, ['interest_minor' => 591000, 'amortisation_minor' => 410000, 'note' => 'Corrected'])->assertOk();
    $this->withHeaders(actualBearer($this->sam, 'delete'))->deleteJson($url)->assertNoContent();

    $audits = Audit::query()->where('auditable_type', 'mortgage_actual')->where('household_id', $this->household->id)->orderBy('id')->get();

    expect($audits->pluck('event')->all())->toBe(['created', 'updated', 'deleted'])
        ->and($audits[0]->channel)->toBe('api')
        ->and($audits[0]->household_id)->toBe($this->household->id)
        ->and($audits[0]->user_id)->toBe($this->sam->id)
        ->and($audits[0]->token_id)->not->toBeNull()
        ->and($audits[0]->new_values)->toMatchArray(['mortgage_part_id' => $this->part->id, 'month' => '2026-08-01', 'interest_minor' => 590000, 'amortisation_minor' => 410000, 'note' => 'From the bank statement'])
        ->and($audits[1]->old_values)->toMatchArray(['interest_minor' => 590000, 'note' => 'From the bank statement'])
        ->and($audits[1]->new_values)->toMatchArray(['interest_minor' => 591000, 'note' => 'Corrected'])
        ->and($audits[1]->user_id)->toBe($this->alex->id)
        ->and($audits[2]->old_values)->toMatchArray(['interest_minor' => 591000]);
});

it('requires the matching ability', function (): void {
    $url = '/api/v1/mortgage/parts/'.$this->part->id.'/actuals';
    MortgageActual::factory()->for($this->part, 'part')->create(['month' => '2026-08-01']);

    $this->withHeaders(actualBearer($this->sam, 'create', 'update', 'delete'))->getJson($url)->assertForbidden();
    $this->withHeaders(actualBearer($this->sam, 'read', 'create', 'delete'))->putJson($url.'/2026-09', $this->body)->assertForbidden();
    $this->withHeaders(actualBearer($this->sam, 'read', 'create', 'update'))->deleteJson($url.'/2026-08')->assertForbidden();

    // The ability is checked before the id is looked up, so a token learns nothing about which ids exist.
    $this->withHeaders(actualBearer($this->sam, 'read', 'create'))->putJson('/api/v1/mortgage/parts/'.$this->foreignPart->id.'/actuals/2026-08', $this->body)->assertForbidden();

    expect(MortgageActual::query()->where('mortgage_part_id', $this->part->id)->count())->toBe(1);
});

it('is exposed as mcp tools', function (): void {
    $manifest = resolve(ToolManifest::class);
    $names = [
        'homechecker_mortgage_actuals_list' => 'mortgage-actuals.index',
        'homechecker_mortgage_actuals_update' => 'mortgage-actuals.update',
        'homechecker_mortgage_actuals_delete' => 'mortgage-actuals.destroy',
    ];

    foreach ($names as $name => $route) {
        expect($manifest->tool($name)['route'] ?? null)->toBe($route, $name);
    }
});
