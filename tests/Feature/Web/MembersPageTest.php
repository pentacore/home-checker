<?php

declare(strict_types=1);

use App\Audit\Audit;
use App\Costs\ContributionKind;
use App\Costs\CostGroup;
use App\Costs\CostItem;
use App\Costs\CostItemVersion;
use App\Costs\CostMonth;
use App\Costs\MonthKey;
use App\Costs\MonthOpener;
use App\Costs\MonthStatus;
use App\Costs\SplitRule;
use App\Households\Household;
use App\Households\MemberContribution;
use App\Households\MemberEvent;
use App\Households\MemberIncome;
use App\Households\MemberLink;
use App\Households\MemberNotice;
use App\Households\MemberRole;
use App\Models\User;
use App\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Date;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

beforeEach(function (): void {
    $this->travelTo('2026-12-17 10:00:00');

    $this->household = Household::factory()->create();
    $this->sam = User::factory()->inHousehold($this->household)->create(['name' => 'Sam', 'locale' => 'en']);
    $this->alex = User::factory()->inHousehold($this->household)->create(['name' => 'Alex', 'email' => 'alex@example.com', 'locale' => 'sv']);
    $this->kim = User::factory()->inHousehold($this->household)->contributor()->notContributing()->create(['name' => 'Kim', 'email' => 'kim@example.com', 'locale' => 'sv']);
    $this->household->update(['payer_id' => $this->sam->id]);

    foreach ([$this->sam, $this->alex] as $member) {
        MemberIncome::factory()->for($member)->create(['amount' => Money::of(3000000, 'SEK'), 'valid_from' => '2026-08-01']);
    }

    $this->stranger = User::factory()->inHousehold(Household::factory()->create())->create(['name' => 'Stranger']);
});

/**
 * Signed in with the password confirmed just now.
 */
function manages(User $user): TestCase
{
    return test()->actingAs($user)->withSession(['auth.password_confirmed_at' => Date::now()->getTimestamp()]);
}

/**
 * What the form for a new member sends.
 *
 * @param  array<string, mixed>  $with
 * @return array<string, mixed>
 */
function newMember(array $with = []): array
{
    return [
        'name' => 'Robin',
        'email' => 'Robin@Example.com',
        'locale' => 'sv',
        'role' => 'contributor',
        'kind' => 'fixed',
        'month' => '2027-01',
        'amount_minor' => 150000,
        ...$with,
    ];
}

/**
 * What the form for an existing member sends: Kim as Kim is, but for what is given.
 *
 * @param  array<string, mixed>  $with
 * @return array<string, mixed>
 */
function memberAccount(array $with = []): array
{
    return ['name' => 'Kim', 'locale' => 'sv', 'email' => 'kim@example.com', 'role' => 'contributor', ...$with];
}

function contributesFrom(User $member, string $from, ContributionKind $kind, ?int $amount = null): void
{
    MemberContribution::query()->create(['user_id' => $member->id, 'valid_from' => $from, 'kind' => $kind, 'amount_minor' => $amount, 'currency' => 'SEK']);
}

function closedMonth(mixed $test, string $month): void
{
    CostMonth::factory()->for($test->household)->create(['month' => $month, 'status' => MonthStatus::Closed, 'payer_id' => $test->sam->id]);
}

/**
 * Every change of the page, as method, path and data. `:kim` stands for the member's id.
 *
 * @return array<string, array{string, string, array<string, mixed>}>
 */
function memberChanges(): array
{
    return [
        'add' => ['POST', '/settings/members', newMember()],
        'account' => ['PATCH', '/settings/members/:kim/account', memberAccount(['email' => 'new@example.com'])],
        'link' => ['POST', '/settings/members/:kim/link', []],
        'two-factor' => ['DELETE', '/settings/members/:kim/two-factor', []],
        'deactivate' => ['POST', '/settings/members/:kim/deactivate', ['last_month' => '2026-12']],
        'reactivate' => ['POST', '/settings/members/:kim/reactivate', []],
    ];
}

it('asks for the password before the page and every change', function (): void {
    $this->actingAs($this->sam)->get('/settings/members')->assertRedirect('/user/confirm-password');

    // Also when it was confirmed too long ago, on a page that is still open: the way back leads to the page.
    foreach (memberChanges() as [$method, $path, $data]) {
        $this->actingAs($this->sam)
            ->withSession(['auth.password_confirmed_at' => Date::now()->subHours(4)->getTimestamp(), 'url.intended' => null])
            ->from(url('/settings/members'))
            ->call($method, str_replace(':kim', (string) $this->kim->id, $path), $data)
            ->assertRedirect('/user/confirm-password')
            ->assertSessionHas('url.intended', url('/settings/members'));
    }

    expect($this->household->members()->count())->toBe(3)
        ->and($this->kim->fresh()->email)->toBe('kim@example.com')
        ->and($this->kim->fresh()->isActive())->toBeTrue()
        ->and(MemberLink::query()->count())->toBe(0);

    $this->post('/user/confirm-password', ['password' => 'password'])->assertRedirect(url('/settings/members'));
});

it('leads a request of the page to the confirmation by a redirect that is followed with a get', function (string $method, string $path, array $data): void {
    $headers = ['X-Inertia' => 'true', 'X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'text/html, application/xhtml+xml'];

    $this->actingAs($this->sam)
        ->call($method, str_replace(':kim', (string) $this->kim->id, $path), $data, server: $this->transformHeadersToServerVars($headers))
        ->assertStatus($method === 'POST' ? 302 : 303)
        ->assertRedirect('/user/confirm-password');
})->with(memberChanges());

it('lists active members first with their contribution', function (): void {
    $robin = User::factory()->inHousehold($this->household)->deactivated()->create(['name' => 'Robin']);
    $kai = User::factory()->inHousehold($this->household)->withTwoFactor()->create(['name' => 'Kai']);
    $kai->contributions()->delete();
    $this->alex->contributions()->delete();
    contributesFrom($this->alex, MonthKey::FIRST_DAY, ContributionKind::Share);
    contributesFrom($this->kim, '2027-03-01', ContributionKind::Share);
    contributesFrom($this->kim, '2026-12-01', ContributionKind::Fixed, 150000);
    contributesFrom($this->kim, '2027-02-01', ContributionKind::Fixed, 200000);
    closedMonth($this, '2026-11-01');

    $response = manages($this->sam)->get('/settings/members')->assertOk()->assertInertia(fn (Assert $page): Assert => $page
        ->component('settings/Members')
        ->where('currentMonth', '2026-12')
        ->where('latestClosedMonth', '2026-11')
        ->where('latestLastMonth', '2026-12')
        ->where('baseCurrency', 'SEK')
        ->where('members', fn ($members): bool => $members->pluck('name')->all() === ['Sam', 'Alex', 'Kim', 'Kai', 'Robin'])
        ->where('members.0.is_payer', true)
        ->where('members.0.is_you', true)
        ->where('members.0.role', 'manager')
        ->where('members.0.income_from', '2026-08-01')
        ->where('members.1.is_payer', false)
        ->where('members.1.is_you', false)
        ->where('members.1.email', 'alex@example.com')
        ->where('members.1.locale', 'sv')
        ->where('members.1.contribution.kind', 'share')
        ->where('members.1.contribution.amount', null)
        ->where('members.1.contribution.valid_from', '1000-01-01')
        ->where('members.1.planned', [])
        ->where('members.2.role', 'contributor')
        ->where('members.2.contribution.kind', 'fixed')
        ->where('members.2.contribution.amount.minor', 150000)
        ->where('members.2.contribution.amount.currency', 'SEK')
        ->where('members.2.planned.0.valid_from', '2027-02-01')
        ->where('members.2.planned.1.kind', 'share')
        ->where('members.2.income_from', null)
        ->where('members.2.has_two_factor', false)
        // Added with the command on the server: nothing is chosen yet.
        ->where('members.3.contribution', null)
        ->where('members.3.has_two_factor', true)
        ->where('members.4.active', false)
        ->where('members.4.deactivated_at', $robin->deactivated_at->toIso8601String()));

    expect($response->getContent())->not->toContain('Stranger')->not->toContain($kai->two_factor_secret);
});

it('adds a member and shows the link once', function (): void {
    manages($this->sam)->post('/settings/members', newMember())->assertRedirect('/settings/members')->assertSessionHasNoErrors();

    $robin = User::query()->where('email', 'robin@example.com')->sole();
    $contribution = $robin->contributions()->sole();

    expect($robin->household_id)->toBe($this->household->id)
        ->and($robin->role)->toBe(MemberRole::Contributor)
        ->and($robin->locale)->toBe('sv')
        ->and($contribution->kind)->toBe(ContributionKind::Fixed)
        ->and($contribution->amount_minor)->toBe(150000)
        ->and($contribution->valid_from->toDateString())->toBe('2027-01-01');

    $url = '';
    manages($this->sam)->get('/settings/members')->assertInertia(function (Assert $page) use (&$url): void {
        $page->hasFlash('memberLink.name', 'Robin')->hasFlash('memberLink.days', 7);
        $url = (string) $page->toArray()['flash']['memberLink']['url'];

        // Only in the flash, which Inertia keeps out of the history of the browser.
        expect(json_encode($page->toArray()['props'], JSON_UNESCAPED_SLASHES))->not->toContain($url);
    });

    expect($url)->toStartWith(url('/join/'));

    $later = manages($this->sam)->get('/settings/members')->assertInertia(fn (Assert $page): Assert => $page->missingFlash('memberLink'));

    expect($later->getContent())->not->toContain(basename($url))
        ->and(json_encode(session()->all()))->not->toContain(basename($url))
        ->and(MemberLink::query()->sole()->user_id)->toBe($robin->id);

    // The link that was shown is the one that works.
    resolve('auth')->forgetGuards();
    $this->get($url)->assertOk()->assertInertia(fn (Assert $page): Assert => $page->where('link.email', 'robin@example.com'));
});

it('adds a member on a share with an income from the same month', function (): void {
    manages($this->sam)->post('/settings/members', newMember(['role' => 'manager', 'kind' => 'share', 'amount_minor' => null, 'income_minor' => 2500000]))
        ->assertSessionHasNoErrors();

    $robin = User::query()->where('email', 'robin@example.com')->sole();
    $income = $robin->incomes()->sole();

    expect($robin->isManager())->toBeTrue()
        ->and($income->amount_minor)->toBe(2500000)
        ->and($income->currency)->toBe('SEK')
        ->and($income->valid_from->toDateString())->toBe('2027-01-01');
});

it('makes a new link in place of the old one', function (): void {
    foreach (range(1, 2) as $ignored) {
        manages($this->sam)->post('/settings/members/'.$this->kim->id.'/link')->assertRedirect('/settings/members');
        manages($this->sam)->get('/settings/members')->assertInertia(fn (Assert $page): Assert => $page->hasFlash('memberLink.name', 'Kim'));
    }

    expect(MemberLink::query()->sole()->user_id)->toBe($this->kim->id);
});

it('changes the name, language, email and role in one go, and removes two factor login', function (): void {
    $this->alex->forceFill(['two_factor_secret' => encrypt('secret'), 'two_factor_confirmed_at' => now()])->save();

    manages($this->sam)->patch('/settings/members/'.$this->alex->id.'/account', ['name' => 'Alexis', 'locale' => 'en', 'email' => 'Alex.New@Example.com', 'role' => 'contributor'])
        ->assertRedirect('/settings/members')->assertSessionHasNoErrors();
    manages($this->sam)->delete('/settings/members/'.$this->alex->id.'/two-factor')
        ->assertRedirect('/settings/members')->assertSessionHasNoErrors();

    $alex = $this->alex->fresh();

    expect($alex->only(['name', 'locale', 'email', 'role']))->toBe(['name' => 'Alexis', 'locale' => 'en', 'email' => 'alex.new@example.com', 'role' => MemberRole::Contributor])
        ->and($alex->two_factor_secret)->toBeNull();
});

it('saves nothing of an account when a part of it is refused', function (array $with, string $field): void {
    $this->household->update(['payer_id' => $this->alex->id]);

    manages($this->sam)->patch('/settings/members/'.$this->alex->id.'/account', memberAccount(['name' => 'Alexis', 'locale' => 'en', 'email' => 'alex.new@example.com', 'role' => 'manager', ...$with]))
        ->assertRedirect('/settings/members')->assertSessionHasErrors($field);

    expect($this->alex->fresh()->only(['name', 'locale', 'email']))->toBe(['name' => 'Alex', 'locale' => 'sv', 'email' => 'alex@example.com']);
})->with([
    'the role of the payer' => [['role' => 'contributor'], 'member'],
    'an address that is taken' => [['email' => 'kim@example.com'], 'email'],
    'no name' => [['name' => ''], 'name'],
    'a language the app does not have' => [['locale' => 'de'], 'locale'],
]);

it('says once, after the password is confirmed, that the change was not saved', function (): void {
    $expired = ['auth.password_confirmed_at' => Date::now()->subHours(4)->getTimestamp()];

    // Only the page itself was asked for: nothing is lost.
    $this->actingAs($this->sam)->withSession($expired)->get('/settings/members')->assertRedirect('/user/confirm-password');
    manages($this->sam)->get('/settings/members')->assertInertia(fn (Assert $page): Assert => $page->missingFlash('notSaved'));

    $this->withSession($expired)->from(url('/settings/members'))
        ->patch('/settings/members/'.$this->kim->id.'/account', memberAccount(['name' => 'Kim K']))
        ->assertRedirect('/user/confirm-password');
    $this->post('/user/confirm-password', ['password' => 'password'])->assertRedirect(url('/settings/members'));

    $this->get('/settings/members')->assertInertia(fn (Assert $page): Assert => $page->hasFlash('notSaved', true));
    $this->get('/settings/members')->assertInertia(fn (Assert $page): Assert => $page->missingFlash('notSaved'));

    expect($this->kim->fresh()->name)->toBe('Kim');
});

it('forgets the change that was not saved when the person does something else than confirm', function (int $minutes, bool $told): void {
    $this->actingAs($this->sam)->withSession(['auth.password_confirmed_at' => Date::now()->subHours(4)->getTimestamp()])
        ->from(url('/settings/members'))
        ->post('/settings/members/'.$this->kim->id.'/deactivate', ['last_month' => '2026-12'])
        ->assertRedirect('/user/confirm-password');

    // They leave the page that asks for the password, and come to the members another way.
    $this->get('/dashboard')->assertOk();
    $this->travel($minutes)->minutes();

    $flash = manages($this->sam)->get('/settings/members')->assertOk()->inertiaPage()['flash'] ?? [];

    expect($flash['notSaved'] ?? false)->toBe($told);
})->with(['within some minutes' => [4, true], 'later' => [6, false]]);

it('marks a refusal that an income would mend', function (Closure $prepare, array $with, bool $marked): void {
    $prepare($this);

    manages($this->sam)->post('/settings/members', newMember($with))->assertSessionHasErrors('member');

    expect(session('errors')->has('income'))->toBe($marked);
})->with([
    'a payer without one' => [fn ($test) => $test->sam->incomes()->delete(), ['kind' => 'share', 'amount_minor' => null, 'income_minor' => 100], true],
    'incomes that add up to zero' => [fn () => MemberIncome::query()->update(['amount_minor' => 0]), ['kind' => 'share', 'amount_minor' => null, 'income_minor' => 0], true],
    'a closed month' => [fn ($test) => closedMonth($test, '2027-01-01'), [], false],
]);

it('tells a new member that they were added, and not of the link that came with it', function (): void {
    manages($this->sam)->post('/settings/members', newMember())->assertSessionHasNoErrors();
    $robin = User::query()->where('email', 'robin@example.com')->sole();

    expect(MemberNotice::query()->where('user_id', $robin->id)->pluck('kind')->all())->toBe([MemberEvent::Added])
        ->and(Audit::query()->where('auditable_type', 'user')->where('auditable_id', $robin->id)->orderBy('id')->pluck('event')->all())->toBe(['member_added', 'link_created']);

    // One that is made later is news.
    manages($this->sam)->post('/settings/members/'.$robin->id.'/link')->assertSessionHasNoErrors();

    expect(MemberNotice::query()->where('user_id', $robin->id)->orderBy('id')->pluck('kind')->all())->toBe([MemberEvent::Added, MemberEvent::LinkCreated]);
});

it('deactivates and reactivates a member', function (): void {
    contributesFrom($this->kim, '2026-12-01', ContributionKind::Fixed, 150000);

    manages($this->sam)->post('/settings/members/'.$this->kim->id.'/deactivate', ['last_month' => '2026-12'])
        ->assertRedirect('/settings/members')->assertSessionHasNoErrors();

    $last = $this->kim->contributions()->orderByDesc('valid_from')->firstOrFail();

    expect($this->kim->fresh()->isActive())->toBeFalse()
        ->and($last->kind)->toBe(ContributionKind::None)
        ->and($last->valid_from->toDateString())->toBe('2027-01-01');

    manages($this->sam)->post('/settings/members/'.$this->kim->id.'/reactivate')
        ->assertRedirect('/settings/members')->assertSessionHasNoErrors();

    expect($this->kim->fresh()->isActive())->toBeTrue();
});

it('says why a change is refused', function (Closure $prepare, string $method, string $path, array $data, string $field, string $message): void {
    $prepare($this);

    // From another page: the answer is on the members page wherever the browser says it came from.
    manages($this->sam)->from('/dashboard')
        ->call($method, str_replace([':sam', ':alex', ':kim'], [(string) $this->sam->id, (string) $this->alex->id, (string) $this->kim->id], $path), $data)
        ->assertRedirect('/settings/members')
        ->assertSessionHasErrors([$field => $message]);

    expect($this->household->members()->count())->toBe(3)
        ->and($this->household->members()->whereNotNull('deactivated_at')->count())->toBe(0)
        ->and($this->sam->fresh()->isManager())->toBeTrue()
        ->and(MemberLink::query()->count())->toBe(0);
})->with([
    'an address that is taken' => [fn (): null => null, 'POST', '/settings/members', newMember(['email' => 'KIM@example.com']), 'email', 'The email has already been taken.'],
    'the address of someone else' => [fn (): null => null, 'PATCH', '/settings/members/:kim/account', memberAccount(['email' => 'alex@example.com']), 'email', 'The email has already been taken.'],
    'a share without an income' => [fn (): null => null, 'POST', '/settings/members', newMember(['kind' => 'share', 'amount_minor' => null]), 'member', 'Robin has no income in force for 2027-01. Add an income that starts on or before that month.'],
    'a payer without an income' => [fn ($test) => $test->sam->incomes()->delete(), 'POST', '/settings/members', newMember(['kind' => 'share', 'amount_minor' => null, 'income_minor' => 100]), 'member', 'Sam has no income in force for 2027-01. Add an income that starts on or before that month.'],
    'incomes that add up to zero' => [fn () => MemberIncome::query()->update(['amount_minor' => 0]), 'POST', '/settings/members', newMember(['kind' => 'share', 'amount_minor' => null, 'income_minor' => 0]), 'member', 'The incomes in force for 2027-01 add up to zero, so there is no income share to split by. Give a member an income above zero.'],
    'a start in a closed month' => [fn ($test) => closedMonth($test, '2027-01-01'), 'POST', '/settings/members', newMember(), 'member', 'A contribution can only change from a month after the latest closed one. Reopen the closed month first, or choose a later month.'],
    'no amount' => [fn (): null => null, 'POST', '/settings/members', newMember(['amount_minor' => null]), 'amount_minor', 'The amount minor field is required.'],
    'no month' => [fn (): null => null, 'POST', '/settings/members', newMember(['month' => '2027-13']), 'month', 'The month field format is invalid.'],
    'your own role' => [fn ($test) => $test->household->update(['payer_id' => $test->alex->id]), 'PATCH', '/settings/members/:sam/account', memberAccount(['name' => 'Sam', 'email' => 'sam@example.com']), 'member', 'You cannot do this to your own account. Ask another manager.'],
    'your own link' => [fn (): null => null, 'POST', '/settings/members/:sam/link', [], 'member', 'You cannot do this to your own account. Ask another manager.'],
    'your own two factor login' => [fn (): null => null, 'DELETE', '/settings/members/:sam/two-factor', [], 'member', 'You cannot do this to your own account. Ask another manager.'],
    'the payer' => [fn ($test) => $test->household->update(['payer_id' => $test->alex->id]), 'POST', '/settings/members/:alex/deactivate', ['last_month' => '2026-12'], 'member', 'The member who pays the bills must stay an active manager. Choose another payer first.'],
    'the last manager' => [fn ($test) => $test->alex->forceFill(['role' => MemberRole::Contributor])->save(), 'POST', '/settings/members/:sam/deactivate', ['last_month' => '2026-12'], 'member', 'The household needs at least one active manager. Make someone else a manager first.'],
    'a last month before a closed one' => [fn ($test) => closedMonth($test, '2026-12-01'), 'POST', '/settings/members/:kim/deactivate', ['last_month' => '2026-11'], 'member', 'The last contributing month cannot be before the latest closed month.'],
    'a received transfer after the last month' => [function ($test): void {
        // The factory's December, with Alex on a share.
        $month = CostMonth::factory()->for($test->household)->create();
        $month->participants()->where('user_id', $test->alex->id)->sole()->update(['received_at' => now()]);
    }, 'POST', '/settings/members/:alex/deactivate', ['last_month' => '2026-11'], 'member', 'The transfer of Alex for 2026-12 is marked as received. Remove the mark before changing the contribution.'],
    'a last month that has not come' => [fn (): null => null, 'POST', '/settings/members/:kim/deactivate', ['last_month' => '2030-12'], 'last_month', 'The last contributing month cannot be after 2026-12.'],
    'no last month' => [fn (): null => null, 'POST', '/settings/members/:kim/deactivate', [], 'last_month', 'The last month field is required.'],
]);

it('lets a member contribute until the latest stored month when that is later than this one', function (): void {
    closedMonth($this, '2027-02-01');

    manages($this->sam)->get('/settings/members')->assertInertia(fn (Assert $page): Assert => $page->where('latestLastMonth', '2027-02'));
});

it('leaves nothing of a new member who would change a received transfer', function (string $locale, string $message, array $with): void {
    $this->sam->update(['locale' => $locale]);
    $rent = CostItem::factory()->for($this->household)->for(CostGroup::factory()->for($this->household), 'group')->create();
    CostItemVersion::factory()->for($rent, 'item')->create(['amount_minor' => 1040000, 'split_rule' => SplitRule::Equal, 'valid_from' => '2026-08-01']);
    $december = resolve(MonthOpener::class)->open($this->household->fresh(), CarbonImmutable::parse('2026-12-01'));
    $december->participants()->sole()->update(['received_at' => now()]);
    $counts = fn (): array => [User::query()->count(), MemberContribution::query()->count(), MemberIncome::query()->count(), MemberLink::query()->count(), MemberNotice::query()->count(), Audit::query()->count(), $december->participants()->count()];
    $before = $counts();

    manages($this->sam)->post('/settings/members', newMember(['month' => '2026-12', ...$with]))
        ->assertRedirect('/settings/members')->assertSessionHasErrors(['member' => $message]);

    expect($counts())->toBe($before);
})->with([
    'in English' => ['en', 'The transfer of Alex for 2026-12 is marked as received, and this change would give it another amount. Remove the mark first, or let the change start after that month.'],
    'in Swedish' => ['sv', 'Överföringen från Alex för 2026-12 är markerad som mottagen, och ändringen skulle ge den ett annat belopp. Ta bort markeringen först, eller låt ändringen börja gälla efter den månaden.'],
])->with([
    'with a fixed amount' => [['amount_minor' => 180000]],
    'on a share' => [['kind' => 'share', 'amount_minor' => null, 'income_minor' => 2500000]],
]);

it('refuses a link for a deactivated member', function (): void {
    $this->kim->forceFill(['deactivated_at' => now()])->save();

    manages($this->sam)->post('/settings/members/'.$this->kim->id.'/link')
        ->assertSessionHasErrors(['member' => 'The member is deactivated. Reactivate them first.']);
    manages($this->sam)->get('/settings/members')->assertInertia(fn (Assert $page): Assert => $page->missingFlash('memberLink'));
});

it('is closed to contributors', function (): void {
    manages($this->kim)->get('/settings/members')->assertForbidden();

    foreach (memberChanges() as [$method, $path, $data]) {
        manages($this->kim)->call($method, str_replace(':kim', (string) $this->alex->id, $path), $data)->assertForbidden();
    }

    expect($this->household->members()->count())->toBe(3);
});

it('knows nobody of another household', function (): void {
    foreach (memberChanges() as $name => [$method, $path, $data]) {
        if ($name !== 'add') {
            manages($this->sam)->call($method, str_replace(':kim', (string) $this->stranger->id, $path), $data)->assertNotFound();
        }
    }

    // Longer than a bigint, which would fail in the database.
    manages($this->sam)->post('/settings/members/99999999999999999999/link')->assertNotFound();
});

it('shows a notice until it is dismissed', function (): void {
    manages($this->sam)->post('/settings/members/'.$this->kim->id.'/link');
    manages($this->sam)->post('/settings/members/'.$this->alex->id.'/link');

    $notice = MemberNotice::query()->where('user_id', $this->kim->id)->sole();
    $theirs = MemberNotice::query()->where('user_id', $this->alex->id)->sole();

    // On every page of the person concerned, a contributor here, and on nobody else's.
    foreach (['/settings/profile', '/settings/appearance'] as $path) {
        $this->actingAs($this->kim)->get($path)->assertInertia(fn (Assert $page): Assert => $page
            ->where('notices', [['id' => $notice->id, 'kind' => 'link_created', 'by' => 'Sam', 'created_at' => '2026-12-17T10:00:00+01:00']]));
    }

    $this->actingAs($this->sam)->get('/settings/profile')->assertInertia(fn (Assert $page): Assert => $page->where('notices', []));

    // One that comes after the page was opened is not seen yet.
    $later = MemberNotice::factory()->create(['user_id' => $this->kim->id, 'by_user_id' => null, 'kind' => MemberEvent::AccountChanged]);

    $this->actingAs($this->kim)->from('/settings/profile')->post('/settings/notices/seen', ['ids' => [$notice->id, $theirs->id]])
        ->assertRedirect('/settings/profile');

    expect($notice->fresh()->seen_at?->equalTo(now()))->toBeTrue()
        ->and($later->fresh()->seen_at)->toBeNull()
        ->and($theirs->fresh()->seen_at)->toBeNull();

    $this->actingAs($this->kim)->get('/settings/profile')->assertInertia(fn (Assert $page): Assert => $page
        ->has('notices', 1)
        ->where('notices.0.id', $later->id)
        ->where('notices.0.by', null));
});

it('refuses to dismiss what is no list of ids', function (mixed $ids): void {
    $this->actingAs($this->kim)->post('/settings/notices/seen', ['ids' => $ids])->assertSessionHasErrors();
})->with(['nothing' => [null], 'text' => ['1'], 'an id too long for the database' => [['99999999999999999999']], 'a word' => [['abc']]]);

it('gives nobody a notice of what they did to their own account', function (): void {
    manages($this->sam)->patch('/settings/members/'.$this->sam->id.'/account', memberAccount(['name' => 'Sam', 'email' => 'sam.new@example.com', 'role' => 'manager']))->assertSessionHasNoErrors();

    expect($this->sam->fresh()->email)->toBe('sam.new@example.com')
        ->and(MemberNotice::query()->count())->toBe(0);
});
