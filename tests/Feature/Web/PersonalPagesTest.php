<?php

declare(strict_types=1);

use App\Costs\ContributionKind;
use App\Models\User;
use App\Personal\PaymentDirection;
use App\Personal\PaymentEditor;
use App\Personal\PaymentInterval;
use App\Personal\PersonalMonth;
use App\Personal\PersonalMonthEditor;
use App\Personal\PersonalShares;
use App\Personal\ShareLevel;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\PersonalHome;

/*
 * The personal pages: what each gets in its props, and that a page about someone else follows what they share.
 */

beforeEach(function (): void {
    $this->travelTo('2026-12-17 10:00:00');

    $this->home = PersonalHome::make();
    $this->sam = $this->home->sam;
    $this->kim = $this->home->kim;
    $this->robin = $this->home->robin;
});

function startMonth(User $owner, string $month = '2026-12'): PersonalMonth
{
    return resolve(PersonalMonthEditor::class)->open($owner, PersonalHome::month($month));
}

function shareOne(User $owner, string $name, int $minor, ?string $comment = null): void
{
    $payment = PersonalHome::payment($owner, $name, $minor, comment: $comment);
    resolve(PaymentEditor::class)->change($payment, ['shared' => true]);
}

it('shows the start and stores nothing until it is chosen', function (): void {
    foreach (['/personal/months', '/personal/months/2026-12'] as $path) {
        $this->actingAs($this->sam)->get($path)->assertOk()->assertInertia(fn (Assert $page): Assert => $page
            ->component('personal/Month')
            ->where('month', null)
            ->where('months', [])
            ->where('coming', [])
            ->where('readOnly', false)
            ->where('owner', null)
            ->where('currentMonth', '2026-12'));
    }

    // There is nothing before the start, and a month to come is no page.
    $this->get('/personal/months/2026-11')->assertNotFound();
    $this->get('/personal/months/2027-01')->assertNotFound();
    $this->get('/personal/payments')->assertOk();

    expect(PersonalMonth::query()->count())->toBe(0);
});

it('shows the month and the coming ones', function (): void {
    PersonalHome::pay($this->sam, 3000000);
    PersonalHome::payment($this->sam, 'Gym', 30000);
    PersonalHome::payment($this->sam, 'Bilförsäkring', 240000, '2026-03', PaymentInterval::Year);
    startMonth($this->sam);

    // 30 000 less Sam's part, 10 958,30, and the gym; the insurance is due in March.
    $this->actingAs($this->sam)->get('/personal/months')->assertOk()->assertInertia(fn (Assert $page): Assert => $page
        ->component('personal/Month')
        ->where('month.data.month', '2026-12')
        ->where('month.data.status', 'open')
        ->where('month.data.left.minor', 3000000 - 1095830 - 30000)
        ->where('month.data.spread.minor', 3000000 - 1095830 - 30000 - 20000)
        ->has('month.data.lines', 1)
        ->where('months', [['month' => '2026-12', 'status' => 'open']])
        ->has('coming', 12)
        ->where('coming.0.month', '2027-01')
        ->has('coming.2.lines', 2));
});

it('shows an earlier month without the coming ones', function (): void {
    startMonth($this->sam);
    $this->travelTo('2027-02-10 10:00:00');

    $this->actingAs($this->sam)->get('/personal/months/2027-01')->assertOk()->assertInertia(fn (Assert $page): Assert => $page
        ->where('month.data.status', 'planned')
        ->where('months', [
            ['month' => '2027-02', 'status' => 'planned'],
            ['month' => '2027-01', 'status' => 'planned'],
            ['month' => '2026-12', 'status' => 'open'],
        ])
        ->where('coming', []));
});

it('gives a contributor their own pages', function (): void {
    startMonth($this->kim);

    $this->actingAs($this->kim)->get('/personal/months')->assertOk()->assertInertia(fn (Assert $page): Assert => $page
        ->where('month.data.household.amount.minor', 1095900));
    $this->get('/personal/payments')->assertOk()->assertInertia(fn (Assert $page): Assert => $page
        ->component('personal/Payments')
        ->where('isPayer', false)
        ->where('shares', [
            ['member_id' => $this->sam->id, 'name' => 'Sam', 'level' => 'none', 'includes_expenses' => false],
            ['member_id' => $this->robin->id, 'name' => 'Robin', 'level' => 'none', 'includes_expenses' => false],
        ]));
});

it('shows the payments, the pay and who sees them', function (): void {
    PersonalHome::pay($this->sam, 3000000, '2026-01');
    PersonalHome::pay($this->sam, 3100000, '2026-10');
    PersonalHome::payment($this->sam, 'Gym', 30000);
    PersonalShares::set($this->sam, $this->kim, ShareLevel::Picked);

    $this->actingAs($this->sam)->get('/personal/payments')->assertOk()->assertInertia(fn (Assert $page): Assert => $page
        ->component('personal/Payments')
        ->has('payments', 1)
        ->where('payments.0.name', 'Gym')
        ->where('payments.0.next_month', '2026-12')
        ->where('payments.0.shared', false)
        ->where('pays.0.from', '2026-10')
        ->where('pays.1.from', '2026-01')
        ->where('shares.0', ['member_id' => $this->kim->id, 'name' => 'Kim', 'level' => 'picked', 'includes_expenses' => false])
        ->where('shares.1.level', 'none')
        ->where('isPayer', true)
        ->where('baseCurrency', 'SEK')
        ->where('readOnly', false));
});

it('shows the menu item only while someone shares', function (): void {
    $shown = fn (bool $expected) => $this->actingAs($this->kim)->get('/dashboard')->assertOk()
        ->assertInertia(fn (Assert $page): Assert => $page->where('sharedWithMe', $expected));

    $shown(false);
    PersonalShares::set($this->sam, $this->kim, ShareLevel::Picked);
    $shown(true);
    $this->get('/personal/shared')->assertOk()->assertInertia(fn (Assert $page): Assert => $page
        ->component('personal/Shared')
        ->where('people', [['owner_id' => $this->sam->id, 'name' => 'Sam', 'views' => ['payments']]]));

    // Sam sees no more of it than before, and an ended sharing leaves nothing.
    $this->actingAs($this->sam)->get('/dashboard')->assertInertia(fn (Assert $page): Assert => $page->where('sharedWithMe', false));
    PersonalShares::set($this->sam, $this->kim, null);
    $shown(false);
    $this->get('/personal/shared')->assertOk()->assertInertia(fn (Assert $page): Assert => $page->where('people', []));
});

it('tells a guest nothing about sharing', function (): void {
    $this->get('/login')->assertOk()->assertInertia(fn (Assert $page): Assert => $page->where('sharedWithMe', false));
});

it('shows a picked list without a word about the rest', function (): void {
    PersonalHome::pay($this->sam, 7654321);
    PersonalHome::payment($this->sam, 'Hemligheten', 8765432, comment: 'Tyst');
    shareOne($this->sam, 'Tidningen', 12900, 'Delas med Kim');
    startMonth($this->sam);
    PersonalShares::set($this->sam, $this->kim, ShareLevel::Picked);

    $response = $this->actingAs($this->kim)->get('/personal/shared/'.$this->sam->id.'/payments')->assertOk();
    $props = $response->inertiaPage()['props'];
    $shared = array_keys($this->get('/personal/shared')->inertiaPage()['props']);

    expect($response->inertiaPage()['component'])->toBe('personal/SharedPayments')
        // Besides what every page has.
        ->and(array_values(array_diff(array_keys($props), $shared)))->toBe(['owner', 'shared', 'currentMonth'])
        ->and($props['owner'])->toBe(['id' => $this->sam->id, 'name' => 'Sam'])
        ->and($props['shared'])->toBe(['data' => [
            'payments' => [[
                'name' => 'Tidningen', 'amount' => ['minor' => 12900, 'currency' => 'SEK'], 'interval' => 'month',
                'next_month' => '2026-12', 'last_payment' => null, 'comment' => 'Delas med Kim',
            ]],
            'sum' => ['minor' => 12900, 'currency' => 'SEK'],
        ]])
        ->and((string) $response->getContent())->not->toContain('Hemligheten')
        ->not->toContain('Tyst')
        ->not->toContain('8765432')
        ->not->toContain('7654321');

    // The months are not shared, so there is no such page.
    $this->get('/personal/shared/'.$this->sam->id.'/months')->assertNotFound();
    $this->get('/personal/shared/'.$this->sam->id.'/months/2026-12')->assertNotFound();
});

it('gives the same page when nothing is picked as when there is nothing', function (): void {
    PersonalShares::set($this->sam, $this->kim, ShareLevel::Picked);
    $page = fn (): array => $this->actingAs($this->kim)->get('/personal/shared/'.$this->sam->id.'/payments')->assertOk()->inertiaPage();
    $nothing = $page();
    PersonalHome::payment($this->sam, 'Hemligheten', 8765432);

    expect($page()['props'])->toBe($nothing['props'])
        ->and($nothing['props']['shared'])->toBe(['data' => ['payments' => [], 'sum' => ['minor' => 0, 'currency' => 'SEK']]]);
});

it('shows the whole page of someone who shares it', function (): void {
    PersonalHome::pay($this->sam, 3000000);
    PersonalHome::payment($this->sam, 'Gym', 30000, comment: 'Säg upp i vår');
    PersonalHome::payment($this->sam, 'Barnbidrag', 125000, direction: PaymentDirection::In);
    startMonth($this->sam);
    PersonalShares::set($this->sam, $this->kim, ShareLevel::All, true);
    PersonalShares::set($this->sam, $this->robin, ShareLevel::Picked);
    $owner = ['id' => $this->sam->id, 'name' => 'Sam', 'expenses' => true];

    foreach (['', '/2026-12'] as $month) {
        $this->actingAs($this->kim)->get('/personal/shared/'.$this->sam->id.'/months'.$month)->assertOk()->assertInertia(fn (Assert $page): Assert => $page
            ->component('personal/Month')
            ->where('readOnly', true)
            ->where('owner', $owner)
            ->where('month.data.left.minor', 3000000 + 125000 - 1095830 - 30000)
            ->has('coming', 12));
    }

    // The payments as the owner's own, but not whom else they share with.
    $this->get('/personal/shared/'.$this->sam->id.'/payments')->assertOk()->assertInertia(fn (Assert $page): Assert => $page
        ->component('personal/Payments')
        ->has('payments', 2)
        ->where('payments.0.comment', 'Säg upp i vår')
        // Nor which of them others see.
        ->missing('payments.0.shared')
        ->missing('payments.1.shared')
        ->where('readOnly', true)
        ->where('owner', $owner)
        ->where('shares', [])
        ->where('pays', []));
});

it('shows nothing to read before someone who shares has started', function (): void {
    PersonalShares::set($this->sam, $this->kim, ShareLevel::All, true);

    $this->actingAs($this->kim)->get('/personal/shared/'.$this->sam->id.'/months')->assertOk()->assertInertia(fn (Assert $page): Assert => $page
        ->where('month', null)
        ->where('readOnly', true));

    expect(PersonalMonth::query()->count())->toBe(0);
});

it('answers 404 when sharing has ended', function (): void {
    startMonth($this->sam);
    $paths = array_map(fn (string $path): string => '/personal/shared/'.$this->sam->id.$path, ['/payments', '/months', '/months/2026-12']);
    $statuses = fn (User $caller): array => array_map(fn (string $path): int => $this->actingAs($caller)->get($path)->getStatusCode(), $paths);

    expect($statuses($this->kim))->toBe([404, 404, 404]);
    PersonalShares::set($this->sam, $this->kim, ShareLevel::All, true);
    expect($statuses($this->kim))->toBe([200, 200, 200])
        // Nobody gets in by their role, nor by sharing themselves.
        ->and($statuses($this->robin))->toBe([404, 404, 404])
        ->and($statuses($this->sam))->toBe([404, 404, 404]);
    PersonalShares::set($this->sam, $this->kim, ShareLevel::Picked);
    expect($statuses($this->kim))->toBe([200, 404, 404]);
    PersonalShares::set($this->sam, $this->kim, null);
    expect($statuses($this->kim))->toBe([404, 404, 404]);
});

it('sends no user along', function (): void {
    startMonth($this->sam);
    PersonalShares::set($this->sam, $this->kim, ShareLevel::All, true);
    PersonalShares::set($this->kim, $this->sam, ShareLevel::Picked);

    foreach (['/personal/shared', '/personal/shared/'.$this->sam->id.'/months', '/personal/shared/'.$this->sam->id.'/payments', '/personal/payments'] as $path) {
        $content = (string) $this->actingAs($this->kim)->get($path)->assertOk()->getContent();

        expect($content)->not->toContain($this->sam->email)
            ->not->toContain('household_id')
            ->not->toContain('owner_id&quot;:'.$this->kim->id);
    }
});

it('needs no income of a contributor to say that the month is not ready', function (): void {
    $this->robin->contributions()->sole()->update(['kind' => ContributionKind::Share, 'amount_minor' => null]);
    startMonth($this->robin);

    // Robin has no income, so no share can be worked out: the page says that it is not known and not why.
    $this->actingAs($this->robin)->get('/personal/months')->assertOk()->assertInertia(fn (Assert $page): Assert => $page
        ->where('month.data.household', ['state' => 'not_ready', 'amount' => null, 'incomplete' => false, 'stored' => false, 'closed' => false])
        ->where('month.data.left', null)
        ->missing('problem'));
});
