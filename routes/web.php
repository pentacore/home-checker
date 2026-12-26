<?php

declare(strict_types=1);

use App\Costs\MonthKey;
use App\Http\Controllers\Web\AuditController;
use App\Http\Controllers\Web\CostController;
use App\Http\Controllers\Web\DashboardController;
use App\Http\Controllers\Web\ForecastController;
use App\Http\Controllers\Web\InvoiceImportController;
use App\Http\Controllers\Web\LedgerController;
use App\Http\Controllers\Web\MemberLinkController;
use App\Http\Controllers\Web\MonthController;
use App\Http\Controllers\Web\MortgageController;
use App\Http\Controllers\Web\PersonalController;
use App\Http\Controllers\Web\StatisticsController;
use App\Http\Controllers\Web\UtilityController;
use Illuminate\Support\Facades\Route;

// The app has no public page: guests land on the login page through the auth middleware of the dashboard.
Route::redirect('/', '/dashboard')->name('home');

// A one-time link to choose a password: open to guests and to anyone signed in, since it can be opened in any browser.
// `AddSecurityHeaders` keeps its address out of the referrer. The limit has a count of its own: without a prefix it would
// be shared with every other limited page, such as the change of a password.
Route::middleware('throttle:10,1,member-links')->group(function (): void {
    Route::get('join/{token}', [MemberLinkController::class, 'show'])->name('member-links.show');
    Route::post('join/{token}', [MemberLinkController::class, 'store'])->name('member-links.store');
});

Route::middleware(['auth', 'verified'])->group(function (): void {
    Route::get('dashboard', [DashboardController::class, 'show'])->name('dashboard');

    // The API owns the names `months.*`, so the pages are `month-pages.*`. `{month}` is a `YYYY-MM`, bound to the
    // first day of the month in AppServiceProvider; anything else is a 404.
    Route::get('months', [MonthController::class, 'index'])->name('month-pages.index');
    Route::get('months/{month}', [MonthController::class, 'show'])
        ->where('month', MonthKey::ROUTE_PATTERN)
        ->name('month-pages.show');

    // The API owns the names `ledger-entries.*` and `ledger-balances.*`, so the page is `ledger-pages.*`.
    Route::get('ledger', [LedgerController::class, 'index'])->name('ledger-pages.index');

    // The API owns the names `cost-*` and `utility-readings.*`, so the pages are `cost-pages.*` and `utility-pages.*`.
    Route::get('costs', [CostController::class, 'index'])->name('cost-pages.index');
    Route::get('utilities', [UtilityController::class, 'index'])->name('utility-pages.index');

    // The API owns the names `invoice-imports.*`, so the pages are `invoice-pages.*`. `{import}` is an id of the
    // household's own imports (bound in AppServiceProvider); anything else is a 404.
    Route::get('invoices', [InvoiceImportController::class, 'index'])->name('invoice-pages.index');
    Route::get('invoices/{import}', [InvoiceImportController::class, 'review'])
        ->where('import', '[0-9]{1,18}')
        ->name('invoice-pages.review');

    // The API owns the names `forecast.*` and `audit.*`, so the pages are `forecast-pages.*` and `history-pages.*`.
    Route::get('forecast', [ForecastController::class, 'index'])->name('forecast-pages.index');
    Route::get('history', [AuditController::class, 'index'])->name('history-pages.index');

    // The API owns the names `mortgage.*` and `property.*`, so the page is `mortgage-pages.index`.
    Route::get('mortgage', [MortgageController::class, 'index'])->name('mortgage-pages.index');

    // The API owns the names `statistics.*`, so the page is `statistics-pages.index`.
    Route::get('statistics', [StatisticsController::class, 'index'])->name('statistics-pages.index');

    // The API owns the names `personal-*`, so the pages are `personal-pages.*`. They are about the caller, or about someone
    // who shares with them: every one with an `{owner}` asks `PersonalAccess`.
    Route::get('personal/months/{month?}', [PersonalController::class, 'month'])
        ->where('month', MonthKey::ROUTE_PATTERN)
        ->name('personal-pages.month');
    Route::get('personal/payments', [PersonalController::class, 'payments'])->name('personal-pages.payments');
    Route::get('personal/expenses/{month?}', [PersonalController::class, 'expenses'])
        ->where('month', MonthKey::ROUTE_PATTERN)
        ->name('personal-pages.expenses');
    Route::get('personal/categories', [PersonalController::class, 'categorise'])->name('personal-pages.categories');
    Route::get('personal/debts', [PersonalController::class, 'debts'])->name('personal-pages.debts');
    Route::get('personal/debts/{debt}', [PersonalController::class, 'debt'])->name('personal-pages.debt');
    Route::get('personal/shared', [PersonalController::class, 'shared'])->name('personal-pages.shared');
    Route::get('personal/shared/{owner}/payments', [PersonalController::class, 'sharedPayments'])
        ->where('owner', '[0-9]{1,18}')
        ->name('personal-pages.shared-payments');
    Route::get('personal/shared/{owner}/months/{month?}', [PersonalController::class, 'sharedMonth'])
        ->where(['owner' => '[0-9]{1,18}', 'month' => MonthKey::ROUTE_PATTERN])
        ->name('personal-pages.shared-month');
    Route::get('personal/shared/{owner}/debts', [PersonalController::class, 'sharedDebts'])
        ->where('owner', '[0-9]{1,18}')
        ->name('personal-pages.shared-debts');
    Route::get('personal/shared/{owner}/debts/{sharedDebt}', [PersonalController::class, 'sharedDebt'])
        ->where('owner', '[0-9]{1,18}')
        ->name('personal-pages.shared-debt');
    Route::get('personal/shared/{owner}/expenses/{month?}', [PersonalController::class, 'sharedExpenses'])
        ->where(['owner' => '[0-9]{1,18}', 'month' => MonthKey::ROUTE_PATTERN])
        ->name('personal-pages.shared-expenses');
});

require __DIR__.'/settings.php';
