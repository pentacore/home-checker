<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;

it('displays the profile page', function (): void {
    $this->actingAs(User::factory()->create())
        ->get('/settings/profile')
        ->assertOk();
});

it('keeps the account verified when the email address changes', function (): void {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->withSession(['auth.password_confirmed_at' => Date::now()->getTimestamp()])
        ->patch('/settings/profile', [
            'name' => 'Test User',
            'email' => 'changed@example.com',
        ])
        ->assertSessionHasNoErrors();

    expect($user->refresh()->email)->toBe('changed@example.com')
        ->and($user->email_verified_at)->not->toBeNull();
});

it('updates the profile information', function (): void {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->withSession(['auth.password_confirmed_at' => Date::now()->getTimestamp()])
        ->patch('/settings/profile', [
            'name' => 'Test User',
            'email' => 'test@example.com',
        ])
        ->assertSessionHasNoErrors()
        ->assertRedirect('/settings/profile');

    $user->refresh();

    expect($user->name)->toBe('Test User')
        ->and($user->email)->toBe('test@example.com');
});

it('stores the email in lowercase so the user can still log in', function (): void {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->withSession(['auth.password_confirmed_at' => Date::now()->getTimestamp()])
        ->patch('/settings/profile', [
            'name' => 'Test User',
            'email' => 'Test@Example.com',
        ])
        ->assertSessionHasNoErrors();

    expect($user->refresh()->email)->toBe('test@example.com');

    $this->post('/logout');

    $this->post('/login', [
        'email' => 'Test@Example.com',
        'password' => 'password',
    ]);

    $this->assertAuthenticatedAs($user);
});

it('requires the email to be unique regardless of case', function (): void {
    User::factory()->create(['email' => 'taken@example.com']);

    $user = User::factory()->create();

    $this->actingAs($user)
        ->withSession(['auth.password_confirmed_at' => Date::now()->getTimestamp()])
        ->from('/settings/profile')
        ->patch('/settings/profile', [
            'name' => 'Test User',
            'email' => 'Taken@Example.com',
        ])
        ->assertSessionHasErrors('email')
        ->assertRedirect('/settings/profile');
});

it('refuses the address of an old account that is stored with capitals, but not the own one', function (): void {
    User::factory()->create(['email' => 'Taken@Example.com']);
    $user = User::factory()->create(['email' => 'Sam@Example.com']);
    $this->actingAs($user)->withSession(['auth.password_confirmed_at' => Date::now()->getTimestamp()]);

    $this->patch('/settings/profile', ['name' => 'Sam', 'email' => 'taken@example.com'])
        ->assertSessionHasErrors(['email' => __('validation.unique', ['attribute' => __('validation.attributes.email')])]);
    $this->patch('/settings/profile', ['name' => 'Sam', 'email' => 'sam@example.com'])->assertSessionHasNoErrors();

    expect($user->fresh()->email)->toBe('sam@example.com');
});

it('keeps the verification status when the email address is unchanged', function (): void {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->withSession(['auth.password_confirmed_at' => Date::now()->getTimestamp()])
        ->patch('/settings/profile', [
            'name' => 'Test User',
            'email' => $user->email,
        ])
        ->assertSessionHasNoErrors()
        ->assertRedirect('/settings/profile');

    expect($user->refresh()->email_verified_at)->not->toBeNull();
});

it('has no way to delete an account', function (): void {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->delete('/settings/profile', ['password' => 'password'])
        ->assertStatus(405);

    $this->assertAuthenticatedAs($user);

    expect($user->fresh())->not->toBeNull();
});

it('asks for the password before the profile is changed', function (): void {
    $user = User::factory()->create(['email' => 'old@example.com', 'name' => 'Old Name']);

    $this->actingAs($user)
        ->from('/settings/profile')
        ->patch('/settings/profile', [
            'name' => 'New Name',
            'email' => 'new@example.com',
        ])
        ->assertRedirect('/user/confirm-password');

    $user->refresh();

    expect($user->email)->toBe('old@example.com')
        ->and($user->name)->toBe('Old Name')
        ->and($user->email_verified_at)->not->toBeNull();
});

it('changes the email after the password was confirmed and keeps it verified', function (): void {
    $user = User::factory()->create(['email' => 'old@example.com']);

    $this->actingAs($user)
        ->withSession(['auth.password_confirmed_at' => Date::now()->getTimestamp()])
        ->patch('/settings/profile', [
            'name' => $user->name,
            'email' => 'new@example.com',
        ])
        ->assertSessionHasNoErrors()
        ->assertRedirect('/settings/profile');

    $user->refresh();

    expect($user->email)->toBe('new@example.com')
        ->and($user->email_verified_at)->not->toBeNull();
});

it('drops the reset links of both addresses when the email changes, so none works for the next owner', function (): void {
    $kim = User::factory()->create(['email' => 'kim@example.com']);
    $token = Password::broker()->createToken($kim);
    Password::broker()->createToken(new User(['email' => 'kim.new@example.com']));

    $this->actingAs($kim)
        ->withSession(['auth.password_confirmed_at' => Date::now()->getTimestamp()])
        ->patch('/settings/profile', ['name' => 'Kim', 'email' => 'Kim.New@example.com'])
        ->assertSessionHasNoErrors();

    expect(DB::table('password_reset_tokens')->count())->toBe(0);

    $this->post('/logout');
    // The next owner, put in place without the application's own clean-up.
    $robin = User::factory()->create();
    DB::table('users')->where('id', $robin->id)->update(['email' => 'kim@example.com']);
    $this->post('/reset-password', ['token' => $token, 'email' => 'kim@example.com', 'password' => 'a-new-Secret-1', 'password_confirmation' => 'a-new-Secret-1']);

    expect(Hash::check('password', $robin->fresh()->password))->toBeTrue();
});
