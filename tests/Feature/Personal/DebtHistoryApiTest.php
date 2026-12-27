<?php

declare(strict_types=1);

use App\Models\User;
use App\Money\Money;
use App\Personal\Debts\DebtEditor;
use App\Personal\Debts\DebtKind;
use App\Personal\Debts\DebtLoan;
use App\Personal\Debts\LoanDraft;
use App\Personal\Debts\LoanEditor;
use App\Personal\Debts\OlderBalance;
use App\Personal\Debts\OlderBalances;
use App\Personal\Debts\PersonalDebt;
use App\Personal\PersonalMonth;
use App\Personal\PersonalMonthEditor;
use App\Personal\PersonalShares;
use App\Personal\ShareLevel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\PersonalHome;

/*
 * Billånet is 12 000 at 12 %, 1 % a month, paid with 1 000 a month from October 2026: 11 120 is left after October, 10 231,20
 * after November and 9 333,51 after December. It is December.
 */
beforeEach(function (): void {
    Http::fake(['*' => Http::response(status: 500)]);
    $this->travelTo('2026-12-17 10:00:00');

    $this->home = PersonalHome::make();
    $this->sam = $this->home->sam;
    $this->kim = $this->home->kim;
    $this->debts = resolve(DebtEditor::class);
    $this->loans = resolve(LoanEditor::class);
    $this->older = resolve(OlderBalances::class);
});

/**
 * Calls a route of the personal page with a token that carries every ability.
 *
 * @param  array<string, mixed>  $body
 */
function historyCall(User $user, string $method, string $path, array $body = []): TestResponse
{
    // The test app is reused between requests; forget the user the last token resolved to.
    resolve('auth')->forgetGuards();
    $token = $user->createToken('t', ['read', 'create', 'update', 'delete', 'personal'])->plainTextToken;

    return test()->json($method, '/api/v1/me/personal'.$path, $body, ['Authorization' => 'Bearer '.$token]);
}

function followedLoan(string $name = 'Billånet', string $currency = 'SEK'): PersonalDebt
{
    return PersonalHome::debt(test()->sam, $name, balance: 1200000, from: '2026-10', plan: PersonalHome::plan('2026-10'), currency: $currency);
}

function paidInMonth(PersonalDebt $debt, string $month, int $minor): void
{
    $months = resolve(PersonalMonthEditor::class);
    $now = now();
    test()->travelTo($month.'-17 10:00:00');
    $opened = PersonalMonth::query()->where('user_id', test()->sam->id)->where('month', $month.'-01')->first() ?? $months->open(test()->sam, PersonalHome::month($month));
    test()->travelTo($now);
    $months->payDebt($opened, $debt, ['amount' => Money::of($minor, $debt->currency)]);
}

/** @return array{minor: int, currency: string} */
function historyMoney(int $minor): array
{
    return ['minor' => $minor, 'currency' => 'SEK'];
}

/**
 * A month as the API gives it, from the figures that are not 0.
 *
 * @param  array<string, int>  $figures
 * @return array<string, mixed>
 */
function historyRow(string $month, array $figures, bool $byPlan = true, bool $expected = false): array
{
    $names = ['owed_before', 'started', 'moved', 'new', 'corrections', 'costs', 'paid', 'overpaid', 'planned', 'owed_after', 'change'];
    expect(array_diff(array_keys($figures), $names))->toBe([]);

    return [
        'month' => $month,
        'by_plan' => $byPlan,
        'expected' => $expected,
        ...array_combine($names, array_map(fn (string $name): array => historyMoney($figures[$name] ?? 0), $names)),
    ];
}

/**
 * @param  list<string>  $missing
 * @return array<string, mixed>
 */
function historyPoint(string $month, int $owed, string $kind = 'known', array $missing = []): array
{
    return ['month' => $month, 'owed' => historyMoney($owed), 'kind' => $kind, 'missing' => $missing];
}

/** @return array<string, list<string>> */
function rowsOfHistory(): array
{
    $tables = ['personal_debts', 'personal_debt_balances', 'personal_debt_loans', 'personal_debt_loan_balances', 'personal_debt_older_balances', 'personal_month_lines'];

    return array_combine($tables, array_map(fn (string $table): array => array_column(DB::select("SELECT t::text AS row FROM \"{$table}\" t ORDER BY 1"), 'row'), $tables));
}

it('gives the whole history of one debt', function (): void {
    $debt = followedLoan();
    $this->older->put($debt, ['2026-08' => Money::of(1250000, 'SEK'), '2026-06' => Money::of(1300000, 'SEK')]);
    paidInMonth($debt, '2026-10', 120000);
    paidInMonth($debt, '2026-11', 80000);
    $this->debts->setBalance($debt, PersonalHome::month('2026-12'), Money::of(1100000, 'SEK'), Money::of(50000, 'SEK'));
    [$june, $august] = $debt->olderBalances()->pluck('id')->all();

    $answer = historyCall($this->sam, 'GET', "/debts/{$debt->id}/history")->assertOk()->json('data');
    $coming = array_splice($answer['line'], 7);

    expect($answer)->toBe([
        'currency' => 'SEK',
        'months' => [
            historyRow('2026-10', ['started' => 1200000, 'costs' => 12000, 'paid' => 120000, 'planned' => 100000, 'owed_after' => 1092000, 'change' => -108000], byPlan: false),
            historyRow('2026-11', ['owed_before' => 1092000, 'costs' => 10920, 'paid' => 80000, 'planned' => 100000, 'owed_after' => 1022920, 'change' => -69080], byPlan: false),
            historyRow('2026-12', ['owed_before' => 1022920, 'new' => 50000, 'corrections' => 27080, 'costs' => 11000, 'paid' => 100000, 'planned' => 100000, 'owed_after' => 1011000, 'change' => -11920]),
        ],
        'periods' => [
            12 => ['from' => '2026-09', 'change' => historyMoney(-189000)],
            'all' => ['from' => '2026-09', 'change' => historyMoney(-189000)],
        ],
        'costs_this_year' => historyMoney(33920),
        'above_plan' => historyMoney(20000),
        'below_plan' => ['2026-11'],
        'line' => [
            historyPoint('2026-06', 1300000),
            historyPoint('2026-07', 1275000, 'between'),
            historyPoint('2026-08', 1250000),
            historyPoint('2026-09', 1225000, 'between'),
            historyPoint('2026-10', 1092000),
            historyPoint('2026-11', 1022920),
            historyPoint('2026-12', 1011000),
        ],
        'joins' => [],
        'older' => [
            ['id' => $june, 'month' => '2026-06', 'amount' => historyMoney(1300000), 'change' => null],
            ['id' => $august, 'month' => '2026-08', 'amount' => historyMoney(1250000), 'change' => historyMoney(-50000)],
        ],
    ])
        ->and($coming)->toHaveCount(12)
        ->and($coming[0])->toBe(historyPoint('2027-01', 921110, 'coming'))
        ->and($coming[1])->toBe(historyPoint('2027-02', 830321, 'coming'));
});

it('gives the history of one loan by itself', function (): void {
    $debt = PersonalHome::collected($this->sam, from: '2026-10');
    $this->older->put($debt, ['2026-09' => Money::of(5600000, 'SEK')]);
    // Above the plan, all of which goes to Lån A.
    paidInMonth($debt, '2026-11', 200000);
    $loan = $debt->loans()->where('name', 'Lån B')->sole();

    foreach ([$loan->id, Str::upper($loan->id)] as $id) {
        $answer = historyCall($this->sam, 'GET', "/debts/{$debt->id}/history?loan={$id}")->assertOk()->json('data');
        $coming = array_splice($answer['line'], 3);

        // Its interest is 0,75 % a month, and of what is paid it gets its lowest amount.
        expect($answer)->toBe([
            'currency' => 'SEK',
            'months' => [
                historyRow('2026-10', ['started' => 1500000, 'costs' => 11250, 'paid' => 40000, 'planned' => 40000, 'owed_after' => 1471250, 'change' => -28750]),
                historyRow('2026-11', ['owed_before' => 1471250, 'costs' => 11034, 'paid' => 40000, 'planned' => 40000, 'owed_after' => 1442284, 'change' => -28966], byPlan: false),
                historyRow('2026-12', ['owed_before' => 1442284, 'costs' => 10817, 'paid' => 40000, 'planned' => 40000, 'owed_after' => 1413101, 'change' => -29183]),
            ],
            'periods' => [
                12 => ['from' => '2026-09', 'change' => historyMoney(-86899)],
                'all' => ['from' => '2026-09', 'change' => historyMoney(-86899)],
            ],
            'costs_this_year' => historyMoney(33101),
            'above_plan' => historyMoney(0),
            'below_plan' => [],
            'line' => [historyPoint('2026-10', 1471250), historyPoint('2026-11', 1442284), historyPoint('2026-12', 1413101)],
            'joins' => [],
        ])->and(array_column($coming, 'kind'))->toBe(array_fill(0, 12, 'coming'));
    }

    // The debt has what the loan has not.
    historyCall($this->sam, 'GET', "/debts/{$debt->id}/history")->assertOk()
        ->assertJsonPath('data.above_plan', historyMoney(20000))
        ->assertJsonPath('data.older.0.amount', historyMoney(5600000))
        ->assertJsonPath('data.line.0', historyPoint('2026-09', 5600000));
});

it('names in the line of a collected debt the loan that is added later', function (): void {
    $debt = PersonalHome::collected($this->sam, from: '2026-10');
    $this->loans->add($debt, PersonalHome::month('2026-12'), [PersonalHome::loan('Lån C', 100000)]);

    historyCall($this->sam, 'GET', "/debts/{$debt->id}/history")->assertOk()
        ->assertJsonPath('data.line.0.kind', 'partial')->assertJsonPath('data.line.0.missing', ['Lån C'])
        ->assertJsonPath('data.line.2.kind', 'known')
        ->assertJsonPath('data.joins', [['month' => '2026-12', 'name' => 'Lån C']]);

    // By itself it has nothing before it is there.
    $loan = $debt->loans()->where('name', 'Lån C')->sole()->id;
    historyCall($this->sam, 'GET', "/debts/{$debt->id}/history?loan={$loan}")->assertOk()
        ->assertJsonPath('data.line.0.month', '2026-12')->assertJsonPath('data.line.0.kind', 'known')->assertJsonPath('data.joins', []);
});

it('gives the whole history of all debts', function (): void {
    $loan = followedLoan();
    $card = PersonalHome::debt($this->sam, 'Kreditkort', DebtKind::Card, 500000, '2026-11', PersonalHome::plan('2026-11', purchases: 50000));

    $answer = historyCall($this->sam, 'GET', '/debts/history')->assertOk()->json('data');
    $coming = array_splice($answer['line'], 3);
    $row = fn (PersonalDebt $debt, array $row): array => ['id' => $debt->id, 'name' => $debt->name, ...$row];

    // The bill of the card: 5 000 - 1 000 + 40 + 500 = 4 540, and then 4 540 - 1 000 + 35,40 + 500 = 4 075,40.
    expect($answer)->toBe([
        'currency' => 'SEK',
        'months' => [
            [
                ...$october = historyRow('2026-10', ['started' => 1200000, 'costs' => 12000, 'paid' => 100000, 'planned' => 100000, 'owed_after' => 1112000, 'change' => -88000]),
                'debts' => [$row($loan, $october)],
            ],
            [
                ...historyRow('2026-11', ['owed_before' => 1112000, 'started' => 500000, 'new' => 50000, 'costs' => 15120, 'paid' => 200000, 'planned' => 200000, 'owed_after' => 1477120, 'change' => -134880], expected: true),
                'debts' => [
                    $row($loan, historyRow('2026-11', ['owed_before' => 1112000, 'costs' => 11120, 'paid' => 100000, 'planned' => 100000, 'owed_after' => 1023120, 'change' => -88880])),
                    $row($card, historyRow('2026-11', ['started' => 500000, 'new' => 50000, 'costs' => 4000, 'paid' => 100000, 'planned' => 100000, 'owed_after' => 454000, 'change' => -46000], expected: true)),
                ],
            ],
            [
                ...historyRow('2026-12', ['owed_before' => 1477120, 'new' => 50000, 'costs' => 13771, 'paid' => 200000, 'planned' => 200000, 'owed_after' => 1340891, 'change' => -136229], expected: true),
                'debts' => [
                    $row($loan, historyRow('2026-12', ['owed_before' => 1023120, 'costs' => 10231, 'paid' => 100000, 'planned' => 100000, 'owed_after' => 933351, 'change' => -89769])),
                    $row($card, historyRow('2026-12', ['owed_before' => 454000, 'new' => 50000, 'costs' => 3540, 'paid' => 100000, 'planned' => 100000, 'owed_after' => 407540, 'change' => -46460], expected: true)),
                ],
            ],
        ],
        'periods' => [
            12 => ['from' => '2026-09', 'change' => historyMoney(-359109)],
            'all' => ['from' => '2026-09', 'change' => historyMoney(-359109)],
        ],
        'costs_this_year' => historyMoney(40891),
        'above_plan' => historyMoney(0),
        'below_plan' => [],
        'line' => [historyPoint('2026-10', 1112000, 'partial', ['Kreditkort']), historyPoint('2026-11', 1477120), historyPoint('2026-12', 1340891)],
        'joins' => [['month' => '2026-11', 'name' => 'Kreditkort']],
    ])->and(array_column($coming, 'kind'))->toBe(array_fill(0, 12, 'coming'));
});

it('sets nothing off when one debt is above the plan and another below it in the same month', function (): void {
    paidInMonth(followedLoan(), '2026-11', 130000);
    paidInMonth(followedLoan('Studielån'), '2026-11', 70000);

    // Together it is what was planned.
    historyCall($this->sam, 'GET', '/debts/history')->assertOk()
        ->assertJsonPath('data.months.1.paid', historyMoney(200000))->assertJsonPath('data.months.1.planned', historyMoney(200000))
        ->assertJsonPath('data.above_plan', historyMoney(30000))
        ->assertJsonPath('data.below_plan', ['2026-11']);
});

it('counts the periods by their months', function (): void {
    $debt = PersonalHome::debt($this->sam, balance: 5000000, from: '2025-06', plan: PersonalHome::plan('2025-06'), percent: '0');

    foreach (['/debts/history', "/debts/{$debt->id}/history"] as $path) {
        historyCall($this->sam, 'GET', $path)->assertOk()
            ->assertJsonPath('data.periods.12', ['from' => '2025-12', 'change' => historyMoney(-1200000)])
            ->assertJsonPath('data.periods.all', ['from' => '2025-05', 'change' => historyMoney(-1900000)]);
    }
});

it('has an empty history without debts, and before the first one starts', function (): void {
    $empty = ['currency' => 'SEK', 'months' => [], 'periods' => [12 => null, 'all' => null], 'costs_this_year' => historyMoney(0), 'above_plan' => historyMoney(0), 'below_plan' => [], 'line' => [], 'joins' => []];
    expect(historyCall($this->sam, 'GET', '/debts/history')->assertOk()->json('data'))->toBe($empty);

    $debt = PersonalHome::debt($this->sam, from: '2027-02', plan: PersonalHome::plan('2027-02'));

    foreach (['/debts/history', "/debts/{$debt->id}/history"] as $path) {
        $answer = historyCall($this->sam, 'GET', $path)->assertOk()->json('data');
        expect($answer['line'][0]['month'])->toBe('2027-02')
            ->and(array_intersect_key($answer, $empty))->toBe([...$empty, 'line' => $answer['line']]);
    }
});

it('says that the figures of all debts are not known when a rate is missing', function (): void {
    paidInMonth(followedLoan(), '2026-11', 50000);
    $euro = followedLoan('Resan', 'EUR');
    $unknown = ['currency' => 'SEK', 'months' => null, 'periods' => [12 => null, 'all' => null], 'costs_this_year' => null, 'above_plan' => null, 'below_plan' => ['2026-11'], 'line' => null, 'joins' => null];

    expect(historyCall($this->sam, 'GET', '/debts/history')->assertOk()->json('data'))->toBe($unknown);

    // By itself a debt is in its own currency and needs none.
    historyCall($this->sam, 'GET', "/debts/{$euro->id}/history")->assertOk()
        ->assertJsonPath('data.currency', 'EUR')->assertJsonCount(3, 'data.months')
        ->assertJsonPath('data.months.2.owed_after', ['minor' => 933351, 'currency' => 'EUR'])
        ->assertJsonPath('data.line.2.owed', ['minor' => 933351, 'currency' => 'EUR']);
});

it('tells only what is known of a debt that outgrew what can be counted', function (): void {
    $debt = PersonalHome::debt($this->sam, balance: 900000000000, from: '2026-10', plan: PersonalHome::plan('2026-10', 0), percent: '100');
    $unknown = ['periods' => [12 => null, 'all' => null], 'costs_this_year' => null, 'above_plan' => null, 'below_plan' => []];

    $one = historyCall($this->sam, 'GET', "/debts/{$debt->id}/history")->assertOk()->json('data');
    $all = historyCall($this->sam, 'GET', '/debts/history')->assertOk()->json('data');

    // Nothing is known of December.
    expect(array_intersect_key($one, $unknown))->toBe($unknown)
        ->and(array_column($one['months'], 'month'))->toBe(['2026-10', '2026-11'])
        ->and(array_column($one['line'], 'month'))->toBe(['2026-10', '2026-11'])
        ->and(array_intersect_key($all, $unknown))->toBe($unknown)
        ->and($all['months'])->toBeNull()
        ->and(array_column($all['line'], 'month'))->toBe(['2026-10', '2026-11']);
});

it('takes older balances, and removes one', function (): void {
    $debt = followedLoan();
    $path = "/debts/{$debt->id}/older-balances";
    $months = fn (TestResponse $answer): array => array_map(fn (array $older): array => [$older['month'], $older['amount']['minor']], $answer->json('data.older'));

    $added = historyCall($this->sam, 'POST', $path, ['balances' => [['month' => '2026-08', 'amount_minor' => 1250000], ['month' => '2026-06', 'amount_minor' => 1300000]]])->assertCreated();
    expect($months($added))->toBe([['2026-06', 1300000], ['2026-08', 1250000]])
        ->and($added->json('data'))->toBe(historyCall($this->sam, 'GET', "/debts/{$debt->id}/history")->json('data'));

    // In place of one there is, and then that one and another.
    expect($months(historyCall($this->sam, 'POST', $path, ['balances' => [['month' => '2026-08', 'amount_minor' => 1240000]]])->assertOk()))->toBe([['2026-06', 1300000], ['2026-08', 1240000]])
        ->and($months(historyCall($this->sam, 'POST', $path, ['balances' => [['month' => '2026-08', 'amount_minor' => 0], ['month' => '2016-12', 'amount_minor' => 1]]])->assertCreated()))->toBe([['2016-12', 1], ['2026-06', 1300000], ['2026-08', 0]]);

    historyCall($this->sam, 'DELETE', $path.'/'.$added->json('data.older.0.id'))->assertNoContent();
    expect($months(historyCall($this->sam, 'GET', "/debts/{$debt->id}/history")))->toBe([['2016-12', 1], ['2026-08', 0]]);
    historyCall($this->sam, 'DELETE', $path.'/'.$added->json('data.older.0.id'))->assertNotFound();
});

it('takes 120 older balances at once', function (): void {
    $debt = followedLoan();
    $balances = array_map(fn (int $back): array => ['month' => PersonalHome::month('2026-10')->subMonths($back)->format('Y-m'), 'amount_minor' => $back], range(1, 118));

    historyCall($this->sam, 'POST', "/debts/{$debt->id}/older-balances", ['balances' => $balances])->assertCreated()->assertJsonCount(118, 'data.older');

    // More than there are months to enter, and one too many in the request.
    $more = [...$balances, ['month' => '2016-10', 'amount_minor' => 1], ['month' => '2016-11', 'amount_minor' => 1]];
    historyCall($this->sam, 'POST', "/debts/{$debt->id}/older-balances", ['balances' => $more])->assertUnprocessable()->assertJsonPath('message', 'An older balance can be from at most 10 years back.');
    historyCall($this->sam, 'POST', "/debts/{$debt->id}/older-balances", ['balances' => [...$more, ['month' => '2016-09', 'amount_minor' => 1]]])->assertUnprocessable()
        ->assertJsonPath('message', 'The balances field must not have more than 120 items.');
});

it('tells and changes whether a debt or a loan is new', function (): void {
    $body = ['name' => 'Billånet', 'kind' => 'loan', 'currency' => 'SEK', 'month' => '2026-12', 'balance_minor' => 1200000, 'percent' => '12', 'way' => 'same', 'amount_minor' => 100000, 'interval' => 'month', 'due_from' => '2026-12'];
    historyCall($this->sam, 'POST', '/debts', $body)->assertCreated()->assertJsonPath('data.is_new', false);
    $id = historyCall($this->sam, 'POST', '/debts', [...$body, 'is_new' => true])->assertCreated()->assertJsonPath('data.is_new', true)->json('data.id');
    historyCall($this->sam, 'GET', "/debts/{$id}/history")->assertJsonPath('data.months.0.new', historyMoney(1200000))->assertJsonPath('data.months.0.started', historyMoney(0));
    historyCall($this->sam, 'PATCH', "/debts/{$id}", ['name' => 'Bilen'])->assertOk()->assertJsonPath('data.is_new', true);
    historyCall($this->sam, 'PATCH', "/debts/{$id}", ['is_new' => false])->assertOk()->assertJsonPath('data.is_new', false)->assertJsonPath('data.name', 'Bilen');

    $row = fn (string $name, mixed ...$more): array => ['name' => $name, 'balance_minor' => 100000, 'percent' => '12', 'minimum_minor' => 10000, ...$more];
    $collected = historyCall($this->sam, 'POST', '/collected-debts', ['name' => 'Samlingslånet', 'currency' => 'SEK', 'month' => '2026-12', 'way' => 'minimum', 'loans' => [$row('Lån A'), $row('Lån B', is_new: true)]])->assertCreated()
        // Each loan tells it, and not the debt.
        ->assertJsonPath('data.is_new', null)->assertJsonPath('data.loans.0.is_new', false)->assertJsonPath('data.loans.1.is_new', true)->json('data');
    historyCall($this->sam, 'POST', "/debts/{$collected['id']}/loans", ['month' => '2026-12', 'loans' => [$row('Lån C', is_new: true)]])->assertCreated()->assertJsonPath('data.loans.2.is_new', true);
    historyCall($this->sam, 'PATCH', "/debts/{$collected['id']}", ['is_new' => false])->assertOk()->assertJsonPath('data.is_new', null);

    $loan = "/debts/{$collected['id']}/loans/{$collected['loans'][0]['id']}";
    historyCall($this->sam, 'PATCH', $loan, ['is_new' => true])->assertOk()->assertJsonPath('data.is_new', true)->assertJsonPath('data.name', 'Lån A');
    historyCall($this->sam, 'PATCH', $loan, ['name' => 'Lån D'])->assertOk()->assertJsonPath('data.is_new', true)->assertJsonPath('data.name', 'Lån D');
    historyCall($this->sam, 'PATCH', $loan, ['name' => 'Lån A', 'is_new' => false])->assertOk()->assertJsonPath('data.is_new', false)->assertJsonPath('data.name', 'Lån A');
    // Nothing to change is still asked for as before.
    historyCall($this->sam, 'PATCH', $loan)->assertUnprocessable()->assertJsonValidationErrors(['name']);
});

it('takes what was borrowed with a balance', function (): void {
    $debt = followedLoan();
    $path = "/debts/{$debt->id}/balances";
    historyCall($this->sam, 'POST', $path, ['month' => '2026-12', 'balance_minor' => 1100000, 'borrowed_minor' => 50000])->assertCreated()
        ->assertJsonPath('data.balances.0.borrowed', historyMoney(0))->assertJsonPath('data.balances.1.borrowed', historyMoney(50000));
    // A balance in place of it takes that away too.
    historyCall($this->sam, 'POST', $path, ['month' => '2026-12', 'balance_minor' => 1100000])->assertOk()->assertJsonPath('data.balances.1.borrowed', historyMoney(0));

    $collected = PersonalHome::collected($this->sam, from: '2026-10');
    [$a, $b] = $collected->loans()->pluck('id')->all();
    historyCall($this->sam, 'POST', "/debts/{$collected->id}/loan-balances", ['month' => '2026-12', 'balances' => [
        ['loan_id' => $a, 'balance_minor' => 4100000],
        ['loan_id' => Str::upper($b), 'balance_minor' => 1600000, 'borrowed_minor' => 70000],
    ]])->assertCreated()
        ->assertJsonPath('data.loans.0.balances.1.borrowed', historyMoney(0))
        ->assertJsonPath('data.loans.1.balances.0.borrowed', historyMoney(0))
        ->assertJsonPath('data.loans.1.balances.1.borrowed', historyMoney(70000));
});

it('says beside the field why the history cannot be changed so', function (Closure $request, ?string $field, string $message): void {
    $ids = [
        'old' => followedLoan()->id,
        'new' => ($new = followedLoan('Nytt lån'))->id,
        'card' => PersonalHome::debt($this->sam, 'Kreditkort', DebtKind::Card, from: '2026-10', plan: PersonalHome::plan('2026-10'))->id,
        'collected' => ($collected = PersonalHome::collected($this->sam, from: '2026-10'))->id,
        'moved' => ($moved = PersonalHome::collected($this->sam, [PersonalHome::loan('Lån C', cameWithMove: true)], from: '2026-11', name: 'Andra lånet', moves: [followedLoan('Flyttat')]))->id,
        'a' => $collected->loans()->firstOrFail()->id,
        'b' => $collected->loans()->get()->last()?->id,
        'c' => $moved->loans()->sole()->id,
    ];
    $this->debts->change($new, ['is_new' => true]);
    $this->older->put(PersonalDebt::query()->findOrFail($ids['old']), ['2026-06' => Money::of(1300000, 'SEK')]);
    $this->older->put($collected, ['2026-06' => Money::of(5600000, 'SEK')]);

    $arguments = $request((object) $ids);
    $before = rowsOfHistory();

    historyCall($this->sam, ...$arguments)->assertUnprocessable()
        ->assertExactJson(['message' => $message, ...$field === null ? [] : ['errors' => [$field => [$message]]]]);
    expect(rowsOfHistory())->toBe($before);
})->with(function (): Generator {
    $older = fn (string $debt, string $month): array => ['POST', "/debts/{$debt}/older-balances", ['balances' => [['month' => '2026-07', 'amount_minor' => 1], ['month' => $month, 'amount_minor' => 1]]]];
    $loans = fn (stdClass $ids, string $month, array $a, array $b): array => ['POST', "/debts/{$ids->collected}/loan-balances", ['month' => $month, 'balances' => [['loan_id' => $ids->a, 'balance_minor' => 100, ...$a], ['loan_id' => $ids->b, 'balance_minor' => 100, ...$b]]]];
    $isNew = 'Older balances are entered, so it cannot be a new debt. Remove them first.';
    $borrowed = 'New borrowing cannot be entered on a card, with the first balance or as more than the balance.';
    $cameWithMove = 'The loan was part of a debt that was moved here, so it cannot be new.';
    $loan = ['name' => 'Lån D', 'balance_minor' => 100000, 'percent' => '12', 'minimum_minor' => 10000];

    yield 'older balances of a new debt' => [fn (stdClass $ids): array => $older($ids->new, '2026-08'), 'balances', 'The debt is marked as new, so it has no older balances. Change that first.'];
    yield 'an older balance from the first month' => [fn (stdClass $ids): array => $older($ids->old, '2026-10'), 'balances.1.month', 'An older balance must be from a month before the first month of the debt.'];
    yield 'an older balance too far back' => [fn (stdClass $ids): array => $older($ids->old, '2016-11'), 'balances.1.month', 'An older balance can be from at most 10 years back.'];
    yield 'older balances of a debt that all moved' => [fn (stdClass $ids): array => $older($ids->moved, '2026-08'), 'balances', 'This debt has no loan of its own from its first month, so it takes no older balances. What was owed on a debt that was moved here is entered on that debt.'];
    yield 'a debt with older balances as new' => [fn (stdClass $ids): array => ['PATCH', "/debts/{$ids->old}", ['name' => 'Bilen', 'is_new' => true]], 'is_new', $isNew];
    yield 'a collected debt as new' => [fn (stdClass $ids): array => ['PATCH', "/debts/{$ids->collected}", ['is_new' => true]], 'is_new', 'This debt is made of loans. Say for each loan whether it is new.'];
    yield 'a loan with older balances as new, also with its name' => [fn (stdClass $ids): array => ['PATCH', "/debts/{$ids->collected}/loans/{$ids->a}", ['name' => 'Annat', 'is_new' => true]], 'is_new', $isNew];
    yield 'a loan that came with a move as new' => [fn (stdClass $ids): array => ['PATCH', "/debts/{$ids->moved}/loans/{$ids->c}", ['is_new' => true]], 'is_new', $cameWithMove];
    yield 'an added loan that comes with a move as new' => [fn (stdClass $ids): array => ['POST', "/debts/{$ids->collected}/loans", ['month' => '2026-12', 'loans' => [$loan, [...$loan, 'came_with_move' => true, 'is_new' => true]], 'move_debt_ids' => [$ids->old]]], 'loans.1.is_new', $cameWithMove];
    yield 'a first loan that comes with a move as new' => [fn (stdClass $ids): array => ['POST', '/collected-debts', ['name' => 'Tredje', 'currency' => 'SEK', 'month' => '2026-12', 'way' => 'minimum', 'loans' => [[...$loan, 'came_with_move' => true, 'is_new' => true]], 'move_debt_ids' => [$ids->old]]], 'loans.0.is_new', $cameWithMove];
    yield 'the last loan of older balances deleted' => [fn (stdClass $ids): array => ['DELETE', "/debts/{$ids->collected}/loans/".tap($ids->b, function () use ($ids): void {
        DebtLoan::query()->findOrFail($ids->a)->update(['is_new' => true]);
    }), []], null, 'The older balances of the debt are what was owed on this loan. Remove them before you delete the loan.'];
    yield 'borrowed on a card' => [fn (stdClass $ids): array => ['POST', "/debts/{$ids->card}/balances", ['month' => '2026-12', 'balance_minor' => 100, 'borrowed_minor' => 1]], 'borrowed_minor', $borrowed];
    yield 'borrowed with a first balance' => [fn (stdClass $ids): array => ['POST', "/debts/{$ids->old}/balances", ['month' => '2026-10', 'balance_minor' => 100, 'borrowed_minor' => 1]], 'borrowed_minor', $borrowed];
    yield 'borrowed more than the balance' => [fn (stdClass $ids): array => ['POST', "/debts/{$ids->old}/balances", ['month' => '2026-12', 'balance_minor' => 100, 'borrowed_minor' => 101]], 'borrowed_minor', $borrowed];
    yield 'borrowed more than the balance of the first loan' => [fn (stdClass $ids): array => $loans($ids, '2026-12', ['borrowed_minor' => 101], ['borrowed_minor' => 1]), 'balances.0.borrowed_minor', $borrowed];
    yield 'borrowed more than the balance of the second loan' => [fn (stdClass $ids): array => $loans($ids, '2026-12', ['borrowed_minor' => 100], ['borrowed_minor' => 101]), 'balances.1.borrowed_minor', $borrowed];
    yield 'borrowed with the first balance of the second loan' => [fn (stdClass $ids): array => $loans($ids, '2026-10', [], ['borrowed_minor' => 1]), 'balances.1.borrowed_minor', $borrowed];
});

it('refuses what is not valid with a text, and never repeats it', function (string $method, string $path, array $body, string $field): void {
    $debt = PersonalHome::collected($this->sam, from: '2026-10');
    $path = strtr($path, ['{collected}' => $debt->id, '{loan}' => $debt->loans()->firstOrFail()->id, '{debt}' => followedLoan()->id]);
    $before = rowsOfHistory();

    $answer = historyCall($this->sam, $method, $path, $body)->assertUnprocessable()->assertJsonValidationErrors([$field]);

    expect(array_keys($answer->json('errors')))->toBe([$field])
        ->and($answer->getContent())->not->toContain('Hemlig')
        ->and($answer->getContent())->not->toContain('7654321')
        ->and(rowsOfHistory())->toBe($before);
})->with(function (): Generator {
    $older = fn (mixed ...$row): array => ['POST', '/debts/{debt}/older-balances', ['balances' => [['month' => '2026-05', 'amount_minor' => 1], ['month' => '2026-06', 'amount_minor' => 1, ...$row]]]];

    foreach (['missing' => null, 'below zero' => -7654321, 'too large' => 1_000_000_000_001, 'a decimal' => 7654321.5, 'text' => 'Hemlig'] as $case => $amount) {
        yield 'older balance '.$case => [...$older(amount_minor: $amount), 'balances.1.amount_minor'];
        yield 'borrowed '.$case => ['POST', '/debts/{debt}/balances', ['month' => '2026-12', 'balance_minor' => 1, 'borrowed_minor' => $amount], 'borrowed_minor'];
        yield 'borrowed on a loan '.$case => ['POST', '/debts/{collected}/loan-balances', ['month' => '2026-12', 'balances' => [['loan_id' => '01942f1e-7c1b-7000-8000-000000000000', 'balance_minor' => 1, 'borrowed_minor' => $amount]]], 'balances.0.borrowed_minor'];
    }

    foreach (['missing' => null, 'a day' => '2026-06-01', 'no month' => '2026-13', 'after 2100' => '2101-01', 'a list' => ['2026-06']] as $case => $month) {
        yield 'older month '.$case => [...$older(month: $month), 'balances.1.month'];
    }

    foreach (['missing' => null, 'none' => [], 'text' => 'Hemlig', 'by name' => ['Hemlig' => ['month' => '2026-06', 'amount_minor' => 1]]] as $case => $balances) {
        yield 'older balances '.$case => ['POST', '/debts/{debt}/older-balances', ['balances' => $balances], 'balances'];
    }

    foreach (['missing' => null, 'text' => 'Hemlig'] as $case => $isNew) {
        yield 'new debt '.$case => ['PATCH', '/debts/{debt}', ['is_new' => $isNew], 'is_new'];
        yield 'new loan '.$case => ['PATCH', '/debts/{collected}/loans/{loan}', ['is_new' => $isNew], 'is_new'];
    }

    yield 'a loan that is no id' => ['GET', '/debts/{collected}/history?loan=Hemlig', [], 'loan'];
});

it('refuses a month that is there twice', function (): void {
    $debt = followedLoan();
    $row = ['month' => '2026-06', 'amount_minor' => 1];

    historyCall($this->sam, 'POST', "/debts/{$debt->id}/older-balances", ['balances' => [$row, $row]])->assertUnprocessable()->assertJsonValidationErrors(['balances.0.month', 'balances.1.month']);
    expect(OlderBalance::query()->count())->toBe(0);
});

it("answers 404 for what is someone else's", function (string $method, string $path, array $body): void {
    $entries = function (User $user): array {
        $debt = PersonalHome::collected($user, from: '2026-10', name: 'Hemlig');
        $this->older->put($debt, ['2026-06' => Money::of(7654321, 'SEK')]);

        return ['debt' => $debt->id, 'loan' => $debt->loans()->firstOrFail()->id, 'older' => $debt->olderBalances()->sole()->id];
    };
    $values = ['{owner}' => (string) $this->sam->id, '{robin}' => (string) $this->home->robin->id, '{none}' => (string) Str::uuid7()];

    foreach (['sam' => $this->sam, 'own' => $this->kim, 'other' => $this->kim, 'robin' => $this->home->robin] as $whose => $user) {
        foreach ($entries($user) as $what => $id) {
            $values["{{$whose}.{$what}}"] = $id;
        }
    }

    // Robin shares all, which is no way to what is Sam's; and Sam does, but not with Kim.
    PersonalShares::set($this->home->robin, $this->kim, ShareLevel::All, true);
    PersonalShares::set($this->sam, $this->home->robin, ShareLevel::All, true);
    $before = rowsOfHistory();

    historyCall($this->kim, $method, strtr($path, $values), $body)->assertNotFound()->assertExactJson(['message' => 'Not found.']);
    expect(rowsOfHistory())->toBe($before);
})->with([
    'history' => ['GET', '/debts/{sam.debt}/history', []],
    'history of an id of nothing' => ['GET', '/debts/{none}/history', []],
    'history of no id' => ['GET', '/debts/1/history', []],
    'loan' => ['GET', '/debts/{own.debt}/history?loan={sam.loan}', []],
    'loan of nothing' => ['GET', '/debts/{own.debt}/history?loan={none}', []],
    'own loan of another debt' => ['GET', '/debts/{own.debt}/history?loan={other.loan}', []],
    'new older balances' => ['POST', '/debts/{sam.debt}/older-balances', ['balances' => [['month' => '2026-06', 'amount_minor' => 1]]]],
    'older balance' => ['DELETE', '/debts/{own.debt}/older-balances/{sam.older}', []],
    'own older balance of another debt' => ['DELETE', '/debts/{own.debt}/older-balances/{other.older}', []],
    'older balance of no id' => ['DELETE', '/debts/{own.debt}/older-balances/1', []],
    'shared history' => ['GET', '/shared/{owner}/debts/history', []],
    'shared history of a debt' => ['GET', '/shared/{owner}/debts/{sam.debt}/history', []],
    'shared history of a debt, under someone who shares' => ['GET', '/shared/{robin}/debts/{sam.debt}/history', []],
    'shared history of a loan, under someone who shares' => ['GET', '/shared/{robin}/debts/{robin.debt}/history?loan={sam.loan}', []],
    'shared history of no id' => ['GET', '/shared/{robin}/debts/1/history', []],
]);

it('shows the whole history to someone who sees the whole page, and lets them change nothing', function (): void {
    $debt = PersonalHome::collected($this->sam, from: '2026-10');
    $card = PersonalHome::debt($this->sam, 'Kreditkort', DebtKind::Card);
    $this->older->put($debt, ['2026-06' => Money::of(5600000, 'SEK')]);
    $loan = $debt->loans()->firstOrFail();
    $this->loans->setBalances($debt, PersonalHome::month('2026-12'), [$loan->id => Money::of(4200000, 'SEK')], [$loan->id => Money::of(100000, 'SEK')]);
    PersonalShares::set($this->sam, $this->kim, ShareLevel::All, false);

    foreach (['/debts/history', "/debts/{$debt->id}/history", "/debts/{$debt->id}/history?loan={$loan->id}", "/debts/{$card->id}/history"] as $path) {
        $own = historyCall($this->sam, 'GET', $path)->assertOk()->getContent();
        expect(historyCall($this->kim, 'GET', "/shared/{$this->sam->id}{$path}")->assertOk()->getContent())->toBe($own);
    }

    historyCall($this->kim, 'GET', "/shared/{$this->sam->id}/debts/{$debt->id}")->assertOk()
        ->assertJsonPath('data.is_new', null)->assertJsonPath('data.loans.0.is_new', false)->assertJsonPath('data.loans.0.balances.1.borrowed', historyMoney(100000));
    historyCall($this->kim, 'GET', "/shared/{$this->sam->id}/debts/{$card->id}")->assertOk()->assertJsonPath('data.is_new', false)->assertJsonPath('data.balances.0.borrowed', historyMoney(0));

    $before = rowsOfHistory();
    $older = $debt->olderBalances()->sole()->id;

    foreach (["/debts/{$debt->id}", "/shared/{$this->sam->id}/debts/{$debt->id}"] as $path) {
        historyCall($this->kim, 'POST', $path.'/older-balances', ['balances' => [['month' => '2026-06', 'amount_minor' => 1]]])->assertNotFound();
        historyCall($this->kim, 'DELETE', $path.'/older-balances/'.$older)->assertNotFound();
        historyCall($this->kim, 'PATCH', $path.'/loans/'.$loan->id, ['is_new' => true])->assertNotFound();
    }

    expect(rowsOfHistory())->toBe($before);
});

it('tells those who see picked payments nothing of a history, nor that there is one', function (?ShareLevel $level): void {
    $debt = PersonalHome::collected($this->sam, from: '2026-10');
    $loan = $debt->loans()->firstOrFail()->id;
    $this->debts->change($debt, ['shared' => true]);
    PersonalShares::set($this->sam, $this->kim, ShareLevel::All, true);

    foreach (['/debts/history', "/debts/{$debt->id}/history", "/debts/{$debt->id}/history?loan={$loan}"] as $path) {
        historyCall($this->kim, 'GET', "/shared/{$this->sam->id}{$path}")->assertOk();
    }

    PersonalShares::set($this->sam, $this->kim, $level);
    $ask = fn (): array => array_map(function (string $path): string {
        $answer = historyCall($this->kim, 'GET', '/shared'.$path);

        return $answer->getStatusCode().' '.$answer->getContent();
    }, ['', "/{$this->sam->id}/payments", "/{$this->sam->id}/debts/history", "/{$this->sam->id}/debts/{$debt->id}/history", "/{$this->sam->id}/debts/{$debt->id}/history?loan={$loan}", "/{$this->sam->id}/debts/{$debt->id}"]);
    $before = $ask();

    $this->older->put($debt, ['2026-06' => Money::of(7654321, 'SEK')]);
    // The payment goes on as it was, whatever is owed.
    $this->loans->setBalances($debt, PersonalHome::month('2026-12'), [$loan => Money::of(8765432, 'SEK')], [$loan => Money::of(1234567, 'SEK')]);

    expect($ask())->toBe($before)
        ->and(array_slice($before, 2))->toBe(array_fill(0, 4, '404 {"message":"Not found."}'));

    if ($level === ShareLevel::Picked) {
        expect(json_decode(Str::after($before[1], ' '), true)['data'])->toBe([
            'payments' => [['name' => 'Samlingslånet', 'amount' => historyMoney(180000), 'interval' => 'month', 'next_month' => '2026-12', 'last_payment' => null, 'comment' => null]],
            'sum' => historyMoney(180000),
        ]);
    }
})->with(['picked payments' => ShareLevel::Picked, 'nothing' => null]);

it('asks the database as often for many debts, loans and months as for one', function (): void {
    $enter = function (string $name, int $loans, string ...$paid): PersonalDebt {
        $debt = PersonalHome::collected($this->sam, array_map(fn (int $number): LoanDraft => PersonalHome::loan('Lån '.$number, 1000000), range(1, $loans)), from: '2026-10', name: $name);
        $this->older->put($debt, array_fill_keys(['2026-06', ...$paid], Money::of(2000000, 'SEK')));

        return $debt;
    };
    $count = function (string $path): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        historyCall($this->sam, 'GET', $path)->assertOk();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
    $debt = $enter('Samlingslånet', 1);
    paidInMonth($debt, '2026-10', 200000);
    $paths = ['/debts/history', "/debts/{$debt->id}/history", "/debts/{$debt->id}/history?loan=".$debt->loans()->sole()->id];
    $before = array_map($count, $paths);

    foreach (['Andra', 'Tredje', 'Fjärde'] as $name) {
        $more = $enter($name, 3, '2026-05', '2026-07');
        paidInMonth($more, '2026-10', 210000);
        paidInMonth($more, '2026-11', 190000);
    }

    $this->loans->add($debt, PersonalHome::month('2026-12'), [PersonalHome::loan('Lån 2', 1000000)]);

    expect($before[0])->toBeGreaterThan(3)
        ->and(array_map($count, $paths))->toBe($before);
});

it('needs the personal ability on every route of the history', function (string $method, string $path, string $ability): void {
    $debt = followedLoan();
    $path = '/api/v1/me/personal'.strtr($path, ['{debt}' => $debt->id, '{id}' => (string) Str::uuid7()]);
    $ask = function (array $abilities) use ($method, $path): TestResponse {
        resolve('auth')->forgetGuards();

        return $this->json($method, $path, [], ['Authorization' => 'Bearer '.$this->sam->createToken('t', $abilities)->plainTextToken]);
    };
    $lacks = fn (string $ability): array => ['message' => 'This token does not have the "'.$ability.'" ability.'];

    $ask(['read', 'create', 'update', 'delete'])->assertForbidden()->assertExactJson($lacks('personal'));
    $ask(['*'])->assertForbidden();
    $ask(array_values(array_diff(['read', 'create', 'update', 'delete', 'personal'], [$ability])))->assertForbidden()->assertExactJson($lacks($ability));
    expect($ask([$ability, 'personal'])->getStatusCode())->toBeIn([200, 404, 422]);
})->with([
    ['GET', '/debts/history', 'read'],
    ['GET', '/debts/{debt}/history', 'read'],
    ['POST', '/debts/{debt}/older-balances', 'create'],
    ['DELETE', '/debts/{debt}/older-balances/{id}', 'delete'],
    ['GET', '/shared/1/debts/history', 'read'],
    ['GET', '/shared/1/debts/{id}/history', 'read'],
]);

it('leaves no trace of the history in the log when it cannot be stored or shown', function (string $table, string $column, string $method, string $path, string $controller): void {
    $debt = PersonalHome::debt($this->sam, 'Hemlig skuld', balance: 7654321, from: '2026-10', plan: PersonalHome::plan('2026-10'), comment: 'Hemlig text');
    $this->older->put($debt, ['2026-06' => Money::of(8765432, 'SEK')]);
    PersonalShares::set($this->sam, $this->kim, ShareLevel::All, true);
    DB::statement("ALTER TABLE {$table} RENAME COLUMN {$column} TO renamed");
    $status = null;

    $log = loggedDuring(function () use (&$status, $debt, $method, $path): void {
        $body = $method === 'GET' ? [] : ['balances' => [['month' => '2026-07', 'amount_minor' => 7654321]]];
        $status = historyCall(str_starts_with($path, '/shared') ? $this->kim : $this->sam, $method, strtr($path, ['{debt}' => $debt->id, '{sam}' => (string) $this->sam->id]), $body)->getStatusCode();
    });

    expect($status)->toBe(500)
        ->and($log)->toContain($controller)
        ->and($log)->not->toContain('Hemlig')
        ->and($log)->not->toContain('7654321')
        ->and($log)->not->toContain('8765432');
})->with([
    'stored' => ['personal_debt_older_balances', 'balance_minor', 'POST', '/debts/{debt}/older-balances', 'OlderBalanceController'],
    'shown' => ['personal_debt_older_balances', 'month', 'GET', '/debts/{debt}/history', 'DebtHistoryController'],
    'all shown' => ['personal_debt_older_balances', 'month', 'GET', '/debts/history', 'DebtHistoryController'],
    'shown to others' => ['personal_debt_older_balances', 'month', 'GET', '/shared/{sam}/debts/history', 'SharedController'],
]);
