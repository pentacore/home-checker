<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;

// The app has no public page: guests land on the login page through the auth middleware of the dashboard.
Route::redirect('/', '/dashboard')->name('home');

Route::middleware(['auth', 'verified'])->group(function (): void {
    Route::inertia('dashboard', 'Dashboard')->name('dashboard');
});

require __DIR__.'/settings.php';
