<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Support\Facades\Date;

it('returns validation errors in Swedish for a Swedish user', function (): void {
    $this->actingAs(User::factory()->create(['locale' => 'sv']))
        ->withSession(['auth.password_confirmed_at' => Date::now()->getTimestamp()])
        ->patch('/settings/profile', ['name' => '', 'email' => 'not-an-email'])
        ->assertSessionHasErrors([
            'name' => 'Fältet namn måste fyllas i.',
            'email' => 'Fältet e-postadress måste vara en giltig e-postadress.',
        ]);
});

it('returns validation errors in English for an English user', function (): void {
    $this->actingAs(User::factory()->create(['locale' => 'en']))
        ->withSession(['auth.password_confirmed_at' => Date::now()->getTimestamp()])
        ->patch('/settings/profile', ['name' => '', 'email' => 'not-an-email'])
        ->assertSessionHasErrors([
            'name' => 'The name field is required.',
            'email' => 'The email field must be a valid email address.',
        ]);
});

it('returns authentication failures in Swedish for a guest on the default locale', function (): void {
    config(['app.default_locale' => 'sv']);

    User::factory()->create(['email' => 'known@example.com']);

    $this->post('/login', ['email' => 'known@example.com', 'password' => 'wrong-password'])
        ->assertSessionHasErrors(['email' => 'Uppgifterna stämmer inte med våra register.']);
});
