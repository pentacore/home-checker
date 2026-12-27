<?php

declare(strict_types=1);

use App\Models\User;
use App\Money\Money;
use App\Personal\Debts\DebtEditor;
use App\Personal\Debts\DebtKind;
use App\Personal\Debts\OlderBalances;
use App\Personal\Debts\PaymentWay;
use App\Personal\Debts\PersonalDebt;
use App\Personal\PaymentDirection;
use App\Personal\PaymentInterval;
use App\Personal\PersonalMonthEditor;
use App\Personal\PersonalShares;
use App\Personal\ShareLevel;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\PersonalHome;

/*
 * The pages of the debts: what each gets in its props, and that a page about someone else follows what they share. The loan is
 * 20 000 at 12 %, paid with 1 000 a month from December 2026, the last in October 2028.
 */

beforeEach(function (): void {
    $this->travelTo('2026-12-17 10:00:00');

    $this->home = PersonalHome::make();
    $this->sam = $this->home->sam;
    $this->kim = $this->home->kim;
    $this->robin = $this->home->robin;
    $this->months = resolve(PersonalMonthEditor::class);
});

it('shows the debts and what they come to', function (): void {
    PersonalHome::debt($this->sam);
    PersonalHome::debt($this->sam, 'Kreditkort', DebtKind::Card, 1000000, plan: PersonalHome::plan(minor: 50000), percent: '18');
    PersonalHome::debt($this->sam, 'Cykeln', DebtKind::Instalment, 0, plan: PersonalHome::plan(), percent: '0');
    PersonalHome::debt($this->kim, 'Hemlig');
    $gym = PersonalHome::payment($this->sam, 'Gym', 30000);
    PersonalHome::payment($this->sam, 'Slutade i våras', 30000, lastMonth: '2026-04');
    PersonalHome::payment($this->sam, 'Barnbidrag', 125000, direction: PaymentDirection::In);
    PersonalShares::set($this->sam, $this->kim, ShareLevel::All, true);
    PersonalShares::set($this->sam, $this->robin, ShareLevel::Picked);

    $this->actingAs($this->sam)->get('/personal/debts')->assertOk()->assertInertia(fn (Assert $page): Assert => $page
        ->component('personal/Debts')
        ->has('overview.data.debts', 2)
        ->where('overview.data.debts.0.name', 'Privatlån')
        ->where('overview.data.debts.0.shared', false)
        ->where('overview.data.debts.0.forecast.payoff_month', '2028-10')
        ->has('overview.data.paid_off', 1)
        ->where('overview.data.total_left', ['minor' => 3000000, 'currency' => 'SEK'])
        ->where('overview.data.total_this_month', ['minor' => 150000, 'currency' => 'SEK'])
        ->where('overview.data.debt_free_month', '2028-11')
        // What a new debt can take the place of: money out that is not over.
        ->where('replaceable', [['id' => $gym->id, 'name' => 'Gym', 'currency' => 'SEK']])
        // Those who will see a new debt, by name; Robin sees picked payments alone.
        ->where('seenBy', ['Kim'])
        ->has('movable', 2)
        ->where('currentMonth', '2026-12')
        ->where('baseCurrency', 'SEK')
        ->where('readOnly', false)
        ->where('owner', null));
});

it('shows a debt with its forecast', function (): void {
    $debt = PersonalHome::debt($this->sam, comment: 'Hos banken');

    $this->actingAs($this->sam)->get('/personal/debts/'.$debt->id)->assertOk()->assertInertia(fn (Assert $page): Assert => $page
        ->component('personal/Debt')
        ->where('debt.data.name', 'Privatlån')
        ->where('debt.data.comment', 'Hos banken')
        ->where('debt.data.forecast.payoff_month', '2028-10')
        ->where('debt.data.forecast.interest.minor', 242696)
        ->has('debt.data.months', 23)
        ->has('debt.data.balances', 1)
        ->where('currentMonth', '2026-12')
        ->where('readOnly', false)
        ->where('owner', null));
});

it('says whether the present month is open, only to the owner', function (): void {
    $debt = PersonalHome::debt($this->sam);
    PersonalShares::set($this->sam, $this->kim, ShareLevel::All, true);
    $shown = fn (?string $status) => $this->actingAs($this->sam)->get('/personal/debts/'.$debt->id)->assertOk()
        ->assertInertia(fn (Assert $page): Assert => $page->where('presentMonth', $status)->has('debt.data.payable', $status === 'open' ? 1 : 0));

    $shown(null);
    $month = resolve(PersonalMonthEditor::class)->open($this->sam, PersonalHome::month('2026-12'));
    $shown('open');
    $this->actingAs($this->kim)->get("/personal/shared/{$this->sam->id}/debts/{$debt->id}")->assertOk()
        ->assertInertia(fn (Assert $page): Assert => $page->where('presentMonth', null)->missing('debt.data.payable'));
    resolve(PersonalMonthEditor::class)->close($month, true);
    $shown('closed');
});

it('shows a debt with its loans', function (): void {
    $debt = PersonalHome::collected($this->sam);
    PersonalShares::set($this->sam, $this->kim, ShareLevel::All, true);

    $this->actingAs($this->sam)->get('/personal/debts/'.$debt->id)->assertOk()->assertInertia(fn (Assert $page): Assert => $page
        ->component('personal/Debt')
        ->where('debt.data.kind', 'collected')
        ->where('debt.data.left.minor', 5500000)
        ->where('debt.data.minimums.minor', 130000)
        ->where('debt.data.forecast.payoff_month', '2030-01')
        ->where('debt.data.loans.0.name', 'Lån A')
        ->where('debt.data.loans.0.gets.minor', 140000)
        ->where('debt.data.loans.0.payoff_month', '2029-11')
        ->where('debt.data.loans.1.name', 'Lån B')
        ->where('debt.data.loans.1.gets.minor', 40000)
        ->has('debt.data.months.0.loans', 2)
        ->where('movable', []));

    // Whoever sees the whole page sees the loans, and not what came with a move.
    $this->actingAs($this->kim)->get('/personal/shared/'.$this->sam->id.'/debts/'.$debt->id)->assertOk()->assertInertia(fn (Assert $page): Assert => $page
        ->where('debt.data.loans.0.name', 'Lån A')
        ->missing('debt.data.loans.0.came_with_move')
        ->missing('debt.data.moves')
        ->where('movable', [])
        ->where('readOnly', true));
});

it('shows where a debt has moved', function (): void {
    $debt = PersonalHome::debt($this->sam);
    $collected = PersonalHome::collected($this->sam, [PersonalHome::loan(cameWithMove: true)], moves: [$debt]);
    PersonalShares::set($this->sam, $this->kim, ShareLevel::All, true);

    $this->actingAs($this->sam)->get('/personal/debts/'.$debt->id)->assertOk()->assertInertia(fn (Assert $page): Assert => $page
        ->where('debt.data.moved', ['to_id' => $collected->id, 'to_name' => 'Samlingslånet', 'from' => '2027-01'])
        ->where('debt.data.is_over', true));
    $this->get('/personal/debts/'.$collected->id)->assertInertia(fn (Assert $page): Assert => $page
        ->where('debt.data.moves.0.debts', [['id' => $debt->id, 'name' => 'Privatlån']]));

    // By name alone for someone else.
    $this->actingAs($this->kim)->get('/personal/shared/'.$this->sam->id.'/debts/'.$debt->id)->assertOk()->assertInertia(fn (Assert $page): Assert => $page
        ->where('debt.data.moved', ['to_name' => 'Samlingslånet', 'from' => '2027-01']));
});

it('offers only debts that can move', function (): void {
    PersonalHome::euro('2026-12-17', '11.00');
    $loan = PersonalHome::debt($this->sam);
    $euro = PersonalHome::debt($this->sam, 'Semestern', from: '2027-02', currency: 'EUR');
    $gone = PersonalHome::debt($this->sam, 'Soffan');
    PersonalHome::debt($this->sam, 'Cykeln', DebtKind::Instalment, 0, percent: '0');
    PersonalHome::debt($this->kim, 'Hemlig');
    $collected = PersonalHome::collected($this->sam, [PersonalHome::loan(cameWithMove: true)], moves: [$gone]);
    // From the month after the latest that is entered on it.
    $expected = [
        ['id' => $loan->id, 'name' => 'Privatlån', 'currency' => 'SEK', 'from' => '2027-01'],
        ['id' => $euro->id, 'name' => 'Semestern', 'currency' => 'EUR', 'from' => '2027-03'],
    ];

    $this->actingAs($this->sam)->get('/personal/debts')->assertOk()->assertInertia(fn (Assert $page): Assert => $page->where('movable', $expected));
    $this->get('/personal/debts/'.$collected->id)->assertInertia(fn (Assert $page): Assert => $page->where('movable', $expected));
    // Nothing moves into a debt that is not made of loans.
    $this->get('/personal/debts/'.$loan->id)->assertInertia(fn (Assert $page): Assert => $page->where('movable', []));
});

it('answers 404 for a debt that is not shared', function (): void {
    $debt = PersonalHome::debt($this->sam);
    $own = PersonalHome::debt($this->kim, 'Soffan');
    // Sam shares, but not with Kim, and Robin shares with Kim, which is no way to Sam's.
    PersonalShares::set($this->sam, $this->robin, ShareLevel::All, true);
    PersonalShares::set($this->robin, $this->kim, ShareLevel::All, true);
    $statuses = fn (User $caller, array $paths): array => array_map(fn (string $path): int => $this->actingAs($caller)->get($path)->getStatusCode(), $paths);
    $shared = ['/personal/shared/'.$this->sam->id.'/debts', '/personal/shared/'.$this->sam->id.'/debts/'.$debt->id];

    expect($statuses($this->kim, [...$shared, '/personal/debts/'.$debt->id, '/personal/shared/'.$this->robin->id.'/debts/'.$debt->id]))->toBe([404, 404, 404, 404]);

    PersonalShares::set($this->sam, $this->kim, ShareLevel::Picked);
    expect($statuses($this->kim, $shared))->toBe([404, 404]);

    PersonalShares::set($this->sam, $this->kim, ShareLevel::All, true);
    expect($statuses($this->kim, $shared))->toBe([200, 200])
        // Not one's own through someone else, nor an id that is none.
        ->and($statuses($this->kim, array_map(fn (string $id): string => $shared[0].'/'.$id, [$own->id, (string) Str::uuid7(), '1'])))->toBe([404, 404, 404])
        ->and($statuses($this->kim, ['/personal/debts/1', '/personal/debts/'.Str::uuid7(), '/personal/debts/'.$own->id]))->toBe([404, 404, 200])
        // The owner has their own pages, not those of the ones they share with.
        ->and($statuses($this->sam, $shared))->toBe([404, 404]);

    PersonalShares::set($this->sam, $this->kim, null);
    expect($statuses($this->kim, $shared))->toBe([404, 404]);
});

it('shows shared debts without a way to change them', function (): void {
    $debt = PersonalHome::debt($this->sam, comment: 'Hos banken');
    resolve(DebtEditor::class)->change($debt, ['shared' => true]);
    PersonalHome::payment($this->sam, 'Gym', 30000);
    PersonalShares::set($this->sam, $this->kim, ShareLevel::All, true);
    PersonalShares::set($this->sam, $this->robin, ShareLevel::All, true);
    $owner = ['id' => $this->sam->id, 'name' => 'Sam', 'expenses' => true];

    $list = $this->actingAs($this->kim)->get('/personal/shared/'.$this->sam->id.'/debts')->assertOk()->assertInertia(fn (Assert $page): Assert => $page
        ->component('personal/Debts')
        ->where('overview.data.debts.0.name', 'Privatlån')
        ->missing('overview.data.debts.0.shared')
        // Nor whom else they share with, or what only a form needs.
        ->where('replaceable', [])
        ->where('seenBy', [])
        ->where('movable', [])
        ->where('readOnly', true)
        ->where('owner', $owner));
    $one = $this->get('/personal/shared/'.$this->sam->id.'/debts/'.$debt->id)->assertOk()->assertInertia(fn (Assert $page): Assert => $page
        ->component('personal/Debt')
        ->where('debt.data.comment', 'Hos banken')
        ->missing('debt.data.shared')
        ->where('readOnly', true)
        ->where('owner', $owner));

    foreach ([$list, $one] as $response) {
        expect((string) $response->getContent())->not->toContain('Robin')
            ->not->toContain($this->sam->email)
            ->not->toContain('household_id');
    }
});

it('gives the history after the page itself, to the owner and to those who see the whole page', function (): void {
    $debt = PersonalHome::debt($this->sam, from: '2026-11', plan: PersonalHome::plan('2026-11'));
    resolve(OlderBalances::class)->put($debt, ['2026-08' => Money::of(2500000, 'SEK')]);
    PersonalShares::set($this->sam, $this->kim, ShareLevel::All, true);
    PersonalShares::set($this->sam, $this->robin, ShareLevel::Picked);
    $shared = '/personal/shared/'.$this->sam->id.'/debts';

    foreach ([[$this->sam, '/personal/debts'], [$this->kim, $shared]] as [$reader, $path]) {
        $this->actingAs($reader)->get($path)->assertOk()->assertInertia(fn (Assert $page): Assert => $page
            ->missing('history')
            ->loadDeferredProps(fn (Assert $reload): Assert => $reload
                ->has('history.data.months', 2)
                ->where('history.data.months.1.month', '2026-12')
                ->where('history.data.months.0.owed_after', ['minor' => 1920000, 'currency' => 'SEK'])));
        $this->get($path.'/'.$debt->id)->assertOk()->assertInertia(fn (Assert $page): Assert => $page
            ->missing('history')
            ->loadDeferredProps(fn (Assert $reload): Assert => $reload
                ->has('history.data.months', 2)
                ->where('history.data.older.0.month', '2026-08')
                ->where('history.data.older.0.amount', ['minor' => 2500000, 'currency' => 'SEK'])));
    }

    $version = $this->get($shared)->viewData('page')['version'];

    // Who sees picked payments has no such page, whatever they ask it for.
    foreach ([$shared, $shared.'/'.$debt->id] as $path) {
        $this->actingAs($this->robin)->get($path)->assertNotFound();
        $this->get($path, ['X-Inertia' => 'true', 'X-Inertia-Version' => $version, 'X-Inertia-Partial-Data' => 'history', 'X-Inertia-Partial-Component' => 'personal/Debts'])->assertNotFound();
    }
});

it('gives a contributor their own debts', function (): void {
    $debt = PersonalHome::debt($this->robin);

    $this->actingAs($this->robin)->get('/personal/debts')->assertOk()->assertInertia(fn (Assert $page): Assert => $page->has('overview.data.debts', 1));
    $this->get('/personal/debts/'.$debt->id)->assertOk();
});

it('names the debts an extra payment can be made on in an open month', function (): void {
    $month = fn (string $path, ?User $caller = null): array => $this->actingAs($caller ?? $this->sam)->get($path)->assertOk()->inertiaPage()['props']['extraDebts'];
    PersonalHome::debt($this->sam);
    $student = PersonalHome::debt($this->sam, 'Studielån', DebtKind::Student, 7654300, plan: PersonalHome::plan(minor: 300000, interval: PaymentInterval::Quarter, dueFrom: '2027-02'));
    PersonalHome::debt($this->sam, 'Cykeln', DebtKind::Instalment, 0, plan: PersonalHome::plan(), percent: '0');
    PersonalHome::debt($this->sam, 'Senare', from: '2027-01');
    PersonalShares::set($this->sam, $this->kim, ShareLevel::All, true);
    $offered = [['id' => $student->id, 'name' => 'Studielån', 'currency' => 'SEK']];

    // Before the start there is no month to put it in.
    expect($month('/personal/months'))->toBe([]);
    $opened = $this->months->open($this->sam, PersonalHome::month('2026-12'));

    expect($month('/personal/months'))->toBe($offered)
        ->and($month('/personal/shared/'.$this->sam->id.'/months', $this->kim))->toBe([]);

    $this->months->addDebtPayment($opened, $student, Money::of(100000, 'SEK'), null);
    expect($month('/personal/months'))->toBe([]);
});

it('offers no extra payment in a closed month', function (): void {
    PersonalHome::debt($this->sam, 'Studielån', DebtKind::Student, plan: PersonalHome::plan(interval: PaymentInterval::Quarter, dueFrom: '2027-02'));
    $this->months->close($this->months->open($this->sam, PersonalHome::month('2026-12')), confirmed: true);

    $this->actingAs($this->sam)->get('/personal/months')->assertOk()->assertInertia(fn (Assert $page): Assert => $page->where('extraDebts', []));
});

it('tells the sharing whether a debt is shown to others', function (): void {
    $sharesDebt = fn (bool $expected) => $this->actingAs($this->sam)->get('/personal/payments')->assertOk()
        ->assertInertia(fn (Assert $page): Assert => $page->where('sharesDebt', $expected));
    $debt = PersonalHome::debt($this->sam);

    $sharesDebt(false);
    resolve(DebtEditor::class)->change($debt, ['shared' => true]);
    $sharesDebt(true);

    // Not something that is told of someone else.
    PersonalShares::set($this->sam, $this->kim, ShareLevel::All, true);
    $this->actingAs($this->kim)->get('/personal/shared/'.$this->sam->id.'/payments')->assertOk()->assertInertia(fn (Assert $page): Assert => $page->where('sharesDebt', false));
});

it('stores nothing by showing a debt', function (): void {
    $debt = PersonalHome::debt($this->sam, 'Kreditkort', DebtKind::Card, plan: PersonalHome::plan(minor: 0, way: PaymentWay::Full));
    $before = PersonalDebt::query()->with(['balances', 'rates', 'plans'])->get()->toArray();

    $this->actingAs($this->sam)->get('/personal/debts/'.$debt->id)->assertOk();
    $this->get('/personal/debts')->assertOk();

    expect(PersonalDebt::query()->with(['balances', 'rates', 'plans'])->get()->toArray())->toBe($before);
});
