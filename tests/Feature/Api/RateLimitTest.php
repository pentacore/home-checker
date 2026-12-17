<?php

declare(strict_types=1);

use App\Households\Household;
use App\Models\User;
use Illuminate\Testing\TestResponse;

beforeEach(function (): void {
    config(['homechecker.api.requests_per_minute' => 2]);

    $this->household = Household::factory()->create();
    $this->sam = User::factory()->inHousehold($this->household)->create(['locale' => 'en']);
    $this->alex = User::factory()->inHousehold($this->household)->create(['locale' => 'sv']);
});

function limitedToken(User $user, string ...$abilities): string
{
    return $user->createToken('t', $abilities === [] ? ['read'] : array_values($abilities))->plainTextToken;
}

function limitedApiGet(string $token): TestResponse
{
    resolve('auth')->forgetGuards();

    return test()->withToken($token)->getJson('/api/v1/me');
}

function limitedToolCall(string $token): TestResponse
{
    resolve('auth')->forgetGuards();

    return test()->withToken($token)->postJson('/mcp', [
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => 'tools/call',
        'params' => ['name' => 'homechecker_me_show', 'arguments' => new stdClass],
    ]);
}

it('answers 429 with retry-after and a translated message once a token has used its requests', function (string $user, string $message): void {
    $token = limitedToken($this->{$user});

    limitedApiGet($token)->assertOk();
    limitedApiGet($token)->assertOk();

    limitedApiGet($token)
        ->assertTooManyRequests()
        ->assertHeader('Retry-After')
        ->assertExactJson(['message' => $message]);
})->with([
    'english' => ['sam', 'Too many requests. Wait a moment and try again.'],
    'swedish' => ['alex', 'För många förfrågningar. Vänta en stund och försök igen.'],
]);

it('counts each token on its own', function (): void {
    $first = limitedToken($this->sam);
    $second = limitedToken($this->sam);

    limitedApiGet($first)->assertOk();
    limitedApiGet($first)->assertOk();
    limitedApiGet($first)->assertTooManyRequests();

    limitedApiGet($second)->assertOk();
});

it('counts writes with the same limiter', function (): void {
    $token = limitedToken($this->sam, 'read', 'update');

    limitedApiGet($token)->assertOk();
    resolve('auth')->forgetGuards();
    $this->withToken($token)->patchJson('/api/v1/me', ['locale' => 'en'])->assertOk();
    resolve('auth')->forgetGuards();

    $this->withToken($token)->patchJson('/api/v1/me', ['locale' => 'en'])->assertTooManyRequests();
});

it('limits a first party session by its member', function (): void {
    $session = fn (): TestResponse => $this->actingAs($this->sam)->getJson('/api/v1/me');

    $session()->assertOk();
    $session()->assertOk();
    $session()->assertTooManyRequests()->assertHeader('Retry-After');
});

it('counts an mcp tool call once, not again for the api request it makes', function (): void {
    $token = limitedToken($this->sam);

    limitedToolCall($token)->assertOk()->assertJsonPath('result.isError', false);
    limitedToolCall($token)->assertOk()->assertJsonPath('result.isError', false);

    limitedToolCall($token)
        ->assertTooManyRequests()
        ->assertHeader('Retry-After')
        ->assertExactJson(['message' => 'Too many requests. Wait a moment and try again.']);
});

it('shares one count between the api and the mcp server, so neither path goes around the other', function (): void {
    $token = limitedToken($this->sam);

    limitedApiGet($token)->assertOk();
    limitedToolCall($token)->assertOk()->assertJsonPath('result.isError', false);

    limitedApiGet($token)->assertTooManyRequests();
    limitedToolCall($token)->assertTooManyRequests();
});

it('counts every mcp message, not only tool calls', function (): void {
    $token = limitedToken($this->sam);
    $list = function () use ($token): TestResponse {
        resolve('auth')->forgetGuards();

        return $this->withToken($token)->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list']);
    };

    $list()->assertOk();
    $list()->assertOk();
    $list()->assertTooManyRequests();
});
