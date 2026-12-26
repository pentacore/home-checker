<?php

declare(strict_types=1);

use App\Audit\Audit;
use App\Costs\ContributionKind;
use App\Costs\CostGroup;
use App\Costs\CostItem;
use App\Costs\CostItemVersion;
use App\Costs\CostMonth;
use App\Costs\MonthCloser;
use App\Costs\MonthOpener;
use App\Costs\SplitRule;
use App\Households\ContributionEditor;
use App\Households\Exceptions\ContributionRefused;
use App\Households\Exceptions\MemberChangeRefused;
use App\Households\Household;
use App\Households\MemberContribution;
use App\Households\MemberEvent;
use App\Households\MemberIncome;
use App\Households\MemberManager;
use App\Households\MemberNotice;
use App\Households\MemberRole;
use App\Models\User;
use App\Money\Money;
use App\Personal\PersonalShare;
use App\Personal\PersonalShares;
use App\Personal\ShareLevel;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Validation\ValidationException;

beforeEach(function (): void {
    $this->travelTo('2026-12-17 10:00:00');

    $this->household = Household::factory()->create(['name' => 'Home', 'transfer_rounding_minor' => 100]);
    $this->sam = User::factory()->inHousehold($this->household)->create(['name' => 'Sam', 'locale' => 'en']);
    $this->alex = User::factory()->inHousehold($this->household)->create(['name' => 'Alex', 'email' => 'alex@example.com']);
    $this->kim = User::factory()->inHousehold($this->household)->contributor()->notContributing()->create(['name' => 'Kim', 'email' => 'kim@example.com', 'locale' => 'en']);
    $this->household->update(['payer_id' => $this->sam->id]);
    MemberIncome::factory()->for($this->sam)->create(['amount' => Money::of(3000000, 'SEK'), 'valid_from' => '2026-08-01']);
    MemberIncome::factory()->for($this->alex)->create(['amount' => Money::of(1000000, 'SEK'), 'valid_from' => '2026-08-01']);

    $this->manager = resolve(MemberManager::class);
    $this->december = CarbonImmutable::parse('2026-12-01');
});

/**
 * What a refused change must leave as it was.
 *
 * @return array<string, mixed>
 */
function memberState(): array
{
    return [
        'users' => DB::table('users')->orderBy('id')->get()->toArray(),
        'contributions' => DB::table('member_contributions')->orderBy('id')->get()->toArray(),
        'incomes' => DB::table('member_incomes')->count(),
        'tokens' => DB::table('personal_access_tokens')->count(),
        'audits' => DB::table('audits')->count(),
        'notices' => DB::table('member_notices')->count(),
    ];
}

/**
 * The change is refused with the exception and writes nothing.
 *
 * @param  class-string<Throwable>  $exception
 */
function refusesMemberChange(Closure $change, string $exception, ?string $message = null): void
{
    $before = memberState();

    expect($change)->toThrow($exception, $message)
        ->and(memberState())->toEqual($before);
}

/**
 * @return array<string, string>
 */
function memberBearer(User $user, string ...$abilities): array
{
    resolve('auth')->forgetGuards();

    return ['Authorization' => 'Bearer '.$user->createToken('t', array_values($abilities))->plainTextToken];
}

function addRobin(mixed $test, array $with = []): User
{
    return $test->manager->add(...[
        'by' => $test->sam,
        'name' => 'Robin',
        'email' => 'Robin@Example.com',
        'locale' => 'en',
        'role' => MemberRole::Contributor,
        'kind' => ContributionKind::Share,
        'from' => $test->december,
        'amount' => null,
        'income' => Money::of(2000000, 'SEK'),
        ...$with,
    ]);
}

it('adds a member with a contribution and income', function (): void {
    $month = resolve(MonthOpener::class)->open($this->household->fresh(), $this->december);

    $robin = addRobin($this)->fresh();

    expect($robin->household_id)->toBe($this->household->id)
        // Sign-in looks the address up in lower case.
        ->and($robin->email)->toBe('robin@example.com')
        ->and($robin->name)->toBe('Robin')
        ->and($robin->locale)->toBe('en')
        ->and($robin->role)->toBe(MemberRole::Contributor)
        ->and($robin->hasVerifiedEmail())->toBeTrue()
        ->and($robin->isActive())->toBeTrue()
        ->and($robin->contributions()->sole()->kind)->toBe(ContributionKind::Share)
        ->and($robin->contributions()->sole()->valid_from->toDateString())->toBe('2026-12-01')
        ->and($robin->incomes()->sole()->amount->minor)->toBe(2000000)
        ->and($month->participants()->pluck('user_id')->all())->toEqualCanonicalizing([$this->alex->id, $robin->id]);
});

it('gives a new member a password nobody knows', function (): void {
    $robin = addRobin($this);
    $max = addRobin($this, ['email' => 'max@example.com']);

    expect(Hash::isHashed($robin->password))->toBeTrue()
        ->and($robin->password)->not->toBe($max->password);

    foreach (['', 'password', 'Robin', 'robin@example.com'] as $guess) {
        expect(Hash::check($guess, $robin->password))->toBeFalse();
    }
});

it('adds a member who does not contribute, or with a fixed amount', function (): void {
    $robin = addRobin($this, ['kind' => ContributionKind::None, 'income' => null]);
    $max = addRobin($this, ['email' => 'max@example.com', 'role' => MemberRole::Manager, 'kind' => ContributionKind::Fixed, 'amount' => Money::of(150000, 'SEK'), 'income' => null]);

    expect($robin->contributions()->sole()->kind)->toBe(ContributionKind::None)
        ->and($max->contributions()->sole()->amount_minor)->toBe(150000)
        ->and($max->isManager())->toBeTrue();
});

it('adds nobody when the contribution is refused', function (): void {
    refusesMemberChange(fn (): User => addRobin($this, ['income' => null]), ContributionRefused::class, 'Robin has no income in force');

    $november = resolve(MonthOpener::class)->open($this->household->fresh(), CarbonImmutable::parse('2026-11-01'));
    resolve(MonthCloser::class)->close($november, $this->sam);

    refusesMemberChange(fn (): User => addRobin($this, ['from' => CarbonImmutable::parse('2026-11-01')]), ContributionRefused::class);
});

/**
 * December with a rent of 8 000 kronor, of which Alex has a quarter, marked as received.
 */
function receivedRent(mixed $test): CostMonth
{
    $rent = CostItem::factory()->for($test->household)->for(CostGroup::factory()->for($test->household), 'group')->create();
    CostItemVersion::factory()->for($rent, 'item')->create(['amount_minor' => 800000, 'split_rule' => SplitRule::IncomeShare, 'valid_from' => '2026-08-01']);
    $december = resolve(MonthOpener::class)->open($test->household->fresh(), $test->december);
    $december->participants()->where('user_id', $test->alex->id)->sole()->update(['received_at' => now()]);

    return $december;
}

const ALEX_IS_RECEIVED = 'The transfer of Alex for 2026-12 is marked as received, and this change would give it another amount.';

it('adds nobody who would change a received transfer', function (array $with): void {
    $december = receivedRent($this);

    refusesMemberChange(fn (): User => addRobin($this, $with), ContributionRefused::class, ALEX_IS_RECEIVED);
    expect($december->participants()->pluck('user_id')->all())->toBe([$this->alex->id]);

    addRobin($this, [...$with, 'from' => CarbonImmutable::parse('2027-01-01')]);
    addRobin($this, ['email' => 'max@example.com', 'kind' => ContributionKind::None, 'income' => null]);

    expect($december->participants()->pluck('user_id')->all())->toBe([$this->alex->id]);
})->with([
    'on a share' => [[]],
    'with a fixed amount' => [['kind' => ContributionKind::Fixed, 'amount' => Money::of(180000, 'SEK'), 'income' => null]],
]);

it('deactivates nobody whose end would change a received transfer', function (): void {
    $editor = resolve(ContributionEditor::class);
    $editor->set($this->kim, $this->december, ContributionKind::Fixed, Money::of(180000, 'SEK'));

    $december = receivedRent($this);
    $this->kim->createToken('t', ['read']);

    refusesMemberChange(fn () => $this->manager->deactivate($this->sam, $this->kim, CarbonImmutable::parse('2026-11-01')), ContributionRefused::class, ALEX_IS_RECEIVED);
    expect($this->kim->fresh()->isActive())->toBeTrue()
        ->and($december->participants()->count())->toBe(2);

    // Until the received month itself nothing changes in it.
    $this->manager->deactivate($this->sam, $this->kim, $this->december);

    // Back again, they contribute nothing until something is set: that is what can change the month.
    $this->manager->reactivate($this->sam, $this->kim);

    expect($this->kim->fresh()->isActive())->toBeTrue();

    refusesMemberChange(fn () => $editor->set($this->kim->fresh(), $this->december, ContributionKind::Fixed, Money::of(100000, 'SEK')), ContributionRefused::class, ALEX_IS_RECEIVED);
    $editor->set($this->kim->fresh(), CarbonImmutable::parse('2027-01-01'), ContributionKind::Fixed, Money::of(100000, 'SEK'));

    expect($december->participants()->where('user_id', $this->kim->id)->sole()->fixed_minor)->toBe(180000);
});

it('refuses an email someone has, however it is written', function (): void {
    $stranger = User::factory()->inHousehold(Household::factory()->create())->create(['email' => 'stranger@example.com']);

    // One from before addresses were stored in lower case.
    User::factory()->create(['email' => 'Old.Member@Example.com']);

    foreach (['alex@example.com', 'ALEX@example.com', ' Alex@Example.com ', $stranger->email, 'old.member@example.com'] as $email) {
        refusesMemberChange(fn (): User => addRobin($this, ['email' => $email]), ValidationException::class);
        refusesMemberChange(fn () => $this->manager->changeAccount($this->sam, $this->kim, $email, MemberRole::Contributor), ValidationException::class);
    }
});

it('changes the email and role of a member', function (): void {
    $this->manager->changeAccount($this->sam, $this->kim, 'Kim.New@example.com', MemberRole::Manager);

    expect($this->kim->fresh())
        ->email->toBe('kim.new@example.com')
        ->role->toBe(MemberRole::Manager)
        ->and($this->kim->fresh()->hasVerifiedEmail())->toBeTrue();

    $audit = Audit::query()->latest('id')->firstOrFail();

    expect($audit->event)->toBe('account_changed')
        ->and($audit->old_values)->toEqual(['email' => 'kim@example.com', 'role' => 'contributor'])
        ->and($audit->new_values)->toEqual(['email' => 'kim.new@example.com', 'role' => 'manager']);
});

it('changes the profile and the account in one go, each with its own trace', function (): void {
    $last = (int) Audit::query()->max('id');

    $this->manager->changeAccount($this->sam, $this->kim, 'kim.new@example.com', MemberRole::Contributor, 'Kim K', 'sv');

    $audits = Audit::query()->where('id', '>', $last)->orderBy('id')->get();

    expect($this->kim->fresh())->name->toBe('Kim K')->locale->toBe('sv')->email->toBe('kim.new@example.com')
        ->and($audits->pluck('event')->all())->toBe(['updated', 'account_changed'])
        ->and($audits[0]->old_values)->toEqual(['name' => 'Kim', 'locale' => 'en'])
        ->and($audits[0]->new_values)->toEqual(['name' => 'Kim K', 'locale' => 'sv'])
        ->and($audits[1]->old_values)->toEqual(['email' => 'kim@example.com'])
        ->and($audits[1]->new_values)->toEqual(['email' => 'kim.new@example.com'])
        ->and(MemberNotice::query()->pluck('kind')->all())->toBe([MemberEvent::AccountChanged]);

    // A name alone is nothing to tell of.
    $this->manager->changeAccount($this->sam, $this->kim, 'kim.new@example.com', MemberRole::Contributor, 'Kim', 'sv');

    expect(Audit::query()->latest('id')->firstOrFail()->new_values)->toEqual(['name' => 'Kim'])
        ->and(Audit::query()->where('id', '>', $last)->count())->toBe(3)
        ->and(MemberNotice::query()->count())->toBe(1);
});

it('writes nothing when the account is as asked already', function (): void {
    $before = memberState();

    $this->manager->changeAccount($this->sam, $this->kim, 'KIM@example.com', MemberRole::Contributor, 'Kim', 'en');
    $this->manager->removeTwoFactor($this->sam, $this->kim);
    $this->manager->reactivate($this->sam, $this->kim);

    expect(memberState())->toEqual($before);

    $this->manager->deactivate($this->sam, $this->kim, $this->december);
    $before = memberState();
    $this->travel(1)->days();
    $this->manager->deactivate($this->sam, $this->kim, $this->december);

    expect(memberState())->toEqual($before);
});

it('drops the reset links of both addresses when an email changes', function (): void {
    $old = Password::broker()->createToken($this->kim);
    $new = Password::broker()->createToken(new User(['email' => 'kim.new@example.com']));

    $this->manager->changeAccount($this->sam, $this->kim, 'Kim.New@example.com', MemberRole::Contributor);

    expect(DB::table('password_reset_tokens')->count())->toBe(0)
        ->and(Password::broker()->tokenExists($this->kim->fresh(), $old))->toBeFalse()
        ->and(Password::broker()->tokenExists($this->kim->fresh(), $new))->toBeFalse();
});

it('drops a reset link that a former owner of the address left, for a new member', function (): void {
    $token = Password::broker()->createToken(new User(['email' => 'robin@example.com']));

    $robin = addRobin($this);
    $this->post('/reset-password', ['token' => $token, 'email' => 'robin@example.com', 'password' => 'a-new-Secret-1', 'password_confirmation' => 'a-new-Secret-1']);

    expect(Hash::check('a-new-Secret-1', $robin->fresh()->password))->toBeFalse();
});

it('keeps a reset link when something else than the email changes', function (): void {
    $token = Password::broker()->createToken($this->kim);

    $this->manager->changeAccount($this->sam, $this->kim, 'kim@example.com', MemberRole::Manager);

    expect(Password::broker()->tokenExists($this->kim->fresh(), $token))->toBeTrue();
});

it('refuses to demote or deactivate yourself, the payer or the last manager', function (): void {
    $demote = fn (User $by, User $member) => $this->manager->changeAccount($by, $member, $member->email, MemberRole::Contributor);
    $deactivate = fn (User $by, User $member) => $this->manager->deactivate($by, $member, $this->december);

    foreach ([$demote, $deactivate] as $change) {
        refusesMemberChange(fn () => $change($this->alex, $this->alex), MemberChangeRefused::class, MemberChangeRefused::yourself()->getMessage());
        refusesMemberChange(fn () => $change($this->alex, $this->sam), MemberChangeRefused::class, MemberChangeRefused::payer()->getMessage());
    }

    // A manager who cannot sign in is no manager to count on.
    $this->alex->forceFill(['deactivated_at' => now()])->save();

    foreach ([$demote, $deactivate] as $change) {
        refusesMemberChange(fn () => $change($this->sam, $this->sam), MemberChangeRefused::class, MemberChangeRefused::lastManager()->getMessage());
    }

    // The email can still change.
    $this->manager->changeAccount($this->sam, $this->sam, 'sam.new@example.com', MemberRole::Manager);

    expect($this->sam->fresh()->email)->toBe('sam.new@example.com');
});

it('keeps a manager when two demote each other', function (): void {
    $robin = User::factory()->inHousehold($this->household)->notContributing()->create(['name' => 'Robin']);
    // Both were read while both were managers.
    [$alex, $staleRobin] = [$this->alex->fresh(), $robin->fresh()];

    $this->manager->changeAccount($alex, $staleRobin, $robin->email, MemberRole::Contributor);

    refusesMemberChange(fn () => $this->manager->changeAccount($staleRobin, $alex, $alex->email, MemberRole::Contributor), AuthorizationException::class);
    expect($this->alex->fresh()->isManager())->toBeTrue();
});

it('lets only an active manager of the same household change members', function (string $who): void {
    $by = match ($who) {
        'a contributor' => $this->kim,
        'a manager deactivated since' => tap($this->alex->fresh(), fn () => $this->manager->deactivate($this->sam, $this->alex, $this->december)),
        'a manager without a household' => User::factory()->create(),
    };
    $target = User::factory()->inHousehold($this->household)->notContributing()->withTwoFactor()->create();

    foreach ([
        fn (): User => addRobin($this, ['by' => $by]),
        fn () => $this->manager->changeProfile($by, $target, name: 'X'),
        fn () => $this->manager->changeAccount($by, $target, 'x@example.com', MemberRole::Contributor),
        fn () => $this->manager->removeTwoFactor($by, $target),
        fn () => $this->manager->deactivate($by, $target, $this->december),
        fn () => $this->manager->reactivate($by, $target),
    ] as $change) {
        refusesMemberChange($change, $who === 'a manager without a household' ? ModelNotFoundException::class : AuthorizationException::class);
    }
})->with(['a contributor', 'a manager deactivated since', 'a manager without a household']);

it('finds no member of another household', function (): void {
    $stranger = User::factory()->inHousehold(Household::factory()->create())->withTwoFactor()->create();

    foreach ([
        fn () => $this->manager->changeProfile($this->sam, $stranger, name: 'X'),
        fn () => $this->manager->changeAccount($this->sam, $stranger, 'x@example.com', MemberRole::Contributor),
        fn () => $this->manager->removeTwoFactor($this->sam, $stranger),
        fn () => $this->manager->deactivate($this->sam, $stranger, $this->december),
        fn () => $this->manager->reactivate($this->sam, $stranger),
    ] as $change) {
        refusesMemberChange($change, ModelNotFoundException::class);
    }
});

it('removes two factor login and passkeys of someone else', function (): void {
    $this->kim->forceFill(['two_factor_secret' => encrypt('secret'), 'two_factor_recovery_codes' => encrypt('[]'), 'two_factor_confirmed_at' => now()])->save();
    $this->kim->passkeys()->create(['name' => 'Phone', 'credential_id' => 'credential-kim', 'credential' => []]);
    $this->alex->passkeys()->create(['name' => 'Phone', 'credential_id' => 'credential-alex', 'credential' => []]);

    $this->manager->removeTwoFactor($this->sam, $this->kim);

    expect($this->kim->fresh())
        ->two_factor_secret->toBeNull()
        ->two_factor_recovery_codes->toBeNull()
        ->two_factor_confirmed_at->toBeNull()
        ->and($this->kim->passkeys()->count())->toBe(0)
        ->and($this->alex->passkeys()->count())->toBe(1);

    // One's own is removed on the security page.
    refusesMemberChange(fn () => $this->manager->removeTwoFactor($this->alex, $this->alex), MemberChangeRefused::class);
});

it('ends the contribution after the chosen month', function (): void {
    $opener = resolve(MonthOpener::class);
    $months = array_map(fn (string $month): CostMonth => $opener->open($this->household->fresh(), CarbonImmutable::parse($month)), ['2026-10-01', '2026-11-01', '2026-12-01']);
    resolve(MonthCloser::class)->close($months[0], $this->sam);

    $this->manager->deactivate($this->sam, $this->alex, CarbonImmutable::parse('2026-11-01'));

    $alex = $this->alex->fresh();

    expect($alex->isActive())->toBeFalse()
        ->and($alex->contributions()->orderBy('valid_from')->get()->map(fn (MemberContribution $version): array => [$version->valid_from->toDateString(), $version->kind->value])->all())
        ->toBe([['2000-01-01', 'share'], ['2026-12-01', 'none']])
        ->and(array_map(fn (CostMonth $month): int => $month->participants()->where('user_id', $alex->id)->count(), $months))->toBe([1, 1, 0]);
});

it('deactivates all or nothing', function (): void {
    $opener = resolve(MonthOpener::class);
    $october = $opener->open($this->household->fresh(), CarbonImmutable::parse('2026-10-01'));
    $december = $opener->open($this->household->fresh(), $this->december);
    resolve(MonthCloser::class)->close($october, $this->sam);
    $this->alex->createToken('t', ['read']);

    refusesMemberChange(fn () => $this->manager->deactivate($this->sam, $this->alex, CarbonImmutable::parse('2026-09-30')), MemberChangeRefused::class, MemberChangeRefused::lastMonthClosed()->getMessage());
    // Also for someone who contributes nothing, whose contribution has no end to refuse.
    refusesMemberChange(fn () => $this->manager->deactivate($this->sam, $this->kim, CarbonImmutable::parse('2026-09-30')), MemberChangeRefused::class);

    $december->participants()->where('user_id', $this->alex->id)->sole()->update(['received_at' => now()]);

    refusesMemberChange(fn () => $this->manager->deactivate($this->sam, $this->alex, CarbonImmutable::parse('2026-11-01')), ContributionRefused::class);

    // The latest closed month itself can be the last one.
    $december->participants()->where('user_id', $this->alex->id)->sole()->update(['received_at' => null]);
    $this->manager->deactivate($this->sam, $this->alex, CarbonImmutable::parse('2026-10-31'));

    expect($this->alex->fresh()->isActive())->toBeFalse();
});

it('takes no last month after both this one and the latest stored one', function (): void {
    $late = fn () => $this->manager->deactivate($this->sam, $this->alex, CarbonImmutable::parse('2027-01-01'));

    // The current month, without any stored, with an earlier one and with itself.
    refusesMemberChange($late, ValidationException::class, 'The last contributing month cannot be after 2026-12.');
    resolve(MonthOpener::class)->open($this->household->fresh(), CarbonImmutable::parse('2026-11-01'));
    refusesMemberChange($late, ValidationException::class, 'The last contributing month cannot be after 2026-12.');

    // A stored month that is later than the current one can be the last.
    CostMonth::factory()->for($this->household)->create(['month' => '2027-02-01', 'payer_id' => $this->sam->id]);
    refusesMemberChange(fn () => $this->manager->deactivate($this->sam, $this->alex, CarbonImmutable::parse('2027-03-01')), ValidationException::class, 'The last contributing month cannot be after 2027-02.');
    $this->manager->deactivate($this->sam, $this->alex, CarbonImmutable::parse('2027-02-28'));

    expect($this->alex->contributions()->orderByDesc('valid_from')->first()->valid_from->toDateString())->toBe('2027-03-01');
});

it('ends every sign-in at deactivation and gives none back at reactivation', function (): void {
    $this->alex->createToken('t', ['read']);
    $this->sam->createToken('t', ['read']);
    $token = Password::broker()->createToken($this->alex);
    $before = $this->alex->fresh();

    $this->travelTo(CarbonImmutable::parse('2026-12-17 11:00:00.123456'));
    $this->manager->deactivate($this->sam, $this->alex, $this->december);
    $deactivated = $this->alex->fresh();

    expect($deactivated->tokens()->count())->toBe(0)
        ->and($this->sam->tokens()->count())->toBe(1)
        ->and($deactivated->remember_token)->not->toBe($before->remember_token)
        ->and(mb_strlen((string) $deactivated->remember_token))->toBe(60)
        ->and($deactivated->password)->toBe($before->password)
        ->and($deactivated->sessions_revoked_at->equalTo(now()))->toBeTrue()
        ->and(Password::broker()->tokenExists($deactivated, $token))->toBeFalse();

    // A request that was under way when the member was deactivated can have made these since.
    $deactivated->createToken('late', ['read']);
    $lateLink = Password::broker()->createToken($deactivated);
    $deactivated->forceFill(['remember_token' => 'late'])->save();
    $this->travel(1)->days();
    $this->manager->reactivate($this->sam, $this->alex);
    $reactivated = $this->alex->fresh();

    expect($reactivated->isActive())->toBeTrue()
        ->and($reactivated->tokens()->count())->toBe(0)
        ->and($reactivated->sessions_revoked_at->equalTo($deactivated->sessions_revoked_at))->toBeTrue()
        ->and(Password::broker()->tokenExists($reactivated, $lateLink))->toBeFalse()
        ->and(mb_strlen((string) $reactivated->remember_token))->toBe(60)
        // A contribution has to be set again.
        ->and($reactivated->contributions()->orderByDesc('valid_from')->first()->kind)->toBe(ContributionKind::None);

    resolve(ContributionEditor::class)->set($reactivated, CarbonImmutable::parse('2027-01-01'), ContributionKind::Share, null);
});

it('ends the sharing to and from a member at deactivation, and only then', function (): void {
    PersonalShares::set($this->sam, $this->alex, ShareLevel::All, true);
    PersonalShares::set($this->alex, $this->kim, ShareLevel::Picked);
    PersonalShares::set($this->sam, $this->kim, ShareLevel::Picked);
    $received = receivedRent($this);

    // Refused, so nothing of it stands.
    refusesMemberChange(fn () => $this->manager->deactivate($this->sam, $this->alex, CarbonImmutable::parse('2026-11-01')), ContributionRefused::class);
    expect(PersonalShare::query()->count())->toBe(3);

    $received->participants()->update(['received_at' => null]);
    $this->manager->deactivate($this->sam, $this->alex, $this->december);

    expect(PersonalShare::query()->sole()->only(['owner_id', 'recipient_id']))->toBe(['owner_id' => $this->sam->id, 'recipient_id' => $this->kim->id]);

    $this->manager->reactivate($this->sam, $this->alex);

    expect(PersonalShare::query()->count())->toBe(1);
});

it('records the change and tells the person, without secrets', function (): void {
    request()->setUserResolver(fn (): User => $this->sam);
    $this->kim->forceFill(['two_factor_secret' => encrypt('totp-secret'), 'two_factor_recovery_codes' => encrypt('["code-1"]'), 'two_factor_confirmed_at' => now()])->save();
    $this->kim->passkeys()->create(['name' => 'Phone', 'credential_id' => 'credential-kim', 'credential' => ['publicKey' => 'pk']]);
    $secrets = [$this->kim->two_factor_secret, $this->kim->two_factor_recovery_codes, $this->kim->password, $this->kim->remember_token, 'credential-kim', 'totp-secret'];
    $lastAudit = (int) Audit::query()->max('id');

    $robin = addRobin($this, ['kind' => ContributionKind::None, 'income' => null]);
    $this->manager->changeAccount($this->sam, $this->kim, 'kim.new@example.com', MemberRole::Manager);
    $this->manager->removeTwoFactor($this->sam, $this->kim);
    $this->manager->deactivate($this->sam, $this->kim, $this->december);
    $this->manager->reactivate($this->sam, $this->kim);

    $audits = Audit::query()->where('id', '>', $lastAudit)->where('auditable_type', 'user')->orderBy('id')->get();
    $kinds = ['account_changed', 'two_factor_removed', 'deactivated', 'reactivated'];
    $written = $audits->toJson();

    expect($audits->pluck('event')->all())->toBe(['member_added', ...$kinds])
        ->and($audits->pluck('auditable_id')->all())->toBe([$robin->id, ...array_fill(0, 4, $this->kim->id)])
        ->and($audits->pluck('household_id')->unique()->all())->toBe([$this->household->id])
        ->and($audits->pluck('user_id')->unique()->all())->toBe([$this->sam->id])
        ->and($audits[0]->new_values)->toEqual(['name' => 'Robin', 'email' => 'robin@example.com', 'locale' => 'en', 'role' => 'contributor'])
        ->and($audits[2]->old_values)->toEqual(['two_factor' => true, 'passkeys' => 1])
        ->and($audits[2]->new_values)->toEqual(['two_factor' => false, 'passkeys' => 0])
        ->and($audits[3]->new_values)->toEqual(['active' => false, 'last_month' => '2026-12'])
        ->and($audits[4]->new_values)->toEqual(['active' => true]);

    foreach ([...$secrets, $robin->password, $this->kim->fresh()->remember_token] as $secret) {
        expect($written)->not->toContain((string) $secret)->not->toContain(mb_trim((string) json_encode($secret), '"'));
    }

    $notices = MemberNotice::query()->orderBy('id')->get();

    expect($notices->map(fn (MemberNotice $notice): array => [$notice->user_id, $notice->by_user_id, $notice->kind->value, $notice->seen_at])->all())->toBe([
        [$robin->id, $this->sam->id, 'member_added', null],
        ...array_map(fn (string $kind): array => [$this->kim->id, $this->sam->id, $kind, null], $kinds),
    ])->and($notices[0]->created_at->equalTo(now()))->toBeTrue();
});

it('locks the household before it writes or locks anything else', function (string $method): void {
    $this->kim->forceFill(['two_factor_secret' => encrypt('secret')])->save();
    $statements = [];
    DB::listen(function ($query) use (&$statements): void {
        if (preg_match('/^(insert|update|delete)|\bfor (update|no key update|share|key share)$/', $query->sql) === 1) {
            $statements[] = $query->sql;
        }
    });

    match ($method) {
        'add' => addRobin($this),
        'changeProfile' => $this->manager->changeProfile($this->sam, $this->kim, name: 'Kim K'),
        'changeAccount' => $this->manager->changeAccount($this->sam, $this->kim, 'new@example.com', MemberRole::Contributor),
        'removeTwoFactor' => $this->manager->removeTwoFactor($this->sam, $this->kim),
        'deactivate' => $this->manager->deactivate($this->sam, $this->kim, $this->december),
        'reactivate' => $this->manager->reactivate($this->sam, $this->alex->forceFill(['deactivated_at' => now()])),
    };

    expect($statements[0])->toStartWith('select * from "households"')->toEndWith('for update');
})->with(['add', 'changeProfile', 'changeAccount', 'removeTwoFactor', 'deactivate', 'reactivate']);

it('lists the members through the api, deactivated ones too', function (): void {
    $this->kim->forceFill(['deactivated_at' => now()])->save();
    $stranger = User::factory()->inHousehold(Household::factory()->create())->create();

    $response = $this->getJson('/api/v1/members', memberBearer($this->alex, 'read'))->assertOk()->assertExactJson(['data' => [
        ['id' => $this->sam->id, 'name' => 'Sam', 'locale' => 'en', 'role' => 'manager', 'active' => true, 'deactivated_at' => null],
        ['id' => $this->alex->id, 'name' => 'Alex', 'locale' => 'sv', 'role' => 'manager', 'active' => true, 'deactivated_at' => null],
        ['id' => $this->kim->id, 'name' => 'Kim', 'locale' => 'en', 'role' => 'contributor', 'active' => false, 'deactivated_at' => '2026-12-17T10:00:00+01:00'],
    ]]);

    expect($response->getContent())->not->toContain($stranger->name)->not->toContain('@');
});

it('changes the name and language of a member through the api', function (): void {
    $this->patchJson('/api/v1/members/'.$this->kim->id, ['name' => 'Kim K'], memberBearer($this->sam, 'update'))
        ->assertOk()
        ->assertExactJson(['data' => ['id' => $this->kim->id, 'name' => 'Kim K', 'locale' => 'en', 'role' => 'contributor', 'active' => true, 'deactivated_at' => null]]);
    $this->patchJson('/api/v1/members/'.$this->kim->id, ['locale' => 'sv'], memberBearer($this->sam, 'update'))->assertOk()->assertJsonPath('data.locale', 'sv');

    $audits = Audit::query()->where('auditable_type', 'user')->orderBy('id')->get();

    expect($audits->map(fn (Audit $audit): array => [$audit->event, $audit->auditable_id, $audit->user_id, $audit->channel, $audit->old_values, $audit->new_values])->all())->toBe([
        ['updated', $this->kim->id, $this->sam->id, 'api', ['name' => 'Kim'], ['name' => 'Kim K']],
        ['updated', $this->kim->id, $this->sam->id, 'api', ['locale' => 'en'], ['locale' => 'sv']],
    ])->and(MemberNotice::query()->count())->toBe(0);
});

it('refuses email and role through the api', function (string $field, mixed $value): void {
    $headers = memberBearer($this->sam, 'read', 'create', 'update', 'delete');
    $before = memberState();

    $this->patchJson('/api/v1/members/'.$this->kim->id, ['name' => 'Kim K', $field => $value], $headers)
        ->assertUnprocessable()
        ->assertJsonPath("errors.{$field}.0", 'The email and role of a member can only be changed in the browser, under Settings > Members.');

    expect(DB::table('users')->orderBy('id')->get()->toArray())->toEqual($before['users'])
        ->and(DB::table('audits')->count())->toBe($before['audits']);
})->with([
    'an email' => ['email', 'kim.new@example.com'],
    'a role' => ['role', 'manager'],
    'an empty email' => ['email', ''],
    'no role' => ['role', null],
]);

it('takes nothing else through the api', function (): void {
    $this->patchJson('/api/v1/members/'.$this->kim->id, [
        'name' => 'Kim K',
        'password' => 'x',
        'household_id' => 999,
        'deactivated_at' => '2026-01-01',
        'sessions_revoked_at' => null,
        'two_factor_secret' => null,
    ], memberBearer($this->sam, 'update'))->assertOk();

    $kim = $this->kim->fresh();

    expect($kim->name)->toBe('Kim K')
        ->and($kim->password)->toBe($this->kim->password)
        ->and($kim->household_id)->toBe($this->household->id)
        ->and($kim->isActive())->toBeTrue();

    foreach ([['name' => ''], ['name' => null], ['name' => str_repeat('a', 256)], ['locale' => 'de'], ['locale' => null]] as $body) {
        $this->patchJson('/api/v1/members/'.$this->kim->id, $body, memberBearer($this->sam, 'update'))->assertUnprocessable();
    }
});

it('keeps the member operations to managers of the household and to the ability', function (): void {
    $stranger = User::factory()->inHousehold(Household::factory()->create())->create();
    $url = '/api/v1/members/'.$this->alex->id;

    $this->getJson('/api/v1/members', memberBearer($this->kim, 'read'))->assertForbidden();
    $this->patchJson($url, ['name' => 'X'], memberBearer($this->kim, 'update'))->assertForbidden();
    $this->getJson('/api/v1/members', memberBearer($this->sam, 'update'))->assertForbidden();
    $this->patchJson($url, ['name' => 'X'], memberBearer($this->sam, 'read', 'create', 'delete'))->assertForbidden();
    $this->patchJson('/api/v1/members/'.$stranger->id, ['name' => 'X'], memberBearer($this->sam, 'update'))->assertNotFound();
    // Not even a mistake in the body tells that the id exists.
    $this->patchJson('/api/v1/members/'.$stranger->id, ['role' => 'manager'], memberBearer($this->sam, 'update'))->assertNotFound();

    expect($this->alex->fresh()->name)->toBe('Alex')->and($stranger->fresh()->name)->toBe($stranger->name);
});

it('tells the role and status of each member with the household and the ledger parties', function (): void {
    $this->kim->forceFill(['deactivated_at' => now()])->save();

    $this->getJson('/api/v1/household', memberBearer($this->sam, 'read'))->assertOk()
        ->assertJsonPath('data.members.0', ['id' => $this->sam->id, 'name' => 'Sam', 'locale' => 'en', 'role' => 'manager', 'active' => true])
        ->assertJsonPath('data.members.2', ['id' => $this->kim->id, 'name' => 'Kim', 'locale' => 'en', 'role' => 'contributor', 'active' => false]);
    $this->getJson('/api/v1/ledger/parties', memberBearer($this->sam, 'read'))->assertOk()
        ->assertJsonPath('data', [
            ['type' => 'member', 'id' => $this->alex->id, 'name' => 'Alex', 'active' => true],
            ['type' => 'member', 'id' => $this->kim->id, 'name' => 'Kim', 'active' => false],
            ['type' => 'member', 'id' => $this->sam->id, 'name' => 'Sam', 'active' => true],
        ]);
});
