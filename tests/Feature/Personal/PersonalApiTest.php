<?php

declare(strict_types=1);

use App\Audit\Audit;
use App\Costs\MonthOpener;
use App\Households\Household;
use App\Http\RouteAccess;
use App\Mcp\ToolMap;
use App\Models\User;
use App\Money\Money;
use App\Personal\PaymentDirection;
use App\Personal\PaymentEditor;
use App\Personal\PaymentInterval;
use App\Personal\PaymentPrice;
use App\Personal\PersonalMonthEditor;
use App\Personal\PersonalMonthLine;
use App\Personal\PersonalPay;
use App\Personal\PersonalPayment;
use App\Personal\PersonalPaymentPrice;
use App\Personal\PersonalShare;
use App\Personal\PersonalShares;
use App\Personal\ShareLevel;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\PersonalHome;

const PERSONAL = '/api/v1/me/personal';

beforeEach(function (): void {
    $this->travelTo('2026-12-17 10:00:00');

    $this->home = PersonalHome::make();
    $this->sam = $this->home->sam;
    $this->kim = $this->home->kim;
    $this->robin = $this->home->robin;
});

/**
 * @param  list<string>  $abilities
 * @return array<string, string>
 */
function personalBearer(User $user, array $abilities = ['read', 'create', 'update', 'delete', 'personal']): array
{
    // The test app is reused between requests; forget the user the last token resolved to.
    resolve('auth')->forgetGuards();

    return ['Authorization' => 'Bearer '.$user->createToken('t', $abilities)->plainTextToken];
}

/**
 * Calls a personal route with a token that carries every ability.
 *
 * @param  array<string, mixed>  $body
 */
function personalCall(User $user, string $method, string $path, array $body = []): TestResponse
{
    return test()->json($method, PERSONAL.$path, $body, personalBearer($user));
}

/**
 * @return list<RoutingRoute>
 */
function personalRoutes(): array
{
    return array_values(array_filter(Route::getRoutes()->getRoutes(), fn (RoutingRoute $route): bool => str_contains($route->uri(), '/me/personal')));
}

/**
 * The abilities a personal route asks for besides `personal`: one, but for what is one's own and becomes the household's.
 *
 * @return list<string>
 */
function usualAbilities(RoutingRoute $route): array
{
    return $route->getName() === 'personal-expenses.share' ? ['create', 'delete'] : [match (true) {
        Str::endsWith($route->uri(), ['/close', '/reopen']) => 'update',
        Str::endsWith($route->uri(), '/try') => 'read',
        default => ['GET' => 'read', 'POST' => 'create', 'PATCH' => 'update', 'PUT' => 'update', 'DELETE' => 'delete'][$route->methods()[0]],
    }];
}

function personalPath(RoutingRoute $route): string
{
    return '/'.preg_replace_callback('/\{(\w+)}/', fn (array $match): string => match ($match[1]) {
        'month' => '2026-12',
        'member', 'owner', 'entry' => '1',
        default => (string) Str::uuid7(),
    }, $route->uri());
}

/**
 * @return array<string, mixed>
 */
function gymBody(mixed ...$changes): array
{
    return ['name' => 'Gym', 'direction' => 'out', 'amount_minor' => 30000, 'currency' => 'SEK', 'interval' => 'month', 'first_month' => '2026-01', ...$changes];
}

/**
 * @return array{minor: int, currency: string}
 */
function sek(int $minor): array
{
    return ['minor' => $minor, 'currency' => 'SEK'];
}

it('needs the personal ability besides the usual one on every personal route', function (): void {
    $routes = personalRoutes();

    expect($routes)->toHaveCount(51);

    foreach ($routes as $route) {
        [$method, $path, $usual, $name] = [$route->methods()[0], personalPath($route), usualAbilities($route), (string) $route->getName()];
        // Only a manager writes in the ledger.
        $caller = $name === 'personal-expenses.share' ? $this->sam : $this->kim;
        $lacks = fn (string $ability): array => ['message' => 'This token does not have the "'.$ability.'" ability.'];

        $this->json($method, $path, [], personalBearer($caller, $usual))->assertForbidden()->assertExactJson($lacks('personal'));

        foreach ($usual as $ability) {
            $this->json($method, $path, [], personalBearer($caller, array_values(array_diff(['read', 'create', 'update', 'delete', 'personal'], [$ability]))))
                ->assertForbidden()->assertExactJson($lacks($ability));
        }

        expect($this->json($method, $path, [], personalBearer($caller, [...$usual, 'personal']))->getStatusCode())->not->toBe(403, $name)
            ->and($name)->toStartWith('personal-')
            ->and($caller->is($this->kim) ? RouteAccess::CONTRIBUTOR : RouteAccess::MANAGER)->toContain($name);
    }
});

it('does not open personal routes to a token made before', function (array $abilities): void {
    foreach (personalRoutes() as $route) {
        $this->json($route->methods()[0], personalPath($route), [], personalBearer($this->sam, $abilities))->assertForbidden();
    }
})->with([
    'every ability there was' => [['read', 'create', 'update', 'delete']],
    'the wildcard' => [['*']],
]);

it('works for a browser session without a token', function (): void {
    $browser = $this->actingAs($this->kim)
        ->withSession(['_token' => 'csrf-token'])
        ->withHeaders(['Origin' => 'http://localhost', 'Referer' => 'http://localhost/dashboard', 'X-CSRF-TOKEN' => 'csrf-token']);

    $browser->postJson(PERSONAL.'/payments', gymBody())->assertCreated();
    $browser->getJson(PERSONAL.'/payments')->assertOk()->assertJsonCount(1, 'data');
});

it('gives a contributor their own page', function (): void {
    PersonalHome::payment($this->sam, 'Hemlig', 7654321);
    personalCall($this->kim, 'POST', '/payments', gymBody())->assertCreated();
    personalCall($this->kim, 'POST', '/pay', ['amount_minor' => 3000000, 'currency' => 'SEK', 'from' => '2026-01'])->assertCreated();
    personalCall($this->kim, 'POST', '/months', ['month' => '2026-12'])->assertCreated();

    // 30 000 less Kim's part, 10 959, and the gym.
    personalCall($this->kim, 'GET', '/months/2026-12')->assertOk()
        ->assertJsonPath('data.household.amount', sek(1095900))
        ->assertJsonPath('data.left', sek(3000000 - 1095900 - 30000))
        ->assertJsonCount(1, 'data.lines');
    personalCall($this->kim, 'GET', '/coming')->assertOk()->assertJsonCount(12, 'data');
    personalCall($this->kim, 'GET', '/shares')->assertOk()->assertJsonCount(2, 'data');

    // And nothing more of the household.
    foreach (['/api/v1/household', '/api/v1/months', '/api/v1/months/2026-12', '/api/v1/members'] as $path) {
        $this->getJson($path, personalBearer($this->kim))->assertForbidden();
    }
});

it('answers 404 for the id of someone else', function (Closure $request): void {
    $editor = resolve(PaymentEditor::class);
    $months = resolve(PersonalMonthEditor::class);
    $this->theirs = PersonalHome::payment($this->sam, 'Hemlig', 7654321);
    $editor->setPrice($this->theirs, new PaymentPrice(PersonalHome::month('2026-06'), Money::of(8765432, 'SEK'), PaymentInterval::Month));
    PersonalHome::pay($this->sam, 9876543);
    $this->theirMonth = $months->open($this->sam, PersonalHome::month('2026-12'));

    $this->own = PersonalHome::payment($this->kim, 'Gym', 30000);
    $this->other = PersonalHome::payment($this->kim, 'Mobil', 29900);
    $editor->setPrice($this->other, new PaymentPrice(PersonalHome::month('2026-06'), Money::of(19900, 'SEK'), PaymentInterval::Month));
    $this->travelTo('2026-11-17 10:00:00');
    $this->november = $months->open($this->kim, PersonalHome::month('2026-11'));
    $this->travelTo('2026-12-17 10:00:00');
    $months->open($this->kim, PersonalHome::month('2026-12'));

    $tables = ['personal_payments', 'personal_payment_prices', 'personal_pays', 'personal_months', 'personal_month_lines', 'personal_shares'];
    $rows = fn (): array => array_map(fn (string $table): string => DB::table($table)->orderBy('id')->get()->toJson(), $tables);
    $before = $rows();

    [$method, $path, $body] = $request->call($this);
    // The last id of the path, in place of which comes one that nobody has.
    $missing = preg_replace_callback('#/(\d{1,9}|[0-9a-f-]{36})(?=/|$)(?!.*/(\d{1,9}|[0-9a-f-]{36})(/|$))#', fn (array $id): string => '/'.(ctype_digit($id[1]) ? '999999999' : Str::uuid7()), $path);

    $answer = personalCall($this->kim, $method, $path, $body)->assertNotFound()->assertExactJson(['message' => 'Not found.']);
    $nothing = personalCall($this->kim, $method, $missing, $body)->assertNotFound();

    expect($missing)->not->toBe($path)
        ->and($answer->getContent())->toBe($nothing->getContent())
        ->and($rows())->toBe($before);
})->with([
    'payment, changed' => [fn (): array => ['PATCH', '/payments/'.$this->theirs->id, ['name' => 'Gym']]],
    'payment, invalid' => [fn (): array => ['PATCH', '/payments/'.$this->theirs->id, ['name' => '']]],
    'payment, deleted' => [fn (): array => ['DELETE', '/payments/'.$this->theirs->id, []]],
    'payment, a new price' => [fn (): array => ['POST', '/payments/'.$this->theirs->id.'/prices', ['amount_minor' => 1, 'currency' => 'SEK', 'interval' => 'month', 'from' => '2026-07']]],
    'price' => [fn (): array => ['DELETE', '/payments/'.$this->theirs->id.'/prices/'.$this->theirs->prices()->get()->last()->id, []]],
    'price, under an own payment' => [fn (): array => ['DELETE', '/payments/'.$this->own->id.'/prices/'.$this->theirs->prices()->get()->last()->id, []]],
    'own price, under another payment' => [fn (): array => ['DELETE', '/payments/'.$this->own->id.'/prices/'.$this->other->prices()->get()->last()->id, []]],
    'pay' => [fn (): array => ['DELETE', '/pay/'.$this->sam->personalPays()->sole()->id, []]],
    'line, changed' => [fn (): array => ['PATCH', '/months/2026-12/lines/'.$this->theirMonth->lines()->sole()->id, ['note' => 'x']]],
    'line, removed' => [fn (): array => ['DELETE', '/months/2026-12/lines/'.$this->theirMonth->lines()->sole()->id, []]],
    'own line, in another month' => [fn (): array => ['PATCH', '/months/2026-12/lines/'.$this->november->lines()->first()->id, ['note' => 'x']]],
    'owner, payments' => [fn (): array => ['GET', '/shared/'.$this->sam->id.'/payments', []]],
    'owner, months' => [fn (): array => ['GET', '/shared/'.$this->sam->id.'/months', []]],
    'owner, a month' => [fn (): array => ['GET', '/shared/'.$this->sam->id.'/months/2026-12', []]],
    'owner, coming' => [fn (): array => ['GET', '/shared/'.$this->sam->id.'/coming', []]],
    'recipient' => [fn (): array => ['PUT', '/shares/'.User::factory()->inHousehold(Household::factory()->create())->create()->id, ['level' => 'all']]],
]);

it('answers 404 for a month the caller has not opened, whoever else has', function (string $method, string $path, array $body): void {
    resolve(PersonalMonthEditor::class)->open($this->sam, PersonalHome::month('2026-12'));

    personalCall($this->kim, $method, $path, $body)->assertNotFound()->assertExactJson(['message' => 'Not found.']);

    expect($this->sam->personalMonths()->sole()->pay_actual_minor)->toBeNull();
})->with([
    'an earlier one' => ['GET', '/months/2026-11', []],
    'one to come' => ['GET', '/months/2027-01', []],
    'no month' => ['GET', '/months/2026-13', []],
    'changed' => ['PATCH', '/months/2026-12', ['pay_actual_minor' => 1]],
    'closed' => ['POST', '/months/2026-12/close', []],
    'opened again' => ['POST', '/months/2026-12/reopen', []],
    'a line added' => ['POST', '/months/2026-12/lines', ['name' => 'Present', 'direction' => 'out', 'amount_minor' => 1, 'currency' => 'SEK']],
]);

it('answers 404 for an id that is none, as for one that nobody has', function (string $id): void {
    $gym = PersonalHome::payment($this->kim, 'Gym', 30000);
    resolve(PersonalMonthEditor::class)->open($this->kim, PersonalHome::month('2026-12'));
    // Not the language of the app, so that an answer from outside the routes would be told apart.
    $this->kim->update(['locale' => config('app.locale') === 'sv' ? 'en' : 'sv']);
    $paths = [['PATCH', '/payments/%s'], ['DELETE', '/payments/%s'], ['POST', '/payments/%s/prices'], ['DELETE', '/payments/'.$gym->id.'/prices/%s'], ['DELETE', '/pay/%s'], ['PATCH', '/months/2026-12/lines/%s'], ['DELETE', '/months/2026-12/lines/%s']];

    foreach ($paths as [$method, $path]) {
        $unknown = personalCall($this->kim, $method, sprintf($path, Str::uuid7()))->assertNotFound();

        expect(personalCall($this->kim, $method, sprintf($path, $id))->assertNotFound()->getContent())->toBe($unknown->getContent());
        // Without the ability it is refused before anything is said about the id.
        $this->json($method, PERSONAL.sprintf($path, $id), [], personalBearer($this->kim, ['read']))->assertForbidden();
    }
})->with([
    'a number' => '1',
    'a number too large' => '99999999999999999999999',
    'a word' => 'gym',
    'one digit short' => '01942f1e-7c1b-7000-8000-00000000000',
    'one digit too many' => '01942f1e-7c1b-7000-8000-0000000000000',
    'a line break' => '01942f1e-7c1b-7000-8000-000000000000%0A',
]);

it('gives out no number that could count what others have', function (): void {
    $answers = [];
    $call = function (User $user, string $method, string $path, array $body = []) use (&$answers): TestResponse {
        return $answers[$method.' '.$path] = personalCall($user, $method, $path, $body)->assertSuccessful();
    };

    $payment = $call($this->sam, 'POST', '/payments', gymBody())->json('data.id');
    $price = $call($this->sam, 'POST', '/payments/'.$payment.'/prices', ['amount_minor' => 1, 'currency' => 'SEK', 'interval' => 'month', 'from' => '2026-07'])->json('data.prices.1.id');
    $call($this->sam, 'PATCH', '/payments/'.$payment, ['shared' => true]);
    $pay = $call($this->sam, 'POST', '/pay', ['amount_minor' => 3000000, 'currency' => 'SEK', 'from' => '2026-01'])->json('data.id');
    $call($this->sam, 'POST', '/months', ['month' => '2026-12']);
    $line = $call($this->sam, 'POST', '/months/2026-12/lines', ['name' => 'Present', 'direction' => 'out', 'amount_minor' => 1, 'currency' => 'SEK'])->json('data.id');
    $call($this->sam, 'PATCH', '/months/2026-12/lines/'.$line, ['note' => 'x']);
    $call($this->sam, 'PATCH', '/months/2026-12', ['pay_actual_minor' => 1]);
    $call($this->sam, 'PUT', '/shares/'.$this->kim->id, ['level' => 'all']);
    $call($this->sam, 'PUT', '/shares/'.$this->robin->id, ['level' => 'picked']);

    foreach (['/months', '/months/2026-12', '/coming', '/payments', '/pay', '/shares'] as $path) {
        $call($this->sam, 'GET', $path);
    }

    foreach (['', '/payments', '/months', '/months/2026-12', '/coming'] as $path) {
        $call($this->kim, 'GET', '/shared'.($path === '' ? '' : '/'.$this->sam->id.$path));
    }

    $answers['picked'] = personalCall($this->robin, 'GET', '/shared/'.$this->sam->id.'/payments')->assertOk();

    $numbers = [];
    $ids = [];

    foreach ($answers as $answer) {
        $json = $answer->json();
        array_walk_recursive($json, function (mixed $value, int|string $key) use (&$numbers, &$ids): void {
            if (is_int($value) || is_float($value)) {
                $numbers[$key] = true;
            } elseif (($key === 'id' || Str::endsWith((string) $key, '_id')) && $value !== null) {
                $ids[] = $value;
            }
        });
    }

    // Amounts, and the members, whom everyone in the household knows of.
    expect(array_diff(array_keys($numbers), ['minor', 'member_id', 'owner_id']))->toBe([])
        ->and($ids)->toContain($payment, $price, $pay, $line)
        ->and(array_filter($ids, fn (mixed $id): bool => ! Str::isUuid($id, 7)))->toBe([]);
});

it('keeps the order payments were made in, however fast', function (): void {
    $made = PersonalPayment::factory()->for($this->sam)->count(300)->create()->modelKeys();

    expect($this->sam->personalPayments()->orderBy('id')->pluck('id')->all())->toBe($made);
});

it('changes nothing on a page that is only shared', function (): void {
    $payment = PersonalHome::payment($this->sam, 'Gym', 30000);
    $month = resolve(PersonalMonthEditor::class)->open($this->sam, PersonalHome::month('2026-12'));
    PersonalShares::set($this->sam, $this->kim, ShareLevel::All);

    foreach (personalRoutes() as $route) {
        if (in_array('owner', $route->parameterNames(), true)) {
            expect($route->methods())->toBe(['GET', 'HEAD'], (string) $route->getName());
        }
    }

    personalCall($this->kim, 'PATCH', '/payments/'.$payment->id, ['name' => 'Annat'])->assertNotFound();
    personalCall($this->kim, 'PATCH', '/months/2026-12/lines/'.$month->lines()->sole()->id, ['note' => 'x'])->assertNotFound();

    expect($payment->fresh()?->name)->toBe('Gym');
});

it('runs a month from start to close through the API', function (): void {
    $trail = Audit::query()->count();
    resolve(MonthOpener::class)->open($this->home->household, PersonalHome::month('2026-12'));
    $trail = Audit::query()->count() - $trail;
    $before = Audit::query()->count();
    PersonalHome::euro('2026-12-01', '11.0');

    personalCall($this->sam, 'GET', '/months')->assertExactJson(['data' => [['month' => '2026-12', 'status' => 'planned']]]);
    personalCall($this->sam, 'POST', '/pay', ['amount_minor' => 3000000, 'currency' => 'SEK', 'from' => '2026-01'])->assertCreated()
        ->assertJsonPath('data.amount', sek(3000000))->assertJsonPath('data.from', '2026-01');
    personalCall($this->sam, 'POST', '/payments', gymBody(name: 'Mobil', amount_minor: 29900, last_month: '2027-03', comment: 'Avbetalning'))->assertCreated();
    $music = personalCall($this->sam, 'POST', '/payments', gymBody(name: 'Musik', amount_minor: 1000, currency: 'EUR'))->assertCreated()->json('data.id');

    $opened = personalCall($this->sam, 'POST', '/months', ['month' => '2026-12'])->assertCreated()
        ->assertJsonPath('data.status', 'open')
        ->assertJsonPath('data.base_currency', 'SEK')
        ->assertJsonPath('data.pay', ['planned' => sek(3000000), 'actual' => null, 'source' => 'own'])
        ->assertJsonPath('data.household', ['state' => 'amount', 'amount' => sek(1095830), 'incomplete' => false, 'stored' => true, 'closed' => false])
        ->assertJsonPath('data.left', sek(3000000 - 1095830 - 29900 - 11000))
        ->assertJsonPath('data.household_changed', false);

    expect(array_keys($opened->json('data')))->toBe(['month', 'status', 'base_currency', 'pay', 'household', 'left', 'spread', 'household_changed', 'lines', 'cards_without_purchases', 'expenses', 'upcoming', 'on_card', 'moves', 'moves_out', 'ledger_change'])
        ->and($opened->json('data.lines.0'))->toBe([
            'id' => PersonalMonthLine::query()->where('name', 'Mobil')->sole()->id,
            'payment_id' => PersonalPayment::query()->where('name', 'Mobil')->sole()->id,
            'name' => 'Mobil',
            'comment' => 'Avbetalning',
            'note' => null,
            'direction' => 'out',
            'interval' => 'month',
            'planned' => sek(29900),
            'actual' => null,
            'due' => true,
            'counts' => true,
            'base' => sek(29900),
            'rate' => null,
            'rate_date' => null,
            'last_payment' => '2027-03',
            'debt_id' => null,
            'debt_left' => null,
            'asks_for_bill' => false,
            'category_id' => null,
        ]);

    // Opening it again changes nothing.
    personalCall($this->sam, 'POST', '/months', ['month' => '2026-12'])->assertOk();

    $line = PersonalMonthLine::query()->where('personal_payment_id', $music)->sole();
    personalCall($this->sam, 'PATCH', '/months/2026-12/lines/'.$line->id, ['actual_minor' => 11234, 'actual_currency' => 'SEK', 'note' => 'Som på kontoutdraget'])->assertOk()
        ->assertJsonPath('data.lines.1.actual', sek(11234))
        ->assertJsonPath('data.lines.1.base', sek(11234))
        ->assertJsonPath('data.lines.1.note', 'Som på kontoutdraget')
        ->assertJsonPath('data.left', sek(3000000 - 1095830 - 29900 - 11234));

    $present = personalCall($this->sam, 'POST', '/months/2026-12/lines', ['name' => 'Present', 'direction' => 'out', 'amount_minor' => 50000, 'currency' => 'SEK'])->assertCreated()
        ->assertJsonPath('data.name', 'Present')->assertJsonPath('data.payment_id', null)->assertJsonPath('data.interval', 'once')->json('data.id');
    personalCall($this->sam, 'DELETE', '/months/2026-12/lines/'.$line->id)->assertUnprocessable();
    personalCall($this->sam, 'DELETE', '/months/2026-12/lines/'.$present)->assertNoContent();
    personalCall($this->sam, 'PATCH', '/months/2026-12', ['pay_actual_minor' => 3100000])->assertOk()->assertJsonPath('data.pay.actual', sek(3100000));

    $asked = personalCall($this->sam, 'POST', '/months/2026-12/close')->assertUnprocessable();
    expect(array_keys($asked->json()))->toBe(['message'])
        ->and($asked->json('message'))->toContain('Confirm to close anyway.');

    personalCall($this->sam, 'POST', '/months/2026-12/close', ['confirmed' => true])->assertOk()
        ->assertJsonPath('data.status', 'closed')
        ->assertJsonPath('data.household.closed', true)
        ->assertJsonPath('data.left', sek(3100000 - 1095830 - 29900 - 11234));

    foreach ([
        ['PATCH', '/months/2026-12', ['pay_actual_minor' => 1]],
        ['PATCH', '/months/2026-12', []],
        ['PATCH', '/months/2026-12/lines/'.$line->id, []],
        ['POST', '/months/2026-12/lines', ['name' => 'Present', 'direction' => 'out', 'amount_minor' => 1, 'currency' => 'SEK']],
        ['DELETE', '/months/2026-12/lines/'.$line->id, []],
        ['POST', '/months/2026-12/close', ['confirmed' => true]],
    ] as [$method, $path, $body]) {
        expect(array_keys(personalCall($this->sam, $method, $path, $body)->assertConflict()->json()))->toBe(['message']);
    }

    personalCall($this->sam, 'GET', '/months')->assertExactJson(['data' => [['month' => '2026-12', 'status' => 'closed']]]);
    personalCall($this->sam, 'POST', '/months/2026-12/reopen')->assertOk()->assertJsonPath('data.status', 'open');
    personalCall($this->sam, 'POST', '/months/2026-12/reopen')->assertConflict();
    // Null takes the actual pay away, and leaving it out does not.
    personalCall($this->sam, 'PATCH', '/months/2026-12')->assertOk()->assertJsonPath('data.pay.actual', sek(3100000));
    personalCall($this->sam, 'PATCH', '/months/2026-12', ['pay_actual_minor' => null])->assertOk()->assertJsonPath('data.pay.actual', null);

    // Only the household's own month is in its history.
    expect($trail)->toBeGreaterThan(0)
        ->and(Audit::query()->count())->toBe($before);
});

it('lists the opened months and those that can be opened, the latest first', function (): void {
    $this->travelTo('2026-09-17 10:00:00');
    personalCall($this->sam, 'POST', '/months', ['month' => '2026-09'])->assertCreated();
    $this->travelTo('2026-12-17 10:00:00');
    personalCall($this->sam, 'POST', '/months', ['month' => '2026-11'])->assertCreated();

    personalCall($this->sam, 'GET', '/months')->assertExactJson(['data' => [
        ['month' => '2026-12', 'status' => 'planned'],
        ['month' => '2026-11', 'status' => 'open'],
        ['month' => '2026-10', 'status' => 'planned'],
        ['month' => '2026-09', 'status' => 'open'],
    ]]);
    personalCall($this->sam, 'GET', '/months/2026-10')->assertOk()->assertJsonPath('data.status', 'planned');
    personalCall($this->sam, 'POST', '/months', ['month' => '2026-08'])->assertUnprocessable()
        ->assertExactJson(['message' => 'Only the current month can be opened, or one you have missed since the first you opened.']);
});

it('says when a figure is not known and never how much is left without it', function (): void {
    Http::fake(['*' => Http::response(status: 500)]);
    PersonalHome::pay($this->sam, 3000000);
    PersonalHome::payment($this->sam, 'Musik', 1000, currency: 'EUR');

    personalCall($this->sam, 'GET', '/months/2026-12')->assertOk()
        ->assertJsonPath('data.lines.0.planned', ['minor' => 1000, 'currency' => 'EUR'])
        ->assertJsonPath('data.lines.0.base', null)
        ->assertJsonPath('data.left', null)
        ->assertJsonPath('data.spread', null);

    $this->home->household->update(['payer_id' => null]);

    personalCall($this->kim, 'GET', '/months/2026-12')->assertOk()
        ->assertJsonPath('data.household.state', 'not_ready')
        ->assertJsonPath('data.household.amount', null)
        ->assertJsonPath('data.left', null);
});

it('keeps a line that is not due any more for its note, out of the figures', function (): void {
    PersonalHome::pay($this->sam, 3000000);
    $gym = PersonalHome::payment($this->sam, 'Gym', 30000);
    $line = resolve(PersonalMonthEditor::class)->open($this->sam, PersonalHome::month('2026-12'))->lines()->sole();
    $url = '/months/2026-12/lines/'.$line->id;
    personalCall($this->sam, 'PATCH', $url, ['note' => 'Uppsagt'])->assertOk();
    personalCall($this->sam, 'PATCH', '/payments/'.$gym->id, ['last_month' => '2026-11'])->assertOk()
        ->assertJsonPath('data.next_month', null)->assertJsonPath('data.last_payment', '2026-11');

    personalCall($this->sam, 'GET', '/months/2026-12')
        ->assertJsonPath('data.lines.0.due', false)
        ->assertJsonPath('data.lines.0.counts', false)
        ->assertJsonPath('data.lines.0.base', null)
        ->assertJsonPath('data.left', sek(3000000 - 1095830));

    // Without the note there is nothing to keep it for, so the answer is the month, without the line.
    personalCall($this->sam, 'PATCH', $url, ['note' => null])->assertOk()->assertJsonPath('data.lines', []);
});

it('lists, changes and deletes payments and their prices', function (): void {
    $id = personalCall($this->sam, 'POST', '/payments', gymBody(name: 'Bilförsäkring', amount_minor: 240000, interval: 'year', first_month: '2026-03'))->assertCreated()->json('data.id');
    $price = personalCall($this->sam, 'POST', '/payments/'.$id.'/prices', ['amount_minor' => 130000, 'currency' => 'SEK', 'interval' => 'half_year', 'from' => '2027-03'])->assertCreated()->json('data.prices.1.id');

    // The same month again puts another price in place of it.
    $list = personalCall($this->sam, 'POST', '/payments/'.$id.'/prices', ['amount_minor' => 140000, 'currency' => 'SEK', 'interval' => 'half_year', 'from' => '2027-03'])->assertOk()->json('data');

    expect($list)->toBe([
        'id' => $id,
        'name' => 'Bilförsäkring',
        'direction' => 'out',
        'comment' => null,
        'shared' => false,
        'amount' => sek(140000),
        'interval' => 'half_year',
        'next_month' => '2027-03',
        'last_month' => null,
        'last_payment' => null,
        'prices' => [
            ['id' => PersonalPaymentPrice::query()->oldest('valid_from')->firstOrFail()->id, 'from' => '2026-03', 'amount' => sek(240000), 'interval' => 'year'],
            ['id' => $price, 'from' => '2027-03', 'amount' => sek(140000), 'interval' => 'half_year'],
        ],
        'category_id' => null,
    ]);

    personalCall($this->sam, 'GET', '/payments')->assertExactJson(['data' => [$list]]);
    personalCall($this->sam, 'DELETE', '/payments/'.$id.'/prices/'.$list['prices'][0]['id'])->assertUnprocessable()
        ->assertExactJson(['message' => 'The first price of a payment cannot be removed. Change it, or delete the payment.']);
    personalCall($this->sam, 'DELETE', '/payments/'.$id.'/prices/'.$price)->assertNoContent();
    personalCall($this->sam, 'GET', '/payments')->assertJsonPath('data.0.amount', sek(240000));
    personalCall($this->sam, 'DELETE', '/payments/'.$id)->assertNoContent();
    personalCall($this->sam, 'GET', '/payments')->assertExactJson(['data' => []]);
});

it('lists and deletes the pay, and puts one in place of another from the same month', function (): void {
    $body = ['amount_minor' => 3000000, 'currency' => 'SEK', 'from' => '2026-01'];
    personalCall($this->sam, 'POST', '/pay', $body)->assertCreated();
    personalCall($this->sam, 'POST', '/pay', [...$body, 'amount_minor' => 3100000])->assertOk();
    personalCall($this->sam, 'POST', '/pay', [...$body, 'from' => '2026-06'])->assertCreated();

    [$later, $first] = $this->sam->personalPays()->orderByDesc('valid_from')->pluck('id')->all();

    personalCall($this->sam, 'GET', '/pay')->assertExactJson(['data' => [
        ['id' => $later, 'amount' => sek(3000000), 'from' => '2026-06'],
        ['id' => $first, 'amount' => sek(3100000), 'from' => '2026-01'],
    ]]);
    personalCall($this->sam, 'DELETE', '/pay/'.$later)->assertNoContent();

    expect(PersonalPay::query()->sole()->id)->toBe($first);
});

it('keeps the value of a field that is not sent', function (array $sent, array $changed): void {
    $values = ['name' => 'Gym', 'comment' => 'Ett år i taget', 'shared' => true, 'last_month' => '2027-06'];
    $id = personalCall($this->sam, 'POST', '/payments', gymBody(...$values))->assertCreated()->json('data.id');

    personalCall($this->sam, 'PATCH', '/payments/'.$id, $sent)->assertOk();

    $now = personalCall($this->sam, 'GET', '/payments')->json('data.0');
    expect(array_intersect_key($now, $values))->toEqual([...$values, ...$changed]);
})->with([
    'nothing' => [[], []],
    'the name' => [['name' => 'Badhus'], ['name' => 'Badhus']],
    'the comment' => [['comment' => 'Annat'], ['comment' => 'Annat']],
    'no comment' => [['comment' => null], ['comment' => null]],
    'the switch' => [['shared' => false], ['shared' => false]],
    'the last month' => [['last_month' => '2027-01'], ['last_month' => '2027-01']],
    'no last month' => [['last_month' => null], ['last_month' => null]],
]);

it('keeps the actual amount or the note of a line when only the other is sent', function (): void {
    PersonalHome::payment($this->sam, 'Gym', 30000);
    $line = resolve(PersonalMonthEditor::class)->open($this->sam, PersonalHome::month('2026-12'))->lines()->sole();
    $url = '/months/2026-12/lines/'.$line->id;
    personalCall($this->sam, 'PATCH', $url, ['actual_minor' => 0, 'actual_currency' => 'SEK', 'note' => 'Gratis'])->assertOk();

    personalCall($this->sam, 'PATCH', $url, ['note' => 'Nästan gratis'])->assertJsonPath('data.lines.0.actual', sek(0))->assertJsonPath('data.lines.0.note', 'Nästan gratis');
    personalCall($this->sam, 'PATCH', $url, ['actual_minor' => null])->assertJsonPath('data.lines.0.actual', null)->assertJsonPath('data.lines.0.note', 'Nästan gratis');
});

it('does not bring back what another request changed after this one began', function (): void {
    $gym = PersonalHome::payment($this->sam, 'Gym', 30000);
    $editor = resolve(PaymentEditor::class);
    $editor->update($gym, 'Gym', null, true, null);

    $line = resolve(PersonalMonthEditor::class)->open($this->sam, PersonalHome::month('2026-12'))->lines()->sole();
    $during = function (Closure $other): void {
        $done = false;
        Event::listen(function (TransactionBeginning $event) use (&$done, $other): void {
            if (! $done) {
                $done = true;
                $other();
            }
        });
    };

    // The sharing was turned off after this request read the payment.
    $during(fn () => DB::table('personal_payments')->update(['shared' => false]));
    personalCall($this->sam, 'PATCH', '/payments/'.$gym->id, ['name' => 'Badhus'])->assertOk()->assertJsonPath('data.shared', false);

    $during(fn () => DB::table('personal_month_lines')->update(['actual_minor' => 12345, 'actual_currency' => 'SEK']));
    personalCall($this->sam, 'PATCH', '/months/2026-12/lines/'.$line->id, ['note' => 'x'])->assertOk()->assertJsonPath('data.lines.0.actual', sek(12345));
});

it('refuses what is not valid with a text, and never repeats it', function (string $method, string $path, array $body, string $field): void {
    $gym = PersonalHome::payment($this->sam, 'Gym', 30000);
    $line = resolve(PersonalMonthEditor::class)->open($this->sam, PersonalHome::month('2026-12'))->lines()->sole();
    $path = str_replace(['{payment}', '{line}'], [(string) $gym->id, (string) $line->id], $path);

    $response = personalCall($this->sam, $method, $path, $body)->assertUnprocessable()->assertJsonValidationErrors([$field]);

    expect(array_keys($response->json('errors')))->toBe([$field])
        ->and($response->getContent())->not->toContain('Hemlig', '7654321');
})->with(function (): Generator {
    $long = 'Hemlig'.str_repeat('å', 95);
    $text = 'Hemlig'.str_repeat('å', 495);
    $amounts = ['missing' => null, 'below zero' => -7654321, 'too large' => 1_000_000_000_001, 'a decimal' => 7654321.5, 'true' => true, 'text' => 'Hemlig'];
    $months = ['a day' => '2026-01-01', 'no month' => '2026-13', 'before 1900' => '1899-12', 'after 2100' => '2101-01', 'a list' => ['2026-01']];
    $currencies = ['missing' => null, 'unknown' => 'XYZ', 'small letters' => 'sek', 'a list' => ['SEK']];
    $payment = ['name' => 'Gym', 'direction' => 'out', 'amount_minor' => 1, 'currency' => 'SEK', 'interval' => 'month', 'first_month' => '2026-01'];
    $price = ['amount_minor' => 1, 'currency' => 'SEK', 'interval' => 'month', 'from' => '2026-07'];
    $pay = ['amount_minor' => 1, 'currency' => 'SEK', 'from' => '2026-07'];
    $line = ['name' => 'Present', 'direction' => 'out', 'amount_minor' => 1, 'currency' => 'SEK'];
    $lines = '/months/2026-12/lines';

    foreach (['blank' => " \u{00A0}\u{200B}", 'missing' => null, 'too long' => $long, 'a list' => ['Hemlig']] as $case => $name) {
        yield 'payment name '.$case => ['POST', '/payments', [...$payment, 'name' => $name], 'name'];
        yield 'new payment name '.$case => ['PATCH', '/payments/{payment}', ['name' => $name], 'name'];
        yield 'line name '.$case => ['POST', $lines, [...$line, 'name' => $name], 'name'];
    }

    foreach ($amounts as $case => $amount) {
        yield 'payment amount '.$case => ['POST', '/payments', [...$payment, 'amount_minor' => $amount], 'amount_minor'];
        yield 'price amount '.$case => ['POST', '/payments/{payment}/prices', [...$price, 'amount_minor' => $amount], 'amount_minor'];
        yield 'pay amount '.$case => ['POST', '/pay', [...$pay, 'amount_minor' => $amount], 'amount_minor'];
        yield 'line amount '.$case => ['POST', $lines, [...$line, 'amount_minor' => $amount], 'amount_minor'];

        if ($amount !== null) {
            yield 'actual pay '.$case => ['PATCH', '/months/2026-12', ['pay_actual_minor' => $amount], 'pay_actual_minor'];
            yield 'actual amount '.$case => ['PATCH', $lines.'/{line}', ['actual_minor' => $amount, 'actual_currency' => 'SEK'], 'actual_minor'];
        }
    }

    foreach ($months as $case => $month) {
        yield 'first month '.$case => ['POST', '/payments', [...$payment, 'first_month' => $month], 'first_month'];
        yield 'last month '.$case => ['POST', '/payments', [...$payment, 'last_month' => $month], 'last_month'];
        yield 'new last month '.$case => ['PATCH', '/payments/{payment}', ['last_month' => $month], 'last_month'];
        yield 'price from '.$case => ['POST', '/payments/{payment}/prices', [...$price, 'from' => $month], 'from'];
        yield 'pay from '.$case => ['POST', '/pay', [...$pay, 'from' => $month], 'from'];
        yield 'opened '.$case => ['POST', '/months', ['month' => $month], 'month'];
    }

    foreach ($currencies as $case => $currency) {
        yield 'payment currency '.$case => ['POST', '/payments', [...$payment, 'currency' => $currency], 'currency'];
        yield 'price currency '.$case => ['POST', '/payments/{payment}/prices', [...$price, 'currency' => $currency], 'currency'];
        yield 'line currency '.$case => ['POST', $lines, [...$line, 'currency' => $currency], 'currency'];
        yield 'actual currency '.$case => ['PATCH', $lines.'/{line}', ['actual_minor' => 1, 'actual_currency' => $currency], 'actual_currency'];
    }

    yield 'pay in another currency' => ['POST', '/pay', [...$pay, 'currency' => 'EUR'], 'currency'];
    yield 'a currency without an amount' => ['PATCH', $lines.'/{line}', ['actual_currency' => 'SEK'], 'actual_currency'];
    yield 'payment comment' => ['POST', '/payments', [...$payment, 'comment' => $text], 'comment'];
    yield 'new payment comment' => ['PATCH', '/payments/{payment}', ['comment' => $text], 'comment'];
    yield 'line note' => ['POST', $lines, [...$line, 'note' => $text], 'note'];
    yield 'new line note' => ['PATCH', $lines.'/{line}', ['note' => $text], 'note'];
    yield 'interval' => ['POST', '/payments', [...$payment, 'interval' => 'Hemlig'], 'interval'];
    yield 'direction' => ['POST', '/payments', [...$payment, 'direction' => 'Hemlig'], 'direction'];
    yield 'shared' => ['PATCH', '/payments/{payment}', ['shared' => null], 'shared'];
    yield 'confirmed' => ['POST', '/months/2026-12/close', ['confirmed' => 'Hemlig'], 'confirmed'];
});

it('takes the longest texts and the largest amount', function (): void {
    $body = gymBody(name: str_repeat('å', 100), comment: str_repeat('ö', 500), amount_minor: 1_000_000_000_000);

    personalCall($this->sam, 'POST', '/payments', $body)->assertCreated()->assertJsonPath('data.name', $body['name'])->assertJsonPath('data.comment', $body['comment']);
    personalCall($this->sam, 'POST', '/months', ['month' => '2026-12'])->assertCreated();
});

it('answers a refused change with its reason', function (string $method, string $path, array $body, string $message): void {
    $gym = PersonalHome::payment($this->sam, 'Gym', 30000);
    $barnbidrag = PersonalHome::payment($this->sam, 'Barnbidrag', 125000, direction: PaymentDirection::In);
    $line = resolve(PersonalMonthEditor::class)->open($this->sam, PersonalHome::month('2026-12'))->lines()->first();

    personalCall($this->sam, $method, str_replace(['{payment}', '{income}', '{line}', '{self}'], [(string) $gym->id, (string) $barnbidrag->id, (string) $line?->id, (string) $this->sam->id], $path), $body)
        ->assertUnprocessable()->assertExactJson(['message' => $message]);
})->with([
    'an income that is shared' => ['PATCH', '/payments/{income}', ['shared' => true], 'Only payments can be shown to others, not money in.'],
    'a last month before the first' => ['PATCH', '/payments/{payment}', ['last_month' => '2025-12'], 'The month is outside the payment: it must be from its first month up to its last.'],
    'a third currency' => ['PATCH', '/months/2026-12/lines/{line}', ['actual_minor' => 1, 'actual_currency' => 'EUR'], 'Enter the amount in the currency of the line or of the household.'],
    'sharing with oneself' => ['PUT', '/shares/{self}', ['level' => 'all'], 'You cannot share with yourself.'],
]);

it('sets and lists what the caller shares with the other active members', function (User $caller): void {
    $gone = User::factory()->inHousehold($this->home->household)->deactivated()->create();
    [$first, $second] = $this->home->household->members()->whereNull('deactivated_at')->whereKeyNot($caller->id)->orderBy('id')->get()->all();
    // The whole page has the expenses too, unless the caller says otherwise.
    $row = fn (User $member, string $level): array => ['member_id' => $member->id, 'name' => $member->name, 'level' => $level, 'includes_expenses' => $level === 'all'];

    personalCall($caller, 'GET', '/shares')->assertExactJson(['data' => [$row($first, 'none'), $row($second, 'none')]]);
    personalCall($caller, 'PUT', '/shares/'.$first->id, ['level' => 'all'])->assertOk()->assertExactJson(['data' => $row($first, 'all')]);
    personalCall($caller, 'PUT', '/shares/'.$second->id, ['level' => 'picked'])->assertOk()->assertExactJson(['data' => $row($second, 'picked')]);
    personalCall($caller, 'GET', '/shares')->assertExactJson(['data' => [$row($first, 'all'), $row($second, 'picked')]]);
    personalCall($caller, 'PUT', '/shares/'.$first->id, ['level' => 'none'])->assertOk()->assertExactJson(['data' => $row($first, 'none')]);
    personalCall($caller, 'PUT', '/shares/'.$second->id, ['level' => 'everything'])->assertUnprocessable()->assertJsonValidationErrors(['level']);
    personalCall($caller, 'PUT', '/shares/'.$second->id)->assertUnprocessable()->assertJsonValidationErrors(['level']);
    personalCall($caller, 'PUT', '/shares/'.$gone->id, ['level' => 'all'])->assertUnprocessable()
        ->assertExactJson(['message' => 'The member is deactivated, so nothing can be shared with them.']);

    expect(PersonalShare::query()->sole()->only(['owner_id', 'recipient_id', 'level']))
        ->toBe(['owner_id' => $caller->id, 'recipient_id' => $second->id, 'level' => ShareLevel::Picked]);
})->with(['a manager' => [fn (): User => $this->sam], 'a contributor' => [fn (): User => $this->kim]]);

it('shows picked payments and says nothing of the rest', function (): void {
    $gym = PersonalHome::payment($this->sam, 'Gym', 30000, comment: 'Ett år i taget', lastMonth: '2027-06');
    PersonalShares::set($this->sam, $this->kim, ShareLevel::Picked);
    $url = '/shared/'.$this->sam->id;

    // With nothing picked, too, there is only an empty list.
    personalCall($this->kim, 'GET', $url.'/payments')->assertOk()->assertExactJson(['data' => ['payments' => [], 'sum' => sek(0)]]);

    personalCall($this->sam, 'PATCH', '/payments/'.$gym->id, ['shared' => true])->assertOk();
    $alone = personalCall($this->kim, 'GET', $url.'/payments')->assertOk()->assertExactJson(['data' => [
        'payments' => [[
            'name' => 'Gym',
            'amount' => sek(30000),
            'interval' => 'month',
            'next_month' => '2026-12',
            'last_payment' => '2027-06',
            'comment' => 'Ett år i taget',
        ]],
        'sum' => sek(30000),
    ]]);

    PersonalHome::payment($this->sam, 'Hemlig', 7654321);
    PersonalHome::pay($this->sam, 8888888);
    $month = resolve(PersonalMonthEditor::class)->open($this->sam, PersonalHome::month('2026-12'));
    resolve(PersonalMonthEditor::class)->addLine($month, 'Engångsköp', PaymentDirection::Out, Money::of(5555555, 'SEK'), 'Privat');

    // To the letter what it was when there was nothing else, headers aside.
    expect(personalCall($this->kim, 'GET', $url.'/payments')->getContent())->toBe($alone->getContent());

    personalCall($this->kim, 'GET', '/shared')->assertExactJson(['data' => [['owner_id' => $this->sam->id, 'name' => 'Sam', 'views' => ['payments']]]]);

    foreach (['/months', '/months/2026-12', '/coming'] as $path) {
        personalCall($this->kim, 'GET', $url.$path)->assertNotFound()->assertExactJson(['message' => 'Not found.']);
    }
});

/**
 * The answer about one month or more, without what is told differently to its owner and to a contributor who may see it:
 * SharedExpensesTest has that.
 */
function sharedFigures(TestResponse $answer): mixed
{
    $data = $answer->assertOk()->json('data');
    $strip = fn (array $month): array => array_diff_key($month, array_flip(['moves', 'moves_out', 'ledger_change', 'ledger', 'left_before_expenses']));

    return array_is_list($data) ? array_map($strip, $data) : $strip($data);
}

it('shows the whole page as its owner sees it, until the sharing ends', function (): void {
    PersonalHome::payment($this->sam, 'Gym', 30000, comment: 'Ett år i taget');
    PersonalHome::payment($this->sam, 'Barnbidrag', 125000, direction: PaymentDirection::In);
    PersonalHome::pay($this->sam, 3000000);
    resolve(PersonalMonthEditor::class)->open($this->sam, PersonalHome::month('2026-12'));
    PersonalShares::set($this->sam, $this->kim, ShareLevel::All);
    $paths = ['/payments', '/months', '/months/2026-12', '/coming'];

    personalCall($this->kim, 'GET', '/shared')->assertExactJson(['data' => [['owner_id' => $this->sam->id, 'name' => 'Sam', 'views' => ['months', 'payments', 'expenses']]]]);
    personalCall($this->robin, 'GET', '/shared')->assertExactJson(['data' => []]);

    foreach (['/months/2026-12', '/coming'] as $path) {
        expect(sharedFigures(personalCall($this->kim, 'GET', '/shared/'.$this->sam->id.$path)))->toBe(sharedFigures(personalCall($this->sam, 'GET', $path)))->not->toBeEmpty();
    }

    foreach (['/payments', '/months'] as $path) {
        // All but whether others see a payment: that would tell what the owner shares with them.
        $own = str_replace('"shared":false,', '', (string) personalCall($this->sam, 'GET', $path)->assertOk()->getContent());

        expect(personalCall($this->kim, 'GET', '/shared/'.$this->sam->id.$path)->assertOk()->getContent())->toBe($own);
    }

    personalCall($this->kim, 'GET', '/shared/'.$this->sam->id.'/months/2026-11')->assertNotFound();
    personalCall($this->sam, 'PUT', '/shares/'.$this->kim->id, ['level' => 'none'])->assertOk();

    foreach ($paths as $path) {
        personalCall($this->kim, 'GET', '/shared/'.$this->sam->id.$path)->assertNotFound()->assertExactJson(['message' => 'Not found.']);
    }
});

it('goes by one reading of what is shared', function (): void {
    PersonalHome::payment($this->sam, 'Gym', 30000);
    PersonalShares::set($this->sam, $this->kim, ShareLevel::All);
    $own = str_replace('"shared":false,', '', (string) personalCall($this->sam, 'GET', '/payments')->getContent());
    $done = false;

    // The sharing ends right after it was looked up.
    DB::listen(function (QueryExecuted $query) use (&$done): void {
        if (! $done && str_contains($query->sql, 'personal_shares')) {
            $done = true;
            DB::table('personal_shares')->delete();
        }
    });

    expect(personalCall($this->kim, 'GET', '/shared/'.$this->sam->id.'/payments')->getContent())->toBe($own)
        ->and($done)->toBeTrue();
});

it('leaves no trace of personal texts and amounts in the log or the history', function (): void {
    $before = Audit::query()->count();
    // The writes fail in the database, for a reason nobody foresaw.
    DB::statement('ALTER TABLE personal_payment_prices RENAME COLUMN amount_minor TO renamed');
    $status = null;

    $log = loggedDuring(function () use (&$status): void {
        $status = personalCall($this->sam, 'POST', '/payments', gymBody(name: 'Hemlig gym', comment: 'Hemlig text', amount_minor: 7654321))->getStatusCode();
    });

    expect($status)->toBe(500)
        ->and($log)->toContain('PaymentController')
        ->not->toContain('Hemlig', '7654321')
        ->and(Audit::query()->count())->toBe($before);
});

it('has every personal operation as a tool', function (): void {
    $names = array_map(fn (RoutingRoute $route): string => (string) $route->getName(), personalRoutes());

    expect(array_diff($names, array_keys(ToolMap::NAMES)))->toBe([])
        ->and(array_filter($names, fn (string $name): bool => ! str_starts_with(ToolMap::NAMES[$name] ?? '', 'homechecker_personal_')))->toBe([])
        ->and($names)->toHaveCount(51);
});
