<?php

declare(strict_types=1);

use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;

it('renders the confirm password screen', function (): void {
    $this->actingAs(User::factory()->create())
        ->get('/user/confirm-password')
        ->assertOk()
        ->assertInertia(fn (Assert $page): Assert => $page->component('auth/ConfirmPassword'));
});

it('requires authentication to confirm a password', function (): void {
    $this->get('/user/confirm-password')->assertRedirect('/login');
});
