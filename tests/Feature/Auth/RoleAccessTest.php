<?php

declare(strict_types=1);

use App\Costs\ContributionKind;
use App\Costs\CostItem;
use App\Costs\CostMonth;
use App\Households\Household;
use App\Households\MemberIncome;
use App\Households\MemberRole;
use App\Http\Middleware\EnforceRole;
use App\Http\Middleware\RequireAbility;
use App\Http\RouteAccess;
use App\Ledger\LedgerEntry;
use App\Models\User;
use App\Money\Money;
use Dedoc\Scramble\Generator;
use Dedoc\Scramble\Scramble;
use Illuminate\Auth\Middleware\Authenticate;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;

beforeEach(function (): void {
    $this->travelTo('2026-12-17 10:00:00');
    // The tests below ask for every route within one minute.
    config(['homechecker.api.requests_per_minute' => 10_000]);

    $this->household = Household::factory()->create(['name' => 'Home']);
    $this->sam = User::factory()->inHousehold($this->household)->create(['name' => 'Sam', 'locale' => 'en']);
    $this->household->update(['payer_id' => $this->sam->id]);
    MemberIncome::factory()->for($this->sam)->create(['amount' => Money::of(3800000, 'SEK'), 'valid_from' => '2026-08-01']);
    $this->kim = User::factory()->inHousehold($this->household)->contributor()->create(['name' => 'Kim', 'locale' => 'en']);
});

const REFUSED = 'This part of the app is only for managers.';

/**
 * Every route but those of the development packages, the MCP endpoint (its tools send API requests, which are refused
 * themselves) and the health check. A route in neither the `web` nor the API group is here too: it needs a decision.
 *
 * @return list<RoutingRoute>
 */
function classifiableRoutes(): array
{
    return array_values(array_filter(
        Route::getRoutes()->getRoutes(),
        fn (RoutingRoute $route): bool => ! Str::is(['boost.*', 'scramble.*'], (string) $route->getName())
            && ! Str::is(['_inertia/*', 'mcp', 'up'], $route->uri()),
    ));
}

/**
 * The path of a route, with something that fits each of its parameters.
 *
 * @param  array<string, int|string>  $parameters
 */
function pathOf(RoutingRoute $route, array $parameters = []): string
{
    return '/'.preg_replace_callback(
        '/\{(\w+)\??\}/',
        fn (array $match): string => (string) ($parameters[$match[1]] ?? ($match[1] === 'month' ? '2026-12' : '1')),
        $route->uri(),
    );
}

/**
 * @return array<string, string>
 */
function fullToken(User $user): array
{
    // The test app is reused between requests; forget the user the last token resolved to.
    resolve('auth')->forgetGuards();

    return ['Authorization' => 'Bearer '.$user->createToken('t', ['read', 'create', 'update', 'delete'])->plainTextToken];
}

function isRefusedByRole(TestResponse $response): bool
{
    return $response->getStatusCode() === 403 && str_contains((string) $response->getContent(), REFUSED);
}

it('classifies every route exactly once', function (): void {
    $names = array_map(fn (RoutingRoute $route): string => $route->getName() ?? 'unnamed: '.$route->uri(), classifiableRoutes());
    $both = array_values(array_intersect(RouteAccess::CONTRIBUTOR, RouteAccess::MANAGER));
    $listed = [...RouteAccess::CONTRIBUTOR, ...RouteAccess::MANAGER];
    $neither = array_values(array_diff($names, $listed));
    $gone = array_values(array_diff($listed, $names));

    expect($neither)->toBe([], 'Routes in neither list of RouteAccess: '.implode(', ', $neither))
        ->and($both)->toBe([], 'Routes in both lists of RouteAccess: '.implode(', ', $both))
        ->and($gone)->toBe([], 'Names in RouteAccess without a route: '.implode(', ', $gone))
        ->and($listed)->toBe(array_values(array_unique($listed)))
        ->and($names)->toBe(array_values(array_unique($names)));
});

it('checks the role on every route, after sign-in and before anything looks an id up', function (): void {
    $router = resolve('router');

    foreach (classifiableRoutes() as $route) {
        $middleware = array_map(fn (string $name): string => Str::before($name, ':'), array_filter($router->gatherRouteMiddleware($route), is_string(...)));
        $position = array_flip(array_values($middleware));
        $name = (string) $route->getName();

        expect($position)->toHaveKey(EnforceRole::class, message: $name.' does not check the role')
            ->and($position[EnforceRole::class])->toBeLessThan($position[SubstituteBindings::class], $name)
            ->and($position[EnforceRole::class])->toBeGreaterThan($position[Authenticate::class] ?? -1, $name)
            ->and($position[EnforceRole::class])->toBeLessThan($position[RequireAbility::class] ?? PHP_INT_MAX, $name);
    }
});

it('refuses a contributor on every manager route', function (): void {
    $let = [];

    foreach (RouteAccess::MANAGER as $name) {
        $route = Route::getRoutes()->getByName($name);
        $isApi = str_starts_with($route->uri(), 'api/');

        foreach (array_diff($route->methods(), ['HEAD', 'OPTIONS']) as $method) {
            resolve('auth')->forgetGuards();
            $this->actingAs($this->kim);

            // The body of an unsafe method is empty, so a validation error would show if the role came later.
            $response = $isApi ? $this->json($method, pathOf($route)) : $this->call($method, pathOf($route));

            if (! isRefusedByRole($response)) {
                $let[] = $name.' by session: '.$response->getStatusCode();
            }

            if ($isApi) {
                $response = $this->json($method, pathOf($route), [], fullToken($this->kim));

                if (! isRefusedByRole($response)) {
                    $let[] = $name.' by token: '.$response->getStatusCode();
                }
            }
        }
    }

    expect($let)->toBe([], count($let).' requests were not refused: '.implode(', ', $let));
});

it('answers 403 and not 404 for a contributor asking for an id', function (): void {
    $month = CostMonth::factory()->for($this->household)->create();
    $entry = LedgerEntry::factory()->for($this->household)->create();
    $item = CostItem::factory()->for($this->household)->create();

    foreach ([
        ['GET', 'months/2026-12', 'months/2031-01'],
        ['GET', 'ledger/entries/'.$entry->id, 'ledger/entries/999999'],
        ['PUT', 'ledger/entries/'.$entry->id, 'ledger/entries/999999'],
        ['GET', 'cost-items/'.$item->id, 'cost-items/999999'],
        ['GET', 'members/'.$this->sam->id.'/incomes', 'members/999999/incomes'],
        ['GET', 'members/'.$this->kim->id.'/contributions', 'members/999999/contributions'],
        ['PATCH', 'months/2026-12/transfers/'.$this->kim->id, 'months/2026-12/transfers/999999'],
    ] as [$method, $existing, $missing]) {
        $there = $this->json($method, '/api/v1/'.$existing, [], fullToken($this->kim));
        $gone = $this->json($method, '/api/v1/'.$missing, [], fullToken($this->kim));

        expect($there->getStatusCode())->toBe(403, $existing)
            ->and($gone->getStatusCode())->toBe(403, $missing)
            ->and($gone->json('message'))->toBe(REFUSED)
            ->and($there->json('message'))->toBe(REFUSED);
    }

    resolve('auth')->forgetGuards();
    $this->actingAs($this->kim)->get('/invoices/999999')->assertForbidden();
    $this->actingAs($this->kim)->get('/months/2026-12')->assertForbidden();
    expect($month->exists)->toBeTrue();
});

it('refuses in the language of the person, on a page that says nothing else', function (): void {
    $this->kim->update(['locale' => 'sv']);

    $this->actingAs($this->kim)->get('/dashboard')
        ->assertForbidden()
        ->assertSee('Den här delen av appen är bara för förvaltare.')
        ->assertDontSee('Sam')
        ->assertDontSee('Home');
    $this->getJson('/api/v1/household')
        ->assertForbidden()
        ->assertJsonPath('message', 'Den här delen av appen är bara för förvaltare.');
});

it('refuses a contributor on a route nobody has classified', function (): void {
    Route::middleware('web')->get('later', fn (): string => 'open')->name('later');
    Route::middleware('web')->get('unnamed', fn (): string => 'open');
    Route::getRoutes()->refreshNameLookups();

    $this->actingAs($this->kim)->get('/later')->assertForbidden();
    $this->actingAs($this->kim)->get('/unnamed')->assertForbidden();
    $this->actingAs($this->sam)->get('/later')->assertOk();
});

it('lets managers and guests pass', function (): void {
    $this->get('/dashboard')->assertRedirect('/login');
    $this->getJson('/api/v1/household')->assertUnauthorized();
    $this->actingAs($this->sam)->get('/dashboard')->assertOk();
    $this->getJson('/api/v1/household')->assertOk();
});

it('opens the own settings to a contributor and tells them of nobody else', function (string $path): void {
    // Relations that happen to be loaded must not reach the page with the user.
    $this->kim->load('household.members.incomes');

    $response = $this->actingAs($this->kim)
        ->withSession(['auth.password_confirmed_at' => now()->getTimestamp()])
        ->get($path)
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page->where('auth.user', [
            'id' => $this->kim->id,
            'name' => 'Kim',
            'email' => $this->kim->email,
            'email_verified_at' => $this->kim->email_verified_at->toJSON(),
            'locale' => 'en',
            'role' => 'contributor',
        ]));

    expect($response->getContent())->not->toContain($this->sam->email)->not->toContain('3800000');
})->with(['/settings/profile', '/settings/security', '/settings/appearance', '/settings/api-tokens']);

it('sends a contributor from the settings to their profile', function (): void {
    $this->actingAs($this->kim)->get('/settings')->assertRedirect('/settings/profile');
});

it('tells the caller their role', function (): void {
    $this->getJson('/api/v1/me', fullToken($this->kim))->assertOk()->assertExactJson(['data' => [
        'id' => $this->kim->id,
        'name' => 'Kim',
        'email' => $this->kim->email,
        'locale' => 'en',
        'role' => 'contributor',
        'household_id' => $this->household->id,
    ]]);
    $this->getJson('/api/v1/me', fullToken($this->sam))->assertJsonPath('data.role', 'manager');
});

it('changes nothing but the own settings through the open routes', function (): void {
    $other = Household::factory()->create();
    $smuggled = [
        'role' => 'manager',
        'household_id' => $other->id,
        'deactivated_at' => null,
        'contributions' => [['kind' => 'none', 'valid_from' => '2026-01-01']],
        'incomes' => [['amount_minor' => 1, 'currency' => 'SEK', 'valid_from' => '2026-01-01']],
    ];

    $this->patchJson('/api/v1/me', ['locale' => 'sv', ...$smuggled], fullToken($this->kim))->assertOk();
    resolve('auth')->forgetGuards();
    $this->actingAs($this->kim)
        ->withSession(['auth.password_confirmed_at' => now()->getTimestamp()])
        ->patch('/settings/profile', ['name' => 'Kim K', 'email' => 'kim@example.com', ...$smuggled])
        ->assertRedirect('/settings/profile');
    $this->put('/settings/password', ['current_password' => 'password', 'password' => 'another-Secret-1', 'password_confirmation' => 'another-Secret-1', ...$smuggled])
        ->assertSessionHasNoErrors();

    $kim = $this->kim->fresh();

    expect($kim->name)->toBe('Kim K')
        ->and($kim->locale)->toBe('sv')
        ->and($kim->role)->toBe(MemberRole::Contributor)
        ->and($kim->household_id)->toBe($this->household->id)
        ->and($kim->contributions()->sole()->kind)->toBe(ContributionKind::Share)
        ->and($kim->incomes()->count())->toBe(0);
});

it('documents that a contributor is refused on the manager operations and on no other', function (): void {
    $config = Scramble::getGeneratorConfig(Scramble::DEFAULT_API);
    $document = json_decode((string) json_encode(resolve(Generator::class)->generate($config)->spec($config->openApiVersion())), true);
    $wrong = [];

    foreach (classifiableRoutes() as $route) {
        if (! str_starts_with($route->uri(), 'api/v1/')) {
            continue;
        }

        $path = Str::after($route->uri(), 'api/v1');
        $operation = $document['paths'][$path][strtolower($route->methods()[0])];
        $says = str_contains((string) ($operation['responses']['403']['description'] ?? ''), 'contributor');

        if ($says !== in_array($route->getName(), RouteAccess::MANAGER, true)) {
            $wrong[] = $route->getName();
        }
    }

    expect($wrong)->toBe([]);
});
