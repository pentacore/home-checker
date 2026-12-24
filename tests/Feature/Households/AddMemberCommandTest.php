<?php

declare(strict_types=1);

use App\Households\Household;
use App\Households\MemberRole;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;

it('creates a household with the first member as its payer', function (): void {
    $this->artisan('homechecker:add-member', ['name' => 'Sam', 'email' => 'sam@example.test'])
        ->expectsQuestion('Password', 'correct-horse-battery')
        ->assertSuccessful();

    $user = User::query()->where('email', 'sam@example.test')->firstOrFail();

    expect($user->name)->toBe('Sam')
        ->and($user->locale)->toBe('sv')
        ->and(Hash::check('correct-horse-battery', $user->password))->toBeTrue()
        ->and(Household::query()->count())->toBe(1)
        ->and($user->household->name)->toBe('Household')
        ->and($user->household->payer_id)->toBe($user->id);
});

it('adds a member to the given household without changing its payer', function (): void {
    $household = Household::factory()->create();
    $payer = User::factory()->create(['household_id' => $household->id]);
    $household->update(['payer_id' => $payer->id]);

    $this->artisan('homechecker:add-member', [
        'name' => 'Alex',
        'email' => 'alex@example.test',
        '--household' => $household->id,
    ])
        ->expectsQuestion('Password', 'correct-horse-battery')
        ->assertSuccessful();

    $user = User::query()->where('email', 'alex@example.test')->firstOrFail();

    expect($user->household_id)->toBe($household->id)
        ->and($user->locale)->toBe('sv')
        ->and($household->refresh()->payer_id)->toBe($payer->id)
        ->and($household->members()->count())->toBe(2);
});

it('adds a third member as a manager who does not contribute yet', function (): void {
    $household = Household::factory()->create();
    User::factory()->count(2)->create(['household_id' => $household->id]);

    $this->artisan('homechecker:add-member', [
        'name' => 'Kim',
        'email' => 'kim@example.test',
        '--household' => $household->id,
    ])
        ->expectsQuestion('Password', 'correct-horse-battery')
        ->expectsOutputToContain('Settings > Members')
        ->assertSuccessful();

    $kim = User::query()->where('email', 'kim@example.test')->sole();

    expect($household->members()->count())->toBe(3)
        ->and($kim->role)->toBe(MemberRole::Manager)
        ->and($kim->contributions()->count())->toBe(0);
});

it('refuses an unknown household', function (): void {
    $this->artisan('homechecker:add-member', [
        'name' => 'Nobody',
        'email' => 'nobody@example.test',
        '--household' => 999,
    ])
        ->expectsOutputToContain('Household 999 does not exist')
        ->assertFailed();

    expect(User::query()->where('email', 'nobody@example.test')->exists())->toBeFalse();
});

it('refuses an email that is already taken and creates no household', function (): void {
    User::factory()->create(['email' => 'taken@example.test']);

    $this->artisan('homechecker:add-member', ['name' => 'Copy', 'email' => 'taken@example.test'])
        ->expectsOutputToContain('email has already been taken')
        ->assertFailed();

    expect(Household::query()->count())->toBe(0);
});

it('creates a member whose email is already verified and who can reach the dashboard', function (): void {
    $this->artisan('homechecker:add-member', ['name' => 'Sam', 'email' => 'sam@example.test'])
        ->expectsQuestion('Password', 'correct-horse-battery')
        ->assertSuccessful();

    $user = User::query()->where('email', 'sam@example.test')->firstOrFail();

    expect($user->hasVerifiedEmail())->toBeTrue();

    $this->actingAs($user)->get('/dashboard')->assertOk();
});

it('drops a reset link that a former owner of the address left', function (): void {
    Password::broker()->createToken(new User(['email' => 'kim@example.test']));

    $this->artisan('homechecker:add-member', ['name' => 'Kim', 'email' => 'kim@example.test'])
        ->expectsQuestion('Password', 'correct-horse-battery')
        ->assertSuccessful();

    expect(DB::table('password_reset_tokens')->count())->toBe(0);
});

it('stores the email in lower case, as the sign-in looks it up, and takes no other spelling of one in use', function (): void {
    $this->artisan('homechecker:add-member', ['name' => 'Kim', 'email' => 'Kim@Example.test'])
        ->expectsQuestion('Password', 'correct-horse-battery')
        ->assertSuccessful();

    expect(User::query()->sole()->email)->toBe('kim@example.test');

    $this->artisan('homechecker:add-member', ['name' => 'Kim', 'email' => 'KIM@example.test'])->assertFailed();
});

it('refuses the address of an old account that is stored with capitals', function (): void {
    User::factory()->create(['email' => 'Kim@Example.test']);

    $this->artisan('homechecker:add-member', ['name' => 'Copy', 'email' => 'kim@example.test'])
        ->expectsOutputToContain('email has already been taken')
        ->assertFailed();

    expect(User::query()->count())->toBe(1)->and(Household::query()->count())->toBe(0);
});
