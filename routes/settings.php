<?php

declare(strict_types=1);

use App\Http\Controllers\Settings\ProfileController;
use App\Http\Controllers\Settings\SecurityController;
use App\Http\Controllers\Web\Settings\ApiTokenController;
use App\Http\Controllers\Web\Settings\CategoryController;
use App\Http\Controllers\Web\Settings\HouseholdController;
use App\Http\Controllers\Web\Settings\MemberController;
use App\Http\Controllers\Web\Settings\NoticeController;
use App\Http\Middleware\RememberInterruptedChange;
use Illuminate\Auth\Middleware\RequirePassword;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth'])->group(function (): void {
    Route::redirect('settings', '/settings/profile')->name('settings');

    Route::get('settings/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    // The email is the login, and it stays verified when it changes, so a change asks for the password first.
    Route::patch('settings/profile', [ProfileController::class, 'update'])
        ->middleware(RequirePassword::class)
        ->name('profile.update');

    // The notices are on every page, also on those that need no verified address.
    Route::post('settings/notices/seen', [NoticeController::class, 'seen'])->name('notices.seen');
});

Route::middleware(['auth', 'verified'])->group(function (): void {
    Route::get('settings/security', [SecurityController::class, 'edit'])
        ->middleware(RequirePassword::class)
        ->name('security.edit');

    Route::put('settings/password', [SecurityController::class, 'update'])
        ->middleware('throttle:6,1')
        ->name('user-password.update');

    Route::inertia('settings/appearance', 'settings/Appearance')->name('appearance.edit');

    Route::get('settings/household', [HouseholdController::class, 'edit'])->name('household-settings.edit');
    Route::get('settings/categories', [CategoryController::class, 'edit'])->name('category-settings.edit');

    // Tokens open the API to other clients, so the page and every change on it ask for the password first.
    Route::middleware(RequirePassword::class)->group(function (): void {
        Route::get('settings/api-tokens', [ApiTokenController::class, 'index'])->name('api-tokens.index');
        Route::post('settings/api-tokens', [ApiTokenController::class, 'store'])->name('api-tokens.store');
        // At most 18 digits, as the API's ids: a longer number is no bigint and would fail in PostgreSQL.
        Route::delete('settings/api-tokens/{token}', [ApiTokenController::class, 'destroy'])
            ->where('token', '[0-9]{1,18}')
            ->name('api-tokens.destroy');
    });

    // Who can sign in, and as what: only here and never through the API, so that a leaked token cannot take over an account.
    Route::middleware([RememberInterruptedChange::class, RequirePassword::class])
        ->prefix('settings/members')
        ->name('member-settings.')
        ->controller(MemberController::class)
        ->group(function (): void {
            Route::get('/', 'index')->name('index');
            Route::post('/', 'store')->name('store');

            Route::prefix('{member}')->where(['member' => '[0-9]{1,18}'])->group(function (): void {
                Route::patch('account', 'account')->name('account');
                Route::post('link', 'link')->name('link');
                Route::delete('two-factor', 'removeTwoFactor')->name('two-factor');
                Route::post('deactivate', 'deactivate')->name('deactivate');
                Route::post('reactivate', 'reactivate')->name('reactivate');
            });
        });
});

Route::get('.well-known/passkey-endpoints', fn () => response()->json([
    'enroll' => route('security.edit'),
    'manage' => route('security.edit'),
]))->name('well-known.passkeys');
