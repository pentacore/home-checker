<?php

declare(strict_types=1);

use App\Households\Household;
use App\Households\MemberIncome;
use App\Models\User;

beforeEach(function (): void {
    $this->household = Household::factory()->create();
    $this->user = User::factory()->inHousehold($this->household)->create();
    $this->household->update(['payer_id' => $this->user->id]);
});

it('rejects a request without a token with a json 401', function (): void {
    // No Accept header on purpose: every /api/* error is json.
    $response = $this->get('/api/v1/me')->assertUnauthorized();

    expect($response->json())->toHaveKey('message')
        ->and(array_keys($response->json()))->toBe(['message']);
});

it('rejects a token that does not exist', function (): void {
    $this->withToken('1|not-a-real-token')
        ->getJson('/api/v1/me')
        ->assertUnauthorized();
});

it('refuses a read only token on a write route with the same json shape as other errors', function (): void {
    $token = $this->user->createToken('t', ['read'])->plainTextToken;

    $response = $this->withToken($token)
        ->patchJson('/api/v1/household', ['transfer_rounding_minor' => 5000])
        ->assertForbidden();

    expect(array_keys($response->json()))->toBe(['message'])
        ->and($response->json('message'))->toBeString()->not->toBeEmpty()
        ->and($this->household->fresh()->transfer_rounding_minor)->toBe(10000);
});

it('does not let update imply create', function (): void {
    $token = $this->user->createToken('t', ['update'])->plainTextToken;

    $this->withToken($token)
        ->postJson('/api/v1/members/'.$this->user->id.'/incomes', [
            'amount_minor' => 3800000,
            'currency' => 'SEK',
            'valid_from' => '2026-08-01',
        ])
        ->assertForbidden()
        ->assertJsonStructure(['message']);

    expect(MemberIncome::query()->count())->toBe(0);
});

it('does not let create imply read', function (): void {
    $token = $this->user->createToken('t', ['create'])->plainTextToken;

    $this->withToken($token)
        ->getJson('/api/v1/members/'.$this->user->id.'/incomes')
        ->assertForbidden();
});

it('does not let read imply update on the profile', function (): void {
    $token = $this->user->createToken('t', ['read'])->plainTextToken;

    $this->withToken($token)
        ->patchJson('/api/v1/me', ['locale' => 'en'])
        ->assertForbidden();

    expect($this->user->fresh()->locale)->toBe('sv');
});

it('reads the profile with a real personal access token', function (): void {
    $token = $this->user->createToken('t', ['read'])->plainTextToken;

    $this->withToken($token)
        ->getJson('/api/v1/me')
        ->assertOk()
        ->assertJsonPath('data.id', $this->user->id)
        ->assertJsonPath('data.email', $this->user->email);
});

it('lets a first party session call the api without a token and write', function (): void {
    $this->actingAs($this->user)
        ->withSession(['_token' => 'csrf-token'])
        ->withHeaders([
            'Origin' => 'http://localhost',
            'Referer' => 'http://localhost/dashboard',
            'X-CSRF-TOKEN' => 'csrf-token',
        ])
        ->patchJson('/api/v1/me', ['locale' => 'en'])
        ->assertOk()
        ->assertJsonPath('data.locale', 'en');

    expect($this->user->fresh()->locale)->toBe('en');
});

it('keeps the api docs closed outside the local environment', function (): void {
    $this->get('/docs/api')->assertForbidden();
});

it('refuses a wildcard token on every route, since only the four named abilities count', function (string $method, string $uri, array $payload): void {
    $token = $this->user->createToken('t', ['*'])->plainTextToken;

    $response = $this->withToken($token)->json($method, str_replace('{member}', (string) $this->user->id, $uri), $payload)
        ->assertForbidden();

    expect(array_keys($response->json()))->toBe(['message'])
        ->and(MemberIncome::query()->count())->toBe(0)
        ->and($this->household->fresh()->transfer_rounding_minor)->toBe(10000)
        ->and($this->user->fresh()->locale)->toBe('sv');
})->with([
    'read' => ['GET', '/api/v1/me', []],
    'update' => ['PATCH', '/api/v1/household', ['transfer_rounding_minor' => 5000]],
    'create' => ['POST', '/api/v1/members/{member}/incomes', ['amount_minor' => 3800000, 'currency' => 'SEK', 'valid_from' => '2026-08-01']],
]);

it('refuses a token that only carries an unknown ability', function (): void {
    $token = $this->user->createToken('t', ['admin'])->plainTextToken;

    $this->withToken($token)
        ->getJson('/api/v1/me')
        ->assertForbidden()
        ->assertJsonStructure(['message']);
});

it('ignores an unknown ability next to a named one', function (): void {
    $token = $this->user->createToken('t', ['read', 'admin'])->plainTextToken;

    $this->withToken($token)
        ->getJson('/api/v1/me')
        ->assertOk();
});

it('refuses a token whose abilities are null instead of failing', function (): void {
    $plain = $this->user->createToken('t', ['read'])->plainTextToken;
    $this->user->tokens()->update(['abilities' => null]);

    $this->withToken($plain)
        ->getJson('/api/v1/me')
        ->assertForbidden()
        ->assertJsonStructure(['message']);
});

it('refuses a first party session write without the csrf token', function (): void {
    // The framework skips the CSRF check in the `testing` environment; pretend to be a real one for this request.
    app()->detectEnvironment(fn (): string => 'local');

    $this->actingAs($this->user)
        ->withSession(['_token' => 'csrf-token'])
        ->withHeaders(['Origin' => 'http://localhost', 'Referer' => 'http://localhost/dashboard'])
        ->patchJson('/api/v1/me', ['locale' => 'en'])
        ->assertStatus(419);

    expect($this->user->fresh()->locale)->toBe('sv');
});

it('says which ability a token lacks in the language of its user', function (string $locale, string $message): void {
    $this->user->update(['locale' => $locale]);
    $token = $this->user->createToken('t', ['read'])->plainTextToken;

    $this->withToken($token)
        ->patchJson('/api/v1/me', ['locale' => 'en'])
        ->assertForbidden()
        ->assertExactJson(['message' => $message]);
})->with([
    'english' => ['en', 'This token does not have the "update" ability.'],
    'swedish' => ['sv', 'Den här token har inte behörigheten "update".'],
]);
