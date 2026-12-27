<?php

declare(strict_types=1);

namespace App\Providers;

use App\Api\RateLimits;
use App\Audit\AuditContext;
use App\Auth\ActiveUserProvider;
use App\Auth\IntendedPage;
use App\Auth\SignInStamp;
use App\Categories\Category;
use App\Costs\CostGroup;
use App\Costs\CostItem;
use App\Costs\CostItemVersion;
use App\Costs\CostMonth;
use App\Costs\CostMonthLine;
use App\Costs\CostMonthMember;
use App\Costs\Events\CostRulesChanged;
use App\Costs\Listeners\ApplyUtilityReading;
use App\Costs\Listeners\RefreshOpenMonths;
use App\Costs\MonthKey;
use App\Currency\FrankfurterRateSource;
use App\Currency\RateSource;
use App\Database\PostgresConnection;
use App\Households\Contact;
use App\Households\Household;
use App\Households\MemberContribution;
use App\Households\MemberIncome;
use App\Http\Requests\ActiveTwoFactorLoginRequest;
use App\Http\RouteAccess;
use App\Invoices\InvoiceExtractor;
use App\Invoices\InvoiceImport;
use App\Invoices\LaravelAiInvoiceExtractor;
use App\Invoices\SupplierMatch;
use App\Ledger\EntryKind;
use App\Ledger\LedgerEntry;
use App\Ledger\LedgerShare;
use App\Ledger\PartyType;
use App\Models\User;
use App\Mortgage\AmortisationRule;
use App\Mortgage\Events\MortgageActualSaved;
use App\Mortgage\Listeners\ApplyMortgageActual;
use App\Mortgage\Mortgage;
use App\Mortgage\MortgageActual;
use App\Mortgage\MortgagePart;
use App\Mortgage\MortgagePartTerm;
use App\Mortgage\MortgageScenario;
use App\Mortgage\Property;
use App\Mortgage\PropertyValuation;
use App\Personal\Debts\DebtLoan;
use App\Personal\Debts\DebtLoanBalance;
use App\Personal\Debts\DebtLoanTerms;
use App\Personal\Debts\OlderBalance;
use App\Personal\Debts\PersonalDebt;
use App\Personal\Debts\PersonalDebtBalance;
use App\Personal\Debts\PersonalDebtPlan;
use App\Personal\Debts\PersonalDebtRate;
use App\Personal\Expenses\PersonalExpense;
use App\Personal\PersonalMonth;
use App\Personal\PersonalMonthLine;
use App\Personal\PersonalPay;
use App\Personal\PersonalPayment;
use App\Personal\PersonalPaymentPrice;
use App\Sheet\OpenSpoutWorkbookReader;
use App\Sheet\WorkbookReader;
use App\Utilities\Events\UtilityReadingSaved;
use App\Utilities\UtilityReading;
use Carbon\CarbonImmutable;
use Closure;
use Dedoc\Scramble\Scramble;
use Dedoc\Scramble\Support\Generator\OpenApi;
use Dedoc\Scramble\Support\Generator\Operation;
use Dedoc\Scramble\Support\Generator\Response;
use Dedoc\Scramble\Support\Generator\SecurityScheme;
use Dedoc\Scramble\Support\RouteInfo;
use Illuminate\Auth\Events\Login;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\Request;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use InvalidArgumentException;
use Laravel\Fortify\Events\TwoFactorAuthenticationChallenged;
use Laravel\Fortify\Http\Requests\TwoFactorLoginRequest;
use Laravel\Passkeys\Passkey;
use Laravel\Passkeys\Passkeys;
use Laravel\Sanctum\PersonalAccessToken;
use Laravel\Sanctum\Sanctum;
use PDO;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(RateSource::class, FrankfurterRateSource::class);
        $this->app->bind(WorkbookReader::class, OpenSpoutWorkbookReader::class);
        $this->app->bind(InvoiceExtractor::class, LaravelAiInvoiceExtractor::class);
        $this->app->scoped(AuditContext::class);
        $this->app->bind(TwoFactorLoginRequest::class, ActiveTwoFactorLoginRequest::class);

        // Before anything asks for a connection: errors of the database never repeat the values of a row.
        Connection::resolverFor('pgsql', fn (PDO|Closure $pdo, string $database, string $prefix, array $config): PostgresConnection => new PostgresConnection($pdo, $database, $prefix, $config));
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureDefaults();
        $this->configureSignIn();
        $this->configureRouteBindings();
        $this->configureMorphMap();
        $this->configureEventListeners();
        $this->configureApiDocs();
        RateLimits::register();
    }

    /**
     * A deactivated member gets in by no way. The provider of the guard covers the password, the session, the remember
     * cookie and the password reset; a passkey and a token find their user themselves, and so does the two-factor
     * challenge (`ActiveTwoFactorLoginRequest`, bound above).
     */
    protected function configureSignIn(): void
    {
        Auth::provider('active-users', fn (Application $app, array $config): ActiveUserProvider => new ActiveUserProvider($app->make('hash'), $config['model']));

        Passkeys::authorizeLoginUsing(fn (Request $request, mixed $user): bool => $user instanceof User && $user->isActive());

        Sanctum::authenticateAccessTokensUsing(
            fn (PersonalAccessToken $token, bool $isValid): bool => $isValid && $token->tokenable instanceof User && $token->tokenable->isActive(),
        );
    }

    /**
     * A `{member}`, `{income}`, `{category}`, `{group}`, `{contact}`, `{entry}`, `{import}`, `{item}`, `{version}`, `{line}`, `{valuation}`, `{part}`, `{term}` or `{scenario}` in a route is one of the caller's own household, else the route is a 404:
     * a person or record of another household is never revealed, nor are validation errors on their data. A `{month}` is
     * not a record but the first day of a month.
     */
    protected function configureRouteBindings(): void
    {
        Route::bind('member', function (string $id): User {
            $caller = request()->user();
            throw_unless($caller instanceof User, ModelNotFoundException::class);

            return $caller->householdOrFail()->members()->findOrFail($id);
        });

        // Fortify's own route would answer 403 for the passkey of someone else and so tell that it exists. Its route has
        // no pattern, so the id is checked here: anything but a bigint would fail in PostgreSQL.
        Route::bind('passkey', function (string $id): Passkey {
            $caller = request()->user();
            throw_unless($caller instanceof User && preg_match('/^\d{1,18}$/D', $id) === 1, ModelNotFoundException::class);

            return $caller->passkeys()->findOrFail($id);
        });

        // An income is one of a member of the caller's household.
        Route::bind('income', function (string $id): MemberIncome {
            $caller = request()->user();
            throw_unless($caller instanceof User, ModelNotFoundException::class);

            return MemberIncome::query()
                ->whereIn('user_id', $caller->householdOrFail()->members()->select('id'))
                ->findOrFail($id);
        });

        Route::bind('category', function (string $id): Category {
            $caller = request()->user();
            throw_unless($caller instanceof User, ModelNotFoundException::class);

            return $caller->householdOrFail()->categories()->findOrFail($id);
        });

        Route::bind('group', function (string $id): CostGroup {
            $caller = request()->user();
            throw_unless($caller instanceof User, ModelNotFoundException::class);

            return $caller->householdOrFail()->costGroups()->findOrFail($id);
        });

        Route::bind('contact', function (string $id): Contact {
            $caller = request()->user();
            throw_unless($caller instanceof User, ModelNotFoundException::class);

            return $caller->householdOrFail()->contacts()->findOrFail($id);
        });

        // On the route about a card it is an expense the caller paid, so that no other answer tells that there is an entry.
        Route::bind('entry', function (string $id, RoutingRoute $route): LedgerEntry {
            $caller = request()->user();
            throw_unless($caller instanceof User, ModelNotFoundException::class);

            return $caller->householdOrFail()->ledgerEntries()
                ->when($route->named('personal-card-marks.update'), fn (Builder $entries): Builder => $entries
                    ->where('kind', EntryKind::Expense)
                    ->where('payer_type', PartyType::Member)
                    ->where('payer_id', $caller->id))
                ->findOrFail($id);
        });

        Route::bind('import', function (string $id): InvoiceImport {
            $caller = request()->user();
            throw_unless($caller instanceof User, ModelNotFoundException::class);

            return $caller->householdOrFail()->invoiceImports()->findOrFail($id);
        });

        Route::bind('item', function (string $id): CostItem {
            $caller = request()->user();
            throw_unless($caller instanceof User, ModelNotFoundException::class);

            return $caller->householdOrFail()->costItems()->findOrFail($id);
        });

        // A version is looked up through the item of the same route, which is bound before it, so a version of
        // another item or household is a 404 too.
        Route::bind('version', function (string $id, RoutingRoute $route): CostItemVersion {
            $item = $route->parameter('item');
            throw_unless($item instanceof CostItem, ModelNotFoundException::class);

            return $item->versions()->findOrFail($id);
        });

        // A valuation is one of the household's property, a part one of its mortgage and a term one of the part of the same
        // route, which is bound before it: a household without a property or mortgage finds none, and nothing of another
        // household or another part is ever found.
        Route::bind('valuation', function (string $id): PropertyValuation {
            $caller = request()->user();
            throw_unless($caller instanceof User, ModelNotFoundException::class);
            $property = $caller->householdOrFail()->property()->first();
            throw_unless($property instanceof Property, ModelNotFoundException::class);

            return $property->valuations()->findOrFail($id);
        });

        Route::bind('part', function (string $id): MortgagePart {
            $caller = request()->user();
            throw_unless($caller instanceof User, ModelNotFoundException::class);
            $mortgage = $caller->householdOrFail()->mortgage()->first();
            throw_unless($mortgage instanceof Mortgage, ModelNotFoundException::class);

            return $mortgage->parts()->findOrFail($id);
        });

        // A rule is one of the caller's household: a rule of another household is a 404.
        Route::bind('rule', function (string $id): AmortisationRule {
            $caller = request()->user();
            throw_unless($caller instanceof User, ModelNotFoundException::class);

            return $caller->householdOrFail()->amortisationRules()->findOrFail($id);
        });

        Route::bind('scenario', function (string $id): MortgageScenario {
            $caller = request()->user();
            throw_unless($caller instanceof User, ModelNotFoundException::class);
            $mortgage = $caller->householdOrFail()->mortgage()->first();
            throw_unless($mortgage instanceof Mortgage, ModelNotFoundException::class);

            return $mortgage->scenarios()->findOrFail($id);
        });

        Route::bind('term', function (string $id, RoutingRoute $route): MortgagePartTerm {
            $part = $route->parameter('part');
            throw_unless($part instanceof MortgagePart, ModelNotFoundException::class);

            return $part->terms()->findOrFail($id);
        });

        // A line is looked up through the month of the same route, which is bound before it, and the household of the
        // caller: a line of another month or household is a 404 too.
        Route::bind('line', function (string $id, RoutingRoute $route): CostMonthLine {
            $caller = request()->user();
            $month = $route->parameter('month');
            throw_unless($caller instanceof User && $month instanceof CarbonImmutable, ModelNotFoundException::class);

            return $caller->householdOrFail()->costMonths()->where('month', $month->toDateString())->firstOrFail()->lines()->findOrFail($id);
        });

        // What is personal is looked up through the caller alone, never through the household: someone else's is a 404 for a
        // manager too. A price is one of the payment, a line one of the month, and a balance, rate, plan or loan one of the debt, and
        // the balances and terms of a loan its own, of the same route, which are bound before it.
        // Their ids are UUIDs and their routes have no pattern: anything else is refused here, where the abilities have been
        // checked and the language is the caller's, and never reaches PostgreSQL, which would fail on it.
        // An `{owner}` is no binding: `PersonalAccess` asks for what the route shows, and a `{sharedDebt}` is one of theirs.
        Route::bind('payment', function (string $id): PersonalPayment {
            $caller = request()->user();
            throw_unless($caller instanceof User && Str::isUuid($id), ModelNotFoundException::class);

            return $caller->personalPayments()->findOrFail($id);
        });

        Route::bind('price', function (string $id, RoutingRoute $route): PersonalPaymentPrice {
            $payment = $route->parameter('payment');
            throw_unless($payment instanceof PersonalPayment && Str::isUuid($id), ModelNotFoundException::class);

            return $payment->prices()->findOrFail($id);
        });

        Route::bind('pay', function (string $id): PersonalPay {
            $caller = request()->user();
            throw_unless($caller instanceof User && Str::isUuid($id), ModelNotFoundException::class);

            return $caller->personalPays()->findOrFail($id);
        });

        Route::bind('expense', function (string $id): PersonalExpense {
            $caller = request()->user();
            throw_unless($caller instanceof User && Str::isUuid($id), ModelNotFoundException::class);

            return $caller->personalExpenses()->findOrFail($id);
        });

        Route::bind('debt', function (string $id): PersonalDebt {
            $caller = request()->user();
            throw_unless($caller instanceof User && Str::isUuid($id), ModelNotFoundException::class);

            return $caller->personalDebts()->findOrFail($id);
        });

        Route::bind('debtBalance', function (string $id, RoutingRoute $route): PersonalDebtBalance {
            $debt = $route->parameter('debt');
            throw_unless($debt instanceof PersonalDebt && Str::isUuid($id), ModelNotFoundException::class);

            return $debt->balances()->findOrFail($id);
        });

        Route::bind('olderBalance', function (string $id, RoutingRoute $route): OlderBalance {
            $debt = $route->parameter('debt');
            throw_unless($debt instanceof PersonalDebt && Str::isUuid($id), ModelNotFoundException::class);

            return $debt->olderBalances()->findOrFail($id);
        });

        Route::bind('debtRate', function (string $id, RoutingRoute $route): PersonalDebtRate {
            $debt = $route->parameter('debt');
            throw_unless($debt instanceof PersonalDebt && Str::isUuid($id), ModelNotFoundException::class);

            return $debt->rates()->findOrFail($id);
        });

        Route::bind('debtPlan', function (string $id, RoutingRoute $route): PersonalDebtPlan {
            $debt = $route->parameter('debt');
            throw_unless($debt instanceof PersonalDebt && Str::isUuid($id), ModelNotFoundException::class);

            return $debt->plans()->findOrFail($id);
        });

        Route::bind('debtLoan', function (string $id, RoutingRoute $route): DebtLoan {
            $debt = $route->parameter('debt');
            throw_unless($debt instanceof PersonalDebt && Str::isUuid($id), ModelNotFoundException::class);

            return $debt->loans()->findOrFail($id);
        });

        Route::bind('loanBalance', function (string $id, RoutingRoute $route): DebtLoanBalance {
            $loan = $route->parameter('debtLoan');
            throw_unless($loan instanceof DebtLoan && Str::isUuid($id), ModelNotFoundException::class);

            return $loan->balances()->findOrFail($id);
        });

        Route::bind('loanTerms', function (string $id, RoutingRoute $route): DebtLoanTerms {
            $loan = $route->parameter('debtLoan');
            throw_unless($loan instanceof DebtLoan && Str::isUuid($id), ModelNotFoundException::class);

            return $loan->terms()->findOrFail($id);
        });

        Route::bind('personalLine', function (string $id, RoutingRoute $route): PersonalMonthLine {
            $caller = request()->user();
            $month = $route->parameter('month');
            throw_unless($caller instanceof User && $month instanceof CarbonImmutable && Str::isUuid($id), ModelNotFoundException::class);

            return PersonalMonth::openedBy($caller, $month)->lines()->findOrFail($id);
        });

        // A `{month}` is the first day of a month given as `YYYY-MM`: anything else is a 404. The routes constrain it too. That of
        // a move is a `{moveMonth}`.
        foreach (['month', 'moveMonth'] as $parameter) {
            Route::bind($parameter, function (string $key): CarbonImmutable {
                try {
                    return MonthKey::parse($key);
                } catch (InvalidArgumentException) {
                    throw new ModelNotFoundException;
                }
            });
        }
    }

    /**
     * A change of the cost rules reaches the open months it is effective in, a saved utility reading reaches the line of
     * its utility in the open month it is for, and the bank's saved figures for the mortgage reach the Loan line likewise. A sign-in leaves its time in the session. The listeners are not discovered: they live with the costs, outside
     * `app/Listeners`.
     */
    protected function configureEventListeners(): void
    {
        Event::listen([Login::class, TwoFactorAuthenticationChallenged::class], SignInStamp::class);
        Event::listen(Login::class, IntendedPage::class);
        Event::listen(CostRulesChanged::class, RefreshOpenMonths::class);
        Event::listen(UtilityReadingSaved::class, ApplyUtilityReading::class);
        Event::listen(MortgageActualSaved::class, ApplyMortgageActual::class);
    }

    /**
     * Audit rows and Sanctum tokens point at their record by a stable alias, never by class name, and a class
     * without an alias is an error: a renamed class must not orphan the trail. Each audited model adds its alias here.
     */
    protected function configureMorphMap(): void
    {
        Relation::enforceMorphMap([
            'user' => User::class,
            'household' => Household::class,
            'member_income' => MemberIncome::class,
            'member_contribution' => MemberContribution::class,
            'contact' => Contact::class,
            'category' => Category::class,
            'cost_group' => CostGroup::class,
            'cost_item' => CostItem::class,
            'cost_item_version' => CostItemVersion::class,
            'utility_reading' => UtilityReading::class,
            'cost_month' => CostMonth::class,
            'cost_month_line' => CostMonthLine::class,
            'cost_month_member' => CostMonthMember::class,
            'ledger_entry' => LedgerEntry::class,
            'ledger_share' => LedgerShare::class,
            'invoice_import' => InvoiceImport::class,
            'supplier_match' => SupplierMatch::class,
            'property' => Property::class,
            'property_valuation' => PropertyValuation::class,
            'mortgage' => Mortgage::class,
            'mortgage_part' => MortgagePart::class,
            'mortgage_part_term' => MortgagePartTerm::class,
            'mortgage_scenario' => MortgageScenario::class,
            'mortgage_actual' => MortgageActual::class,
            'amortisation_rule' => AmortisationRule::class,
        ]);
    }

    /**
     * Configure default behaviors for production-ready applications.
     */
    protected function configureDefaults(): void
    {
        Date::use(CarbonImmutable::class);

        DB::prohibitDestructiveCommands(
            app()->isProduction(),
        );

        Password::defaults(fn (): ?Password => app()->isProduction()
            ? Password::min(12)
                ->mixedCase()
                ->letters()
                ->numbers()
                ->symbols()
                ->uncompromised()
            : null,
        );
    }

    /**
     * The API is called with a personal access token as a bearer token. What a contributor is refused is said here for
     * every operation `RouteAccess` keeps to managers, not in each controller.
     */
    protected function configureApiDocs(): void
    {
        Scramble::afterOpenApiGenerated(function (OpenApi $openApi): void {
            $openApi->secure(SecurityScheme::http('bearer'));
        });

        Scramble::configure()->withOperationTransformers(function (Operation $operation, RouteInfo $route): void {
            if (RouteAccess::isOpenToContributors($route->route->getName())) {
                return;
            }

            foreach ($operation->responses ?? [] as $response) {
                if ($response instanceof Response && (int) $response->code === 403) {
                    $response->setDescription($response->description.' Or the caller is a contributor: this operation is only for managers.');
                }
            }
        });
    }
}
