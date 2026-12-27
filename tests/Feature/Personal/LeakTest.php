<?php

declare(strict_types=1);
use App\Http\Controllers\Web\PersonalController;
use App\Http\RouteAccess;
use App\Personal\PersonalShares;
use App\Personal\ShareLevel;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Support\AnswerWalk;
use Tests\Support\PersonalHome;

require_once __DIR__.'/../../Support/leaks.php';

beforeEach(fn () => prepareLeaks($this));

it('finds a text and an amount however they are written', function (string $answer, array $found): void {
    expect(findIn($answer, ['Överraskningen', 1262888]))->toBe($found);
})->with([
    'minor units' => ['{"minor":1262888}', [1262888]],
    'Swedish' => ['12 628,88 kr', [1262888]],
    'Swedish, hard space' => ["12\u{a0}628,88\u{a0}kr", [1262888]],
    'Swedish, narrow space' => ["12\u{202f}628,88", [1262888]],
    'decimal' => ['12628.88', [1262888]],
    'English' => ['SEK 12,628.88', [1262888]],
    'escaped in JSON' => ['"12\u00a0628,88 \u00d6verraskningen"', ['Överraskningen', 1262888]],
    'escaped in JSON within JSON' => [json_encode(json_encode(['name' => 'Överraskningen'])), ['Överraskningen']],
    'escaped in HTML' => ['&Ouml;verraskningen 12&nbsp;628,88', ['Överraskningen', 1262888]],
    'in an address' => ['/x?name=%C3%96verraskningen', ['Överraskningen']],
    'in a sentence' => ['Raden "överraskningen" finns.', ['Överraskningen']],
    'a longer number' => ['11262888 12628880', []],
    'a part of a token' => ['a1262888 1262888f', []],
]);

it('finds a percent however it is written', function (string $answer, bool $found): void {
    expect(findIn($answer, ['7.3519']))->toBe($found ? ['7.3519'] : []);
})->with([
    'a string' => ['{"percent":"7.3519"}', true],
    'Swedish' => ['7,3519 %', true],
    'with all its decimals' => ['"7.351900"', true],
    'a longer number' => ['17.3519 7.35191 1.7.3519', false],
]);

it('asks for every route, and gets an answer worth searching', function (): void {
    // The walk goes by the router, so all it can miss is what it leaves out itself: that must not be a route of RouteAccess.
    $names = array_map(fn (RoutingRoute $route): string => (string) $route->getName(), AnswerWalk::routes());
    expect(array_values(array_diff([...RouteAccess::CONTRIBUTOR, ...RouteAccess::MANAGER], $names)))->toBe([]);

    sharePicked($this->sam);
    // One's own debt is read by its id, and that of someone else by theirs.
    $walk = $this->walk->with([...keepToOneself($this->sam), 'debt' => [PersonalHome::debt($this->alex)->id]]);
    PersonalShares::set($this->sam, $this->alex, ShareLevel::All, true);
    $answers = $walk->reads($this->alex);
    $asked = array_unique(array_column($answers, 'route'));
    $answered = array_column(array_filter($answers, fn (array $answer): bool => $answer['status'] === 200), 'route');

    // A manager with whom the whole page is shared gets every page and record, and not an error that would say nothing.
    expect(array_values(array_diff($asked, $answered)))->toEqualCanonicalizing([
        // Lead on to another page, or have no body.
        'home', 'settings', 'sanctum.csrf-cookie',
        // For those who are not signed in, or have not confirmed their address or set up two-factor authentication.
        'login', 'password.request', 'password.reset', 'passkey.login-options', 'two-factor.login', 'two-factor.secret-key',
        'verification.notice', 'verification.verify',
    ]);
});

it('knows every personal route', function (): void {
    $visited = array_map(fn (RoutingRoute $route): string => (string) $route->getName(), AnswerWalk::routes());
    $personal = array_filter(Route::getRoutes()->getRoutes(), fn (RoutingRoute $route): bool => $route->getControllerClass() === PersonalController::class
        || Str::startsWith((string) $route->getControllerClass(), 'App\Http\Controllers\Api\Personal\\'));

    expect(count($personal))->toBeGreaterThan(30);

    foreach ($personal as $route) {
        // By their name the tests tell them from those of the household.
        expect($visited)->toContain($route->getName())
            ->and($route->getName())->toStartWith('personal-');
    }
});

it('finds all of it in what the owner gets, on the pages, in the API and through MCP', function (): void {
    sharePicked($this->sam);
    $walk = $this->walk->with(keepToOneself($this->sam));
    $all = [...PICKED, ...UNPICKED, ...OWN_ONLY, PART, ...personalIds($this->sam), ...$this->sam->personalPays()->pluck('id')->all()];
    $answers = $walk->reads($this->sam);

    expect(foundBy($answers, $all))->toBe(array_fill_keys(AnswerWalk::CHANNELS, $all))
        ->and(leaks($answers, [...NEVER_SHOWN, PICKED_SUM]))->toBe([]);

    $history = historySecrets($this->sam);
    expect(array_intersect_key(foundBy($answers, $history), array_flip(HISTORY_CHANNELS)))->toBe(array_fill_keys(HISTORY_CHANNELS, $history));

    // By these names someone else must not find them.
    $debts = array_values(array_filter($answers, fn (array $answer): bool => in_array($answer['route'], ['personal-debts.show', 'personal-debt-history.show', 'personal-months.show'], true) && $answer['by'] !== 'html'));
    expect($debts)->not->toBe([]);

    foreach ([...OWN_FIELDS, ...DEBT_FIELDS, ...HISTORY_FIELDS] as $field) {
        expect(implode("\n", fieldsOf($debts, [$field])))->toContain(': '.$field);
    }

    // And only on the personal pages: not on those of the household, for the owner either.
    $household = array_values(array_filter($answers, fn (array $answer): bool => ! str_starts_with($answer['route'], 'personal-')));
    expect(leaks($household, [...array_values(array_diff($all, [PART])), ...$history]))->toBe([]);
});

it('gives someone else only what is shared with them', function (string $viewer): void {
    sharePicked($this->sam);
    $walk = $this->walk->with(keepToOneself($this->sam));
    $viewer = $this->{$viewer};
    $ids = personalIds($this->sam);
    $own = [...OWN_ONLY, ...$this->sam->personalPays()->pluck('id')->all()];
    // A manager sees Sam's part of the household on the household's pages: only for a contributor does it tell anything.
    $part = $viewer->isManager() ? [] : [PART];
    $history = historySecrets($this->sam);
    $secrets = [...PICKED, PICKED_SUM, ...UNPICKED, ...$history, ...NEVER_SHOWN, ...$own, ...$ids, ...$part];

    // Nothing is shared: also when it is with someone else.
    PersonalShares::set($this->sam, $this->robin, ShareLevel::All, true);
    expect(leaks([...$walk->reads($viewer), ...$walk->writes($viewer)], $secrets))->toBe([], 'with no sharing');

    // Picked payments: on the two routes for them, and nothing else there.
    $picked = [...PICKED, PICKED_SUM];
    PersonalShares::set($this->sam, $viewer, ShareLevel::Picked);
    $answers = [...$walk->reads($viewer), ...$walk->writes($viewer)];
    expect(leaks($answers, $secrets, $picked, only: '*payments'))->toBe([], 'with picked payments')
        // Nor by a name that one of them is a debt, made of loans, or has a history.
        ->and(fieldsIn($answers, [...OWN_FIELDS, ...DEBT_FIELDS, ...HISTORY_FIELDS]))->toBe([])
        ->and(foundBy($answers, $picked))->toBe(array_fill_keys(AnswerWalk::CHANNELS, $picked));

    // The whole page: all that the owner sees of it, on the routes about the owner.
    $whole = [...PICKED, ...UNPICKED, ...$ids, ...$part];
    PersonalShares::set($this->sam, $viewer, ShareLevel::All, true);
    $answers = [...$walk->reads($viewer), ...$walk->writes($viewer)];
    expect(leaks($answers, $secrets, [...$whole, ...$history]))->toBe([], 'with the whole page')
        ->and(array_intersect_key(foundBy($answers, $history), array_flip(HISTORY_CHANNELS)))->toBe(array_fill_keys(HISTORY_CHANNELS, $history))
        ->and(foundBy($answers, $whole))->toBe(array_fill_keys(AnswerWalk::CHANNELS, $whole))
        // What moved, so that a move can be undone, is for the owner.
        ->and(fieldsIn($answers, OWN_FIELDS))->toBe([]);

    // Lowered to picked payments: the next answers have no more than those.
    PersonalShares::set($this->sam, $viewer, ShareLevel::Picked);
    $answers = [...$walk->reads($viewer), ...$walk->writes($viewer)];
    expect(leaks($answers, $secrets, $picked, only: '*payments'))->toBe([], 'after the sharing was lowered')
        ->and(fieldsIn($answers, [...OWN_FIELDS, ...DEBT_FIELDS, ...HISTORY_FIELDS]))->toBe([])
        ->and(foundBy($answers, $picked))->toBe(array_fill_keys(AnswerWalk::CHANNELS, $picked));

    PersonalShares::set($this->sam, $viewer, null);
    expect(leaks($walk->reads($viewer), $secrets))->toBe([], 'after the sharing ended');
})->with(['another manager' => 'alex', 'a contributor' => 'kim']);

it('tells of a picked debt what it tells of a payment, and not that it is a debt', function (): void {
    sharePicked($this->sam);
    keepToOneself($this->sam);
    PersonalShares::set($this->sam, $this->kim, ShareLevel::Picked);
    $token = $this->kim->createToken('t', ['read', 'personal'])->plainTextToken;
    $payments = $this->getJson("/api/v1/me/personal/shared/{$this->sam->id}/payments", ['Authorization' => 'Bearer '.$token])->assertOk()->json('data.payments');
    $payments = array_column($payments, null, 'name');

    expect(array_keys($payments))->toBe(['Kvartsfiolen', 'Segelklubben', 'Körsångarna', 'Orgellånet', 'Fakturaknippet'])
        // Though more was really paid.
        ->and($payments['Orgellånet'])->toEqual([
            'name' => 'Orgellånet',
            'amount' => ['minor' => 163927, 'currency' => 'SEK'],
            'interval' => 'month',
            'next_month' => '2026-12',
            'last_payment' => null,
            'comment' => 'Piporna är redan stämda',
        ])
        // Nor that it pays several loans, or that one of them came later.
        ->and($payments['Fakturaknippet'])->toEqual([
            'name' => 'Fakturaknippet',
            'amount' => ['minor' => 78741, 'currency' => 'SEK'],
            'interval' => 'month',
            'next_month' => '2026-12',
            'last_payment' => null,
            'comment' => 'Betalas i klump',
        ])
        ->and(array_keys($payments['Orgellånet']))->toBe(array_keys($payments['Körsångarna']))
        ->and(array_keys($payments['Fakturaknippet']))->toBe(array_keys($payments['Körsångarna']));
});

it('finds what was spent in what the owner gets, on the pages, in the API and through MCP', function (): void {
    ledgerOfSam($this->household, $this->alex, $this->sam, $this->kim);
    sharePicked($this->sam);
    $walk = $this->walk->with([...keepToOneself($this->sam), ...$spent = spendAlone($this->sam)]);
    $answers = $walk->reads($this->sam);
    $all = [...SPENT, SPENT_WITH_DINNER, ...$spent['expense']];

    expect(foundBy($answers, $all))->toBe(array_fill_keys(AnswerWalk::CHANNELS, $all))
        ->and(leaks(array_values(array_filter($answers, fn (array $answer): bool => ! str_starts_with($answer['route'], 'personal-'))), $all))->toBe([]);
});

it('leaves everything of the household as it was when someone uses their page', function (): void {
    $household = function (): array {
        $answers = [];

        foreach (['sam', 'alex', 'kim', 'robin'] as $name) {
            foreach (bodies($this->walk->reads($this->{$name})) as $label => $body) {
                $answers[$name.' '.$label] = $body;
            }
        }

        // The personal pages of Sam are what changes.
        return array_filter($answers, fn (string $label): bool => ! str_contains($label, 'personal') || ! str_starts_with($label, 'sam'), ARRAY_FILTER_USE_KEY);
    };
    // Every table there is but those of the personal pages, and those the walk itself writes in.
    $tables = array_values(array_filter(Schema::getTableListing(schemaQualified: false), fn (string $table): bool => ! str_starts_with($table, 'personal_') && ! in_array($table, ['sessions', 'cache', 'cache_locks'], true)));
    $rows = fn (): array => array_combine($tables, array_map(fn (string $table): array => DB::table($table)->get()->map(fn (stdClass $row): string => json_encode($row, JSON_THROW_ON_ERROR))->sort()->values()->all(), $tables));
    expect($tables)->toContain('audits', 'member_notices', 'cost_months', 'cost_month_lines', 'cost_month_members', 'ledger_entries', 'ledger_shares', 'categories');
    ledgerOfSam($this->household, $this->alex, $this->sam, $this->kim);
    [$before, $stored] = [$household(), $rows()];

    sharePicked($this->sam);
    keepToOneself($this->sam);
    spendAlone($this->sam);
    $this->artisan('homechecker:open-personal-months')->assertSuccessful();

    expect($this->sam->personalMonths()->count())->toBe(2)
        ->and(differences($before, $household()))->toBe([])
        ->and($rows())->toBe($stored);
});
