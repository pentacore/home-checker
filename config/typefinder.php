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
    // Enabled for SharedPageProps, the typed shape of the shared Inertia props
    // (HandleInertiaRequests::share()).
    'inertia' => [
        'enabled' => true,
        'paths' => [app_path('Http/Controllers')],
    ],
];
