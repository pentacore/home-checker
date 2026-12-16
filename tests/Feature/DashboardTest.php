<?php

declare(strict_types=1);

use App\Models\User;

it('redirects guests to the login page', function (): void {
    $this->get('/dashboard')->assertRedirect('/login');
});

it('lets authenticated users visit the dashboard', function (): void {
    $this->actingAs(User::factory()->create())
        ->get('/dashboard')
        ->assertOk();
});
