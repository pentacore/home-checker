<?php

declare(strict_types=1);

/*
 * Merged over the package defaults (vendor/pentacore/laravel-typefinder
 * config/typefinder.php); set only what differs here.
 */
return [
    // resources/js/typefinder is committed so a clean checkout type-checks
    // without a generator run. Without this the generator re-adds the folder
    // to .gitignore on every run.
    'gitignore_generated' => false,
    // The ability enum lives in app/Api and the audit channel enum in app/Audit, both outside the default
    // app/Enums. A request rule that names an enum the generator does not emit imports a file that does not
    // exist, with no warning; listing the folders emits TokenAbility and AuditChannel. See https://github.com/pentacore/Laravel-Typefinder/issues/275
    'enums' => [
        'paths' => [app_path('Enums'), app_path('Api'), app_path('Audit')],
    ],
    // The household models live in app/Households; User's relations to them are typed instead of unknown.
    'models' => [
        'paths' => [app_path('Models'), app_path('Households')],
    ],
    // Enabled for SharedPageProps, the typed shape of the shared Inertia props
    // (HandleInertiaRequests::share()).
    'inertia' => [
        'enabled' => true,
        'paths' => [app_path('Http/Controllers')],
    ],
];
