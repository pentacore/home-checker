<?php

declare(strict_types=1);

use App\Models\User;

it('redirects the root to the dashboard', function (): void {
    $this->actingAs(User::factory()->create())
        ->get('/')
        ->assertRedirect('/dashboard');

    expect(route('home', absolute: false))->toBe('/');
});

it('sends a guest from the root on to the login page', function (): void {
    $this->followingRedirects()->get('/')->assertOk();

    $this->get('/dashboard')->assertRedirect('/login');
});
