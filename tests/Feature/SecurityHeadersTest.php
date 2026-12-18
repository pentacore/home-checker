<?php

declare(strict_types=1);

use App\Households\Household;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\Support\InvoiceFixtures;

beforeEach(function (): void {
    $this->household = Household::factory()->create();
    $this->sam = User::factory()->inHousehold($this->household)->create(['locale' => 'en']);
});

/**
 * The headers every response of the application carries, unless the response set its own.
 */
function assertSecurityHeaders(TestResponse $response): TestResponse
{
    return $response
        ->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeader('X-Frame-Options', 'SAMEORIGIN')
        ->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin')
        ->assertHeader('Permissions-Policy', 'camera=(), microphone=(), geolocation=()');
}

it('sends the security headers on a web page, and no content security policy', function (): void {
    assertSecurityHeaders($this->get('/login')->assertOk())
        ->assertHeaderMissing('Content-Security-Policy')
        ->assertHeaderMissing('Strict-Transport-Security');

    assertSecurityHeaders($this->actingAs($this->sam)->get('/dashboard')->assertOk())
        ->assertHeaderMissing('Content-Security-Policy');
});

it('sends the security headers on the api and the mcp server', function (): void {
    $token = $this->sam->createToken('t', ['read'])->plainTextToken;

    assertSecurityHeaders($this->withToken($token)->getJson('/api/v1/me')->assertOk());
    resolve('auth')->forgetGuards();
    assertSecurityHeaders($this->withToken('nonsense')->getJson('/api/v1/me')->assertUnauthorized());

    resolve('auth')->forgetGuards();
    assertSecurityHeaders($this->withToken($token)->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])->assertOk());
});

it('sends strict transport security only over https', function (): void {
    $this->get('https://localhost/login')
        ->assertOk()
        ->assertHeader('Strict-Transport-Security', 'max-age=31536000');

    $this->get('http://localhost/login')->assertHeaderMissing('Strict-Transport-Security');
});

it('sends strict transport security behind a trusted proxy that ends tls, and not behind one that is not trusted', function (): void {
    $forwarded = ['REMOTE_ADDR' => '10.0.0.5', 'HTTP_X_FORWARDED_PROTO' => 'https', 'HTTP_X_FORWARDED_FOR' => '203.0.113.7'];

    $this->call('GET', 'http://localhost/login', [], [], [], $forwarded)->assertHeaderMissing('Strict-Transport-Security');

    TrustProxies::at('10.0.0.0/8');

    try {
        $this->call('GET', 'http://localhost/login', [], [], [], $forwarded)->assertHeader('Strict-Transport-Security', 'max-age=31536000');
        // A request that does not come from the trusted range keeps its own scheme.
        $this->call('GET', 'http://localhost/login', [], [], [], [...$forwarded, 'REMOTE_ADDR' => '198.51.100.9'])->assertHeaderMissing('Strict-Transport-Security');
    } finally {
        TrustProxies::flushState();
    }
});

it('keeps the headers a response set itself, as the invoice pdf does', function (): void {
    Storage::fake('local');
    $import = InvoiceFixtures::import($this->household);

    $this->withHeaders(InvoiceFixtures::bearer($this->sam, 'read'))
        ->get('/api/v1/invoice-imports/'.$import->id.'/file')
        ->assertOk()
        ->assertHeader('Content-Type', 'application/pdf')
        ->assertHeader('Content-Security-Policy', "frame-ancestors 'self'")
        ->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeader('X-Frame-Options', 'SAMEORIGIN');

    Route::get('/_headers-test', fn () => response('framed')->header('X-Frame-Options', 'DENY')->header('Referrer-Policy', 'no-referrer'));

    $this->get('/_headers-test')
        ->assertHeader('X-Frame-Options', 'DENY')
        ->assertHeader('Referrer-Policy', 'no-referrer')
        ->assertHeader('X-Content-Type-Options', 'nosniff');
});

it('does not serve the private disk over the storage route', function (): void {
    Storage::fake('local');
    $import = InvoiceFixtures::import($this->household);

    $this->get('/storage/'.$import->path)->assertNotFound();
    $this->actingAs($this->sam)->get('/storage/'.$import->path)->assertNotFound();
});

it('seeds no user: members are made with homechecker:add-member', function (): void {
    $this->seed(DatabaseSeeder::class);

    expect(User::query()->where('email', 'test@example.com')->exists())->toBeFalse()
        ->and(User::query()->count())->toBe(1);
});
