<?php

declare(strict_types=1);

use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;

it('tells a signed-in person which version is running', function (): void {
    config()->set('app.version', '1.7.2');

    $this->actingAs(User::factory()->create())
        ->get('/dashboard')
        ->assertInertia(fn (Assert $page): Assert => $page->where('version', '1.7.2'));
});

it('does not tell a guest which version is running', function (): void {
    config()->set('app.version', '1.7.2');

    $this->get('/login')
        ->assertInertia(fn (Assert $page): Assert => $page->where('version', null));
});

it('is a development version outside a released image', function (): void {
    expect(config('app.version'))->toBe('dev');
});
