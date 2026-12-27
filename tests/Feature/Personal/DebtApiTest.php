<?php

declare(strict_types=1);

use App\Audit\Audit;
use App\Models\User;
use App\Money\Money;
use App\Personal\Debts\DebtEditor;
use App\Personal\Debts\DebtKind;
use App\Personal\Debts\DebtProjector;
use App\Personal\Debts\DebtRate;
use App\Personal\Debts\PaymentWay;
use App\Personal\Debts\PersonalDebt;
use App\Personal\PaymentDirection;
use App\Personal\PaymentInterval;
use App\Personal\PersonalMonthEditor;
use App\Personal\PersonalShares;
use App\Personal\ShareLevel;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\PersonalHome;

/*
 * The loan is 20 000 at 12 %, 1 % a month, paid with 1 000 a month from December 2026: 23 payments and 2 426,96 in interest, the
 * last in October 2028. With 1 500 it is 15 payments and 1 574,03, the last in February 2028. The card is 10 000 at 18 %, paid
 * with 500: 24 payments and 1 767,02, the last in November 2028. The sofa is 3 000 without interest, paid with 505 of which 5 is
 * a fee: 6 payments, the last in May 2027.
 */
beforeEach(function (): void {
    $this->travelTo('2026-12-17 10:00:00');

    $this->home = PersonalHome::make();
    $this->sam = $this->home->sam;
    $this->kim = $this->home->kim;
    $this->months = resolve(PersonalMonthEditor::class);
    $this->debts = resolve(DebtEditor::class);
});

/**
 * Calls a route about debts with a token that carries every ability.
 *
 * @param  array<string, mixed>  $body
 */
function debtCall(User $user, string $method, string $path, array $body = []): TestResponse
{
    // The test app is reused between requests; forget the user the last token resolved to.
    resolve('auth')->forgetGuards();
    $token = $user->createToken('t', ['read', 'create', 'update', 'delete', 'personal'])->plainTextToken;

    return test()->json($method, '/api/v1/me/personal'.$path, $body, ['Authorization' => 'Bearer '.$token]);
}

/**
 * @return array<string, mixed>
 */
function loanBody(mixed ...$changes): array
{
    return [
        'name' => 'Privatlån', 'kind' => 'loan', 'currency' => 'SEK', 'month' => '2026-12', 'balance_minor' => 2000000, 'percent' => '12',
        'way' => 'same', 'amount_minor' => 100000, 'interval' => 'month', 'due_from' => '2026-12', ...$changes,
    ];
}

/**
 * @return array<string, mixed>
 */
function planBody(mixed ...$changes): array
{
    return ['from' => '2026-12', 'way' => 'same', 'amount_minor' => 150000, 'interval' => 'month', 'due_from' => '2026-12', ...$changes];
}

/**
 * @return array{minor: int, currency: string}
 */
function kronor(int $minor): array
{
    return ['minor' => $minor, 'currency' => 'SEK'];
}

/**
 * Every row of every table, but the token each call is made with.
 *
 * @return array<string, list<string>>
 */
function storedRows(): array
{
    $tables = array_column(DB::select("SELECT tablename FROM pg_tables WHERE schemaname = 'public' AND tablename <> 'personal_access_tokens' ORDER BY tablename"), 'tablename');

    return array_combine($tables, array_map(fn (string $table): array => array_column(DB::select("SELECT t::text AS row FROM \"{$table}\" t ORDER BY 1"), 'row'), $tables));
}

/**
 * A value with every text, number and id in it replaced by its type, so that only the shape is left.
 */
function shapeOf(mixed $value): mixed
{
    return is_array($value) ? array_map(shapeOf(...), $value) : get_debug_type($value);
}

it('runs a debt from start to paid off through the API', function (): void {
    $trail = Audit::query()->count();
    debtCall($this->sam, 'POST', '/months', ['month' => '2026-12'])->assertCreated();

    $created = debtCall($this->sam, 'POST', '/debts', loanBody(comment: 'Hos banken'))->assertCreated();
    $id = $created->json('data.id');
    $debt = PersonalDebt::query()->sole();

    expect($created->json('data.months'))->toHaveCount(23)
        ->and($created->json('data.months.0'))->toBe([
            'month' => '2026-12', 'owed' => kronor(2000000), 'interest' => kronor(20000), 'fee' => kronor(0), 'due' => true,
            'planned' => kronor(100000), 'paid' => kronor(100000), 'left' => kronor(1920000),
        ])
        ->and($created->json('data.months.22'))->toMatchArray(['month' => '2028-10', 'paid' => kronor(42696), 'left' => kronor(0)])
        ->and(collect($created->json('data'))->except('months')->all())->toBe([
            'id' => $id,
            'name' => 'Privatlån',
            'kind' => 'loan',
            'currency' => 'SEK',
            'comment' => 'Hos banken',
            'shared' => false,
            'is_new' => false,
            'ended_from' => null,
            'moved' => null,
            'left' => kronor(2000000),
            'counted_from' => '2026-12',
            'next_payment' => ['month' => '2026-12', 'amount' => kronor(100000), 'interval' => 'month'],
            'next_due' => '2026-12',
            'minimums' => null,
            'is_over' => false,
            'in_use' => false,
            'without_purchases' => false,
            'lowest_payment' => null,
            'forecast' => [
                'outcome' => 'paid_off',
                'payoff_month' => '2028-10',
                'payments' => 23,
                'interest' => kronor(242696),
                'settles_at' => null,
                'after_12_months' => ['owed' => kronor(985399), 'interest' => kronor(185399)],
            ],
            'payable' => [[
                'month' => '2026-12', 'due' => true, 'note' => null, 'planned' => kronor(100000), 'actual' => null, 'all' => kronor(2020000),
                'lowest' => null, 'interest_waits' => false,
            ]],
            'category_id' => null,
            'balances' => [['id' => $debt->balances->sole()->id, 'month' => '2026-12', 'amount' => kronor(2000000), 'borrowed' => kronor(0)]],
            'rates' => [['id' => $debt->rates->sole()->id, 'from' => '2026-12', 'percent' => '12.0000', 'fee' => kronor(0)]],
            'plans' => [[
                'id' => $debt->plans->sole()->id, 'from' => '2026-12', 'way' => 'same', 'amount' => kronor(100000), 'lowest_percent' => null,
                'interval' => 'month', 'due_from' => '2026-12', 'purchases' => kronor(0),
            ]],
            'loans' => [],
            'moves' => [],
            'next_from' => null,
        ]);

    // It is a line of the month, which tells what is left.
    $line = debtCall($this->sam, 'GET', '/months/2026-12')->assertJsonPath('data.cards_without_purchases', [])->json('data.lines.0');
    expect($line)->toMatchArray(['payment_id' => null, 'debt_id' => $id, 'name' => 'Privatlån', 'comment' => 'Hos banken', 'planned' => kronor(100000), 'debt_left' => kronor(1920000), 'asks_for_bill' => false]);

    // 3 000 paid: 17 200 left, and January is the first month without a payment.
    debtCall($this->sam, 'PATCH', '/months/2026-12/lines/'.$line['id'], ['actual_minor' => 300000, 'actual_currency' => 'SEK'])->assertOk()
        ->assertJsonPath('data.lines.0.debt_left', kronor(1720000));
    debtCall($this->sam, 'GET', '/debts/'.$id)->assertOk()
        ->assertJsonPath('data.left', kronor(1720000))
        ->assertJsonPath('data.counted_from', '2027-01')
        ->assertJsonPath('data.next_due', '2027-01')
        ->assertJsonPath('data.months.0.paid', kronor(300000));

    // What the bank says is owed, another rate and another payment from January on. Each answers with the whole debt.
    $from = ['from' => '2027-01', 'percent' => '6.25', 'fee_minor' => 2500];
    $balance = debtCall($this->sam, 'POST', '/debts/'.$id.'/balances', ['month' => '2027-01', 'balance_minor' => 1000000])->assertCreated()
        ->assertJsonPath('data.left', kronor(1000000))->json('data.balances.1.id');
    debtCall($this->sam, 'POST', '/debts/'.$id.'/balances', ['month' => '2027-01', 'balance_minor' => 1100000])->assertOk()->assertJsonPath('data.balances.1.id', $balance);
    $rate = debtCall($this->sam, 'POST', '/debts/'.$id.'/rates', $from)->assertCreated()->assertJsonPath('data.rates.1.fee', kronor(2500))->json('data.rates.1.id');
    debtCall($this->sam, 'POST', '/debts/'.$id.'/rates', [...$from, 'percent' => '6'])->assertOk()->assertJsonPath('data.rates.1.percent', '6.0000');
    $plan = debtCall($this->sam, 'POST', '/debts/'.$id.'/plans', planBody(from: '2027-01', due_from: '2027-01'))->assertCreated()->json('data.plans.1.id');
    debtCall($this->sam, 'POST', '/debts/'.$id.'/plans', planBody(from: '2027-01', way: 'straight', due_from: '2027-01'))->assertOk()
        // 1 500, a half per cent of 11 000 and the fee.
        ->assertJsonPath('data.next_payment', ['month' => '2027-01', 'amount' => kronor(150000 + 5500 + 2500), 'interval' => 'month']);

    debtCall($this->sam, 'DELETE', '/debts/'.$id.'/plans/'.$plan)->assertNoContent();
    debtCall($this->sam, 'DELETE', '/debts/'.$id.'/rates/'.$rate)->assertNoContent();
    debtCall($this->sam, 'DELETE', '/debts/'.$id.'/balances/'.$balance)->assertNoContent();
    debtCall($this->sam, 'DELETE', '/debts/'.$id.'/balances/'.$debt->balances->sole()->id)->assertUnprocessable();
    debtCall($this->sam, 'GET', '/debts/'.$id)->assertJsonPath('data.left', kronor(1720000))->assertJsonCount(1, 'data.plans');
    debtCall($this->sam, 'PATCH', '/debts/'.$id, ['name' => 'Billån', 'shared' => true])->assertOk()
        ->assertJsonPath('data.name', 'Billån')->assertJsonPath('data.shared', true)->assertJsonPath('data.comment', 'Hos banken');
    debtCall($this->sam, 'DELETE', '/debts/'.$id)->assertUnprocessable();

    // Nothing more is owed: it is among those that are paid off, until something is again.
    $this->travelTo('2027-01-17 10:00:00');
    $zero = debtCall($this->sam, 'POST', '/debts/'.$id.'/balances', ['month' => '2027-01', 'balance_minor' => 0])->assertCreated()
        ->assertJsonPath('data.left', kronor(0))->assertJsonPath('data.next_payment', null)->assertJsonPath('data.next_due', null)->json('data.balances.1.id');
    debtCall($this->sam, 'GET', '/debts')->assertOk()->assertJsonPath('data.debts', [])->assertJsonPath('data.paid_off.0.name', 'Billån')
        ->assertJsonPath('data.total_left', kronor(0))->assertJsonPath('data.debt_free_month', null);
    debtCall($this->sam, 'DELETE', '/debts/'.$id.'/balances/'.$zero)->assertNoContent();
    debtCall($this->sam, 'GET', '/debts')->assertJsonPath('data.debts.0.name', 'Billån')->assertJsonPath('data.paid_off', []);

    expect(Audit::query()->count())->toBe($trail);
});

it('lists the debts and what they come to', function (): void {
    PersonalHome::debt($this->sam);
    PersonalHome::debt($this->sam, 'Kreditkort', DebtKind::Card, 1000000, plan: PersonalHome::plan(minor: 50000), percent: '18');
    debtCall($this->sam, 'POST', '/debts', loanBody(name: 'Soffan', kind: 'instalment', balance_minor: 300000, percent: '0', fee_minor: 500, amount_minor: 50500))->assertCreated();
    PersonalHome::debt($this->kim, 'Hemlig', balance: 7654321);

    $list = debtCall($this->sam, 'GET', '/debts')->assertOk()->json('data');

    expect(array_keys($list))->toBe(['debts', 'paid_off', 'total_left', 'total_this_month', 'debt_free_month', 'never', 'in_use'])
        ->and(array_map(fn (array $debt): array => [$debt['name'], $debt['left']['minor'], $debt['next_payment']['amount']['minor'], $debt['forecast']['payoff_month'], $debt['forecast']['interest']['minor'], $debt['without_purchases']], $list['debts']))->toBe([
            ['Privatlån', 2000000, 100000, '2028-10', 242696, false],
            ['Kreditkort', 1000000, 50000, '2028-11', 176702, true],
            ['Soffan', 300000, 50500, '2027-05', 0, false],
        ])
        ->and($list['debts'][0])->not->toHaveKeys(['balances', 'months'])
        ->and(array_slice($list, 1))->toBe(['paid_off' => [], 'total_left' => kronor(3300000), 'total_this_month' => kronor(200500), 'debt_free_month' => '2028-11', 'never' => [], 'in_use' => []]);

    // What was really paid this month counts, and is not left any more.
    $this->months->open($this->sam, PersonalHome::month('2026-12'));
    $this->months->setLine($this->sam->personalMonths()->sole()->lines()->where('name', 'Privatlån')->sole(), Money::of(300000, 'SEK'), null);
    debtCall($this->sam, 'GET', '/debts')->assertJsonPath('data.total_left', kronor(3300000 - 280000))->assertJsonPath('data.total_this_month', kronor(400500));
});

it('names the debts that are never paid off and the cards in use', function (): void {
    PersonalHome::debt($this->sam, plan: PersonalHome::plan(minor: 20000));
    PersonalHome::debt($this->sam, 'Soffan', DebtKind::Instalment, 300000, plan: PersonalHome::plan(minor: 50000), percent: '0');
    PersonalHome::debt($this->sam, 'Matkort', DebtKind::Card, 0, plan: PersonalHome::plan(minor: 0, way: PaymentWay::Full));
    PersonalHome::debt($this->sam, 'Bensinkort', DebtKind::Card, 1000000, plan: PersonalHome::plan(minor: 50000, purchases: 100000), percent: '18');
    $old = PersonalHome::debt($this->sam, 'Gammalt kort', DebtKind::Card, 0);
    $this->debts->end($old, PersonalHome::month('2027-01'));
    $list = fn (): array => debtCall($this->sam, 'GET', '/debts')->assertOk()->json('data');
    $names = fn (array $debts): array => array_column($debts, 'name');

    // The old card is used until it ends.
    expect($names($list()['debts']))->toBe(['Privatlån', 'Soffan', 'Matkort', 'Bensinkort', 'Gammalt kort'])
        ->and($list()['paid_off'])->toBe([])
        ->and(array_column($list()['debts'], 'is_over'))->toBe([false, false, false, false, false])
        ->and([$list()['never'], $list()['in_use'], $list()['debt_free_month']])->toBe([['Privatlån'], ['Matkort', 'Bensinkort'], null])
        ->and(array_column($list()['debts'], 'lowest_payment'))->toBe([kronor(20100), null, null, null, null])
        ->and($list()['debts'][0]['forecast'])->toMatchArray(['outcome' => 'never', 'payoff_month' => null, 'payments' => null, 'interest' => null])
        ->and($list()['debts'][3]['forecast'])->toMatchArray(['outcome' => 'grows', 'payoff_month' => null, 'settles_at' => null])
        ->and(array_column($list()['debts'], 'without_purchases'))->toBe([false, false, true, false, true]);

    // Paid with enough, the loan has an end, and the cards in use do not count.
    $this->debts->setPlan($this->sam->personalDebts()->where('name', 'Privatlån')->sole(), PersonalHome::plan(), replaceLater: false);
    $this->travelTo('2027-01-17 10:00:00');
    expect([$list()['never'], $list()['debt_free_month']])->toBe([[], '2028-10'])
        ->and($names($list()['paid_off']))->toBe(['Gammalt kort'])
        ->and(array_column($list()['paid_off'], 'is_over'))->toBe([true]);

    // The sofa is paid off in May.
    $this->travelTo('2027-05-17 10:00:00');
    expect($names($list()['debts']))->toContain('Soffan');
    $this->travelTo('2027-06-17 10:00:00');
    expect($names($list()['paid_off']))->toBe(['Soffan', 'Gammalt kort'])
        ->and($names($list()['debts']))->toBe(['Privatlån', 'Matkort', 'Bensinkort']);
});

it('keeps an ended card that owes something among the debts', function (): void {
    $card = PersonalHome::debt($this->sam, 'Kreditkort', DebtKind::Card, 1000000, plan: PersonalHome::plan(minor: 0, way: PaymentWay::Full));
    $line = $this->months->open($this->sam, PersonalHome::month('2026-12'))->lines()->sole();
    $this->debts->end($card, PersonalHome::month('2027-01'));
    $this->months->setLine($line, Money::of(600000, 'SEK'), null);
    $this->travelTo('2027-02-17 10:00:00');

    $list = debtCall($this->sam, 'GET', '/debts')->assertOk()->json('data');

    expect($list['paid_off'])->toBe([])
        ->and([$list['never'], $list['in_use'], $list['total_left']])->toBe([['Kreditkort'], [], kronor(400000)])
        ->and($list['debts'][0])->toMatchArray(['left' => kronor(400000), 'counted_from' => null, 'next_payment' => null, 'next_due' => null, 'ended_from' => '2027-01', 'is_over' => false, 'lowest_payment' => null]);
});

it('adds up debts in other currencies at the rate of today, or not at all', function (): void {
    Http::fake(['*' => Http::response(status: 500)]);
    PersonalHome::debt($this->sam);
    PersonalHome::debt($this->sam, 'Tomt kort', DebtKind::Card, 0, currency: 'EUR');
    debtCall($this->sam, 'GET', '/debts')->assertJsonPath('data.total_left', kronor(2000000))->assertJsonPath('data.total_this_month', kronor(100000));
    Http::assertNothingSent();

    PersonalHome::debt($this->sam, 'Studielån', DebtKind::Student, 100000, plan: PersonalHome::plan(minor: 10000), currency: 'EUR');
    debtCall($this->sam, 'GET', '/debts')->assertOk()
        ->assertJsonPath('data.total_left', null)->assertJsonPath('data.total_this_month', null)
        ->assertJsonPath('data.debts.2.left', ['minor' => 100000, 'currency' => 'EUR']);

    PersonalHome::euro('2026-12-17', '11.0');
    debtCall($this->sam, 'GET', '/debts')->assertJsonPath('data.total_left', kronor(3100000))->assertJsonPath('data.total_this_month', kronor(210000));
});

it('tries a payment without storing anything', function (): void {
    $debt = PersonalHome::debt($this->sam);
    $this->months->open($this->sam, PersonalHome::month('2026-12'));
    $token = $this->sam->createToken('t', ['read', 'personal'])->plainTextToken;
    $before = storedRows();
    $writes = [];
    DB::listen(function (QueryExecuted $query) use (&$writes): void {
        if (preg_match('/^(insert|update|delete)|for (no key )?update$/', $query->sql) === 1 && ! str_contains($query->sql, 'personal_access_tokens')) {
            $writes[] = $query->sql;
        }
    });

    $answer = $this->postJson('/api/v1/me/personal/debts/'.$debt->id.'/try', planBody(), ['Authorization' => 'Bearer '.$token])->assertOk()->json('data');

    expect($writes)->toBe([])
        ->and(storedRows())->toBe($before)
        ->and(array_keys($answer))->toBe(['counted_from', 'now', 'tried', 'months_earlier', 'interest_less', 'replaces', 'loans'])
        ->and($answer['now'])->toMatchArray(['outcome' => 'paid_off', 'payoff_month' => '2028-10', 'payments' => 23, 'interest' => kronor(242696)])
        ->and($answer['tried'])->toMatchArray(['outcome' => 'paid_off', 'payoff_month' => '2028-02', 'payments' => 15, 'interest' => kronor(157403)])
        ->and([$answer['counted_from'], $answer['months_earlier'], $answer['interest_less'], $answer['replaces']])->toBe(['2026-12', 8, kronor(85293), []])
        // For the curve: what is left after each month, both from the same one.
        ->and($answer['now']['months'])->toHaveCount(23)
        ->and($answer['now']['months'][0])->toBe(['month' => '2026-12', 'left' => kronor(1920000)])
        ->and($answer['tried']['months'][0])->toBe(['month' => '2026-12', 'left' => kronor(1870000)])
        ->and($answer['tried']['months'][14])->toBe(['month' => '2028-02', 'left' => kronor(0)]);

    // Less a month takes longer and costs more; too little is never enough.
    $slower = debtCall($this->sam, 'POST', '/debts/'.$debt->id.'/try', planBody(amount_minor: 80000))->assertOk()->json('data');
    expect($slower['months_earlier'])->toBeLessThan(0)->and($slower['interest_less']['minor'])->toBeLessThan(0);
    debtCall($this->sam, 'POST', '/debts/'.$debt->id.'/try', planBody(amount_minor: 20000))->assertOk()
        ->assertJsonPath('data.tried.outcome', 'never')->assertJsonPath('data.months_earlier', null)->assertJsonPath('data.interest_less', null)
        ->assertJsonCount(600, 'data.tried.months');
});

it('compares a card in use by what is owed after a year', function (): void {
    $card = PersonalHome::debt($this->sam, 'Kreditkort', DebtKind::Card, 1000000, plan: PersonalHome::plan(minor: 50000, purchases: 30000), percent: '18');

    debtCall($this->sam, 'POST', '/debts/'.$card->id.'/try', planBody(amount_minor: 100000, purchases_minor: 30000))->assertOk()
        ->assertJsonPath('data.now.after_12_months', ['owed' => kronor(925014), 'interest' => kronor(165014)])
        ->assertJsonPath('data.tried.after_12_months', ['owed' => kronor(263170), 'interest' => kronor(103170)])
        ->assertJsonPath('data.now.in_use', true)->assertJsonPath('data.tried.in_use', true)
        ->assertJsonPath('data.months_earlier', null)->assertJsonPath('data.interest_less', null);
});

it('gives no difference when a card is in use with one of the two', function (array $now, array $tried, array $inUse): void {
    $card = PersonalHome::debt($this->sam, 'Kreditkort', DebtKind::Card, 1000000, plan: PersonalHome::plan(...$now), percent: '18');

    // Both are paid off some time, so there are two last months and two sums of interest, but one of them is no last payment.
    $answer = debtCall($this->sam, 'POST', '/debts/'.$card->id.'/try', planBody(...$tried))->assertOk()->json('data');

    expect([$answer['now']['outcome'], $answer['tried']['outcome']])->toBe(['paid_off', 'paid_off'])
        ->and([$answer['now']['in_use'], $answer['tried']['in_use']])->toBe($inUse)
        ->and([$answer['months_earlier'], $answer['interest_less']])->toBe([null, null]);
})->with([
    'paid in full now' => [['minor' => 0, 'way' => PaymentWay::Full], ['amount_minor' => 50000, 'purchases_minor' => 0], [true, false]],
    'paid in full when tried' => [['minor' => 50000], ['way' => 'full', 'purchases_minor' => 0], [false, true]],
]);

it('gets the forecast that the trial showed', function (DebtKind $kind, array $body): void {
    $debt = PersonalHome::debt($this->sam, kind: $kind);
    $this->debts->setPlan($debt, PersonalHome::plan('2027-06', 300000), replaceLater: false);
    $this->debts->setPlan($debt, PersonalHome::plan('2027-09', 10000), replaceLater: false);
    $this->debts->setRate($debt, new DebtRate(PersonalHome::month('2027-04'), '24', 2500));

    $line = $this->months->open($this->sam, PersonalHome::month('2026-12'))->lines()->sole();
    $this->months->setLine($line, Money::of(250000, 'SEK'), null);
    $body = planBody(...['from' => '2027-01', 'due_from' => '2027-01', ...$body]);
    $months = fn (array $rows): array => array_map(fn (array $row): array => ['month' => $row['month'], 'left' => $row['left']], $rows);

    $try = debtCall($this->sam, 'POST', '/debts/'.$debt->id.'/try', $body)->assertOk()->assertJsonPath('data.replaces', ['2027-06', '2027-09'])->assertJsonPath('data.counted_from', '2027-01')->json('data');
    $read = fn (): array => debtCall($this->sam, 'GET', '/debts/'.$debt->id.'?from=2027-01')->assertOk()->json('data');
    $before = $read();
    debtCall($this->sam, 'POST', '/debts/'.$debt->id.'/plans', [...$body, 'replace_later' => true])->assertCreated();
    $used = $read();

    // December is already paid, so both are counted from January.
    expect([...$before['forecast'], 'in_use' => $before['in_use'], 'months' => $months($before['months'])])->toBe($try['now'])
        ->and([...$used['forecast'], 'in_use' => $used['in_use'], 'months' => $months($used['months'])])->toBe($try['tried'])
        ->and($try['tried'])->not->toBe($try['now'])
        ->and(array_column($used['plans'], 'from'))->toBe(['2026-12', $body['from']])
        ->and(array_column($used['rates'], 'from'))->toBe(['2026-12', '2027-04']);
})->with([
    'the same amount' => [DebtKind::Loan, []],
    'straight amortisation' => [DebtKind::Loan, ['way' => 'straight']],
    'every quarter' => [DebtKind::Student, ['interval' => 'quarter', 'amount_minor' => 450000, 'due_from' => '2027-02']],
    'the whole bill' => [DebtKind::Card, ['way' => 'full', 'amount_minor' => 12300, 'purchases_minor' => 100000]],
    'the lowest amount' => [DebtKind::Card, ['way' => 'lowest', 'amount_minor' => 20000, 'lowest_percent' => '3.5', 'purchases_minor' => 0]],
    'from a later month' => [DebtKind::Loan, ['from' => '2027-03', 'due_from' => '2027-04']],
]);

it('refuses to try what cannot be used, with the same words', function (Closure $prepare, array $body): void {
    $debt = PersonalHome::debt($this->sam, kind: DebtKind::Card, balance: 100000, plan: PersonalHome::plan());
    $prepare($this->months->open($this->sam, PersonalHome::month('2026-12')), $debt);
    $body = planBody(...['purchases_minor' => 0, ...$body]);

    $tried = debtCall($this->sam, 'POST', '/debts/'.$debt->id.'/try', $body)->assertUnprocessable();
    $used = debtCall($this->sam, 'POST', '/debts/'.$debt->id.'/plans', [...$body, 'replace_later' => true])->assertUnprocessable();

    // A month before the debt is said beside its field too.
    expect(array_diff(array_keys($tried->json()), ['message', 'errors']))->toBe([])
        ->and($tried->getContent())->toBe($used->getContent());
})->with([
    'before the debt' => [fn (): null => null, ['from' => '2026-11']],
    'a way that is not for a card' => [fn (): null => null, ['way' => 'straight']],
    'every quarter for a card' => [fn (): null => null, ['interval' => 'quarter']],
    'due before it starts' => [fn (): null => null, ['due_from' => '2026-11']],
    'a month already paid' => [fn ($month) => test()->months->setLine($month->lines()->sole(), Money::of(1, 'SEK'), null), []],
    'a closed month' => [fn ($month) => test()->months->close($month, true), []],
    'an ended card left owing' => [fn ($month, PersonalDebt $debt) => test()->debts->end($debt, PersonalHome::month('2027-02')), ['amount_minor' => 100]],
]);

it('refuses a second balance for a closed month', function (): void {
    $debt = PersonalHome::debt($this->sam);
    $this->months->close($this->months->open($this->sam, PersonalHome::month('2026-12')), true);

    debtCall($this->sam, 'POST', '/debts/'.$debt->id.'/balances', ['month' => '2026-12', 'balance_minor' => 1])->assertUnprocessable()
        ->assertExactJson(['message' => 'The debt has a line that month which is closed or already paid. Choose a later month, or reopen the month.']);

    expect($debt->balances()->sole()->balance_minor)->toBe(2000000);
});

it('answers 404 for the debt of someone else', function (string $method, string $path, array $body): void {
    $entries = function (User $user): array {
        $debt = PersonalHome::debt($user, 'Hemlig', balance: 7654321);

        return [
            'debt' => $debt->id,
            'balance' => $this->debts->setBalance($debt, PersonalHome::month('2027-01'), Money::of(8765432, 'SEK'))->id,
            'rate' => $this->debts->setRate($debt, new DebtRate(PersonalHome::month('2027-01'), '6', 0))->id,
            'plan' => $this->debts->setPlan($debt, PersonalHome::plan('2027-01'), replaceLater: false)->id,
        ];
    };
    $theirs = $entries($this->sam);
    $own = $entries($this->kim);
    $other = PersonalHome::debt($this->kim, 'Soffan');
    $payment = PersonalHome::payment($this->sam, 'Hemlig', 7654321);
    $this->months->open($this->kim, PersonalHome::month('2026-12'));
    // Someone else of the household shares all of it, which is no way to Sam's.
    PersonalHome::debt($this->home->robin);
    PersonalShares::set($this->home->robin, $this->kim, ShareLevel::All, true);
    // And Sam shares all of it, but not with Kim.
    PersonalShares::set($this->sam, $this->home->robin, ShareLevel::All, true);
    $body = match (true) {
        isset($body['{plan}']) => planBody(),
        isset($body['{loan}']) => loanBody(replaces_payment_id: '{id}'),
        default => $body,
    };
    $before = storedRows();

    $ask = function (string $id) use ($method, $path, $body, $own, $other): TestResponse {
        $values = ['{own}' => $own['debt'], '{other}' => $other->id, '{sam}' => (string) $this->sam->id, '{robin}' => (string) $this->home->robin->id];

        return debtCall($this->kim, $method, strtr($path, [...$values, '{id}' => $id]), array_map(fn (mixed $value): mixed => $value === '{id}' ? $id : $value, $body));
    };
    $id = match (true) {
        in_array('{id}', $body, true) => isset($body['debt_id']) ? $theirs['debt'] : $payment->id,
        str_contains($path, '{other}/') => $own[Str::between($path, '{other}/', 's/{id}')],
        str_contains($path, '{own}/') => $theirs[Str::between($path, '{own}/', 's/{id}')],
        default => $theirs['debt'],
    };

    $answer = $ask($id)->assertNotFound()->assertExactJson(['message' => 'Not found.']);
    $nobodys = $ask((string) Str::uuid7())->assertNotFound();

    expect($answer->getContent())->toBe($nobodys->getContent())
        ->and(storedRows())->toBe($before);
})->with([
    'debt, shown' => ['GET', '/debts/{id}', []],
    'debt, changed' => ['PATCH', '/debts/{id}', ['name' => 'Annat']],
    'debt, deleted' => ['DELETE', '/debts/{id}', []],
    'debt, tried' => ['POST', '/debts/{id}/try', ['{plan}' => true]],
    'debt, a new balance' => ['POST', '/debts/{id}/balances', ['month' => '2026-12', 'balance_minor' => 1]],
    'debt, a new rate' => ['POST', '/debts/{id}/rates', ['from' => '2026-12', 'percent' => '1', 'fee_minor' => 0]],
    'debt, a new plan' => ['POST', '/debts/{id}/plans', ['{plan}' => true]],
    'debt, what was paid' => ['PUT', '/months/2026-12/debts/{id}/paid', ['amount_minor' => 1]],
    'debt, an extra payment' => ['POST', '/months/2026-12/debt-payments', ['debt_id' => '{id}', 'amount_minor' => 1]],
    'balance' => ['DELETE', '/debts/{own}/balances/{id}', []],
    'rate' => ['DELETE', '/debts/{own}/rates/{id}', []],
    'plan' => ['DELETE', '/debts/{own}/plans/{id}', []],
    'own balance, under another debt' => ['DELETE', '/debts/{other}/balances/{id}', []],
    'own rate, under another debt' => ['DELETE', '/debts/{other}/rates/{id}', []],
    'own plan, under another debt' => ['DELETE', '/debts/{other}/plans/{id}', []],
    'shared debts' => ['GET', '/shared/{sam}/debts', []],
    'shared debt' => ['GET', '/shared/{sam}/debts/{id}', []],
    'shared debt, under someone who shares' => ['GET', '/shared/{robin}/debts/{id}', []],
    'payment to replace' => ['POST', '/debts', ['{loan}' => true, 'replaces_payment_id' => '{id}']],
]);

it('answers 404 for an id that is none', function (string $id): void {
    $debt = PersonalHome::debt($this->sam);
    PersonalShares::set($this->sam, $this->kim, ShareLevel::All, true);

    foreach ([['GET', '/debts/'], ['PATCH', '/debts/'], ['DELETE', '/debts/'.$debt->id.'/balances/'], ['DELETE', '/debts/'.$debt->id.'/rates/'], ['DELETE', '/debts/'.$debt->id.'/plans/']] as [$method, $path]) {
        debtCall($this->sam, $method, $path.$id)->assertNotFound()->assertExactJson(['message' => 'Not found.']);
    }

    debtCall($this->kim, 'GET', '/shared/'.$this->sam->id.'/debts/'.$id)->assertNotFound()->assertExactJson(['message' => 'Not found.']);
})->with(['a number' => '1', 'a word' => 'loan', 'a line break' => '01942f1e-7c1b-7000-8000-000000000000%0A']);

it('shows a picked debt without what is owed', function (): void {
    $picked = fn (): array => debtCall($this->kim, 'GET', '/shared/'.$this->sam->id.'/payments')->assertOk()->json('data');
    PersonalShares::set($this->sam, $this->kim, ShareLevel::Picked);
    $gym = PersonalHome::payment($this->sam, 'Gym', 30000, comment: 'Ett år i taget');
    $loan = PersonalHome::debt($this->sam, comment: 'Hos banken');
    $course = PersonalHome::payment($this->sam, 'Kurs', 50000, '2027-02', PaymentInterval::Quarter, comment: 'Kvällar');
    $student = PersonalHome::debt($this->sam, 'Studielån', DebtKind::Student, 7654321, plan: PersonalHome::plan(minor: 300000, interval: PaymentInterval::Quarter, dueFrom: '2027-02'), comment: 'Termin');
    $income = PersonalHome::payment($this->sam, 'Hyresgäst', 387653, direction: PaymentDirection::In);
    PersonalHome::debt($this->sam, 'Kreditkort', DebtKind::Card, 8765432);

    foreach ([$gym, $course] as $payment) {
        debtCall($this->sam, 'PATCH', '/payments/'.$payment->id, ['shared' => true])->assertOk();
    }

    $without = $picked();
    expect(array_column($without['payments'], 'name'))->toBe(['Gym', 'Kurs']);

    foreach ([$loan, $student] as $debt) {
        debtCall($this->sam, 'PATCH', '/debts/'.$debt->id, ['shared' => true])->assertOk();
    }

    $seen = $picked();

    // In the order they were made, whichever they are, and of the same shape to the last field.
    expect(array_keys($seen))->toBe(['payments', 'sum'])
        ->and(array_column($seen['payments'], 'name'))->toBe(['Gym', 'Privatlån', 'Kurs', 'Studielån'])
        ->and($seen['payments'][1])->toBe(['name' => 'Privatlån', 'amount' => kronor(100000), 'interval' => 'month', 'next_month' => '2026-12', 'last_payment' => null, 'comment' => 'Hos banken'])
        ->and($seen['payments'][3])->toBe(['name' => 'Studielån', 'amount' => kronor(300000), 'interval' => 'quarter', 'next_month' => '2027-02', 'last_payment' => null, 'comment' => 'Termin'])
        ->and(shapeOf($seen['payments'][1]))->toBe(shapeOf($seen['payments'][0]))
        ->and(shapeOf($seen['payments'][3]))->toBe(shapeOf($seen['payments'][2]))
        ->and($seen['sum'])->toBe(kronor(30000 + 100000));

    // What was really paid does not show, nor that the next month is the first unpaid one.
    $line = $this->months->open($this->sam, PersonalHome::month('2026-12'))->lines()->where('name', 'Privatlån')->sole();
    $this->months->setLine($line, Money::of(123400, 'SEK'), 'Extra');
    expect($picked())->toBe($seen);

    // The other two routes about debts are for the whole page.
    debtCall($this->kim, 'GET', '/shared/'.$this->sam->id.'/debts')->assertNotFound();
    debtCall($this->kim, 'GET', '/shared/'.$this->sam->id.'/debts/'.$loan->id)->assertNotFound();

    // Paid off, it is gone from the list.
    $this->debts->setBalance($loan, PersonalHome::month('2026-12'), Money::zero('SEK'));
    expect(array_column($picked()['payments'], 'name'))->toBe(['Gym', 'Kurs', 'Studielån'])
        ->and($income->exists)->toBeTrue();
});

it('gives the sum of picked payments no figure when the rate of a debt is missing', function (): void {
    Http::fake(['*' => Http::response(status: 500)]);
    PersonalShares::set($this->sam, $this->kim, ShareLevel::Picked);
    $debt = PersonalHome::debt($this->sam, currency: 'EUR');
    $this->debts->change($debt, ['shared' => true]);
    debtCall($this->kim, 'GET', '/shared/'.$this->sam->id.'/payments')->assertOk()->assertJsonPath('data.sum', null);

    PersonalHome::euro('2026-12-01', '11.0');
    debtCall($this->kim, 'GET', '/shared/'.$this->sam->id.'/payments')->assertJsonPath('data.sum', kronor(1100000));
});

it('shows the debts of a whole page as the owner sees them', function (): void {
    $debt = PersonalHome::debt($this->sam, comment: 'Hos banken');
    PersonalHome::debt($this->sam, 'Kreditkort', DebtKind::Card, 1000000);
    PersonalHome::debt($this->sam, 'Soffan', DebtKind::Instalment, 0);
    $this->months->open($this->sam, PersonalHome::month('2026-12'));
    PersonalShares::set($this->sam, $this->kim, ShareLevel::All, true);
    expect($debt->fresh()?->shared)->toBeFalse();

    foreach (['/months/2026-12', '/coming'] as $path) {
        // Without what is told differently to a contributor (SharedExpensesTest).
        [$own, $shared] = array_map(PersonalHome::figures(...), [debtCall($this->sam, 'GET', $path), debtCall($this->kim, 'GET', '/shared/'.$this->sam->id.$path)]);
        expect($shared)->toBe($own)->not->toBeEmpty();
    }

    foreach (['/debts', '/debts/'.$debt->id, '/debts/'.$debt->id.'?from=2027-03'] as $path) {
        // All but whether others see it, which would tell what the owner shares with them, what moved into it and what can be entered as paid.
        $own = preg_replace('/"payable":\[.*?\],(?="category_id")/', '', str_replace(['"shared":false,', '"moves":[],'], '', (string) debtCall($this->sam, 'GET', $path)->assertOk()->getContent()));

        expect(debtCall($this->kim, 'GET', '/shared/'.$this->sam->id.$path)->assertOk()->getContent())->toBe($own);
    }

    debtCall($this->kim, 'GET', '/shared/'.$this->sam->id.'/months/2026-12')->assertJsonPath('data.lines.0.debt_id', $debt->id)->assertJsonPath('data.lines.0.debt_left', kronor(1920000));
    debtCall($this->kim, 'POST', '/shared/'.$this->sam->id.'/debts/'.$debt->id.'/try', planBody())->assertNotFound();
});

it('stops showing debts when the share is lowered', function (?ShareLevel $level): void {
    $debt = PersonalHome::debt($this->sam);
    PersonalShares::set($this->sam, $this->kim, ShareLevel::All, true);
    $paths = ['/debts', '/debts/'.$debt->id];

    foreach ($paths as $path) {
        debtCall($this->kim, 'GET', '/shared/'.$this->sam->id.$path)->assertOk();
    }

    PersonalShares::set($this->sam, $this->kim, $level);

    foreach ($paths as $path) {
        debtCall($this->kim, 'GET', '/shared/'.$this->sam->id.$path)->assertNotFound()->assertExactJson(['message' => 'Not found.']);
    }
})->with(['to picked payments' => ShareLevel::Picked, 'to nothing' => null]);

it('changes nothing on a debt that is only shared', function (): void {
    $debt = PersonalHome::debt($this->sam);
    $line = $this->months->open($this->sam, PersonalHome::month('2026-12'))->lines()->sole();
    $this->months->open($this->kim, PersonalHome::month('2026-12'));
    PersonalShares::set($this->sam, $this->kim, ShareLevel::All, true);
    $before = storedRows();

    foreach ([
        ['PATCH', '/debts/'.$debt->id, ['name' => 'Annat']],
        ['DELETE', '/debts/'.$debt->id, []],
        ['POST', '/debts/'.$debt->id.'/try', planBody()],
        ['POST', '/debts/'.$debt->id.'/balances', ['month' => '2026-12', 'balance_minor' => 1]],
        ['DELETE', '/debts/'.$debt->id.'/balances/'.$debt->balances()->sole()->id, []],
        ['POST', '/debts/'.$debt->id.'/rates', ['from' => '2026-12', 'percent' => '1', 'fee_minor' => 0]],
        ['DELETE', '/debts/'.$debt->id.'/rates/'.$debt->rates()->sole()->id, []],
        ['POST', '/debts/'.$debt->id.'/plans', planBody()],
        ['DELETE', '/debts/'.$debt->id.'/plans/'.$debt->plans()->sole()->id, []],
        ['POST', '/months/2026-12/debt-payments', ['debt_id' => $debt->id, 'amount_minor' => 1]],
        ['PUT', '/months/2026-12/debts/'.$debt->id.'/paid', ['amount_minor' => 1]],
        ['PATCH', '/months/2026-12/lines/'.$line->id, ['note' => 'x']],
    ] as [$method, $path, $body]) {
        debtCall($this->kim, $method, $path, $body)->assertNotFound();
    }

    expect(storedRows())->toBe($before);
});

it('needs the personal ability on every debt route', function (string $method, string $path, string $ability): void {
    $debt = PersonalHome::debt($this->sam);
    $path = '/api/v1/me/personal'.strtr($path, ['{debt}' => $debt->id, '{id}' => (string) Str::uuid7()]);
    $ask = function (array $abilities) use ($method, $path): TestResponse {
        resolve('auth')->forgetGuards();

        return $this->json($method, $path, [], ['Authorization' => 'Bearer '.$this->sam->createToken('t', $abilities)->plainTextToken]);
    };
    $lacks = fn (string $ability): array => ['message' => 'This token does not have the "'.$ability.'" ability.'];

    $ask(['read', 'create', 'update', 'delete'])->assertForbidden()->assertExactJson($lacks('personal'));
    $ask(['*'])->assertForbidden();
    $ask(array_values(array_diff(['read', 'create', 'update', 'delete', 'personal'], [$ability])))->assertForbidden()->assertExactJson($lacks($ability));
    expect($ask([$ability, 'personal'])->getStatusCode())->not->toBe(403);
})->with([
    ['GET', '/debts', 'read'],
    ['POST', '/debts', 'create'],
    ['GET', '/debts/{debt}', 'read'],
    ['PATCH', '/debts/{debt}', 'update'],
    ['DELETE', '/debts/{debt}', 'delete'],
    ['POST', '/debts/{debt}/try', 'read'],
    ['POST', '/debts/{debt}/balances', 'create'],
    ['DELETE', '/debts/{debt}/balances/{id}', 'delete'],
    ['POST', '/debts/{debt}/rates', 'create'],
    ['DELETE', '/debts/{debt}/rates/{id}', 'delete'],
    ['POST', '/debts/{debt}/plans', 'create'],
    ['DELETE', '/debts/{debt}/plans/{id}', 'delete'],
    ['POST', '/months/2026-12/debt-payments', 'create'],
    ['GET', '/shared/1/debts', 'read'],
    ['GET', '/shared/1/debts/{id}', 'read'],
]);

it('lists at most 600 months and tells where the rest starts', function (): void {
    // 1 more than the interest a month: 201 kronor lasts for longer than 50 years.
    $debt = PersonalHome::debt($this->sam, plan: PersonalHome::plan(minor: 20001));
    $first = debtCall($this->sam, 'GET', '/debts/'.$debt->id)->assertOk()->json('data');
    $second = debtCall($this->sam, 'GET', '/debts/'.$debt->id.'?from='.$first['next_from'])->assertOk()->json('data');

    expect($first['months'])->toHaveCount(DebtProjector::MAX_MONTHS / 2)
        ->and($first['next_from'])->toBe('2076-12')
        ->and($second['months'][0])->toMatchArray(['month' => '2076-12', 'owed' => $first['months'][599]['left']])
        // The figures are of all of it, whichever months are listed.
        ->and($second['forecast'])->toBe($first['forecast']);

    debtCall($this->sam, 'GET', '/debts/'.$debt->id.'?from=2026')->assertUnprocessable()->assertJsonValidationErrors(['from']);
});

it('adds an extra payment in a month without a line', function (): void {
    $debt = PersonalHome::debt($this->sam, plan: PersonalHome::plan(minor: 300000, interval: PaymentInterval::Quarter, dueFrom: '2027-02'));
    $body = ['debt_id' => $debt->id, 'amount_minor' => 200000, 'note' => 'Skatteåterbäring'];
    debtCall($this->sam, 'POST', '/months/2026-12/debt-payments', $body)->assertNotFound();
    $this->months->open($this->sam, PersonalHome::month('2026-12'));

    $line = debtCall($this->sam, 'POST', '/months/2026-12/debt-payments', $body)->assertCreated()->json('data');
    expect($line)->toMatchArray(['debt_id' => $debt->id, 'payment_id' => null, 'planned' => kronor(0), 'actual' => kronor(200000), 'due' => false, 'counts' => true, 'note' => 'Skatteåterbäring', 'debt_left' => kronor(1800000)]);

    debtCall($this->sam, 'POST', '/months/2026-12/debt-payments', $body)->assertUnprocessable()->assertExactJson(['message' => 'The debt already has a line that month. Enter what was really paid on it.']);
    debtCall($this->sam, 'DELETE', '/months/2026-12/lines/'.$line['id'])->assertNoContent();
    $this->months->close($this->sam->personalMonths()->sole(), true);
    debtCall($this->sam, 'POST', '/months/2026-12/debt-payments', $body)->assertConflict();
});

it('replaces a payment by a debt', function (): void {
    $payment = PersonalHome::payment($this->sam, 'Lån', 100000);

    debtCall($this->sam, 'POST', '/debts', loanBody(replaces_payment_id: $payment->id))->assertCreated();

    expect($payment->fresh()?->last_month?->toDateString())->toBe('2026-11-01');
    debtCall($this->sam, 'GET', '/months/2026-12')->assertJsonCount(1, 'data.lines');
    // Another currency cannot be replaced.
    debtCall($this->sam, 'POST', '/debts', loanBody(currency: 'EUR', replaces_payment_id: PersonalHome::payment($this->sam, 'Annat', 1)->id))->assertUnprocessable();

    expect(PersonalDebt::query()->count())->toBe(1);
});

it('asks for the bill of a card, names it in the months to come, and ends it', function (): void {
    $id = debtCall($this->sam, 'POST', '/debts', loanBody(name: 'Kreditkort', kind: 'card', balance_minor: 0, month: '2026-11', way: 'full', due_from: '2026-11', purchases_minor: 0, amount_minor: null))->assertCreated()
        ->assertJsonPath('data.in_use', true)->assertJsonPath('data.without_purchases', true)->assertJsonPath('data.next_due', '2026-12')->json('data.id');

    debtCall($this->sam, 'GET', '/months/2026-12')->assertJsonPath('data.lines.0.asks_for_bill', true)->assertJsonPath('data.cards_without_purchases', []);
    debtCall($this->sam, 'GET', '/coming')->assertJsonPath('data.0.cards_without_purchases', ['Kreditkort']);

    debtCall($this->sam, 'PATCH', '/debts/'.$id, ['ended_from' => '2026-12'])->assertOk()->assertJsonPath('data.ended_from', '2026-12')->assertJsonPath('data.in_use', false)->assertJsonPath('data.without_purchases', false);
    debtCall($this->sam, 'GET', '/debts')->assertJsonPath('data.debts', [])->assertJsonPath('data.paid_off.0.id', $id);
    debtCall($this->sam, 'PATCH', '/debts/'.$id, ['name' => 'Kort'])->assertOk()->assertJsonPath('data.ended_from', '2026-12');
    debtCall($this->sam, 'PATCH', '/debts/'.$id, ['ended_from' => null])->assertOk()->assertJsonPath('data.ended_from', null)->assertJsonPath('data.in_use', true);
    debtCall($this->sam, 'PATCH', '/debts/'.$id, ['shared' => true])->assertUnprocessable()->assertExactJson(['message' => 'A card cannot be shown to others: what is paid often tells what is owed.']);
});

it('refuses what is not valid with a text, and never repeats it', function (string $method, string $path, array $body, string $field): void {
    $debt = PersonalHome::debt($this->sam);
    $card = PersonalHome::debt($this->sam, 'Kreditkort', DebtKind::Card);
    $this->months->open($this->sam, PersonalHome::month('2026-12'));
    $before = storedRows();

    $response = debtCall($this->sam, $method, strtr($path, ['{debt}' => $debt->id, '{card}' => $card->id]), $body)->assertUnprocessable()->assertJsonValidationErrors([$field]);

    expect(array_keys($response->json('errors')))->toBe([$field])
        ->and($response->getContent())->not->toContain('Hemlig')
        ->not->toContain('7654321')
        ->and(storedRows())->toBe($before);
})->with(function (): Generator {
    $long = 'Hemlig'.str_repeat('å', 495);
    $amounts = ['missing' => null, 'below zero' => -7654321, 'too large' => 1_000_000_000_001, 'a decimal' => 7654321.5, 'text' => 'Hemlig'];
    $months = ['missing' => null, 'a day' => '2026-12-01', 'no month' => '2026-13', 'after 2100' => '2101-01', 'a list' => ['2026-12']];
    $percents = ['a number' => 12.5, 'above 100' => '100.1', 'below zero' => '-1', 'a comma' => '12,5', 'text' => 'Hemlig', 'five decimals' => '1.23456'];
    $rate = ['from' => '2026-12', 'percent' => '1', 'fee_minor' => 0];

    foreach ($amounts as $case => $amount) {
        yield 'first balance '.$case => ['POST', '/debts', loanBody(balance_minor: $amount), 'balance_minor'];
        yield 'balance '.$case => ['POST', '/debts/{debt}/balances', ['month' => '2026-12', 'balance_minor' => $amount], 'balance_minor'];
        yield 'fee '.$case => ['POST', '/debts/{debt}/rates', [...$rate, 'fee_minor' => $amount], 'fee_minor'];
        yield 'first payment '.$case => ['POST', '/debts', loanBody(amount_minor: $amount), 'amount_minor'];
        yield 'plan amount '.$case => ['POST', '/debts/{debt}/plans', planBody(amount_minor: $amount), 'amount_minor'];
        yield 'tried amount '.$case => ['POST', '/debts/{debt}/try', planBody(amount_minor: $amount), 'amount_minor'];
        yield 'extra payment '.$case => ['POST', '/months/2026-12/debt-payments', ['debt_id' => '01942f1e-7c1b-7000-8000-000000000000', 'amount_minor' => $amount], 'amount_minor'];
        yield 'first purchases '.$case => ['POST', '/debts', loanBody(kind: 'card', purchases_minor: $amount), 'purchases_minor'];
        yield 'purchases '.$case => ['POST', '/debts/{card}/plans', planBody(purchases_minor: $amount), 'purchases_minor'];
        yield 'tried purchases '.$case => ['POST', '/debts/{card}/try', planBody(purchases_minor: $amount), 'purchases_minor'];
    }

    foreach ($months as $case => $month) {
        yield 'first month '.$case => ['POST', '/debts', loanBody(month: $month), 'month'];
        yield 'first due month '.$case => ['POST', '/debts', loanBody(due_from: $month), 'due_from'];
        yield 'balance month '.$case => ['POST', '/debts/{debt}/balances', ['month' => $month, 'balance_minor' => 1], 'month'];
        yield 'rate from '.$case => ['POST', '/debts/{debt}/rates', [...$rate, 'from' => $month], 'from'];
        yield 'plan from '.$case => ['POST', '/debts/{debt}/plans', planBody(from: $month), 'from'];
        yield 'tried from '.$case => ['POST', '/debts/{debt}/try', planBody(from: $month), 'from'];

        if ($month !== null) {
            yield 'ended '.$case => ['PATCH', '/debts/{card}', ['ended_from' => $month], 'ended_from'];
        }
    }

    foreach ([...$percents, 'missing' => null] as $case => $percent) {
        yield 'first percent '.$case => ['POST', '/debts', loanBody(percent: $percent), 'percent'];
        yield 'percent '.$case => ['POST', '/debts/{debt}/rates', [...$rate, 'percent' => $percent], 'percent'];
        yield 'lowest percent '.$case => ['POST', '/debts/{card}/plans', planBody(way: 'lowest', lowest_percent: $percent, purchases_minor: 0), 'lowest_percent'];
        yield 'tried lowest percent '.$case => ['POST', '/debts/{card}/try', planBody(way: 'lowest', lowest_percent: $percent, purchases_minor: 0), 'lowest_percent'];
    }

    yield 'three decimals of a bill' => ['POST', '/debts/{card}/plans', planBody(way: 'lowest', lowest_percent: '1.234', purchases_minor: 0), 'lowest_percent'];
    yield 'a percent that is not used' => ['POST', '/debts/{debt}/plans', planBody(lowest_percent: '3'), 'lowest_percent'];

    foreach (['missing' => null, 'unknown' => 'XYZ', 'small letters' => 'sek', 'a list' => ['SEK']] as $case => $currency) {
        yield 'currency '.$case => ['POST', '/debts', loanBody(currency: $currency), 'currency'];
    }

    foreach (['missing' => null, 'too long' => $long, 'a list' => ['Hemlig']] as $case => $name) {
        yield 'name '.$case => ['POST', '/debts', loanBody(name: $name), 'name'];
        yield 'new name '.$case => ['PATCH', '/debts/{debt}', ['name' => $name], 'name'];
    }

    yield 'kind' => ['POST', '/debts', loanBody(kind: 'Hemlig'), 'kind'];
    yield 'way' => ['POST', '/debts/{debt}/plans', planBody(way: 'Hemlig'), 'way'];
    // Collected loans have a request of their own, and their way of paying is for no other debt.
    yield 'kind of collected loans' => ['POST', '/debts', loanBody(kind: 'collected'), 'kind'];
    yield 'first way of collected loans' => ['POST', '/debts', loanBody(way: 'minimum'), 'way'];
    yield 'way of collected loans' => ['POST', '/debts/{debt}/plans', planBody(way: 'minimum'), 'way'];
    yield 'tried way of collected loans' => ['POST', '/debts/{debt}/try', planBody(way: 'minimum'), 'way'];
    yield 'interval' => ['POST', '/debts', loanBody(interval: 'year'), 'interval'];
    yield 'plan interval' => ['POST', '/debts/{debt}/plans', planBody(interval: 'once'), 'interval'];
    yield 'comment' => ['POST', '/debts', loanBody(comment: $long), 'comment'];
    yield 'new comment' => ['PATCH', '/debts/{debt}', ['comment' => $long], 'comment'];
    yield 'shared' => ['PATCH', '/debts/{debt}', ['shared' => null], 'shared'];
    yield 'replace later' => ['POST', '/debts/{debt}/plans', planBody(replace_later: 'Hemlig'), 'replace_later'];
    yield 'payment to replace' => ['POST', '/debts', loanBody(replaces_payment_id: 'Hemlig'), 'replaces_payment_id'];
    yield 'debt of an extra payment' => ['POST', '/months/2026-12/debt-payments', ['debt_id' => 'Hemlig', 'amount_minor' => 1], 'debt_id'];
    yield 'note of an extra payment' => ['POST', '/months/2026-12/debt-payments', ['debt_id' => '01942f1e-7c1b-7000-8000-000000000000', 'amount_minor' => 1, 'note' => $long], 'note'];
});

it('says beside the month why something cannot be entered in it, in words that fit the debt', function (string $debt, string $path, array $body, string $field, string $message): void {
    $debts = [
        'loan' => PersonalHome::debt($this->sam),
        'card' => PersonalHome::debt($this->sam, 'Kreditkort', DebtKind::Card, 0),
    ];
    $this->debts->end($debts['card'], PersonalHome::month('2027-02'));

    debtCall($this->sam, 'POST', '/debts/'.$debts[$debt]->id.$path, $body)->assertUnprocessable()->assertExactJson(['message' => $message, 'errors' => [$field => [$message]]]);
})->with([
    'a balance before a loan' => ['loan', '/balances', ['month' => '2026-11', 'balance_minor' => 100], 'month', 'The debt is entered from a later month. Choose its first month or a later one.'],
    'a balance before a card' => ['card', '/balances', ['month' => '2026-11', 'balance_minor' => 100], 'month', 'The card is entered from a later month. Choose its first month or a later one.'],
    'a balance once a card has ended' => ['card', '/balances', ['month' => '2027-02', 'balance_minor' => 100], 'month', 'The card is ended by then. Choose an earlier month, or take the card up again first.'],
    'interest before a loan' => ['loan', '/rates', ['from' => '2026-11', 'percent' => '1', 'fee_minor' => 0], 'from', 'The debt is entered from a later month. Choose its first month or a later one.'],
    'a payment before a loan' => ['loan', '/plans', fn (): array => planBody(from: '2026-11'), 'from', 'The debt is entered from a later month. Choose its first month or a later one.'],
]);

it('replaces later plans only when asked', function (): void {
    $debt = PersonalHome::debt($this->sam);
    $this->debts->setPlan($debt, PersonalHome::plan('2027-06', 300000), replaceLater: false);

    debtCall($this->sam, 'POST', '/debts/'.$debt->id.'/plans', planBody())->assertOk()->assertJsonCount(2, 'data.plans');
    debtCall($this->sam, 'POST', '/debts/'.$debt->id.'/plans', planBody(replace_later: true))->assertOk()->assertJsonCount(1, 'data.plans');
});

it('leaves no trace of a debt in the log when it cannot be stored or shown', function (string $table, string $column, string $method, string $path): void {
    $debt = PersonalHome::debt($this->sam, 'Hemlig skuld', balance: 7654321, comment: 'Hemlig text');
    // It fails in the database, for a reason nobody foresaw, and when read only after the debt is in memory.
    DB::statement("ALTER TABLE {$table} RENAME COLUMN {$column} TO renamed");
    $status = null;

    $log = loggedDuring(function () use (&$status, $debt, $method, $path): void {
        $status = debtCall($this->sam, $method, str_replace('{debt}', $debt->id, $path), $method === 'GET' ? [] : loanBody(...planBody(name: 'Hemlig skuld', comment: 'Hemlig text', balance_minor: 7654321, amount_minor: 7654321)))->getStatusCode();
    });

    expect($status)->toBe(500)->and($log)->toContain('DebtController')->not->toContain('Hemlig')
        ->not->toContain('7654321');
})->with([
    'stored' => ['personal_debt_plans', 'amount_minor', 'POST', '/debts'],
    'shown' => ['personal_month_lines', 'personal_debt_id', 'GET', '/debts/{debt}'],
    'listed' => ['personal_month_lines', 'personal_debt_id', 'GET', '/debts'],
]);
