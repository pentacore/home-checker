<?php

declare(strict_types=1);
use Laravel\Passkeys\Passkey;

/*
 * Merged over the package defaults (vendor/pentacore/laravel-typefinder
 * config/typefinder.php); set only what differs here.
 */
return [
    // resources/js/typefinder is committed so a clean checkout type-checks
    // without a generator run. Without this the generator re-adds the folder
    // to .gitignore on every run.
    'gitignore_generated' => false,
    // The ability enum lives in app/Api, the audit channel enum in app/Audit, the split rule and the contribution kind in app/Costs, the member role in app/Households, the invoice import status in app/Invoices, the ledger
    // enums in app/Ledger, the mortgage enums in app/Mortgage, the payment enums in app/Personal, the change status in app/Statistics and the utility kind in app/Utilities, all outside the default app/Enums. A request rule or
    // resource that names an enum the generator does not emit gets `unknown` and a warning (`--strict` fails on it); listing the folders emits
    // TokenAbility, AuditChannel, SplitRule, InvoiceImportStatus, EntryKind, PartyType, SplitMode, RateType, ValuationKind, AssumptionType,
    // ChangeStatus, UtilityKind, ContributionKind, MemberRole, PaymentInterval, PaymentDirection and PaySource.
    'enums' => [
        'paths' => [app_path('Enums'), app_path('Api'), app_path('Audit'), app_path('Costs'), app_path('Households'), app_path('Invoices'), app_path('Ledger'), app_path('Mortgage'), app_path('Personal'), app_path('Statistics'), app_path('Utilities')],
    ],
    // The household, category, cost, invoice, ledger, mortgage, personal and utility models live in app/Households, app/Categories, app/Costs, app/Invoices, app/Ledger, app/Mortgage,
    // app/Personal and app/Utilities; User's relations to them are typed instead of unknown. The passkey model belongs to the Fortify package and gets no type: the
    // `passkeys` relation of User stays unknown on purpose (the UI has its own `Passkey` type in types/auth.ts), which also keeps `--strict` passing.
    'models' => [
        'paths' => [app_path('Models'), app_path('Households'), app_path('Categories'), app_path('Costs'), app_path('Invoices'), app_path('Ledger'), app_path('Mortgage'), app_path('Personal'), app_path('Utilities')],
        'type_map' => [Passkey::class => 'unknown'],
    ],
    // Enabled for SharedPageProps, the typed shape of the shared Inertia props
    // (HandleInertiaRequests::share()).
    'inertia' => [
        'enabled' => true,
        'paths' => [app_path('Http/Controllers')],
    ],
];
