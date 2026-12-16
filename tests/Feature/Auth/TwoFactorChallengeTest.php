<?php

declare(strict_types=1);

use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Fortify\Features;

beforeEach(function (): void {
    $this->skipUnlessFortifyHas(Features::twoFactorAuthentication());
});

it('redirects the two factor challenge to login when not authenticated', function (): void {
    $this->get('/two-factor-challenge')->assertRedirect('/login');
});

it('renders the two factor challenge', function (): void {
    Features::twoFactorAuthentication([
        'confirm' => true,
        'confirmPassword' => true,
    ]);

    $user = User::factory()->withTwoFactor()->create();

    $this->post('/login', [
        'email' => $user->email,
        'password' => 'password',
    ]);

    $this->get('/two-factor-challenge')
        ->assertOk()
        ->assertInertia(fn (Assert $page): Assert => $page->component('auth/TwoFactorChallenge'));
});
