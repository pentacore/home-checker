<?php

declare(strict_types=1);

use App\Http\Controllers\Api\HouseholdController;
use App\Http\Controllers\Api\MeController;
use App\Http\Controllers\Api\MemberIncomeController;
use Illuminate\Support\Facades\Route;

// Prefixed `api/v1` in bootstrap/app.php. Route names are stable: each becomes an MCP tool name.
Route::middleware('auth:sanctum')->group(function (): void {
    Route::get('me', [MeController::class, 'show'])->middleware('ability:read')->name('me.show');
    Route::patch('me', [MeController::class, 'update'])->middleware('ability:update')->name('me.update');

    Route::get('household', [HouseholdController::class, 'show'])->middleware('ability:read')->name('household.show');
    Route::patch('household', [HouseholdController::class, 'update'])->middleware('ability:update')->name('household.update');

    Route::get('members/{user}/incomes', [MemberIncomeController::class, 'index'])
        ->whereNumber('user')
        ->middleware('ability:read')
        ->name('member-incomes.index');
    Route::post('members/{user}/incomes', [MemberIncomeController::class, 'store'])
        ->whereNumber('user')
        ->middleware('ability:create')
        ->name('member-incomes.store');
});
