<?php

declare(strict_types=1);

use App\Households\Household;
use App\Households\MemberIncome;
use App\Http\Middleware\RejectCrossSiteRequests;
use App\Mcp\ToolManifest;
use App\Mcp\ToolMap;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

beforeEach(function (): void {
    $this->household = Household::factory()->create(['name' => 'Home']);
    $this->sam = User::factory()->inHousehold($this->household)->create(['name' => 'Sam']);
    $this->household->update(['payer_id' => $this->sam->id]);

    $this->otherHousehold = Household::factory()->create(['name' => 'Other']);
    $this->stranger = User::factory()->inHousehold($this->otherHousehold)->create(['name' => 'Stranger']);
});

/**
 * Sends a JSON-RPC message to `/mcp`, with a bearer token when one is given. The container is deliberately not
 * reset between calls (the other API tests forget the auth guards by hand): whatever one call leaves behind has to
 * be cleaned up by the server itself.
 *
 * @param  array<string, mixed>  $params
 */
function mcp(string $method, array $params = [], ?string $token = null): TestResponse
{
    return test()->postJson('/mcp', [
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => $method,
        ...($params === [] ? [] : ['params' => $params]),
    ], $token === null ? [] : ['Authorization' => 'Bearer '.$token]);
}

/**
 * @param  array<string, mixed>  $arguments
 */
function callTool(?string $token, string $name, array $arguments = []): TestResponse
{
    return mcp('tools/call', ['name' => $name, 'arguments' => $arguments === [] ? new stdClass : $arguments], $token)->assertOk();
}

/**
 * The text of the first content block of a `tools/call` result.
 */
function resultText(TestResponse $response): string
{
    return (string) $response->json('result.content.0.text');
}

function tokenFor(User $user, string ...$abilities): string
{
    return $user->createToken('t', array_values($abilities))->plainTextToken;
}

/**
 * @return array<string, mixed>
 */
function incomeBody(string $validFrom = '2026-08-01'): array
{
    return ['amount_minor' => 3640000, 'currency' => 'SEK', 'valid_from' => $validFrom];
}

it('refuses tools/list without a token', function (): void {
    mcp('tools/list')->assertUnauthorized()->assertHeader('WWW-Authenticate');
});

it('refuses a token that does not exist', function (): void {
    mcp('tools/list', token: '1|not-a-real-token')->assertUnauthorized();
});

it('lists every tool for a read token', function (): void {
    $response = mcp('tools/list', token: tokenFor($this->sam, 'read'))->assertOk();

    expect(array_column($response->json('result.tools'), 'name'))
        ->toContain('homechecker_household_show')
        ->toEqualCanonicalizing(array_values(ToolMap::NAMES));
});

it('answers a read tool through the api', function (): void {
    $response = callTool(tokenFor($this->sam, 'read'), 'homechecker_household_show');

    expect($response->json('result.isError'))->toBeFalse()
        ->and(json_decode(resultText($response), true)['data']['name'])->toBe('Home');
});

it('refuses a read token on a write tool with the status of the api', function (): void {
    $response = callTool(tokenFor($this->sam, 'read'), 'homechecker_member_incomes_create', [
        'member' => (string) $this->sam->id,
        'body' => incomeBody(),
    ]);

    expect($response->json('result.isError'))->toBeTrue()
        ->and(resultText($response))->toContain('403')->toContain('behörigheten')
        ->and(MemberIncome::query()->count())->toBe(0);
});

it('creates through a write tool with a token that carries the ability', function (): void {
    $response = callTool(tokenFor($this->sam, 'create'), 'homechecker_member_incomes_create', [
        'member' => (string) $this->sam->id,
        'body' => incomeBody(),
    ]);

    expect($response->json('result.isError'))->toBeFalse()
        ->and(MemberIncome::query()->where('user_id', $this->sam->id)->count())->toBe(1);
});

it('returns the validation errors of the api as a tool error', function (): void {
    $response = callTool(tokenFor($this->sam, 'create'), 'homechecker_member_incomes_create', [
        'member' => (string) $this->sam->id,
        'body' => ['amount_minor' => -1, 'currency' => 'sek', 'valid_from' => 'not a date'],
    ]);

    expect($response->json('result.isError'))->toBeTrue()
        ->and(resultText($response))->toContain('422')->toContain('amount_minor')->toContain('currency')->toContain('valid_from')
        ->and(resultText($response))->not->toContain('Illuminate\\')
        ->and(MemberIncome::query()->count())->toBe(0);
});

it('refuses a token without an explicit ability on every tool', function (string $name, array $abilities): void {
    $tool = resolve(ToolManifest::class)->tool($name);
    $arguments = [
        ...array_fill_keys($tool['path'], (string) $this->sam->id),
        // A month in a path is a `YYYY-MM`; any other value is a 404 before the ability is checked.
        ...array_fill_keys(array_intersect(['month', 'moveMonth'], $tool['path']), '2026-08'),
        ...($tool['has_body'] ? ['body' => incomeBody()] : []),
    ];

    $response = callTool(tokenFor($this->sam, ...$abilities), $name, $arguments);

    expect($response->json('result.isError'))->toBeTrue()
        ->and(resultText($response))->toContain('403')
        ->and(MemberIncome::query()->count())->toBe(0);
})->with(function (): Generator {
    foreach (array_values(ToolMap::NAMES) as $name) {
        yield $name.' with the wildcard' => [$name, ['*']];
        yield $name.' with an unknown ability' => [$name, ['admin']];
    }
});

it('does not let one call hand its token to the next', function (): void {
    $strangerToken = tokenFor($this->stranger, 'read', 'create');
    $readOnly = tokenFor($this->sam, 'read');

    $first = callTool($readOnly, 'homechecker_household_show');
    $second = callTool($strangerToken, 'homechecker_household_show');
    $third = callTool($readOnly, 'homechecker_household_show');

    expect(json_decode(resultText($first), true)['data']['name'])->toBe('Home')
        ->and(json_decode(resultText($second), true)['data']['name'])->toBe('Other')
        ->and(json_decode(resultText($third), true)['data']['name'])->toBe('Home');

    // The token that may create goes first, then the one that may not: the second must still be refused.
    $created = callTool($strangerToken, 'homechecker_member_incomes_create', ['member' => (string) $this->stranger->id, 'body' => incomeBody()]);
    $refused = callTool($readOnly, 'homechecker_member_incomes_create', ['member' => (string) $this->sam->id, 'body' => incomeBody()]);

    expect($created->json('result.isError'))->toBeFalse()
        ->and($refused->json('result.isError'))->toBeTrue()
        ->and(resultText($refused))->toContain('403')
        ->and(MemberIncome::query()->pluck('user_id')->all())->toBe([$this->stranger->id]);
});

it('puts the mcp request back as the container request after a tool call', function (): void {
    callTool(tokenFor($this->sam, 'read'), 'homechecker_me_show');

    expect(resolve('request')->path())->toBe('mcp');
});

it('does not answer to a session cookie alone', function (): void {
    // A database session, so that the rolled-back test leaves nothing behind.
    config(['session.driver' => 'database']);
    $login = $this->post('/login', ['email' => $this->sam->email, 'password' => 'password'])->assertRedirect();
    $cookie = $login->getCookie((string) config('session.cookie'), decrypt: false);

    // Every request below starts like one in a new process: the guards and the session store know nothing.
    $newProcess = function () use ($cookie): TestCase {
        resolve('auth')->forgetGuards();
        resolve('session')->forgetDrivers();

        app()->forgetInstance('session.store');

        return $this->withUnencryptedCookie($cookie->getName(), $cookie->getValue())->withCredentials()->withHeader('Referer', 'http://localhost/');
    };

    // The cookie is a valid first-party session for the API ...
    $newProcess()->getJson('/api/v1/me')->assertOk();
    // ... and gets nothing from the MCP server, which runs no session middleware.
    $newProcess()->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])->assertUnauthorized();
});

it('refuses a cross-site request', function (string $site): void {
    $this->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'], [
        'Authorization' => 'Bearer '.tokenFor($this->sam, 'read'),
        'Sec-Fetch-Site' => $site,
    ])->assertForbidden()->assertJsonPath('message', 'Cross-site requests are not allowed.');
})->with(['cross-site', 'same-site']);

it('refuses a request from another origin', function (): void {
    $this->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'], [
        'Authorization' => 'Bearer '.tokenFor($this->sam, 'read'),
        'Origin' => 'https://evil.example',
    ])->assertForbidden();
});

it('refuses a post that is not json before it is read', function (?string $contentType): void {
    $message = json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => [
        'name' => 'homechecker_member_incomes_create',
        'arguments' => ['member' => (string) $this->sam->id, 'body' => incomeBody()],
    ]], JSON_THROW_ON_ERROR);

    $this->call('POST', '/mcp', server: [
        'HTTP_ACCEPT' => '*/*',
        'HTTP_AUTHORIZATION' => 'Bearer '.tokenFor($this->sam, 'create'),
        ...($contentType === null ? [] : ['CONTENT_TYPE' => $contentType]),
    ], content: $message)->assertStatus(415);

    expect(MemberIncome::query()->count())->toBe(0);
})->with([
    'text/plain' => 'text/plain',
    'a form' => 'application/x-www-form-urlencoded',
    'json only as a parameter' => 'text/plain; application/json',
    'no content type' => null,
]);

it('answers 405 to GET and DELETE', function (): void {
    $this->get('/mcp')->assertStatus(405)->assertHeader('Allow', 'POST');
    $this->delete('/mcp')->assertStatus(405)->assertHeader('Allow', 'POST');
});

it('refuses an argument the tool does not declare', function (): void {
    $response = callTool(tokenFor($this->sam, 'read'), 'homechecker_household_show', ['household' => '1']);

    expect($response->json('result.isError'))->toBeTrue()
        ->and(resultText($response))->toContain('Unknown argument "household"');
});

it('keeps a member of another household out of reach', function (): void {
    $response = callTool(tokenFor($this->sam, 'read'), 'homechecker_member_incomes_list', ['member' => (string) $this->stranger->id]);

    expect($response->json('result.isError'))->toBeTrue()
        ->and(resultText($response))->toContain('404');
});

it('does not answer to a remember-me cookie', function (string $method, array $params): void {
    // The "remember me" cookie of the web guard is plain `id|token|hash`; /mcp has no cookie decryption, so a
    // hand-made one is the strongest form of it. Sanctum's `web` guard would accept it as a user.
    $this->sam->setRememberToken('remember-token');
    $this->sam->save();

    $guard = resolve('auth')->guard('web');
    $name = $guard->getRecallerName();
    $value = $this->sam->id.'|remember-token|'.$guard->hashPasswordForCookie($this->sam->getAuthPassword());

    $this->withUnencryptedCookie($name, $value)->withCredentials()
        ->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $params])
        ->assertUnauthorized()
        ->assertExactJson(['message' => 'Unauthenticated.']);
})->with([
    'tools/list' => ['tools/list', []],
    'tools/call' => ['tools/call', ['name' => 'homechecker_me_show', 'arguments' => new stdClass]],
]);

it('words the refusals of a cross-site request in the language the application runs in', function (): void {
    app()->setLocale('sv');

    $this->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'], [
        'Authorization' => 'Bearer '.tokenFor($this->sam, 'read'),
        'Sec-Fetch-Site' => 'cross-site',
    ])->assertForbidden()->assertExactJson(['message' => 'Förfrågningar från andra webbplatser tillåts inte.']);

    $this->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'], [
        'Authorization' => 'Bearer '.tokenFor($this->sam, 'read'),
        'Origin' => 'https://evil.example',
    ])->assertForbidden()->assertExactJson(['message' => 'Förfrågans Origin (https://evil.example) är inte ett tillåtet ursprung. Det tillåtna ursprunget är APP_URL.']);

    // The router answers 405 to an overridden method before any route middleware runs, so the guard is called directly.
    $overridden = Request::create('/mcp', 'POST', server: ['HTTP_X_HTTP_METHOD_OVERRIDE' => 'DELETE']);
    $refusal = (new RejectCrossSiteRequests)->handle($overridden, fn (): Response => response('passed'));

    expect($refusal->getStatusCode())->toBe(403)
        ->and(json_decode((string) $refusal->getContent(), true))->toBe(['message' => 'HTTP-metoden kan inte ersättas; skicka den riktiga metoden.']);
});
