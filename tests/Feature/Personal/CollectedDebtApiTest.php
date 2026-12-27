<?php

declare(strict_types=1);

use App\Categories\Category;
use App\Costs\LineConverter;
use App\Models\User;
use App\Money\Money;
use App\Personal\Debts\DebtEditor;
use App\Personal\Debts\DebtKind;
use App\Personal\Debts\DebtLoan;
use App\Personal\Debts\LoanEditor;
use App\Personal\Debts\LoanRate;
use App\Personal\Debts\PaymentWay;
use App\Personal\Debts\PersonalDebt;
use App\Personal\PaymentInterval;
use App\Personal\PersonalMonthEditor;
use App\Personal\PersonalMonthLine;
use App\Personal\PersonalShares;
use App\Personal\ShareLevel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\PersonalHome;

beforeEach(function (): void {
    $this->travelTo('2027-01-17 10:00:00');

    $this->home = PersonalHome::make();
    $this->sam = $this->home->sam;
    $this->kim = $this->home->kim;
    $this->debts = resolve(DebtEditor::class);
});

/**
 * Calls a route of the personal page with a token that carries every ability.
 *
 * @param  array<string, mixed>  $body
 */
function loansCall(User $user, string $method, string $path, array $body = []): TestResponse
{
    // The test app is reused between requests; forget the user the last token resolved to.
    resolve('auth')->forgetGuards();
    $token = $user->createToken('t', ['read', 'create', 'update', 'delete', 'personal'])->plainTextToken;

    return test()->json($method, '/api/v1/me/personal'.$path, $body, ['Authorization' => 'Bearer '.$token]);
}

/**
 * What the API says of a debt of each kind but collected loans, of a loan that is paid off and a card that has ended, and of
 * trying another payment. The ids are numbered as they come,
 * and of each list of months, which is long for a card, there are the first two and a hash of all.
 *
 * @return array{list: array<string, mixed>, debts: list<array<string, mixed>>, tries: list<array<string, mixed>>}
 */
function answersOfEachKind(User $user): array
{
    test()->travelTo('2026-12-17 10:00:00');
    $debts = [
        PersonalHome::debt($user, balance: 300000, comment: 'Hos banken'),
        PersonalHome::debt($user, 'Studielån', DebtKind::Student, 900000, plan: PersonalHome::plan(minor: 300000, interval: PaymentInterval::Quarter, dueFrom: '2027-02', way: PaymentWay::Straight), percent: '2.5'),
        PersonalHome::debt($user, 'Soffan', DebtKind::Instalment, 300000, plan: PersonalHome::plan(minor: 50000), percent: '0'),
        PersonalHome::debt($user, 'Kreditkort', DebtKind::Card, 250000, plan: PersonalHome::plan(minor: 100000), percent: '18'),
    ];
    PersonalHome::debt($user, 'Matkort', DebtKind::Card, 100000, plan: PersonalHome::plan(minor: 0, way: PaymentWay::Full, purchases: 150000), percent: '18');
    PersonalHome::debt($user, 'Billån', plan: PersonalHome::plan(minor: 20000));
    $over = [
        PersonalHome::debt($user, 'Gammalt lån', balance: 100000, from: '2026-10', plan: PersonalHome::plan('2026-10', 60000)),
        PersonalHome::debt($user, 'Gammalt kort', DebtKind::Card, 50000, '2026-10', PersonalHome::plan('2026-10', 0, way: PaymentWay::Full), '18'),
    ];
    resolve(DebtEditor::class)->end($over[1], PersonalHome::month('2026-12'));
    $get = fn (string $path): array => loansCall($user, 'GET', $path)->assertOk()->json('data');
    $try = ['from' => '2027-01', 'way' => 'same', 'amount_minor' => 120000, 'interval' => 'month', 'due_from' => '2027-01', 'purchases_minor' => 0];
    $answers = [
        'list' => $get('/debts'),
        'debts' => array_map(fn (PersonalDebt $debt): array => $get('/debts/'.$debt->id), [...$debts, ...$over]),
        'tries' => array_map(fn (PersonalDebt $debt): array => loansCall($user, 'POST', '/debts/'.$debt->id.'/try', $try)->assertOk()->json('data'), $debts),
    ];
    $ids = [];
    $answers = json_decode((string) preg_replace_callback('/[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}/', function (array $id) use (&$ids): string {
        return $ids[$id[0]] ??= 'id '.(count($ids) + 1);
    }, json_encode($answers, JSON_THROW_ON_ERROR)), true, flags: JSON_THROW_ON_ERROR);

    return shortMonths($answers);
}

/**
 * @param  array<array-key, mixed>  $answer
 * @return array<array-key, mixed>
 */
function shortMonths(array $answer): array
{
    foreach ($answer as $key => $value) {
        if (is_array($value)) {
            $answer[$key] = $key === 'months' ? [...array_slice($value, 0, 2), count($value).' months '.sha1(json_encode($value, JSON_THROW_ON_ERROR))] : shortMonths($value);
        }
    }

    return $answer;
}

/**
 * Lån A and Lån B of `PersonalHome::collected()`, as the API takes them.
 *
 * @return array<string, mixed>
 */
function collectedBody(mixed ...$changes): array
{
    return [
        'name' => 'Samlingslånet', 'currency' => 'SEK', 'month' => '2027-01', 'way' => 'same', 'amount_minor' => 180000,
        'loans' => [loanRow(), loanRow('Lån B', 1500000, '9', 40000)], ...$changes,
    ];
}

/**
 * @return array<string, mixed>
 */
function loanRow(string $name = 'Lån A', int $balance = 4000000, string $percent = '14', int $minimum = 90000, mixed ...$more): array
{
    return ['name' => $name, 'balance_minor' => $balance, 'percent' => $percent, 'minimum_minor' => $minimum, ...$more];
}

/**
 * @return array{minor: int, currency: string}
 */
function loanMoney(int $minor): array
{
    return ['minor' => $minor, 'currency' => 'SEK'];
}

/**
 * Every row about the debts and in the personal months.
 *
 * @return array<string, list<string>>
 */
function rowsOfDebts(): array
{
    $tables = ['personal_debts', 'personal_debt_balances', 'personal_debt_rates', 'personal_debt_plans', 'personal_debt_loans', 'personal_debt_loan_balances', 'personal_debt_loan_terms', 'personal_month_lines', 'personal_payments', 'personal_payment_prices'];

    return array_combine($tables, array_map(fn (string $table): array => array_column(DB::select("SELECT t::text AS row FROM \"{$table}\" t ORDER BY 1"), 'row'), $tables));
}

/** The line of the collected debt in a month that is opened when it comes. */
function collectedLine(User $user, string $month): PersonalMonthLine
{
    test()->travelTo($month.'-17 10:00:00');

    return resolve(PersonalMonthEditor::class)->open($user, PersonalHome::month($month))->lines()->where('name', 'Samlingslånet')->sole();
}

it('runs collected loans from start to paid off through the API', function (): void {
    loansCall($this->sam, 'POST', '/months', ['month' => '2027-01'])->assertCreated();

    $created = loansCall($this->sam, 'POST', '/collected-debts', collectedBody(comment: 'En faktura'))->assertCreated()->json('data');
    $id = $created['id'];
    $debt = PersonalDebt::query()->sole();
    [$a, $b] = $debt->loans()->get()->all();

    expect($created['months'])->toHaveCount(37)
        ->and($created['months'][0])->toBe([
            'month' => '2027-01', 'owed' => loanMoney(5500000), 'interest' => loanMoney(57917), 'fee' => loanMoney(0), 'due' => true,
            'planned' => loanMoney(180000), 'paid' => loanMoney(180000), 'left' => loanMoney(5377917),
            'loans' => [
                ['id' => $a->id, 'owed' => loanMoney(4000000), 'interest' => loanMoney(46667), 'paid' => loanMoney(140000), 'left' => loanMoney(3906667)],
                ['id' => $b->id, 'owed' => loanMoney(1500000), 'interest' => loanMoney(11250), 'paid' => loanMoney(40000), 'left' => loanMoney(1471250)],
            ],
        ])
        // The last payment of Lån A, and then Lån B is alone.
        ->and(array_column($created['months'][34]['loans'], 'paid'))->toBe([loanMoney(133945), loanMoney(46055)])
        ->and(array_column($created['months'][36]['loans'], 'id'))->toBe([$b->id])
        ->and(collect($created)->except('months')->all())->toBe([
            'id' => $id,
            'name' => 'Samlingslånet',
            'kind' => 'collected',
            'currency' => 'SEK',
            'comment' => 'En faktura',
            'shared' => false,
            'is_new' => null,
            'ended_from' => null,
            'moved' => null,
            'left' => loanMoney(5500000),
            'counted_from' => '2027-01',
            'next_payment' => ['month' => '2027-01', 'amount' => loanMoney(180000), 'interval' => 'month'],
            'next_due' => '2027-01',
            'minimums' => loanMoney(130000),
            'is_over' => false,
            'in_use' => false,
            'without_purchases' => false,
            'lowest_payment' => null,
            'forecast' => [
                'outcome' => 'paid_off',
                'payoff_month' => '2030-01',
                'payments' => 37,
                'interest' => loanMoney(1152039),
                'settles_at' => null,
                'after_12_months' => $created['forecast']['after_12_months'],
            ],
            'payable' => [[
                'month' => '2027-01', 'due' => true, 'note' => null, 'planned' => loanMoney(180000), 'actual' => null, 'all' => loanMoney(5557917),
                'lowest' => loanMoney(130000), 'interest_waits' => false,
            ]],
            'category_id' => null,
            'balances' => [],
            'rates' => [],
            'plans' => [[
                'id' => $debt->plans->sole()->id, 'from' => '2027-01', 'way' => 'same', 'amount' => loanMoney(180000), 'lowest_percent' => null,
                'interval' => 'month', 'due_from' => '2027-01', 'purchases' => loanMoney(0),
            ]],
            'loans' => [
                [
                    'id' => $a->id, 'name' => 'Lån A', 'left' => loanMoney(4000000), 'percent' => '14.0000', 'minimum' => loanMoney(90000), 'gets' => loanMoney(140000),
                    'payoff_month' => '2029-11', 'cleared_in' => null, 'is_cleared' => false, 'came_with_move' => false, 'is_new' => false,
                    'balances' => [['id' => $a->balances->sole()->id, 'month' => '2027-01', 'amount' => loanMoney(4000000), 'borrowed' => loanMoney(0)]],
                    'terms' => [['id' => $a->terms->sole()->id, 'from' => '2027-01', 'percent' => '14.0000', 'minimum' => loanMoney(90000)]],
                ],
                [
                    'id' => $b->id, 'name' => 'Lån B', 'left' => loanMoney(1500000), 'percent' => '9.0000', 'minimum' => loanMoney(40000), 'gets' => loanMoney(40000),
                    'payoff_month' => '2030-01', 'cleared_in' => null, 'is_cleared' => false, 'came_with_move' => false, 'is_new' => false,
                    'balances' => [['id' => $b->balances->sole()->id, 'month' => '2027-01', 'amount' => loanMoney(1500000), 'borrowed' => loanMoney(0)]],
                    'terms' => [['id' => $b->terms->sole()->id, 'from' => '2027-01', 'percent' => '9.0000', 'minimum' => loanMoney(40000)]],
                ],
            ],
            'moves' => [],
            'next_from' => null,
        ]);

    // One line for all, and 1 000 paid: Lån A gets 887,50 and Lån B its interest.
    $line = loansCall($this->sam, 'GET', '/months/2027-01')->assertJsonCount(1, 'data.lines')->assertJsonPath('data.lines.0.debt_left', loanMoney(5377917))->json('data.lines.0.id');
    loansCall($this->sam, 'PATCH', '/months/2027-01/lines/'.$line, ['actual_minor' => 100000, 'actual_currency' => 'SEK'])->assertOk();
    loansCall($this->sam, 'GET', '/debts/'.$id)->assertOk()
        ->assertJsonPath('data.counted_from', '2027-02')
        ->assertJsonPath('data.left', loanMoney(3957917 + 1500000))
        ->assertJsonPath('data.loans.0.left', loanMoney(3957917))
        ->assertJsonPath('data.loans.1.left', loanMoney(1500000));

    // A name, new balances, new terms and one more loan, and all but the name taken back.
    loansCall($this->sam, 'PATCH', "/debts/{$id}/loans/{$a->id}", ['name' => 'Soffan'])->assertOk()
        ->assertJsonPath('data.id', $a->id)->assertJsonPath('data.name', 'Soffan')->assertJsonPath('data.left', loanMoney(3957917))->assertJsonMissingPath('data.loans');
    $balances = fn (int $a1, int $b1): array => ['month' => '2027-02', 'balances' => [['loan_id' => $a->id, 'balance_minor' => $a1], ['loan_id' => $b->id, 'balance_minor' => $b1]]];
    loansCall($this->sam, 'POST', "/debts/{$id}/loan-balances", $balances(3900000, 1400000))->assertCreated()->assertJsonPath('data.left', loanMoney(5300000));
    $corrected = loansCall($this->sam, 'POST', "/debts/{$id}/loan-balances", $balances(3800000, 1400000))->assertOk()->assertJsonPath('data.left', loanMoney(5200000))
        ->assertJsonCount(2, 'data.loans.0.balances')->json('data.loans');
    loansCall($this->sam, 'DELETE', "/debts/{$id}/loans/{$a->id}/balances/{$corrected[0]['balances'][1]['id']}")->assertNoContent();
    loansCall($this->sam, 'DELETE', "/debts/{$id}/loans/{$b->id}/balances/{$corrected[1]['balances'][1]['id']}")->assertNoContent();
    loansCall($this->sam, 'DELETE', "/debts/{$id}/loans/{$a->id}/balances/{$corrected[0]['balances'][0]['id']}")->assertUnprocessable();

    $terms = ['from' => '2027-02', 'percent' => '6.25', 'minimum_minor' => 95000];
    loansCall($this->sam, 'POST', "/debts/{$id}/loans/{$a->id}/terms", $terms)->assertCreated()->assertJsonPath('data.loans.0.percent', '6.2500')->assertJsonPath('data.minimums', loanMoney(135000));
    $stored = loansCall($this->sam, 'POST', "/debts/{$id}/loans/{$a->id}/terms", [...$terms, 'percent' => '6'])->assertOk()->assertJsonPath('data.loans.0.percent', '6.0000')->json('data.loans.0.terms');
    expect($stored)->toHaveCount(2);
    loansCall($this->sam, 'DELETE', "/debts/{$id}/loans/{$a->id}/terms/{$stored[1]['id']}")->assertNoContent();

    // A minimum left out is 0.
    $added = loansCall($this->sam, 'POST', "/debts/{$id}/loans", ['month' => '2027-02', 'loans' => [['name' => 'Lån C', 'balance_minor' => 500000, 'percent' => '20']]])->assertCreated()
        ->assertJsonPath('data.loans.2.name', 'Lån C')->assertJsonPath('data.loans.2.minimum', loanMoney(0))->json('data.loans.2.id');
    loansCall($this->sam, 'DELETE', "/debts/{$id}/loans/{$added}")->assertNoContent();

    // By the minimums, with nothing but the way.
    loansCall($this->sam, 'POST', "/debts/{$id}/plans", ['from' => '2027-02', 'way' => 'minimum'])->assertCreated()
        ->assertJsonPath('data.next_payment', ['month' => '2027-02', 'amount' => loanMoney(130000), 'interval' => 'month'])
        ->assertJsonPath('data.plans.1.amount', loanMoney(0));

    // One loan and then both owe nothing, and one of them something again.
    $this->travelTo('2027-02-17 10:00:00');
    $zero = fn (string $loan, int $minor = 0): TestResponse => loansCall($this->sam, 'POST', "/debts/{$id}/loan-balances", ['month' => '2027-02', 'balances' => [['loan_id' => $loan, 'balance_minor' => $minor]]]);
    $zero($a->id)->assertCreated()
        ->assertJsonPath('data.loans.0.is_cleared', true)->assertJsonPath('data.loans.0.cleared_in', '2027-02')->assertJsonPath('data.loans.0.gets', null)
        ->assertJsonPath('data.loans.1.is_cleared', false)->assertJsonPath('data.is_over', false)->assertJsonPath('data.minimums', loanMoney(40000));
    $zero($b->id)->assertCreated()->assertJsonPath('data.is_over', true)->assertJsonPath('data.left', loanMoney(0))->assertJsonPath('data.next_payment', null);
    loansCall($this->sam, 'GET', '/debts')->assertJsonPath('data.debts', [])->assertJsonPath('data.paid_off.0.id', $id)->assertJsonMissingPath('data.paid_off.0.loans');
    $zero($b->id, 100000)->assertOk()->assertJsonPath('data.is_over', false)->assertJsonPath('data.loans.1.cleared_in', null);

    loansCall($this->sam, 'DELETE', '/debts/'.$id)->assertUnprocessable();
});

it('answers as before for the other kinds', function (): void {
    $answers = answersOfEachKind($this->sam);
    $before = json_decode((string) file_get_contents(__DIR__.'/debt-answers.json'), true, flags: JSON_THROW_ON_ERROR);
    // What can be chosen as paid, what is new and what was borrowed came later, and have their own tests.
    $of = function (array $answer, array $new): array {
        if (isset($answer['balances'])) {
            expect(array_unique(array_column(array_column($answer['balances'], 'borrowed'), 'minor')))->toBe([0]);
            $answer['balances'] = array_map(fn (array $balance): array => array_diff_key($balance, ['borrowed' => null]), $answer['balances']);
        }

        return array_diff_key($answer, [...$new, 'payable' => null]);
    };
    $summary = ['minimums' => null, 'moved' => null, 'is_new' => false];
    $full = [...$summary, 'loans' => [], 'moves' => []];

    expect(array_column($answers['list']['paid_off'], 'name'))->toBe(['Gammalt lån', 'Gammalt kort']);

    foreach ([[$answers['list']['debts'], $summary], [$answers['list']['paid_off'], $summary], [$answers['debts'], $full], [$answers['tries'], ['loans' => []]]] as [$each, $new]) {
        foreach ($each as $answer) {
            expect(array_intersect_key($answer, $new))->toEqual($new);
        }
    }

    foreach (['debts', 'paid_off'] as $list) {
        $answers['list'][$list] = array_map(fn (array $debt): array => $of($debt, $summary), $answers['list'][$list]);
    }

    $answers['debts'] = array_map(fn (array $debt): array => $of($debt, $full), $answers['debts']);
    $answers['tries'] = array_map(fn (array $try): array => $of($try, ['loans' => []]), $answers['tries']);

    expect($answers)->toBe($before);
});

it('corrects all balances in one request, or none', function (Closure $rows, int $status): void {
    $debt = PersonalHome::collected($this->sam);
    $other = PersonalHome::collected($this->sam, name: 'Det andra');
    [$a, $b] = $debt->loans()->pluck('id')->all();
    $before = rowsOfDebts();

    $answer = loansCall($this->sam, 'POST', "/debts/{$debt->id}/loan-balances", ['month' => '2027-02', 'balances' => $rows($a, $b, $other->loans()->firstOrFail()->id)])->assertStatus($status);

    if ($status === 201) {
        expect(array_map(fn (array $loan): array => array_column($loan['balances'], 'amount'), $answer->json('data.loans')))->toBe([[loanMoney(4000000), loanMoney(123)], [loanMoney(1500000), loanMoney(456)]]);
    } else {
        expect(rowsOfDebts())->toBe($before);
    }
})->with([
    'both' => [fn (string $a, string $b): array => [['loan_id' => $a, 'balance_minor' => 123], ['loan_id' => $b, 'balance_minor' => 456]], 201],
    'both, with the ids in capitals' => [fn (string $a, string $b): array => [['loan_id' => mb_strtoupper($a), 'balance_minor' => 123], ['loan_id' => mb_strtoupper($b), 'balance_minor' => 456]], 201],
    'one of another debt' => [fn (string $a, string $b, string $other): array => [['loan_id' => $a, 'balance_minor' => 123], ['loan_id' => $other, 'balance_minor' => 456]], 404],
    'one below zero' => [fn (string $a, string $b): array => [['loan_id' => $a, 'balance_minor' => 123], ['loan_id' => $b, 'balance_minor' => -1]], 422],
    'one twice' => [fn (string $a): array => [['loan_id' => $a, 'balance_minor' => 123], ['loan_id' => mb_strtoupper($a), 'balance_minor' => 456]], 422],
    'too much together' => [fn (string $a, string $b): array => [['loan_id' => $a, 'balance_minor' => LineConverter::MAX_BASE_MINOR], ['loan_id' => $b, 'balance_minor' => 1]], 422],
    'none' => [fn (): array => [], 422],
]);

it('gets the forecast that the trial showed', function (array $plan): void {
    $debt = PersonalHome::collected($this->sam);
    $this->debts->setPlan($debt, PersonalHome::plan('2027-06', 300000), replaceLater: false);
    resolve(PersonalMonthEditor::class)->setLine(collectedLine($this->sam, '2027-01'), Money::of(200000, 'SEK'), null);
    $body = ['from' => '2027-02', ...$plan];
    $months = fn (array $debt): array => array_map(fn (array $row): array => ['month' => $row['month'], 'left' => $row['left']], $debt['months']);
    $read = fn (): array => loansCall($this->sam, 'GET', '/debts/'.$debt->id.'?from=2027-02')->assertOk()->json('data');

    $before = $read();
    $try = loansCall($this->sam, 'POST', "/debts/{$debt->id}/try", $body)->assertOk()->assertJsonPath('data.replaces', ['2027-06'])->json('data');
    expect($read())->toBe($before);
    loansCall($this->sam, 'POST', "/debts/{$debt->id}/plans", [...$body, 'replace_later' => true])->assertCreated();
    $used = $read();
    $loans = fn (string $key): array => array_map(fn (array $loan): array => ['id' => $loan['id'], 'name' => $loan['name'], 'payoff_month' => $loan[$key]], $try['loans']);
    $stored = fn (array $debt): array => array_map(fn (array $loan): array => ['id' => $loan['id'], 'name' => $loan['name'], 'payoff_month' => $loan['payoff_month']], $debt['loans']);

    expect([...$before['forecast'], 'in_use' => false, 'months' => $months($before)])->toBe($try['now'])
        ->and([...$used['forecast'], 'in_use' => false, 'months' => $months($used)])->toBe($try['tried'])
        ->and($loans('now'))->toBe($stored($before))
        ->and($loans('tried'))->toBe($stored($used))
        ->and(array_column($try['loans'], 'tried'))->not->toBe(array_column($try['loans'], 'now'))
        ->and(array_keys($try['loans'][0]))->toBe(['id', 'name', 'now', 'tried']);
})->with([
    'the minimums' => [['way' => 'minimum']],
    'another amount' => [['way' => 'same', 'amount_minor' => 250000]],
    'another amount, with the interval and the month' => [['way' => 'same', 'amount_minor' => 250000, 'interval' => 'month', 'due_from' => '2027-02']],
    'one that is never enough' => [['way' => 'same', 'amount_minor' => 50000]],
]);

it('moves debts in and brings them back', function (): void {
    $debt = PersonalHome::debt($this->sam);
    $second = PersonalHome::debt($this->sam, 'Soffan', DebtKind::Instalment, 300000, percent: '0');
    $third = PersonalHome::debt($this->sam, 'Kreditkort', DebtKind::Card, 300000, percent: '0');
    $rows = rowsOfDebts();

    $answer = loansCall($this->sam, 'POST', '/collected-debts', collectedBody(loans: [loanRow(came_with_move: true), loanRow('Lån B', 1500000, '9', 40000)], move_debt_ids: [$debt->id, $second->id]))->assertCreated();
    $id = $answer->json('data.id');
    $loans = $answer->json('data.loans');
    expect(array_column($loans, 'came_with_move'))->toBe([true, false])
        ->and($answer->json('data.moves'))->toBe([['month' => '2027-01', 'debts' => [['id' => $debt->id, 'name' => 'Privatlån'], ['id' => $second->id, 'name' => 'Soffan']], 'loan_ids' => [$loans[0]['id']]]]);

    // A moved debt owes nothing, is over and is not taken up again.
    $moved = loansCall($this->sam, 'GET', '/debts/'.$debt->id)->assertOk()->json('data');
    expect($moved)->toMatchArray(['moved' => ['to_id' => $id, 'to_name' => 'Samlingslånet', 'from' => '2027-01'], 'left' => loanMoney(0), 'is_over' => true])
        ->and($moved['forecast'])->toMatchArray(['outcome' => 'moved', 'payoff_month' => null, 'payments' => null, 'interest' => null, 'after_12_months' => ['owed' => loanMoney(0), 'interest' => loanMoney(0)]]);
    loansCall($this->sam, 'PATCH', '/debts/'.$debt->id, ['ended_from' => null])->assertUnprocessable();
    loansCall($this->sam, 'GET', '/debts')->assertJsonPath('data.debts.0.name', 'Kreditkort')->assertJsonPath('data.debts.1.moved', null)
        ->assertJsonPath('data.paid_off.0.moved', $moved['moved'])->assertJsonPath('data.total_left', loanMoney(5500000 + 200000));

    // One more moves later, with a loan of its own.
    $answer = loansCall($this->sam, 'POST', "/debts/{$id}/loans", ['month' => '2027-03', 'loans' => [loanRow('Lån C', 90000, came_with_move: true)], 'move_debt_ids' => [mb_strtoupper($third->id)]])->assertCreated()
        ->assertJsonPath('data.moves.1.month', '2027-03')->assertJsonPath('data.moves.1.debts', [['id' => $third->id, 'name' => 'Kreditkort']]);
    $c = $answer->json('data.loans.2.id');
    loansCall($this->sam, 'DELETE', "/debts/{$id}/loans/{$c}")->assertUnprocessable();

    // Undone it is as it was, and the collected debt goes with its last loan.
    loansCall($this->sam, 'DELETE', "/debts/{$id}/moves/2027-02")->assertNotFound()->assertExactJson(['message' => 'Not found.']);
    loansCall($this->sam, 'DELETE', "/debts/{$id}/moves/2027-03")->assertOk()->assertJsonCount(2, 'data.loans')->assertJsonCount(1, 'data.moves');
    loansCall($this->sam, 'DELETE', "/debts/{$id}/loans/{$loans[1]['id']}")->assertNoContent();
    loansCall($this->sam, 'DELETE', "/debts/{$id}/moves/2027-01")->assertNoContent();

    $times = fn (array $tables): array => array_map(fn (array $rows): array => array_map(fn (string $row): string => (string) preg_replace('/"?\d{4}-\d\d-\d\d \d\d:\d\d:\d\d"?/', '', $row), $rows), $tables);
    expect($times(rowsOfDebts()))->toBe($times($rows));
    loansCall($this->sam, 'GET', '/debts/'.$debt->id)->assertJsonPath('data.moved', null)->assertJsonPath('data.is_over', false);
});

it("answers 404 for what is someone else's", function (string $method, string $path, array $body): void {
    $entries = function (User $user, string $name): array {
        $debt = PersonalHome::collected($user, name: $name);
        $loan = $debt->loans()->firstOrFail();
        $loans = resolve(LoanEditor::class);
        $loans->setBalances($debt, PersonalHome::month('2027-02'), [$loan->id => Money::of(7654321, 'SEK')]);
        $loans->setTerms($loan, new LoanRate(PersonalHome::month('2027-02'), '7', 90000));

        return ['debt' => $debt->id, 'loan' => $loan->id, 'balance' => $loan->balances()->get()->last()?->id, 'terms' => $loan->terms()->get()->last()?->id];
    };
    $sams = $entries($this->sam, 'Hemlig');
    $own = $entries($this->kim, 'Eget');
    $other = $entries($this->kim, 'Annat');
    $second = PersonalDebt::query()->findOrFail($own['debt'])->loans()->get()->last()?->id;
    $payment = PersonalHome::payment($this->sam, 'Hemlig', 7654321);
    // All of it is shared, which lets nobody change it.
    PersonalShares::set($this->sam, $this->kim, ShareLevel::All, true);
    $before = rowsOfDebts();
    $values = ['{second}' => $second];

    foreach (['sam' => $sams, 'own' => $own, 'other' => $other] as $whose => $ids) {
        foreach ($ids as $what => $id) {
            $values["{{$whose}.{$what}}"] = $id;
        }
    }

    $values['{sam.payment}'] = $payment->id;
    $fill = fn (string $text): string => strtr($text, $values);
    $answer = loansCall($this->kim, $method, $fill($path), json_decode($fill(json_encode($body, JSON_THROW_ON_ERROR)), true, flags: JSON_THROW_ON_ERROR));

    $answer->assertNotFound()->assertExactJson(['message' => 'Not found.']);
    expect(rowsOfDebts())->toBe($before);
})->with([
    'debt, a new loan' => ['POST', '/debts/{sam.debt}/loans', ['month' => '2027-02', 'loans' => [loanRow()]]],
    'debt, new balances' => ['POST', '/debts/{sam.debt}/loan-balances', ['month' => '2027-02', 'balances' => [['loan_id' => '{sam.loan}', 'balance_minor' => 1]]]],
    'debt, a move undone' => ['DELETE', '/debts/{sam.debt}/moves/2027-01', []],
    'loan, renamed' => ['PATCH', '/debts/{sam.debt}/loans/{sam.loan}', ['name' => 'Annat']],
    'loan, renamed under an own debt' => ['PATCH', '/debts/{own.debt}/loans/{sam.loan}', ['name' => 'Annat']],
    'loan, deleted' => ['DELETE', '/debts/{own.debt}/loans/{sam.loan}', []],
    'loan, new terms' => ['POST', '/debts/{own.debt}/loans/{sam.loan}/terms', ['from' => '2027-02', 'percent' => '1', 'minimum_minor' => 1]],
    'loan in new balances' => ['POST', '/debts/{own.debt}/loan-balances', ['month' => '2027-02', 'balances' => [['loan_id' => '{sam.loan}', 'balance_minor' => 1]]]],
    'balance' => ['DELETE', '/debts/{own.debt}/loans/{own.loan}/balances/{sam.balance}', []],
    'terms' => ['DELETE', '/debts/{own.debt}/loans/{own.loan}/terms/{sam.terms}', []],
    'debt that would move into a new one' => ['POST', '/collected-debts', collectedBody(loans: [loanRow(came_with_move: true)], move_debt_ids: ['{sam.debt}'])],
    'debt that would move into one there is' => ['POST', '/debts/{own.debt}/loans', ['month' => '2027-02', 'loans' => [loanRow(came_with_move: true)], 'move_debt_ids' => ['{sam.debt}']]],
    'payment to replace' => ['POST', '/collected-debts', collectedBody(replaces_payment_id: '{sam.payment}')],
    'own loan of another debt, renamed' => ['PATCH', '/debts/{own.debt}/loans/{other.loan}', ['name' => 'Annat']],
    'own loan of another debt, deleted' => ['DELETE', '/debts/{own.debt}/loans/{other.loan}', []],
    'own loan of another debt, new terms' => ['POST', '/debts/{own.debt}/loans/{other.loan}/terms', ['from' => '2027-02', 'percent' => '1', 'minimum_minor' => 1]],
    'own balance of another loan' => ['DELETE', '/debts/{own.debt}/loans/{second}/balances/{own.balance}', []],
    'own terms of another loan' => ['DELETE', '/debts/{own.debt}/loans/{second}/terms/{own.terms}', []],
    'an id that is none' => ['PATCH', '/debts/{own.debt}/loans/1', ['name' => 'Annat']],
    'a month that is none' => ['DELETE', '/debts/{own.debt}/moves/2027-13', []],
]);

it('shows a picked collected debt as a payment', function (): void {
    PersonalShares::set($this->sam, $this->kim, ShareLevel::Picked);
    $picked = fn () => loansCall($this->kim, 'GET', '/shared/'.$this->sam->id.'/payments')->assertOk();
    $shape = fn (array $payment): array => array_map(get_debug_type(...), $payment);
    $loan = PersonalHome::debt($this->sam);
    $collected = PersonalHome::collected($this->sam, [PersonalHome::loan('Hemlig A'), PersonalHome::loan('Hemlig B', 1500000, '9', 40000)]);
    expect($picked()->json('data.payments'))->toBe([]);

    foreach ([$loan, $collected] as $debt) {
        loansCall($this->sam, 'PATCH', '/debts/'.$debt->id, ['shared' => true])->assertOk();
    }

    $answer = $picked();
    $payments = $answer->json('data.payments');

    expect($payments)->toHaveCount(2)
        ->and($payments[1])->toBe(['name' => 'Samlingslånet', 'amount' => loanMoney(180000), 'interval' => 'month', 'next_month' => '2027-01', 'last_payment' => null, 'comment' => null])
        ->and($shape($payments[1]))->toBe($shape($payments[0]))
        ->and($answer->getContent())->not->toContain('Hemlig')
        ->and($answer->getContent())->not->toContain('collected')
        ->and($answer->getContent())->not->toContain('130000');
    loansCall($this->kim, 'GET', "/shared/{$this->sam->id}/debts/{$collected->id}")->assertNotFound();

    // With nothing left on any loan it is gone, as another debt.
    resolve(LoanEditor::class)->setBalances($collected, PersonalHome::month('2027-01'), $collected->loans()->get()->mapWithKeys(fn (DebtLoan $loan): array => [$loan->id => Money::zero('SEK')])->all());
    expect(array_column($picked()->json('data.payments'), 'name'))->toBe(['Privatlån']);
});

it('shows the loans to someone who sees the whole page, and lets them change nothing', function (): void {
    $moved = PersonalHome::debt($this->sam);
    $collected = PersonalHome::collected($this->sam, [PersonalHome::loan(cameWithMove: true), PersonalHome::loan('Lån B', 1500000, '9', 40000)], moves: [$moved]);
    $loan = $collected->loans()->firstOrFail();
    PersonalShares::set($this->sam, $this->kim, ShareLevel::All, true);
    $ask = fn (string $path): array => [
        loansCall($this->sam, 'GET', $path)->assertOk()->json('data'),
        loansCall($this->kim, 'GET', "/shared/{$this->sam->id}{$path}")->assertOk()->json('data'),
    ];

    // All that the owner sees, but what belongs to the move, whether others see it and what can be entered as paid.
    [$own, $seen] = $ask('/debts/'.$collected->id);
    expect($own['moves'])->toHaveCount(1)->and($own['loans'][0]['came_with_move'])->toBeTrue();
    unset($own['shared'], $own['moves'], $own['payable'], $own['loans'][0]['came_with_move'], $own['loans'][1]['came_with_move']);
    expect($seen)->toBe($own);

    [$own, $seen] = $ask('/debts/'.$moved->id);
    expect($own['moved'])->toBe(['to_id' => $collected->id, 'to_name' => 'Samlingslånet', 'from' => '2027-01'])
        ->and($seen['moved'])->toBe(['to_name' => 'Samlingslånet', 'from' => '2027-01']);
    expect($ask('/debts')[1]['paid_off'][0]['moved'])->toBe(['to_name' => 'Samlingslånet', 'from' => '2027-01']);

    $before = rowsOfDebts();

    foreach ([
        ['POST', '/loans', ['month' => '2027-02', 'loans' => [loanRow()]]],
        ['PATCH', '/loans/'.$loan->id, ['name' => 'Annat']],
        ['DELETE', '/loans/'.$loan->id, []],
        ['POST', '/loan-balances', ['month' => '2027-01', 'balances' => [['loan_id' => $loan->id, 'balance_minor' => 1]]]],
        ['DELETE', "/loans/{$loan->id}/balances/{$loan->balances()->sole()->id}", []],
        ['POST', "/loans/{$loan->id}/terms", ['from' => '2027-01', 'percent' => '1', 'minimum_minor' => 1]],
        ['DELETE', "/loans/{$loan->id}/terms/{$loan->terms()->sole()->id}", []],
        ['DELETE', '/moves/2027-01', []],
        ['POST', '/try', ['from' => '2027-01', 'way' => 'minimum']],
    ] as [$method, $path, $body]) {
        loansCall($this->kim, $method, "/debts/{$collected->id}{$path}", $body)->assertNotFound();
        loansCall($this->kim, $method, "/shared/{$this->sam->id}/debts/{$collected->id}{$path}", $body)->assertNotFound();
    }

    expect(rowsOfDebts())->toBe($before);
});

it('needs the personal ability on every loan route', function (string $method, string $path, string $ability): void {
    $debt = PersonalHome::collected($this->sam);
    $path = '/api/v1/me/personal'.strtr($path, ['{debt}' => $debt->id, '{loan}' => $debt->loans()->firstOrFail()->id, '{id}' => (string) Str::uuid7()]);
    $ask = function (array $abilities) use ($method, $path): TestResponse {
        resolve('auth')->forgetGuards();

        return $this->json($method, $path, [], ['Authorization' => 'Bearer '.$this->sam->createToken('t', $abilities)->plainTextToken]);
    };
    $lacks = fn (string $ability): array => ['message' => 'This token does not have the "'.$ability.'" ability.'];

    $ask(['read', 'create', 'update', 'delete'])->assertForbidden()->assertExactJson($lacks('personal'));
    $ask(array_values(array_diff(['read', 'create', 'update', 'delete', 'personal'], [$ability])))->assertForbidden()->assertExactJson($lacks($ability));
    expect($ask([$ability, 'personal'])->getStatusCode())->toBeIn([404, 422]);
})->with([
    ['POST', '/collected-debts', 'create'],
    ['POST', '/debts/{debt}/loans', 'create'],
    ['PATCH', '/debts/{debt}/loans/{loan}', 'update'],
    ['DELETE', '/debts/{debt}/loans/{id}', 'delete'],
    ['POST', '/debts/{debt}/loan-balances', 'create'],
    ['DELETE', '/debts/{debt}/loans/{loan}/balances/{id}', 'delete'],
    ['POST', '/debts/{debt}/loans/{loan}/terms', 'create'],
    ['DELETE', '/debts/{debt}/loans/{loan}/terms/{id}', 'delete'],
    ['DELETE', '/debts/{debt}/moves/2027-01', 'delete'],
]);

it('counts loans that start later in what is left, so that the loans add up to the debt', function (): void {
    $debt = PersonalHome::collected($this->sam);
    resolve(LoanEditor::class)->add($debt, PersonalHome::month('2027-03'), [PersonalHome::loan('Lån C', 1910000)]);
    $answer = fn (): array => loansCall($this->sam, 'GET', '/debts/'.$debt->id)->assertOk()->json('data');
    $lefts = fn (array $debt): array => array_map(fn (array $loan): int => $loan['left']['minor'], $debt['loans']);

    $before = $answer();
    expect($lefts($before))->toBe([4000000, 1500000, 1910000])
        ->and($before['left'])->toBe(loanMoney(7410000))
        ->and($before['months'][0]['owed'])->toBe(loanMoney(5500000))
        // It has not started, so it has its first terms and no payment.
        ->and($before['loans'][2])->toMatchArray(['percent' => '14.0000', 'gets' => null, 'is_cleared' => false]);

    foreach (['2027-01', '2027-02', '2027-03'] as $month) {
        resolve(PersonalMonthEditor::class)->setLine(collectedLine($this->sam, $month), Money::of(180000, 'SEK'), null);
        $after = $answer();
        expect(array_sum($lefts($after)))->toBe($after['left']['minor'], $month);
    }

    expect($lefts($answer())[2])->toBeLessThan(1910000);
});

it('clears a loan once the month of its last payment has passed', function (): void {
    $debt = PersonalHome::collected($this->sam, [PersonalHome::loan(balance: 100000), PersonalHome::loan('Lån B', 1500000, '9', 40000)]);
    $loan = fn (): array => array_intersect_key(loansCall($this->sam, 'GET', '/debts/'.$debt->id)->assertOk()->json('data.loans.0'), array_flip(['left', 'gets', 'payoff_month', 'cleared_in', 'is_cleared']));

    expect($loan())->toBe(['left' => loanMoney(100000), 'gets' => loanMoney(101167), 'payoff_month' => '2027-01', 'cleared_in' => null, 'is_cleared' => false]);

    $this->travelTo('2027-02-01 10:00:00');
    expect($loan())->toBe(['left' => loanMoney(0), 'gets' => null, 'payoff_month' => '2027-01', 'cleared_in' => '2027-01', 'is_cleared' => true]);
});

it('tells what was paid beyond what was owed', function (): void {
    $debt = PersonalHome::collected($this->sam, [PersonalHome::loan(balance: 100000)]);
    $line = collectedLine($this->sam, '2027-01');
    loansCall($this->sam, 'GET', '/debts/'.$debt->id)->assertJsonMissingPath('data.months.0.overpaid');

    resolve(PersonalMonthEditor::class)->setLine($line, Money::of(150000, 'SEK'), null);
    loansCall($this->sam, 'GET', '/debts/'.$debt->id)
        ->assertJsonPath('data.months.0.paid', loanMoney(101167))
        ->assertJsonPath('data.months.0.loans.0.paid', loanMoney(101167))
        ->assertJsonPath('data.months.0.overpaid', loanMoney(48833));

    // Not told of any other debt, which answers as before.
    $loan = PersonalHome::debt($this->sam, balance: 100000, from: '2027-01');
    resolve(PersonalMonthEditor::class)->setLine($this->sam->personalMonths()->sole()->lines()->where('name', 'Privatlån')->sole(), Money::of(150000, 'SEK'), null);
    loansCall($this->sam, 'GET', '/debts/'.$loan->id)->assertJsonMissingPath('data.months.0.overpaid')->assertJsonMissingPath('data.months.0.loans');
});

it('says that loans are too large together, without the amounts', function (string $method, string $path, array $body): void {
    $max = LineConverter::MAX_BASE_MINOR;
    $debt = PersonalHome::collected($this->sam, [PersonalHome::loan(balance: 1000, percent: '0'), PersonalHome::loan('Lån B', $max - 1000, '0', 0)], PersonalHome::plan('2027-01', 0));
    $loan = $debt->loans()->firstOrFail();
    $loans = resolve(LoanEditor::class);
    // Lån A is 0 in March, when Lån B has all there is room for.
    $loans->setBalances($debt, PersonalHome::month('2027-03'), [$loan->id => Money::zero('SEK')]);
    $loans->setBalances($debt, PersonalHome::month('2027-04'), [$debt->loans()->get()->last()?->id => Money::of($max, 'SEK')]);

    $before = rowsOfDebts();
    $values = ['{debt}' => $debt->id, '{loan}' => $loan->id, '{balance}' => $loan->balances()->get()->last()?->id];

    $answer = loansCall($this->sam, $method, strtr($path, $values), json_decode(strtr(json_encode($body, JSON_THROW_ON_ERROR), $values), true, flags: JSON_THROW_ON_ERROR));

    $answer->assertUnprocessable()->assertExactJson(['message' => 'The loans are too large together. Check what is owed on each of them.']);
    expect(rowsOfDebts())->toBe($before);
})->with([
    'a new debt' => ['POST', '/collected-debts', collectedBody(loans: [loanRow(balance: LineConverter::MAX_BASE_MINOR), loanRow(balance: 1)])],
    // The loan sent is small: it is the ones it is added to that leave no room.
    'a loan added' => ['POST', '/debts/{debt}/loans', ['month' => '2027-02', 'loans' => [loanRow(balance: 1)]]],
    'a new balance' => ['POST', '/debts/{debt}/loan-balances', ['month' => '2027-02', 'balances' => [['loan_id' => '{loan}', 'balance_minor' => 1001]]]],
    'a balance deleted' => ['DELETE', '/debts/{debt}/loans/{loan}/balances/{balance}', []],
]);

it('takes the minimums for collected loans only, and points to the way to add them', function (): void {
    $collected = PersonalHome::collected($this->sam);
    $loan = PersonalHome::debt($this->sam);
    $way = 'This way of paying is not for this kind of debt.';
    $minimum = ['from' => '2027-02', 'way' => 'minimum'];

    foreach (['/try', '/plans'] as $path) {
        loansCall($this->sam, 'POST', "/debts/{$loan->id}{$path}", [...$minimum, 'interval' => 'month', 'due_from' => '2027-02'])->assertUnprocessable()->assertExactJson(['message' => $way, 'errors' => ['way' => [$way]]]);
        loansCall($this->sam, 'POST', "/debts/{$loan->id}{$path}", ['from' => '2027-02', 'way' => 'same', 'amount_minor' => 1])->assertUnprocessable()->assertOnlyJsonValidationErrors(['interval', 'due_from']);
        loansCall($this->sam, 'POST', "/debts/{$collected->id}{$path}", ['from' => '2027-02', 'way' => 'same'])->assertUnprocessable()->assertOnlyJsonValidationErrors(['amount_minor' => 'required unless way is in full, minimum.']);
        // Of another debt the minimums are not named, as it cannot be paid by them.
        loansCall($this->sam, 'POST', "/debts/{$loan->id}{$path}", ['from' => '2027-02', 'way' => 'same', 'interval' => 'month', 'due_from' => '2027-02'])->assertUnprocessable()->assertOnlyJsonValidationErrors(['amount_minor' => 'required unless way is in full.']);
        loansCall($this->sam, 'POST', "/debts/{$collected->id}{$path}", ['from' => '2027-02', 'way' => 'same', 'amount_minor' => 1, 'interval' => 'quarter'])->assertUnprocessable()->assertExactJson(['message' => $way]);
    }

    $body = ['name' => 'Lån', 'kind' => 'collected', 'currency' => 'SEK', 'month' => '2027-01', 'balance_minor' => 1, 'percent' => '1', 'way' => 'same', 'amount_minor' => 1, 'interval' => 'month', 'due_from' => '2027-01'];
    $message = loansCall($this->sam, 'POST', '/debts', $body)->assertUnprocessable()->assertOnlyJsonValidationErrors(['kind'])->json('errors.kind');
    expect($message)->toBe(['Loans that are paid together are added in another way: POST /api/v1/me/personal/collected-debts, or the tool homechecker_personal_collected_debts_create.']);

    // Nor can loans be entered on a debt that has none, or a balance of its own on one that does.
    loansCall($this->sam, 'POST', "/debts/{$loan->id}/loans", ['month' => '2027-02', 'loans' => [loanRow()]])->assertUnprocessable()->assertExactJson(['message' => 'Loans can only be entered on a debt that is made of loans.']);
    loansCall($this->sam, 'POST', "/debts/{$collected->id}/balances", ['month' => '2027-02', 'balance_minor' => 1])->assertUnprocessable();
});

it('ignores fields that a new collected debt does not have', function (): void {
    loansCall($this->sam, 'POST', '/collected-debts', collectedBody(way: 'minimum', amount_minor: 180000, interval: 'Hemlig', due_from: 'Hemlig', lowest_percent: 'Hemlig', purchases_minor: 'Hemlig'))->assertCreated()
        ->assertJsonPath('data.plans.0.way', 'minimum')->assertJsonPath('data.plans.0.amount', loanMoney(0))->assertJsonPath('data.plans.0.interval', 'month')->assertJsonPath('data.plans.0.due_from', '2027-01');
});

it('replaces a payment by collected loans, with the category chosen', function (): void {
    $payment = PersonalHome::payment($this->sam, 'Lån', 180000);
    $category = Category::factory()->for($this->home->household)->create();

    loansCall($this->sam, 'POST', '/collected-debts', collectedBody(replaces_payment_id: $payment->id, category_id: $category->id, shared: true))->assertCreated()
        ->assertJsonPath('data.category_id', $category->id)->assertJsonPath('data.shared', true);

    expect($payment->fresh()?->last_month?->toDateString())->toBe('2026-12-01');
});

it('refuses what is not valid with a text, and never repeats it', function (string $method, string $path, array $body, string $field): void {
    $debt = PersonalHome::collected($this->sam);
    $path = strtr($path, ['{debt}' => $debt->id, '{loan}' => $debt->loans()->firstOrFail()->id]);
    $before = rowsOfDebts();

    $answer = loansCall($this->sam, $method, $path, $body)->assertUnprocessable()->assertJsonValidationErrors([$field]);

    expect(array_keys($answer->json('errors')))->toBe([$field])
        ->and($answer->getContent())->not->toContain('Hemlig')
        ->and($answer->getContent())->not->toContain('7654321')
        ->and(rowsOfDebts())->toBe($before);
})->with(function (): Generator {
    $id = '01942f1e-7c1b-7000-8000-000000000000';
    $long = 'Hemlig'.str_repeat('å', 495);
    $terms = ['from' => '2027-02', 'percent' => '1', 'minimum_minor' => 0];
    $loans = fn (mixed ...$changes): array => ['month' => '2027-02', 'loans' => [loanRow('Lån C'), [...loanRow('Lån D'), ...$changes]]];
    $balances = fn (mixed $minor): array => ['month' => '2027-02', 'balances' => [['loan_id' => $id, 'balance_minor' => $minor]]];

    foreach (['missing' => null, 'below zero' => -7654321, 'too large' => 1_000_000_000_001, 'a decimal' => 7654321.5, 'text' => 'Hemlig'] as $case => $amount) {
        yield 'first balance '.$case => ['POST', '/collected-debts', collectedBody(loans: [loanRow(), [...loanRow(), 'balance_minor' => $amount]]), 'loans.1.balance_minor'];
        yield 'balance of an added loan '.$case => ['POST', '/debts/{debt}/loans', $loans(balance_minor: $amount), 'loans.1.balance_minor'];
        yield 'minimum of a loan '.$case => ['POST', '/debts/{debt}/loans', $loans(minimum_minor: $amount), 'loans.1.minimum_minor'];
        yield 'new balance '.$case => ['POST', '/debts/{debt}/loan-balances', $balances($amount), 'balances.0.balance_minor'];
        yield 'new minimum '.$case => ['POST', '/debts/{debt}/loans/{loan}/terms', [...$terms, 'minimum_minor' => $amount], 'minimum_minor'];
        yield 'payment '.$case => ['POST', '/collected-debts', collectedBody(amount_minor: $amount), 'amount_minor'];
    }

    foreach (['missing' => null, 'a day' => '2027-02-01', 'after 2100' => '2101-01', 'a list' => ['2027-02']] as $case => $month) {
        yield 'first month '.$case => ['POST', '/collected-debts', collectedBody(month: $month), 'month'];
        yield 'month of a loan '.$case => ['POST', '/debts/{debt}/loans', [...$loans(), 'month' => $month], 'month'];
        yield 'month of balances '.$case => ['POST', '/debts/{debt}/loan-balances', [...$balances(1), 'month' => $month], 'month'];
        yield 'terms from '.$case => ['POST', '/debts/{debt}/loans/{loan}/terms', [...$terms, 'from' => $month], 'from'];
    }

    foreach (['missing' => null, 'a number' => 12.5, 'above 100' => '100.1', 'text' => 'Hemlig', 'five decimals' => '1.23456'] as $case => $percent) {
        yield 'percent of a loan '.$case => ['POST', '/debts/{debt}/loans', $loans(percent: $percent), 'loans.1.percent'];
        yield 'new percent '.$case => ['POST', '/debts/{debt}/loans/{loan}/terms', [...$terms, 'percent' => $percent], 'percent'];
    }

    foreach (['missing' => null, 'too long' => $long, 'a list' => ['Hemlig']] as $case => $name) {
        yield 'name '.$case => ['POST', '/collected-debts', collectedBody(name: $name), 'name'];
        yield 'name of a loan '.$case => ['POST', '/debts/{debt}/loans', $loans(name: $name), 'loans.1.name'];
        yield 'new name '.$case => ['PATCH', '/debts/{debt}/loans/{loan}', ['name' => $name], 'name'];
    }

    foreach (['missing' => null, 'none' => [], 'text' => 'Hemlig', 'by name' => ['Hemlig' => loanRow()], 'too many' => array_fill(0, 21, loanRow())] as $case => $rows) {
        yield 'loans '.$case => ['POST', '/collected-debts', collectedBody(loans: $rows), 'loans'];
        yield 'added loans '.$case => ['POST', '/debts/{debt}/loans', ['month' => '2027-02', 'loans' => $rows], 'loans'];
    }

    yield 'too many balances' => ['POST', '/debts/{debt}/loan-balances', ['month' => '2027-02', 'balances' => array_map(fn (int $n): array => ['loan_id' => (string) Str::uuid7(), 'balance_minor' => $n], range(1, 21))], 'balances'];
    yield 'balance of no loan' => ['POST', '/debts/{debt}/loan-balances', ['month' => '2027-02', 'balances' => [['loan_id' => 'Hemlig', 'balance_minor' => 1]]], 'balances.0.loan_id'];
    yield 'came with move' => ['POST', '/debts/{debt}/loans', $loans(came_with_move: 'Hemlig'), 'loans.1.came_with_move'];
    yield 'debts that move' => ['POST', '/debts/{debt}/loans', [...$loans(), 'move_debt_ids' => 'Hemlig'], 'move_debt_ids'];
    yield 'a debt that moves' => ['POST', '/collected-debts', collectedBody(move_debt_ids: ['Hemlig']), 'move_debt_ids.0'];
    yield 'way' => ['POST', '/collected-debts', collectedBody(way: 'Hemlig'), 'way'];
    yield 'way of another debt' => ['POST', '/collected-debts', collectedBody(way: 'straight'), 'way'];
    yield 'currency' => ['POST', '/collected-debts', collectedBody(currency: 'XYZ'), 'currency'];
    yield 'comment' => ['POST', '/collected-debts', collectedBody(comment: $long), 'comment'];
    yield 'category' => ['POST', '/collected-debts', collectedBody(category_id: 0), 'category_id'];
    yield 'shared' => ['POST', '/collected-debts', collectedBody(shared: null), 'shared'];
    yield 'payment to replace' => ['POST', '/collected-debts', collectedBody(replaces_payment_id: 'Hemlig'), 'replaces_payment_id'];
});

it('leaves no trace of loans in the log when they cannot be stored or shown', function (string $table, string $column, string $method, string $path, string $controller): void {
    $debt = PersonalHome::collected($this->sam, [PersonalHome::loan('Hemligt lån', 7654321)], name: 'Hemlig skuld');
    // It fails in the database, for a reason nobody foresaw, and when read only after the loans are in memory.
    DB::statement("ALTER TABLE {$table} RENAME COLUMN {$column} TO renamed");
    $status = null;

    $log = loggedDuring(function () use (&$status, $debt, $method, $path): void {
        // The month first: the trace shows how the body begins, as the test itself sends it.
        $body = ['month' => '2027-02', ...collectedBody(name: 'Hemlig skuld', month: '2027-02', loans: [loanRow('Hemligt lån', 7654321)])];
        $status = loansCall($this->sam, $method, str_replace('{debt}', $debt->id, $path), $method === 'GET' ? [] : $body)->getStatusCode();
    });

    expect($status)->toBe(500)
        ->and($log)->toContain($controller)
        ->and($log)->not->toContain('Hemlig')
        ->and($log)->not->toContain('7654321');
})->with([
    'stored' => ['personal_debt_loan_terms', 'minimum_minor', 'POST', '/collected-debts', 'CollectedDebtController'],
    'added' => ['personal_debt_loan_terms', 'minimum_minor', 'POST', '/debts/{debt}/loans', 'DebtLoanController'],
    'shown' => ['personal_month_lines', 'personal_debt_id', 'GET', '/debts/{debt}', 'DebtController'],
]);
