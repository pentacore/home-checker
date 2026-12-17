<?php

declare(strict_types=1);

use App\Http\Controllers\Api\AuditController;
use App\Http\Controllers\Api\HouseholdController;
use App\Http\Controllers\Api\MeController;
use App\Http\Controllers\Api\MemberIncomeController;
use App\Http\Middleware\SetLocale;
use Illuminate\Support\Facades\Route;

// Prefixed `api/v1` in bootstrap/app.php. Route names are stable: each becomes an MCP tool name.
// SetLocale comes after authentication on purpose: it needs the user, and the `api` group runs before auth.
Route::middleware(['auth:sanctum', SetLocale::class])->group(function (): void {
    Route::get('me', [MeController::class, 'show'])->middleware('ability:read')->name('me.show');
    Route::patch('me', [MeController::class, 'update'])->middleware('ability:update')->name('me.update');

    Route::get('household', [HouseholdController::class, 'show'])->middleware('ability:read')->name('household.show');
    Route::patch('household', [HouseholdController::class, 'update'])->middleware('ability:update')->name('household.update');

    Route::get('members/{member}/incomes', [MemberIncomeController::class, 'index'])
        ->where('member', '[0-9]{1,18}')
        ->middleware('ability:read')
        ->name('member-incomes.index');
    Route::post('members/{member}/incomes', [MemberIncomeController::class, 'store'])
        ->where('member', '[0-9]{1,18}')
        ->middleware('ability:create')
        ->name('member-incomes.store');

    Route::get('audit', [AuditController::class, 'index'])->middleware('ability:read')->name('audit.index');
});
