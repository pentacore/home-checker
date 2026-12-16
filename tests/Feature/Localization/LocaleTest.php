<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;

it('shares the Swedish locale and translations with a Swedish user', function (): void {
    $this->actingAs(User::factory()->create(['locale' => 'sv']))
        ->get('/dashboard')
        ->assertOk()
        ->assertInertia(fn (Assert $page): Assert => $page
            ->where('locale', 'sv')
            ->where('translations.Log in', 'Logga in'));
});

it('shares the English locale and translations with an English user', function (): void {
    $this->actingAs(User::factory()->create(['locale' => 'en']))
        ->get('/dashboard')
        ->assertOk()
        ->assertInertia(fn (Assert $page): Assert => $page
            ->where('locale', 'en')
            ->where('translations.Log in', 'Log in'));
});

it('sets the application locale from the user', function (): void {
    $this->actingAs(User::factory()->create(['locale' => 'sv']))->get('/dashboard');

    expect(app()->getLocale())->toBe('sv');

    $this->actingAs(User::factory()->create(['locale' => 'en']))->get('/dashboard');

    expect(app()->getLocale())->toBe('en');
});

it('falls back to the default locale for an unsupported value', function (): void {
    config(['app.default_locale' => 'en']);

    $user = User::factory()->create();
    DB::table('users')->where('id', $user->id)->update(['locale' => 'de']);

    $this->actingAs($user->refresh())
        ->get('/dashboard')
        ->assertOk()
        ->assertInertia(fn (Assert $page): Assert => $page
            ->where('locale', 'en')
            ->where('translations.Log in', 'Log in'));

    expect(app()->getLocale())->toBe('en');
});

it('gives a guest the configured default locale', function (): void {
    config(['app.default_locale' => 'sv']);

    $this->get('/login')
        ->assertOk()
        ->assertInertia(fn (Assert $page): Assert => $page
            ->where('locale', 'sv')
            ->where('translations.Log in', 'Logga in'));

    config(['app.default_locale' => 'en']);

    $this->get('/login')
        ->assertInertia(fn (Assert $page): Assert => $page
            ->where('locale', 'en')
            ->where('translations.Log in', 'Log in'));
});

it('never carries one user locale over to the next request', function (): void {
    $swedish = User::factory()->create(['locale' => 'sv']);
    $english = User::factory()->create(['locale' => 'en']);

    $this->actingAs($swedish)->get('/dashboard')->assertInertia(
        fn (Assert $page): Assert => $page->where('locale', 'sv'),
    );

    $this->actingAs($english)->get('/dashboard')->assertInertia(
        fn (Assert $page): Assert => $page
            ->where('locale', 'en')
            ->where('translations.Log in', 'Log in'),
    );

    // A guest after a Swedish user must not inherit Swedish, and vice versa.
    config(['app.default_locale' => 'en']);
    $this->actingAs($swedish)->get('/dashboard');
    resolve('auth')->forgetGuards();

    $this->get('/login')->assertInertia(
        fn (Assert $page): Assert => $page->where('locale', 'en'),
    );
});

it('shares only the signed in user, never another user or their locale', function (): void {
    $other = User::factory()->create(['locale' => 'en', 'email' => 'other@example.com']);
    $user = User::factory()->create(['locale' => 'sv']);

    $this->actingAs($user)
        ->get('/dashboard')
        ->assertInertia(fn (Assert $page): Assert => $page
            ->where('auth.user.id', $user->id)
            ->where('locale', 'sv')
            ->missing('translations.Sign in as someone else'));

    $content = $this->actingAs($user)->get('/dashboard')->getContent();

    expect($content)->not->toContain($other->email);
});

it('shares the translations as the full key and value object of the current locale', function (): void {
    $english = json_decode((string) file_get_contents(base_path('lang/en.json')), true, flags: JSON_THROW_ON_ERROR);
    $swedish = json_decode((string) file_get_contents(base_path('lang/sv.json')), true, flags: JSON_THROW_ON_ERROR);

    $this->actingAs(User::factory()->create(['locale' => 'sv']))
        ->get('/dashboard')
        ->assertInertia(fn (Assert $page): Assert => $page->where('translations', $swedish));

    $this->actingAs(User::factory()->create(['locale' => 'en']))
        ->get('/dashboard')
        ->assertInertia(fn (Assert $page): Assert => $page->where('translations', $english));
});
