<?php

declare(strict_types=1);

namespace App\Providers;

use App\Audit\AuditContext;
use App\Costs\CostGroup;
use App\Costs\CostItem;
use App\Currency\FrankfurterRateSource;
use App\Currency\RateSource;
use App\Households\Household;
use App\Households\MemberIncome;
use App\Models\User;
use Carbon\CarbonImmutable;
use Dedoc\Scramble\Scramble;
use Dedoc\Scramble\Support\Generator\OpenApi;
use Dedoc\Scramble\Support\Generator\SecurityScheme;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(RateSource::class, FrankfurterRateSource::class);
        $this->app->scoped(AuditContext::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureDefaults();
        $this->configureRouteBindings();
        $this->configureMorphMap();
        $this->configureApiDocs();
    }

    /**
     * A `{member}`, `{group}` or `{item}` in a route is one of the caller's own household, else the route is a 404:
     * a person or record of another household is never revealed, nor are validation errors on their data.
     */
    protected function configureRouteBindings(): void
    {
        Route::bind('member', function (string $id): User {
            $caller = request()->user();
            throw_unless($caller instanceof User, ModelNotFoundException::class);

            return $caller->householdOrFail()->members()->findOrFail($id);
        });

        Route::bind('group', function (string $id): CostGroup {
            $caller = request()->user();
            throw_unless($caller instanceof User, ModelNotFoundException::class);

            return $caller->householdOrFail()->costGroups()->findOrFail($id);
        });

        Route::bind('item', function (string $id): CostItem {
            $caller = request()->user();
            throw_unless($caller instanceof User, ModelNotFoundException::class);

            return $caller->householdOrFail()->costItems()->findOrFail($id);
        });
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
            'cost_group' => CostGroup::class,
            'cost_item' => CostItem::class,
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
     * The API is called with a personal access token as a bearer token.
     */
    protected function configureApiDocs(): void
    {
        Scramble::afterOpenApiGenerated(function (OpenApi $openApi): void {
            $openApi->secure(SecurityScheme::http('bearer'));
        });
    }
}
