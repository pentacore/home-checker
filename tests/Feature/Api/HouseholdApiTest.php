<?php

declare(strict_types=1);

use App\Households\Household;
use App\Households\MemberIncome;
use App\Models\User;
use App\Money\Money;
use Illuminate\Foundation\Http\Middleware\TrimStrings;
use Illuminate\Support\Facades\DB;

beforeEach(function (): void {
    $this->household = Household::factory()->create(['name' => 'Home']);
    $this->sam = User::factory()->inHousehold($this->household)->create(['name' => 'Sam', 'locale' => 'sv']);
    $this->alex = User::factory()->inHousehold($this->household)->create(['name' => 'Alex', 'locale' => 'en']);
    $this->household->update(['payer_id' => $this->sam->id]);

    $this->otherHousehold = Household::factory()->create(['name' => 'Other']);
    $this->stranger = User::factory()->inHousehold($this->otherHousehold)->create(['name' => 'Stranger']);
});

/**
 * @return array<string, string>
 */
function bearer(User $user, string ...$abilities): array
{
    // The test app is reused between requests; forget the user the last token resolved to.
    resolve('auth')->forgetGuards();

    return ['Authorization' => 'Bearer '.$user->createToken('t', array_values($abilities))->plainTextToken];
}

it('shows the signed in user', function (): void {
    $this->withHeaders(bearer($this->sam, 'read'))
        ->getJson('/api/v1/me')
        ->assertOk()
        ->assertExactJson(['data' => [
            'id' => $this->sam->id,
            'name' => 'Sam',
            'email' => $this->sam->email,
            'locale' => 'sv',
            'role' => 'manager',
            'household_id' => $this->household->id,
        ]]);
});

it('updates the locale of the signed in user', function (): void {
    $this->withHeaders(bearer($this->sam, 'update'))
        ->patchJson('/api/v1/me', ['locale' => 'en'])
        ->assertOk()
        ->assertJsonPath('data.locale', 'en');

    expect($this->sam->fresh()->locale)->toBe('en');
});

it('rejects a locale the app has no translations for', function (): void {
    $this->withHeaders(bearer($this->sam, 'update'))
        ->patchJson('/api/v1/me', ['locale' => 'de'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['locale']);

    expect($this->sam->fresh()->locale)->toBe('sv');
});

it('shows the household with its members and the rounding as money', function (): void {
    $this->withHeaders(bearer($this->alex, 'read'))
        ->getJson('/api/v1/household')
        ->assertOk()
        ->assertExactJson(['data' => [
            'id' => $this->household->id,
            'name' => 'Home',
            'base_currency' => 'SEK',
            'payer_id' => $this->sam->id,
            'transfer_rounding' => ['minor' => 10000, 'currency' => 'SEK'],
            'members' => [
                ['id' => $this->sam->id, 'name' => 'Sam', 'locale' => 'sv', 'role' => 'manager', 'active' => true],
                ['id' => $this->alex->id, 'name' => 'Alex', 'locale' => 'en', 'role' => 'manager', 'active' => true],
            ],
        ]]);
});

it('never shows another household or its members', function (): void {
    $response = $this->withHeaders(bearer($this->stranger, 'read'))
        ->getJson('/api/v1/household')
        ->assertOk()
        ->assertJsonPath('data.id', $this->otherHousehold->id);

    expect(collect($response->json('data.members'))->pluck('id')->all())->toBe([$this->stranger->id])
        ->and($response->getContent())->not->toContain('Sam')->not->toContain('Alex');
});

it('updates the payer and the transfer rounding', function (): void {
    // The two share the costs from then on, so both need an income.
    MemberIncome::factory()->for($this->sam)->create(['valid_from' => '2020-01-01']);
    MemberIncome::factory()->for($this->alex)->create(['valid_from' => '2020-01-01']);

    $this->withHeaders(bearer($this->sam, 'update'))
        ->patchJson('/api/v1/household', ['payer_id' => $this->alex->id, 'transfer_rounding_minor' => 5000])
        ->assertOk()
        ->assertJsonPath('data.payer_id', $this->alex->id)
        ->assertJsonPath('data.transfer_rounding', ['minor' => 5000, 'currency' => 'SEK']);

    $household = $this->household->fresh();

    expect($household->payer_id)->toBe($this->alex->id)
        ->and($household->transfer_rounding_minor)->toBe(5000);
});

it('changes only the household fields that are sent', function (): void {
    $this->withHeaders(bearer($this->sam, 'update'))
        ->patchJson('/api/v1/household', ['transfer_rounding_minor' => 2500])
        ->assertOk();

    $household = $this->household->fresh();

    expect($household->payer_id)->toBe($this->sam->id)
        ->and($household->transfer_rounding_minor)->toBe(2500);
});

it('rejects a payer from another household', function (): void {
    $this->withHeaders(bearer($this->sam, 'update'))
        ->patchJson('/api/v1/household', ['payer_id' => $this->stranger->id])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['payer_id']);

    expect($this->household->fresh()->payer_id)->toBe($this->sam->id);
});

it('rejects a payer that does not exist', function (): void {
    $this->withHeaders(bearer($this->sam, 'update'))
        ->patchJson('/api/v1/household', ['payer_id' => 999999])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['payer_id']);
});

it('rejects a null payer and a transfer rounding below one', function (): void {
    $this->withHeaders(bearer($this->sam, 'update'))
        ->patchJson('/api/v1/household', ['payer_id' => null, 'transfer_rounding_minor' => 0])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['payer_id', 'transfer_rounding_minor']);
});

it('adds an income and lists it', function (): void {
    $this->withHeaders(bearer($this->sam, 'create'))
        ->postJson('/api/v1/members/'.$this->sam->id.'/incomes', [
            'amount_minor' => 3640000,
            'currency' => 'SEK',
            'valid_from' => '2026-08-01',
        ])
        ->assertCreated()
        ->assertJsonPath('data.amount', ['minor' => 3640000, 'currency' => 'SEK'])
        ->assertJsonPath('data.valid_from', '2026-08-01');

    expect(MemberIncome::query()->count())->toBe(1);

    $this->withHeaders(bearer($this->sam, 'read'))
        ->getJson('/api/v1/members/'.$this->sam->id.'/incomes')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.amount', ['minor' => 3640000, 'currency' => 'SEK'])
        ->assertJsonPath('data.0.valid_from', '2026-08-01');
});

it('lists the newest income version first', function (): void {
    MemberIncome::factory()->create(['user_id' => $this->alex->id, 'amount' => Money::of(100, 'SEK'), 'valid_from' => '2025-01-01']);
    MemberIncome::factory()->create(['user_id' => $this->alex->id, 'amount' => Money::of(200, 'SEK'), 'valid_from' => '2026-01-01']);

    $response = $this->withHeaders(bearer($this->sam, 'read'))
        ->getJson('/api/v1/members/'.$this->alex->id.'/incomes')
        ->assertOk();

    expect(collect($response->json('data'))->pluck('valid_from')->all())->toBe(['2026-01-01', '2025-01-01']);
});

it('lets either member add an income for the other', function (): void {
    $this->withHeaders(bearer($this->sam, 'create'))
        ->postJson('/api/v1/members/'.$this->alex->id.'/incomes', [
            'amount_minor' => 3100000,
            'currency' => 'SEK',
            'valid_from' => '2026-08-01',
        ])
        ->assertCreated();

    expect(MemberIncome::query()->where('user_id', $this->alex->id)->count())->toBe(1);
});

it('rejects a second income for the same member and date', function (): void {
    $payload = ['amount_minor' => 3640000, 'currency' => 'SEK', 'valid_from' => '2026-08-01'];

    $this->withHeaders(bearer($this->sam, 'create'))
        ->postJson('/api/v1/members/'.$this->sam->id.'/incomes', $payload)
        ->assertCreated();

    $this->withHeaders(bearer($this->sam, 'create'))
        ->postJson('/api/v1/members/'.$this->sam->id.'/incomes', [...$payload, 'amount_minor' => 4000000])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['valid_from']);

    expect(MemberIncome::query()->count())->toBe(1);
});

it('allows the same date for a different member', function (): void {
    MemberIncome::factory()->create(['user_id' => $this->alex->id, 'valid_from' => '2026-08-01']);

    $this->withHeaders(bearer($this->sam, 'create'))
        ->postJson('/api/v1/members/'.$this->sam->id.'/incomes', [
            'amount_minor' => 3640000,
            'currency' => 'SEK',
            'valid_from' => '2026-08-01',
        ])
        ->assertCreated();
});

it('answers 422, not 500, to an income currency with a trailing newline', function (): void {
    // Laravel trims input before validation; without that the rule itself must still refuse the newline.
    $this->withoutMiddleware(TrimStrings::class);

    $this->withHeaders(bearer($this->sam, 'create'))
        ->postJson('/api/v1/members/'.$this->sam->id.'/incomes', ['amount_minor' => 3640000, 'currency' => "SEK\n", 'valid_from' => '2026-08-01'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['currency']);

    expect(MemberIncome::query()->count())->toBe(0);
});

it('rejects a negative income', function (): void {
    $this->withHeaders(bearer($this->sam, 'create'))
        ->postJson('/api/v1/members/'.$this->sam->id.'/incomes', [
            'amount_minor' => -1,
            'currency' => 'SEK',
            'valid_from' => '2026-08-01',
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['amount_minor']);
});

it('rejects an income that does not fit in a bigint', function (): void {
    $this->withHeaders(bearer($this->sam, 'create'))
        ->postJson('/api/v1/members/'.$this->sam->id.'/incomes', [
            'amount_minor' => 9223372036854775808,
            'currency' => 'SEK',
            'valid_from' => '2026-08-01',
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['amount_minor']);
});

it('rejects an income in a currency other than the household base currency', function (string $currency): void {
    $this->withHeaders(bearer($this->alex, 'create'))
        ->postJson('/api/v1/members/'.$this->alex->id.'/incomes', [
            'amount_minor' => 100,
            'currency' => $currency,
            'valid_from' => '2026-08-01',
        ])
        ->assertUnprocessable()
        ->assertJsonPath('errors.currency.0', 'The selected currency is invalid.');

    expect(MemberIncome::query()->count())->toBe(0);
})->with(['USD', 'EUR']);

it('rejects a malformed currency and date', function (string $currency, string $date): void {
    $this->withHeaders(bearer($this->sam, 'create'))
        ->postJson('/api/v1/members/'.$this->sam->id.'/incomes', [
            'amount_minor' => 100,
            'currency' => $currency,
            'valid_from' => $date,
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['currency', 'valid_from']);
})->with([
    'lowercase and slashes' => ['sek', '2026/08/01'],
    'too long and day first' => ['SEKK', '01-08-2026'],
    'two letters and a time' => ['SE', '2026-08-01 10:00'],
]);

it('answers 404 for a member of another household', function (): void {
    $this->withHeaders(bearer($this->sam, 'read', 'create'))
        ->getJson('/api/v1/members/'.$this->stranger->id.'/incomes')
        ->assertNotFound();

    $this->withHeaders(bearer($this->sam, 'create'))
        ->postJson('/api/v1/members/'.$this->stranger->id.'/incomes', [
            'amount_minor' => 100,
            'currency' => 'SEK',
            'valid_from' => '2026-08-01',
        ])
        ->assertNotFound();

    expect(MemberIncome::query()->count())->toBe(0);
});

it('answers 404 for a member that does not exist or is not a number', function (string $member): void {
    $this->withHeaders(bearer($this->sam, 'read'))
        ->getJson('/api/v1/members/'.$member.'/incomes')
        ->assertNotFound();
})->with(['999999', 'abc']);

it('answers 404 for a member id too large for a bigint', function (): void {
    $this->withHeaders(bearer($this->sam, 'read'))
        ->getJson('/api/v1/members/99999999999999999999/incomes')
        ->assertNotFound();
});

it('does not list the incomes of another household', function (): void {
    MemberIncome::factory()->create(['user_id' => $this->stranger->id]);

    $this->withHeaders(bearer($this->stranger, 'read'))
        ->getJson('/api/v1/members/'.$this->stranger->id.'/incomes')
        ->assertOk()
        ->assertJsonCount(1, 'data');

    $this->withHeaders(bearer($this->sam, 'read'))
        ->getJson('/api/v1/members/'.$this->sam->id.'/incomes')
        ->assertOk()
        ->assertJsonCount(0, 'data');
});

it('answers an unknown member with a plain not found message and no class name', function (): void {
    $response = $this->withHeaders(bearer($this->alex, 'read'))
        ->getJson('/api/v1/members/999999/incomes')
        ->assertNotFound()
        ->assertExactJson(['message' => 'Not found.']);

    expect($response->getContent())->not->toContain('App\\')->not->toContain('No query results');
});

it('answers an unknown api path and a member of another household with the same message', function (): void {
    $this->withHeaders(bearer($this->alex, 'read'))
        ->getJson('/api/v1/nothing-here')
        ->assertNotFound()
        ->assertExactJson(['message' => 'Not found.']);

    $this->withHeaders(bearer($this->alex, 'read'))
        ->getJson('/api/v1/members/'.$this->stranger->id.'/incomes')
        ->assertNotFound()
        ->assertExactJson(['message' => 'Not found.']);
});

it('translates the not found message for the user', function (): void {
    $this->withHeaders(bearer($this->sam, 'read'))
        ->getJson('/api/v1/members/999999/incomes')
        ->assertNotFound()
        ->assertExactJson(['message' => 'Hittades inte.']);
});

it('answers 409 when an income is inserted by a concurrent request after validation', function (): void {
    // The validation rule passes; a second request then wins the unique index (user_id, valid_from) before the insert.
    MemberIncome::creating(function (MemberIncome $income): void {
        DB::table('member_incomes')->insert([
            'user_id' => $income->user_id,
            'valid_from' => '2026-08-01',
            'amount_minor' => 1,
            'currency' => 'SEK',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    });

    $response = $this->withHeaders(bearer($this->alex, 'create'))
        ->postJson('/api/v1/members/'.$this->alex->id.'/incomes', [
            'amount_minor' => 3640000,
            'currency' => 'SEK',
            'valid_from' => '2026-08-01',
        ])
        ->assertStatus(409)
        ->assertExactJson(['message' => 'This entry already exists.']);

    expect($response->getContent())->not->toContain('SQLSTATE')->not->toContain('member_incomes');
});

it('answers 422, not 500, to an income that starts in year 0', function (): void {
    $this->withHeaders(bearer($this->sam, 'create'))
        ->postJson('/api/v1/members/'.$this->sam->id.'/incomes', ['amount_minor' => 3640000, 'currency' => 'SEK', 'valid_from' => '0000-01-01'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['valid_from']);

    expect(MemberIncome::query()->count())->toBe(0);
});
