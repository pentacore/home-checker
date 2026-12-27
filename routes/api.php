<?php

declare(strict_types=1);

use App\Costs\MonthKey;
use App\Http\Controllers\Api\AmortisationRuleController;
use App\Http\Controllers\Api\AmortisationStatusController;
use App\Http\Controllers\Api\AuditController;
use App\Http\Controllers\Api\CategoryController;
use App\Http\Controllers\Api\ContactController;
use App\Http\Controllers\Api\CostGroupController;
use App\Http\Controllers\Api\CostItemController;
use App\Http\Controllers\Api\CostItemVersionController;
use App\Http\Controllers\Api\ForecastController;
use App\Http\Controllers\Api\HouseholdController;
use App\Http\Controllers\Api\InvoiceImportController;
use App\Http\Controllers\Api\LedgerBalanceController;
use App\Http\Controllers\Api\LedgerEntryController;
use App\Http\Controllers\Api\LedgerPartyController;
use App\Http\Controllers\Api\MeController;
use App\Http\Controllers\Api\MemberContributionController;
use App\Http\Controllers\Api\MemberController;
use App\Http\Controllers\Api\MemberIncomeController;
use App\Http\Controllers\Api\MonthController;
use App\Http\Controllers\Api\MonthLineController;
use App\Http\Controllers\Api\MonthTransferController;
use App\Http\Controllers\Api\MortgageActualController;
use App\Http\Controllers\Api\MortgageController;
use App\Http\Controllers\Api\MortgagePartController;
use App\Http\Controllers\Api\MortgagePartTermController;
use App\Http\Controllers\Api\MortgageProjectionController;
use App\Http\Controllers\Api\MortgageScenarioController;
use App\Http\Controllers\Api\MyContributionController;
use App\Http\Controllers\Api\MyLedgerController;
use App\Http\Controllers\Api\MyTransferController;
use App\Http\Controllers\Api\Personal;
use App\Http\Controllers\Api\Personal\CardMarkController;
use App\Http\Controllers\Api\Personal\CollectedDebtController;
use App\Http\Controllers\Api\Personal\DebtBalanceController;
use App\Http\Controllers\Api\Personal\DebtController;
use App\Http\Controllers\Api\Personal\DebtHistoryController;
use App\Http\Controllers\Api\Personal\DebtLoanBalanceController;
use App\Http\Controllers\Api\Personal\DebtLoanController;
use App\Http\Controllers\Api\Personal\DebtLoanTermsController;
use App\Http\Controllers\Api\Personal\DebtMoveController;
use App\Http\Controllers\Api\Personal\DebtPaidController;
use App\Http\Controllers\Api\Personal\DebtPaymentController;
use App\Http\Controllers\Api\Personal\DebtPlanController;
use App\Http\Controllers\Api\Personal\DebtRateController;
use App\Http\Controllers\Api\Personal\DebtTrialController;
use App\Http\Controllers\Api\Personal\ExpenseController;
use App\Http\Controllers\Api\Personal\ExpenseSharingController;
use App\Http\Controllers\Api\Personal\LoanInstalmentController;
use App\Http\Controllers\Api\Personal\OlderBalanceController;
use App\Http\Controllers\Api\Personal\OverviewController;
use App\Http\Controllers\Api\Personal\PayController;
use App\Http\Controllers\Api\Personal\PaymentController;
use App\Http\Controllers\Api\Personal\PaymentPriceController;
use App\Http\Controllers\Api\Personal\ShareController;
use App\Http\Controllers\Api\Personal\SharedController;
use App\Http\Controllers\Api\PropertyController;
use App\Http\Controllers\Api\PropertyValuationController;
use App\Http\Controllers\Api\StatisticsController;
use App\Http\Controllers\Api\UtilityReadingController;
use App\Http\Middleware\EnforceRole;
use App\Http\Middleware\SetLocale;
use Illuminate\Support\Facades\Route;

// Prefixed `api/v1` in bootstrap/app.php. Route names are stable: each becomes an MCP tool name.
// SetLocale comes after authentication on purpose: it needs the user, and the `api` group runs before auth.
// EnforceRole closes every route to contributors that RouteAccess does not open: a new route needs a line there.
// `throttle:api` counts every request of a token (or session member) together with its `/mcp` requests (App\Api\RateLimits).
Route::middleware(['auth:sanctum', SetLocale::class, EnforceRole::class, 'throttle:api'])->group(function (): void {
    Route::get('me', [MeController::class, 'show'])->middleware('ability:read')->name('me.show');
    Route::patch('me', [MeController::class, 'update'])->middleware('ability:update')->name('me.update');

    // What concerns the caller, whatever their role: nothing here takes an id or tells of anyone else's figures.
    Route::get('me/contributions', [MyContributionController::class, 'index'])->middleware('ability:read')->name('my-contributions.index');
    Route::get('me/transfers', [MyTransferController::class, 'index'])->middleware('ability:read')->name('my-transfers.index');
    Route::get('me/ledger/entries', [MyLedgerController::class, 'entries'])->middleware('ability:read')->name('my-ledger-entries.index');
    Route::get('me/ledger/balances', [MyLedgerController::class, 'balances'])->middleware('ability:read')->name('my-ledger-balances.index');

    // The caller's own page, for contributors too, and what others share with them of theirs. `personal` is asked for first,
    // besides the usual ability of each. The ids of payments, debts, pay, lines and what belongs to them are
    // UUIDs, which their bindings check.
    Route::prefix('me/personal')->middleware('ability:personal')->group(function (): void {
        Route::get('months', [Personal\MonthController::class, 'index'])->middleware('ability:read')->name('personal-months.index');
        Route::post('months', [Personal\MonthController::class, 'store'])->middleware('ability:create')->name('personal-months.store');
        Route::get('months/{month}', [Personal\MonthController::class, 'show'])
            ->where('month', MonthKey::ROUTE_PATTERN)
            ->middleware('ability:read')
            ->name('personal-months.show');
        Route::patch('months/{month}', [Personal\MonthController::class, 'update'])
            ->where('month', MonthKey::ROUTE_PATTERN)
            ->middleware('ability:update')
            ->name('personal-months.update');
        Route::post('months/{month}/close', [Personal\MonthController::class, 'close'])
            ->where('month', MonthKey::ROUTE_PATTERN)
            ->middleware('ability:update')
            ->name('personal-months.close');
        Route::post('months/{month}/reopen', [Personal\MonthController::class, 'reopen'])
            ->where('month', MonthKey::ROUTE_PATTERN)
            ->middleware('ability:update')
            ->name('personal-months.reopen');
        Route::post('months/{month}/lines', [Personal\MonthLineController::class, 'store'])
            ->where('month', MonthKey::ROUTE_PATTERN)
            ->middleware('ability:create')
            ->name('personal-month-lines.store');
        Route::patch('months/{month}/lines/{personalLine}', [Personal\MonthLineController::class, 'update'])
            ->where('month', MonthKey::ROUTE_PATTERN)
            ->middleware('ability:update')
            ->name('personal-month-lines.update');
        Route::delete('months/{month}/lines/{personalLine}', [Personal\MonthLineController::class, 'destroy'])
            ->where('month', MonthKey::ROUTE_PATTERN)
            ->middleware('ability:delete')
            ->name('personal-month-lines.destroy');
        Route::post('months/{month}/debt-payments', [DebtPaymentController::class, 'store'])
            ->where('month', MonthKey::ROUTE_PATTERN)
            ->middleware('ability:create')
            ->name('personal-debt-payments.store');
        // It changes the line of the debt or adds one, so it asks for both.
        Route::put('months/{month}/debts/{debt}/paid', [DebtPaidController::class, 'update'])
            ->where('month', MonthKey::ROUTE_PATTERN)
            ->middleware(['ability:create', 'ability:update'])
            ->name('personal-debt-paid.update');
        Route::get('coming', [Personal\MonthController::class, 'coming'])->middleware('ability:read')->name('personal-coming.index');

        Route::get('payments', [PaymentController::class, 'index'])->middleware('ability:read')->name('personal-payments.index');
        Route::post('payments', [PaymentController::class, 'store'])->middleware('ability:create')->name('personal-payments.store');
        Route::patch('payments/{payment}', [PaymentController::class, 'update'])
            ->middleware('ability:update')
            ->name('personal-payments.update');
        Route::delete('payments/{payment}', [PaymentController::class, 'destroy'])
            ->middleware('ability:delete')
            ->name('personal-payments.destroy');
        Route::post('payments/{payment}/prices', [PaymentPriceController::class, 'store'])
            ->middleware('ability:create')
            ->name('personal-payment-prices.store');
        Route::delete('payments/{payment}/prices/{price}', [PaymentPriceController::class, 'destroy'])
            ->middleware('ability:delete')
            ->name('personal-payment-prices.destroy');

        Route::get('debts', [DebtController::class, 'index'])->middleware('ability:read')->name('personal-debts.index');
        Route::post('debts', [DebtController::class, 'store'])->middleware('ability:create')->name('personal-debts.store');
        // `history` is no id of a debt, so it comes before them.
        Route::get('debts/history', [DebtHistoryController::class, 'index'])->middleware('ability:read')->name('personal-debts.history');
        Route::get('debts/{debt}/history', [DebtHistoryController::class, 'show'])->middleware('ability:read')->name('personal-debt-history.show');
        Route::post('debts/{debt}/older-balances', [OlderBalanceController::class, 'store'])
            ->middleware('ability:create')
            ->name('personal-debt-older-balances.store');
        Route::delete('debts/{debt}/older-balances/{olderBalance}', [OlderBalanceController::class, 'destroy'])
            ->middleware('ability:delete')
            ->name('personal-debt-older-balances.destroy');
        Route::get('debts/{debt}', [DebtController::class, 'show'])->middleware('ability:read')->name('personal-debts.show');
        Route::patch('debts/{debt}', [DebtController::class, 'update'])->middleware('ability:update')->name('personal-debts.update');
        Route::delete('debts/{debt}', [DebtController::class, 'destroy'])->middleware('ability:delete')->name('personal-debts.destroy');
        // A POST that only reads, as the next: the amounts are in the body, never in an address that is logged.
        Route::post('debts/instalment', LoanInstalmentController::class)->middleware('ability:read')->name('personal-debt-instalment.show');
        // A POST that only reads: the amounts it tries are in the body, never in an address that is logged.
        Route::post('debts/{debt}/try', DebtTrialController::class)->middleware('ability:read')->name('personal-debts.try');
        Route::post('debts/{debt}/balances', [DebtBalanceController::class, 'store'])
            ->middleware('ability:create')
            ->name('personal-debt-balances.store');
        Route::delete('debts/{debt}/balances/{debtBalance}', [DebtBalanceController::class, 'destroy'])
            ->middleware('ability:delete')
            ->name('personal-debt-balances.destroy');
        Route::post('debts/{debt}/rates', [DebtRateController::class, 'store'])
            ->middleware('ability:create')
            ->name('personal-debt-rates.store');
        Route::delete('debts/{debt}/rates/{debtRate}', [DebtRateController::class, 'destroy'])
            ->middleware('ability:delete')
            ->name('personal-debt-rates.destroy');
        Route::post('debts/{debt}/plans', [DebtPlanController::class, 'store'])
            ->middleware('ability:create')
            ->name('personal-debt-plans.store');
        Route::delete('debts/{debt}/plans/{debtPlan}', [DebtPlanController::class, 'destroy'])
            ->middleware('ability:delete')
            ->name('personal-debt-plans.destroy');
        // Several loans with one payment for all.
        Route::post('collected-debts', [CollectedDebtController::class, 'store'])
            ->middleware('ability:create')
            ->name('personal-collected-debts.store');
        Route::post('debts/{debt}/loans', [DebtLoanController::class, 'store'])
            ->middleware('ability:create')
            ->name('personal-debt-loans.store');
        Route::patch('debts/{debt}/loans/{debtLoan}', [DebtLoanController::class, 'update'])
            ->middleware('ability:update')
            ->name('personal-debt-loans.update');
        Route::delete('debts/{debt}/loans/{debtLoan}', [DebtLoanController::class, 'destroy'])
            ->middleware('ability:delete')
            ->name('personal-debt-loans.destroy');
        Route::post('debts/{debt}/loan-balances', [DebtLoanBalanceController::class, 'store'])
            ->middleware('ability:create')
            ->name('personal-debt-loan-balances.store');
        Route::delete('debts/{debt}/loans/{debtLoan}/balances/{loanBalance}', [DebtLoanBalanceController::class, 'destroy'])
            ->middleware('ability:delete')
            ->name('personal-debt-loan-balances.destroy');
        Route::post('debts/{debt}/loans/{debtLoan}/terms', [DebtLoanTermsController::class, 'store'])
            ->middleware('ability:create')
            ->name('personal-debt-loan-terms.store');
        Route::delete('debts/{debt}/loans/{debtLoan}/terms/{loanTerms}', [DebtLoanTermsController::class, 'destroy'])
            ->middleware('ability:delete')
            ->name('personal-debt-loan-terms.destroy');
        Route::delete('debts/{debt}/moves/{moveMonth}', [DebtMoveController::class, 'destroy'])
            ->where('moveMonth', MonthKey::ROUTE_PATTERN)
            ->middleware('ability:delete')
            ->name('personal-debt-moves.destroy');

        Route::get('pay', [PayController::class, 'index'])->middleware('ability:read')->name('personal-pay.index');
        Route::post('pay', [PayController::class, 'store'])->middleware('ability:create')->name('personal-pay.store');
        Route::delete('pay/{pay}', [PayController::class, 'destroy'])
            ->middleware('ability:delete')
            ->name('personal-pay.destroy');

        // `coming` is no id of an expense: only the methods below take one.
        Route::get('expenses', [ExpenseController::class, 'index'])->middleware('ability:read')->name('personal-expenses.index');
        Route::get('expenses/coming', [ExpenseController::class, 'coming'])->middleware('ability:read')->name('personal-expenses.coming');
        Route::post('expenses', [ExpenseController::class, 'store'])->middleware('ability:create')->name('personal-expenses.store');
        Route::patch('expenses/{expense}', [ExpenseController::class, 'update'])->middleware('ability:update')->name('personal-expenses.update');
        Route::delete('expenses/{expense}', [ExpenseController::class, 'destroy'])->middleware('ability:delete')->name('personal-expenses.destroy');
        // It takes the expense away and adds an entry to the ledger, so it asks for both.
        Route::post('expenses/{expense}/share', ExpenseSharingController::class)
            ->middleware(['ability:create', 'ability:delete'])
            ->name('personal-expenses.share');
        // The entry is bound as one the caller paid, and any other is a 404.
        Route::put('ledger-entries/{entry}/card', [CardMarkController::class, 'update'])
            ->where('entry', '[0-9]{1,18}')
            ->middleware('ability:update')
            ->name('personal-card-marks.update');
        Route::get('overview', [OverviewController::class, 'show'])->middleware('ability:read')->name('personal-overview.show');

        Route::get('shares', [ShareController::class, 'index'])->middleware('ability:read')->name('personal-shares.index');
        Route::put('shares/{member}', [ShareController::class, 'update'])
            ->where('member', '[0-9]{1,18}')
            ->middleware('ability:update')
            ->name('personal-shares.update');

        // What others share with the caller: reads only. Every one with an owner asks `PersonalAccess`.
        Route::get('shared', [SharedController::class, 'index'])->middleware('ability:read')->name('personal-shared.index');
        Route::get('shared/{owner}/payments', [SharedController::class, 'payments'])
            ->where('owner', '[0-9]{1,18}')
            ->middleware('ability:read')
            ->name('personal-shared.payments');
        Route::get('shared/{owner}/months', [SharedController::class, 'months'])
            ->where('owner', '[0-9]{1,18}')
            ->middleware('ability:read')
            ->name('personal-shared.months');
        Route::get('shared/{owner}/months/{month}', [SharedController::class, 'month'])
            ->where(['owner' => '[0-9]{1,18}', 'month' => MonthKey::ROUTE_PATTERN])
            ->middleware('ability:read')
            ->name('personal-shared.month');
        Route::get('shared/{owner}/coming', [SharedController::class, 'coming'])
            ->where('owner', '[0-9]{1,18}')
            ->middleware('ability:read')
            ->name('personal-shared.coming');
        Route::get('shared/{owner}/debts', [SharedController::class, 'debts'])
            ->where('owner', '[0-9]{1,18}')
            ->middleware('ability:read')
            ->name('personal-shared.debts');
        Route::get('shared/{owner}/debts/history', [SharedController::class, 'debtsHistory'])
            ->where('owner', '[0-9]{1,18}')
            ->middleware('ability:read')
            ->name('personal-shared.debts-history');
        Route::get('shared/{owner}/debts/{sharedDebt}/history', [SharedController::class, 'debtHistory'])
            ->where('owner', '[0-9]{1,18}')
            ->middleware('ability:read')
            ->name('personal-shared.debt-history');
        Route::get('shared/{owner}/debts/{sharedDebt}', [SharedController::class, 'debt'])
            ->where('owner', '[0-9]{1,18}')
            ->middleware('ability:read')
            ->name('personal-shared.debt');
        Route::get('shared/{owner}/expenses', [SharedController::class, 'expenses'])
            ->where('owner', '[0-9]{1,18}')
            ->middleware('ability:read')
            ->name('personal-shared.expenses');
        Route::get('shared/{owner}/overview', [SharedController::class, 'overview'])
            ->where('owner', '[0-9]{1,18}')
            ->middleware('ability:read')
            ->name('personal-shared.overview');
    });

    Route::get('household', [HouseholdController::class, 'show'])->middleware('ability:read')->name('household.show');
    Route::patch('household', [HouseholdController::class, 'update'])->middleware('ability:update')->name('household.update');

    // Only the name and language: who can sign in, and as what, is decided in the browser.
    Route::get('members', [MemberController::class, 'index'])->middleware('ability:read')->name('members.index');
    Route::patch('members/{member}', [MemberController::class, 'update'])
        ->where('member', '[0-9]{1,18}')
        ->middleware('ability:update')
        ->name('members.update');

    Route::get('members/{member}/incomes', [MemberIncomeController::class, 'index'])
        ->where('member', '[0-9]{1,18}')
        ->middleware('ability:read')
        ->name('member-incomes.index');
    Route::post('members/{member}/incomes', [MemberIncomeController::class, 'store'])
        ->where('member', '[0-9]{1,18}')
        ->middleware('ability:create')
        ->name('member-incomes.store');
    Route::delete('member-incomes/{income}', [MemberIncomeController::class, 'destroy'])
        ->where('income', '[0-9]{1,18}')
        ->middleware('ability:delete')
        ->name('member-incomes.destroy');

    Route::get('members/{member}/contributions', [MemberContributionController::class, 'index'])
        ->where('member', '[0-9]{1,18}')
        ->middleware('ability:read')
        ->name('member-contributions.index');
    Route::put('members/{member}/contributions/{month}', [MemberContributionController::class, 'update'])
        ->where(['member' => '[0-9]{1,18}', 'month' => MonthKey::ROUTE_PATTERN])
        ->middleware('ability:update')
        ->name('member-contributions.update');
    Route::delete('members/{member}/contributions/{month}', [MemberContributionController::class, 'destroy'])
        ->where(['member' => '[0-9]{1,18}', 'month' => MonthKey::ROUTE_PATTERN])
        ->middleware('ability:delete')
        ->name('member-contributions.destroy');

    // Everyone reads the names, contributors too. A delete only marks the category as removed.
    Route::get('categories', [CategoryController::class, 'index'])->middleware('ability:read')->name('categories.index');
    Route::post('categories', [CategoryController::class, 'store'])->middleware('ability:create')->name('categories.store');
    Route::patch('categories/{category}', [CategoryController::class, 'update'])
        ->where('category', '[0-9]{1,18}')
        ->middleware('ability:update')
        ->name('categories.update');
    Route::delete('categories/{category}', [CategoryController::class, 'destroy'])
        ->where('category', '[0-9]{1,18}')
        ->middleware('ability:delete')
        ->name('categories.destroy');

    Route::get('cost-groups', [CostGroupController::class, 'index'])->middleware('ability:read')->name('cost-groups.index');
    Route::post('cost-groups', [CostGroupController::class, 'store'])->middleware('ability:create')->name('cost-groups.store');
    Route::patch('cost-groups/{group}', [CostGroupController::class, 'update'])
        ->where('group', '[0-9]{1,18}')
        ->middleware('ability:update')
        ->name('cost-groups.update');
    Route::delete('cost-groups/{group}', [CostGroupController::class, 'destroy'])
        ->where('group', '[0-9]{1,18}')
        ->middleware('ability:delete')
        ->name('cost-groups.destroy');

    Route::get('contacts', [ContactController::class, 'index'])->middleware('ability:read')->name('contacts.index');
    Route::post('contacts', [ContactController::class, 'store'])->middleware('ability:create')->name('contacts.store');
    Route::patch('contacts/{contact}', [ContactController::class, 'update'])
        ->where('contact', '[0-9]{1,18}')
        ->middleware('ability:update')
        ->name('contacts.update');
    Route::delete('contacts/{contact}', [ContactController::class, 'destroy'])
        ->where('contact', '[0-9]{1,18}')
        ->middleware('ability:delete')
        ->name('contacts.destroy');

    Route::get('ledger/parties', [LedgerPartyController::class, 'index'])->middleware('ability:read')->name('ledger-parties.index');

    Route::get('ledger/entries', [LedgerEntryController::class, 'index'])->middleware('ability:read')->name('ledger-entries.index');
    Route::get('ledger/entries/{entry}', [LedgerEntryController::class, 'show'])
        ->where('entry', '[0-9]{1,18}')
        ->middleware('ability:read')
        ->name('ledger-entries.show');
    Route::post('ledger/entries', [LedgerEntryController::class, 'store'])->middleware('ability:create')->name('ledger-entries.store');
    Route::put('ledger/entries/{entry}', [LedgerEntryController::class, 'update'])
        ->where('entry', '[0-9]{1,18}')
        ->middleware('ability:update')
        ->name('ledger-entries.update');
    Route::delete('ledger/entries/{entry}', [LedgerEntryController::class, 'destroy'])
        ->where('entry', '[0-9]{1,18}')
        ->middleware('ability:delete')
        ->name('ledger-entries.destroy');

    Route::get('ledger/balances', [LedgerBalanceController::class, 'index'])->middleware('ability:read')->name('ledger-balances.index');

    Route::get('cost-items', [CostItemController::class, 'index'])->middleware('ability:read')->name('cost-items.index');
    Route::get('cost-items/{item}', [CostItemController::class, 'show'])
        ->where('item', '[0-9]{1,18}')
        ->middleware('ability:read')
        ->name('cost-items.show');
    Route::post('cost-items', [CostItemController::class, 'store'])->middleware('ability:create')->name('cost-items.store');
    Route::patch('cost-items/{item}', [CostItemController::class, 'update'])
        ->where('item', '[0-9]{1,18}')
        ->middleware('ability:update')
        ->name('cost-items.update');
    Route::delete('cost-items/{item}', [CostItemController::class, 'destroy'])
        ->where('item', '[0-9]{1,18}')
        ->middleware('ability:delete')
        ->name('cost-items.destroy');

    Route::get('cost-items/{item}/versions', [CostItemVersionController::class, 'index'])
        ->where('item', '[0-9]{1,18}')
        ->middleware('ability:read')
        ->name('cost-item-versions.index');
    Route::post('cost-items/{item}/versions', [CostItemVersionController::class, 'store'])
        ->where('item', '[0-9]{1,18}')
        ->middleware('ability:create')
        ->name('cost-item-versions.store');
    Route::delete('cost-items/{item}/versions/{version}', [CostItemVersionController::class, 'destroy'])
        ->where(['item' => '[0-9]{1,18}', 'version' => '[0-9]{1,18}'])
        ->middleware('ability:delete')
        ->name('cost-item-versions.destroy');

    Route::get('cost-items/{item}/readings', [UtilityReadingController::class, 'index'])
        ->where('item', '[0-9]{1,18}')
        ->middleware('ability:read')
        ->name('utility-readings.index');
    // `{month}` is a `YYYY-MM`, bound to the first day of the month in AppServiceProvider; anything else is a 404.
    Route::put('cost-items/{item}/readings/{month}', [UtilityReadingController::class, 'update'])
        ->where(['item' => '[0-9]{1,18}', 'month' => MonthKey::ROUTE_PATTERN])
        ->middleware('ability:update')
        ->name('utility-readings.update');

    Route::get('months', [MonthController::class, 'index'])->middleware('ability:read')->name('months.index');
    Route::get('months/{month}', [MonthController::class, 'show'])
        ->where('month', MonthKey::ROUTE_PATTERN)
        ->middleware('ability:read')
        ->name('months.show');
    Route::post('months', [MonthController::class, 'store'])->middleware('ability:create')->name('months.store');
    Route::post('months/{month}/close', [MonthController::class, 'close'])
        ->where('month', MonthKey::ROUTE_PATTERN)
        ->middleware('ability:update')
        ->name('months.close');
    Route::post('months/{month}/reopen', [MonthController::class, 'reopen'])
        ->where('month', MonthKey::ROUTE_PATTERN)
        ->middleware('ability:update')
        ->name('months.reopen');

    Route::patch('months/{month}/transfers/{member}', [MonthTransferController::class, 'update'])
        ->where(['month' => MonthKey::ROUTE_PATTERN, 'member' => '[0-9]{1,18}'])
        ->middleware('ability:update')
        ->name('month-transfers.update');

    Route::post('months/{month}/lines', [MonthLineController::class, 'store'])
        ->where('month', MonthKey::ROUTE_PATTERN)
        ->middleware('ability:create')
        ->name('month-lines.store');
    Route::patch('months/{month}/lines/{line}', [MonthLineController::class, 'update'])
        ->where(['month' => MonthKey::ROUTE_PATTERN, 'line' => '[0-9]{1,18}'])
        ->middleware('ability:update')
        ->name('month-lines.update');
    Route::delete('months/{month}/lines/{line}', [MonthLineController::class, 'destroy'])
        ->where(['month' => MonthKey::ROUTE_PATTERN, 'line' => '[0-9]{1,18}'])
        ->middleware('ability:delete')
        ->name('month-lines.destroy');

    Route::get('invoice-imports', [InvoiceImportController::class, 'index'])->middleware('ability:read')->name('invoice-imports.index');
    Route::get('invoice-imports/{import}', [InvoiceImportController::class, 'show'])
        ->where('import', '[0-9]{1,18}')
        ->middleware('ability:read')
        ->name('invoice-imports.show');
    Route::get('invoice-imports/{import}/file', [InvoiceImportController::class, 'file'])
        ->where('import', '[0-9]{1,18}')
        ->middleware('ability:read')
        ->name('invoice-imports.file');
    // Every stored file is a paid call to the AI provider: a member's uploads are limited per minute here (also for the
    // MCP tool, whose in-process request passes this middleware) and a household's files per day in the uploader.
    Route::post('invoice-imports', [InvoiceImportController::class, 'store'])
        ->middleware(['ability:create', 'throttle:invoice-imports'])
        ->name('invoice-imports.store');
    Route::post('invoice-imports/{import}/confirm', [InvoiceImportController::class, 'confirm'])
        ->where('import', '[0-9]{1,18}')
        // Both: a confirmation changes a month's line, and can create a cost or a one-off line.
        ->middleware(['ability:create', 'ability:update'])
        ->name('invoice-imports.confirm');
    Route::delete('invoice-imports/{import}', [InvoiceImportController::class, 'destroy'])
        ->where('import', '[0-9]{1,18}')
        ->middleware('ability:delete')
        ->name('invoice-imports.destroy');

    // One property and one mortgage per household: there is no route to delete either.
    Route::get('property', [PropertyController::class, 'show'])->middleware('ability:read')->name('property.show');
    Route::put('property', [PropertyController::class, 'update'])->middleware('ability:update')->name('property.update');

    Route::get('property/valuations', [PropertyValuationController::class, 'index'])->middleware('ability:read')->name('property-valuations.index');
    Route::post('property/valuations', [PropertyValuationController::class, 'store'])->middleware('ability:create')->name('property-valuations.store');
    Route::delete('property/valuations/{valuation}', [PropertyValuationController::class, 'destroy'])
        ->where('valuation', '[0-9]{1,18}')
        ->middleware('ability:delete')
        ->name('property-valuations.destroy');

    Route::get('mortgage', [MortgageController::class, 'show'])->middleware('ability:read')->name('mortgage.show');
    Route::put('mortgage', [MortgageController::class, 'update'])->middleware('ability:update')->name('mortgage.update');

    Route::post('mortgage/parts', [MortgagePartController::class, 'store'])->middleware('ability:create')->name('mortgage-parts.store');
    Route::patch('mortgage/parts/{part}', [MortgagePartController::class, 'update'])
        ->where('part', '[0-9]{1,18}')
        ->middleware('ability:update')
        ->name('mortgage-parts.update');
    Route::delete('mortgage/parts/{part}', [MortgagePartController::class, 'destroy'])
        ->where('part', '[0-9]{1,18}')
        ->middleware('ability:delete')
        ->name('mortgage-parts.destroy');

    Route::get('mortgage/parts/{part}/terms', [MortgagePartTermController::class, 'index'])
        ->where('part', '[0-9]{1,18}')
        ->middleware('ability:read')
        ->name('mortgage-part-terms.index');
    Route::post('mortgage/parts/{part}/terms', [MortgagePartTermController::class, 'store'])
        ->where('part', '[0-9]{1,18}')
        ->middleware('ability:create')
        ->name('mortgage-part-terms.store');
    Route::delete('mortgage/parts/{part}/terms/{term}', [MortgagePartTermController::class, 'destroy'])
        ->where(['part' => '[0-9]{1,18}', 'term' => '[0-9]{1,18}'])
        ->middleware('ability:delete')
        ->name('mortgage-part-terms.destroy');

    Route::get('mortgage/parts/{part}/actuals', [MortgageActualController::class, 'index'])
        ->where('part', '[0-9]{1,18}')
        ->middleware('ability:read')
        ->name('mortgage-actuals.index');
    // `{month}` is a `YYYY-MM`, bound to the first day of the month in AppServiceProvider; anything else is a 404.
    Route::put('mortgage/parts/{part}/actuals/{month}', [MortgageActualController::class, 'update'])
        ->where(['part' => '[0-9]{1,18}', 'month' => MonthKey::ROUTE_PATTERN])
        ->middleware('ability:update')
        ->name('mortgage-actuals.update');
    Route::delete('mortgage/parts/{part}/actuals/{month}', [MortgageActualController::class, 'destroy'])
        ->where(['part' => '[0-9]{1,18}', 'month' => MonthKey::ROUTE_PATTERN])
        ->middleware('ability:delete')
        ->name('mortgage-actuals.destroy');

    Route::get('mortgage/scenarios', [MortgageScenarioController::class, 'index'])->middleware('ability:read')->name('mortgage-scenarios.index');
    Route::post('mortgage/scenarios', [MortgageScenarioController::class, 'store'])->middleware('ability:create')->name('mortgage-scenarios.store');
    Route::patch('mortgage/scenarios/{scenario}', [MortgageScenarioController::class, 'update'])
        ->where('scenario', '[0-9]{1,18}')
        ->middleware('ability:update')
        ->name('mortgage-scenarios.update');
    Route::delete('mortgage/scenarios/{scenario}', [MortgageScenarioController::class, 'destroy'])
        ->where('scenario', '[0-9]{1,18}')
        ->middleware('ability:delete')
        ->name('mortgage-scenarios.destroy');

    Route::get('mortgage/projection', [MortgageProjectionController::class, 'show'])->middleware('ability:read')->name('mortgage-projection.show');
    Route::get('mortgage/projection/compare', [MortgageProjectionController::class, 'compare'])->middleware('ability:read')->name('mortgage-projection.compare');

    // The amortisation requirement as the household's own data: rows are added and deleted, never edited, and the status is a read.
    Route::get('amortisation/rules', [AmortisationRuleController::class, 'index'])->middleware('ability:read')->name('amortisation-rules.index');
    Route::post('amortisation/rules', [AmortisationRuleController::class, 'store'])->middleware('ability:create')->name('amortisation-rules.store');
    Route::delete('amortisation/rules/{rule}', [AmortisationRuleController::class, 'destroy'])
        ->where('rule', '[0-9]{1,18}')
        ->middleware('ability:delete')
        ->name('amortisation-rules.destroy');
    Route::get('amortisation/status', [AmortisationStatusController::class, 'show'])->middleware('ability:read')->name('amortisation-status.show');

    Route::get('forecast', [ForecastController::class, 'show'])->middleware('ability:read')->name('forecast.show');

    // What the household spent, read from its closed months (and the mortgage's projection for the interest): reads only.
    Route::get('statistics/overview', [StatisticsController::class, 'overview'])->middleware('ability:read')->name('statistics.overview');
    Route::get('statistics/items', [StatisticsController::class, 'items'])->middleware('ability:read')->name('statistics.items');
    Route::get('statistics/changes', [StatisticsController::class, 'changes'])->middleware('ability:read')->name('statistics.changes');
    Route::get('statistics/year-over-year', [StatisticsController::class, 'yearOverYear'])->middleware('ability:read')->name('statistics.year-over-year');
    Route::get('statistics/utilities', [StatisticsController::class, 'utilities'])->middleware('ability:read')->name('statistics.utilities');
    Route::get('statistics/interest', [StatisticsController::class, 'interest'])->middleware('ability:read')->name('statistics.interest');
    Route::get('statistics/categories', [StatisticsController::class, 'categories'])->middleware('ability:read')->name('statistics.categories');

    Route::get('audit', [AuditController::class, 'index'])->middleware('ability:read')->name('audit.index');
});
