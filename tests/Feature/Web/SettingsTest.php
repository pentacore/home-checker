<?php

declare(strict_types=1);

use App\Households\Household;
use App\Households\MemberIncome;
use App\Models\User;
use Illuminate\Support\Facades\Date;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Sanctum\PersonalAccessToken;
use Tests\TestCase;

beforeEach(function (): void {
    $this->household = Household::factory()->create(['name' => 'Home']);
    $this->sam = User::factory()->inHousehold($this->household)->create(['name' => 'Sam', 'locale' => 'sv']);
    $this->alex = User::factory()->inHousehold($this->household)->create(['name' => 'Alex', 'locale' => 'sv']);
    $this->household->update(['payer_id' => $this->sam->id]);
    MemberIncome::factory()->create(['user_id' => $this->sam->id]);
    MemberIncome::factory()->create(['user_id' => $this->alex->id]);

    $this->otherHousehold = Household::factory()->create(['name' => 'Other']);
    $this->stranger = User::factory()->inHousehold($this->otherHousehold)->create(['name' => 'Stranger']);
    MemberIncome::factory()->create(['user_id' => $this->stranger->id]);
});

/**
 * The headers a first-party browser session sends to the API: the session cookie is the credential, the CSRF
 * token and a same-origin Origin and Referer make the request stateful.
 *
 * @return array<string, string>
 */
function sessionApiHeaders(): array
{
    return [
        'Origin' => 'http://localhost',
        'Referer' => 'http://localhost/settings/household',
        'X-CSRF-TOKEN' => 'csrf-token',
    ];
}

/**
 * Signs the user in with the password confirmed, as the token pages require.
 */
function signedInAndConfirmed(User $user): TestCase
{
    return test()->actingAs($user)->withSession([
        '_token' => 'csrf-token',
        'auth.password_confirmed_at' => Date::now()->getTimestamp(),
    ]);
}

/**
 * Creates a token through the page and returns the plain text token flashed on the redirect target.
 *
 * @param  list<string>  $abilities
 */
function createTokenThroughThePage(User $user, array $abilities, string $name = 'Claude'): string
{
    signedInAndConfirmed($user)
        ->post('/settings/api-tokens', ['name' => $name, 'abilities' => $abilities])
        ->assertRedirect('/settings/api-tokens');

    $plain = '';
    signedInAndConfirmed($user)->get('/settings/api-tokens')->assertInertia(function (Assert $page) use (&$plain): void {
        $plain = (string) $page->toArray()['flash']['newToken']['token'];
    });

    return $plain;
}

it('shows only the household of the signed in user on the household page', function (): void {
    $this->actingAs($this->sam)
        ->get('/settings/household')
        ->assertOk()
        ->assertInertia(fn (Assert $page): Assert => $page
            ->component('settings/Household')
            ->where('household.data.id', $this->household->id)
            ->where('household.data.name', 'Home')
            ->where('household.data.payer_id', $this->sam->id)
            ->where('household.data.partner_rounding.minor', 10000)
            ->where('household.data.partner_rounding.currency', 'SEK')
            ->has('household.data.members', 2)
            ->where('household.data.members.0.name', 'Sam')
            ->where('household.data.members.1.name', 'Alex')
            ->has('memberIncomes', 2)
            ->where('memberIncomes.0.member_id', $this->sam->id)
            ->where('memberIncomes.0.incomes.0.amount.minor', 3800000)
            ->where('memberIncomes.1.member_id', $this->alex->id)
            ->where('me.data.id', $this->sam->id)
            ->where('me.data.locale', 'sv'));
});

it('does not leak the other household to the signed in user', function (): void {
    $response = $this->actingAs($this->sam)->get('/settings/household')->assertOk();

    expect($response->getContent())->not->toContain('Stranger')
        ->and($response->getContent())->not->toContain('"Other"');
});

it('shows an empty household page for a user outside any household', function (): void {
    $this->actingAs(User::factory()->create())
        ->get('/settings/household')
        ->assertOk()
        ->assertInertia(fn (Assert $page): Assert => $page
            ->component('settings/Household')
            ->where('household', null)
            ->where('memberIncomes', []));
});

it('changes the language of a member through the api and the next page carries the new locale', function (): void {
    $this->actingAs($this->sam)
        ->withSession(['_token' => 'csrf-token'])
        ->withHeaders(sessionApiHeaders())
        ->patchJson('/api/v1/me', ['locale' => 'en'])
        ->assertOk()
        ->assertJsonPath('data.locale', 'en');

    expect($this->sam->fresh()->locale)->toBe('en');

    $this->actingAs($this->sam->fresh())
        ->get('/settings/household')
        ->assertInertia(fn (Assert $page): Assert => $page
            ->where('locale', 'en')
            ->where('me.data.locale', 'en')
            ->where('translations.Settings', 'Settings'));
});

it('redirects guests away from the settings pages', function (string $method, string $uri): void {
    $this->call($method, $uri)->assertRedirect('/login');
})->with([
    'household' => ['GET', '/settings/household'],
    'tokens' => ['GET', '/settings/api-tokens'],
    'create token' => ['POST', '/settings/api-tokens'],
    'revoke token' => ['DELETE', '/settings/api-tokens/1'],
]);

it('asks for the password before showing the token page', function (): void {
    $this->actingAs($this->sam)
        ->get('/settings/api-tokens')
        ->assertRedirect('/user/confirm-password');
});

it('asks for the password before creating or revoking a token', function (): void {
    $token = $this->sam->createToken('t', ['read']);

    $this->actingAs($this->sam)
        ->post('/settings/api-tokens', ['name' => 'Claude', 'abilities' => ['read']])
        ->assertRedirect('/user/confirm-password');

    $this->actingAs($this->sam)
        ->delete('/settings/api-tokens/'.$token->accessToken->id)
        ->assertRedirect('/user/confirm-password');

    expect(PersonalAccessToken::query()->count())->toBe(1)
        ->and(PersonalAccessToken::query()->whereKey($token->accessToken->id)->exists())->toBeTrue();
});

it('creates a token with exactly the chosen abilities and shows the plain token once', function (): void {
    signedInAndConfirmed($this->sam)
        ->post('/settings/api-tokens', ['name' => 'Claude', 'abilities' => ['read', 'update']])
        ->assertRedirect('/settings/api-tokens');

    $stored = PersonalAccessToken::query()->sole();

    expect($stored->name)->toBe('Claude')
        ->and($stored->tokenable_id)->toBe($this->sam->id)
        ->and($stored->abilities)->toBe(['read', 'update'])
        ->and($stored->expires_at)->toBeNull();

    $plain = '';
    signedInAndConfirmed($this->sam)->get('/settings/api-tokens')
        ->assertInertia(function (Assert $page) use (&$plain, $stored): void {
            $page->component('settings/ApiTokens')
                ->hasFlash('newToken.name', 'Claude')
                ->has('tokens', 1)
                ->where('tokens.0.id', $stored->id)
                ->where('tokens.0.name', 'Claude')
                ->where('tokens.0.abilities', ['read', 'update'])
                ->where('tokens.0.last_used_at', null);

            $plain = (string) $page->toArray()['flash']['newToken']['token'];
        });

    expect($plain)->toStartWith($stored->id.'|')->and(strlen($plain))->toBeGreaterThan(30);

    // The next response does not carry it, in the props or the flash, and the database holds only a hash.
    $later = signedInAndConfirmed($this->sam)->get('/settings/api-tokens')
        ->assertInertia(fn (Assert $page): Assert => $page->missingFlash('newToken')->has('tokens', 1));

    expect($later->getContent())->not->toContain($plain)
        ->and(PersonalAccessToken::query()->sole()->token)->not->toContain(explode('|', $plain)[1]);
});

it('issues a token that works on the api and the mcp server with exactly the abilities chosen', function (): void {
    $plain = createTokenThroughThePage($this->sam, ['read']);

    resolve('auth')->forgetGuards();

    $this->withToken($plain)->getJson('/api/v1/me')
        ->assertOk()
        ->assertJsonPath('data.id', $this->sam->id);

    // `read` does not imply `update`, which the tokens page never grants on its own.
    resolve('auth')->forgetGuards();

    $this->withToken($plain)->patchJson('/api/v1/me', ['locale' => 'en'])->assertForbidden();

    resolve('auth')->forgetGuards();

    $this->withToken($plain)->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])
        ->assertOk()
        ->assertJsonStructure(['result' => ['tools']]);

    expect($this->sam->fresh()->locale)->toBe('sv');
});

it('refuses to create a token with the wildcard or an unknown ability', function (array $abilities): void {
    signedInAndConfirmed($this->sam)
        ->postJson('/settings/api-tokens', ['name' => 'Claude', 'abilities' => $abilities])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['abilities.0']);

    expect(PersonalAccessToken::query()->count())->toBe(0);
})->with([
    'wildcard' => [['*']],
    'unknown' => [['admin']],
    'wildcard next to a real one' => [['*', 'read']],
]);

it('refuses to create a token without an ability or a name', function (array $payload, string $field): void {
    signedInAndConfirmed($this->sam)
        ->postJson('/settings/api-tokens', $payload)
        ->assertUnprocessable()
        ->assertJsonValidationErrors([$field]);

    expect(PersonalAccessToken::query()->count())->toBe(0);
})->with([
    'no abilities' => [['name' => 'Claude'], 'abilities'],
    'empty abilities' => [['name' => 'Claude', 'abilities' => []], 'abilities'],
    'no name' => [['abilities' => ['read']], 'name'],
    'a name over 100 characters' => [['name' => str_repeat('a', 101), 'abilities' => ['read']], 'name'],
]);

it('lists only the tokens of the signed in user', function (): void {
    $this->sam->createToken('Mine', ['read']);
    $this->alex->createToken('Hers', ['read']);

    signedInAndConfirmed($this->sam)->get('/settings/api-tokens')
        ->assertInertia(fn (Assert $page): Assert => $page
            ->has('tokens', 1)
            ->where('tokens.0.name', 'Mine')
            ->where('abilities', ['read', 'create', 'update', 'delete']));
});

it('revokes a token of the signed in user', function (): void {
    $token = $this->sam->createToken('Claude', ['read']);

    signedInAndConfirmed($this->sam)
        ->delete('/settings/api-tokens/'.$token->accessToken->id)
        ->assertRedirect('/settings/api-tokens');

    expect(PersonalAccessToken::query()->count())->toBe(0);

    resolve('auth')->forgetGuards();

    $this->withToken($token->plainTextToken)->getJson('/api/v1/me')->assertUnauthorized();
});

it('does not revoke the token of another user', function (): void {
    $token = $this->alex->createToken('Hers', ['read']);

    signedInAndConfirmed($this->sam)
        ->delete('/settings/api-tokens/'.$token->accessToken->id)
        ->assertNotFound();

    expect(PersonalAccessToken::query()->whereKey($token->accessToken->id)->exists())->toBeTrue();
});

it('answers not found for a token that does not exist', function (): void {
    signedInAndConfirmed($this->sam)->delete('/settings/api-tokens/999999')->assertNotFound();
});
