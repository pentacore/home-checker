<?php

declare(strict_types=1);

use App\Mcp\LeanSchema;
use App\Mcp\ToolCatalog;
use App\Mcp\ToolManifest;
use App\Mcp\ToolMap;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

/**
 * The catalog generated from the application as it is now, built once for the whole file: the manifest with trimmed bodies, and the full body schema of each trimmed tool.
 *
 * @return array{tools: list<array<string, mixed>>, schemas: array<string, array<string, mixed>>}
 */
function generatedCatalog(): array
{
    static $catalog = null;

    return $catalog ??= resolve(ToolCatalog::class)->build();
}

/**
 * One generated tool by name.
 *
 * @return array<string, mixed>
 */
function generatedTool(string $name): array
{
    $tool = collect(generatedCatalog()['tools'])->firstWhere('name', $name);

    expect($tool)->not->toBeNull($name.' is not in the manifest');

    return $tool;
}

it('maps every v1 route to a tool and every tool to a route', function (): void {
    $routes = collect(Route::getRoutes()->getRoutes())
        ->filter(fn (RoutingRoute $route): bool => str_starts_with($route->uri(), 'api/v1/'))
        ->map(fn (RoutingRoute $route): string => (string) $route->getName())
        ->values()
        ->all();
    $mapped = array_keys(ToolMap::NAMES);

    $unmapped = array_values(array_diff($routes, $mapped));
    $orphaned = array_values(array_diff($mapped, $routes));

    expect($unmapped)->toBe([], 'Routes without a tool in ToolMap::NAMES: '.implode(', ', $unmapped))
        ->and($orphaned)->toBe([], 'ToolMap::NAMES entries without a route: '.implode(', ', $orphaned))
        ->and(count($routes))->toBe(count($mapped));
});

it('names the tools as the public contract says', function (): void {
    expect(ToolMap::NAMES)->toBe([
        'me.show' => 'homechecker_me_show',
        'me.update' => 'homechecker_me_update',
        'my-contributions.index' => 'homechecker_my_contributions_list',
        'my-transfers.index' => 'homechecker_my_transfers_list',
        'my-ledger-entries.index' => 'homechecker_my_ledger_entries_list',
        'my-ledger-balances.index' => 'homechecker_my_ledger_balances_list',
        'personal-months.index' => 'homechecker_personal_months_list',
        'personal-months.store' => 'homechecker_personal_months_open',
        'personal-months.show' => 'homechecker_personal_months_show',
        'personal-months.update' => 'homechecker_personal_months_update',
        'personal-months.close' => 'homechecker_personal_months_close',
        'personal-months.reopen' => 'homechecker_personal_months_reopen',
        'personal-month-lines.store' => 'homechecker_personal_month_lines_create',
        'personal-month-lines.update' => 'homechecker_personal_month_lines_update',
        'personal-month-lines.destroy' => 'homechecker_personal_month_lines_delete',
        'personal-debt-payments.store' => 'homechecker_personal_debt_payments_create',
        'personal-debt-paid.update' => 'homechecker_personal_debt_paid_update',
        'personal-coming.index' => 'homechecker_personal_coming_list',
        'personal-payments.index' => 'homechecker_personal_payments_list',
        'personal-payments.store' => 'homechecker_personal_payments_create',
        'personal-payments.update' => 'homechecker_personal_payments_update',
        'personal-payments.destroy' => 'homechecker_personal_payments_delete',
        'personal-payment-prices.store' => 'homechecker_personal_payment_prices_create',
        'personal-payment-prices.destroy' => 'homechecker_personal_payment_prices_delete',
        'personal-debts.index' => 'homechecker_personal_debts_list',
        'personal-debts.store' => 'homechecker_personal_debts_create',
        'personal-debts.show' => 'homechecker_personal_debts_show',
        'personal-debts.update' => 'homechecker_personal_debts_update',
        'personal-debts.destroy' => 'homechecker_personal_debts_delete',
        'personal-debts.try' => 'homechecker_personal_debts_try',
        'personal-debts.history' => 'homechecker_personal_debts_history',
        'personal-debt-history.show' => 'homechecker_personal_debt_history_show',
        'personal-debt-older-balances.store' => 'homechecker_personal_debt_older_balances_create',
        'personal-debt-older-balances.destroy' => 'homechecker_personal_debt_older_balances_delete',
        'personal-debt-instalment.show' => 'homechecker_personal_debt_instalment_show',
        'personal-debt-balances.store' => 'homechecker_personal_debt_balances_create',
        'personal-debt-balances.destroy' => 'homechecker_personal_debt_balances_delete',
        'personal-debt-rates.store' => 'homechecker_personal_debt_rates_create',
        'personal-debt-rates.destroy' => 'homechecker_personal_debt_rates_delete',
        'personal-debt-plans.store' => 'homechecker_personal_debt_plans_create',
        'personal-debt-plans.destroy' => 'homechecker_personal_debt_plans_delete',
        'personal-collected-debts.store' => 'homechecker_personal_collected_debts_create',
        'personal-debt-loans.store' => 'homechecker_personal_debt_loans_create',
        'personal-debt-loans.update' => 'homechecker_personal_debt_loans_update',
        'personal-debt-loans.destroy' => 'homechecker_personal_debt_loans_delete',
        'personal-debt-loan-balances.store' => 'homechecker_personal_debt_loan_balances_create',
        'personal-debt-loan-balances.destroy' => 'homechecker_personal_debt_loan_balances_delete',
        'personal-debt-loan-terms.store' => 'homechecker_personal_debt_loan_terms_create',
        'personal-debt-loan-terms.destroy' => 'homechecker_personal_debt_loan_terms_delete',
        'personal-debt-moves.destroy' => 'homechecker_personal_debt_moves_delete',
        'personal-pay.index' => 'homechecker_personal_pay_list',
        'personal-pay.store' => 'homechecker_personal_pay_create',
        'personal-pay.destroy' => 'homechecker_personal_pay_delete',
        'personal-expenses.index' => 'homechecker_personal_expenses_list',
        'personal-expenses.coming' => 'homechecker_personal_expenses_coming',
        'personal-expenses.store' => 'homechecker_personal_expenses_create',
        'personal-expenses.update' => 'homechecker_personal_expenses_update',
        'personal-expenses.destroy' => 'homechecker_personal_expenses_delete',
        'personal-expenses.share' => 'homechecker_personal_expenses_share',
        'personal-card-marks.update' => 'homechecker_personal_ledger_card_update',
        'personal-overview.show' => 'homechecker_personal_overview_show',
        'personal-shares.index' => 'homechecker_personal_shares_list',
        'personal-shares.update' => 'homechecker_personal_shares_update',
        'personal-shared.index' => 'homechecker_personal_shared_list',
        'personal-shared.payments' => 'homechecker_personal_shared_payments',
        'personal-shared.months' => 'homechecker_personal_shared_months',
        'personal-shared.month' => 'homechecker_personal_shared_month',
        'personal-shared.coming' => 'homechecker_personal_shared_coming',
        'personal-shared.debts' => 'homechecker_personal_shared_debts',
        'personal-shared.debt' => 'homechecker_personal_shared_debt',
        'personal-shared.debts-history' => 'homechecker_personal_shared_debts_history',
        'personal-shared.debt-history' => 'homechecker_personal_shared_debt_history',
        'personal-shared.expenses' => 'homechecker_personal_shared_expenses',
        'personal-shared.overview' => 'homechecker_personal_shared_overview',
        'household.show' => 'homechecker_household_show',
        'household.update' => 'homechecker_household_update',
        'members.index' => 'homechecker_members_list',
        'members.update' => 'homechecker_members_update',
        'member-incomes.index' => 'homechecker_member_incomes_list',
        'member-incomes.store' => 'homechecker_member_incomes_create',
        'member-incomes.destroy' => 'homechecker_member_incomes_delete',
        'member-contributions.index' => 'homechecker_member_contributions_list',
        'member-contributions.update' => 'homechecker_member_contributions_update',
        'member-contributions.destroy' => 'homechecker_member_contributions_delete',
        'categories.index' => 'homechecker_categories_list',
        'categories.store' => 'homechecker_categories_create',
        'categories.update' => 'homechecker_categories_update',
        'categories.destroy' => 'homechecker_categories_delete',
        'cost-groups.index' => 'homechecker_cost_groups_list',
        'cost-groups.store' => 'homechecker_cost_groups_create',
        'cost-groups.update' => 'homechecker_cost_groups_update',
        'cost-groups.destroy' => 'homechecker_cost_groups_delete',
        'contacts.index' => 'homechecker_contacts_list',
        'contacts.store' => 'homechecker_contacts_create',
        'contacts.update' => 'homechecker_contacts_update',
        'contacts.destroy' => 'homechecker_contacts_delete',
        'ledger-parties.index' => 'homechecker_ledger_parties_list',
        'ledger-entries.index' => 'homechecker_ledger_entries_list',
        'ledger-entries.show' => 'homechecker_ledger_entries_show',
        'ledger-entries.store' => 'homechecker_ledger_entries_create',
        'ledger-entries.update' => 'homechecker_ledger_entries_update',
        'ledger-entries.destroy' => 'homechecker_ledger_entries_delete',
        'ledger-balances.index' => 'homechecker_ledger_balances_list',
        'cost-items.index' => 'homechecker_cost_items_list',
        'cost-items.show' => 'homechecker_cost_items_show',
        'cost-items.store' => 'homechecker_cost_items_create',
        'cost-items.update' => 'homechecker_cost_items_update',
        'cost-items.destroy' => 'homechecker_cost_items_delete',
        'cost-item-versions.index' => 'homechecker_cost_item_versions_list',
        'cost-item-versions.store' => 'homechecker_cost_item_versions_create',
        'cost-item-versions.destroy' => 'homechecker_cost_item_versions_delete',
        'utility-readings.index' => 'homechecker_utility_readings_list',
        'utility-readings.update' => 'homechecker_utility_readings_update',
        'months.index' => 'homechecker_months_list',
        'months.show' => 'homechecker_months_show',
        'months.store' => 'homechecker_months_open',
        'months.close' => 'homechecker_months_close',
        'months.reopen' => 'homechecker_months_reopen',
        'month-transfers.update' => 'homechecker_month_transfers_update',
        'month-lines.store' => 'homechecker_month_lines_create',
        'month-lines.update' => 'homechecker_month_lines_update',
        'month-lines.destroy' => 'homechecker_month_lines_delete',
        'invoice-imports.index' => 'homechecker_invoice_imports_list',
        'invoice-imports.show' => 'homechecker_invoice_imports_show',
        'invoice-imports.store' => 'homechecker_invoice_imports_upload',
        'invoice-imports.confirm' => 'homechecker_invoice_imports_confirm',
        'invoice-imports.destroy' => 'homechecker_invoice_imports_discard',
        'invoice-imports.file' => 'homechecker_invoice_imports_file',
        'property.show' => 'homechecker_property_show',
        'property.update' => 'homechecker_property_update',
        'property-valuations.index' => 'homechecker_property_valuations_list',
        'property-valuations.store' => 'homechecker_property_valuations_create',
        'property-valuations.destroy' => 'homechecker_property_valuations_delete',
        'mortgage.show' => 'homechecker_mortgage_show',
        'mortgage.update' => 'homechecker_mortgage_update',
        'mortgage-parts.store' => 'homechecker_mortgage_parts_create',
        'mortgage-parts.update' => 'homechecker_mortgage_parts_update',
        'mortgage-parts.destroy' => 'homechecker_mortgage_parts_delete',
        'mortgage-part-terms.index' => 'homechecker_mortgage_part_terms_list',
        'mortgage-part-terms.store' => 'homechecker_mortgage_part_terms_create',
        'mortgage-part-terms.destroy' => 'homechecker_mortgage_part_terms_delete',
        'mortgage-actuals.index' => 'homechecker_mortgage_actuals_list',
        'mortgage-actuals.update' => 'homechecker_mortgage_actuals_update',
        'mortgage-actuals.destroy' => 'homechecker_mortgage_actuals_delete',
        'mortgage-scenarios.index' => 'homechecker_mortgage_scenarios_list',
        'mortgage-scenarios.store' => 'homechecker_mortgage_scenarios_create',
        'mortgage-scenarios.update' => 'homechecker_mortgage_scenarios_update',
        'mortgage-scenarios.destroy' => 'homechecker_mortgage_scenarios_delete',
        'mortgage-projection.show' => 'homechecker_mortgage_projection_show',
        'mortgage-projection.compare' => 'homechecker_mortgage_projection_compare',
        'amortisation-rules.index' => 'homechecker_amortisation_rules_list',
        'amortisation-rules.store' => 'homechecker_amortisation_rules_create',
        'amortisation-rules.destroy' => 'homechecker_amortisation_rules_delete',
        'amortisation-status.show' => 'homechecker_amortisation_status_show',
        'forecast.show' => 'homechecker_forecast_show',
        'statistics.overview' => 'homechecker_statistics_overview',
        'statistics.items' => 'homechecker_statistics_items',
        'statistics.changes' => 'homechecker_statistics_changes',
        'statistics.year-over-year' => 'homechecker_statistics_year_over_year',
        'statistics.utilities' => 'homechecker_statistics_utilities',
        'statistics.interest' => 'homechecker_statistics_interest',
        'statistics.categories' => 'homechecker_statistics_categories',
        'audit.index' => 'homechecker_audit_list',
    ]);
});

it('gives every tool a unique name of the agreed form', function (): void {
    $names = array_values(ToolMap::NAMES);

    foreach ($names as $name) {
        expect(preg_match('/^homechecker_[a-z0-9_]+$/', $name))->toBe(1, $name.' is not of the form homechecker_<group>_<verb>');
    }

    expect(array_values(array_unique($names)))->toBe($names)
        ->and(array_column(generatedCatalog()['tools'], 'name'))->toEqualCanonicalizing($names);
});

it('keeps the committed manifest up to date', function (): void {
    $manifest = resolve(ToolManifest::class);
    $catalog = resolve(ToolCatalog::class);
    $message = 'Run vendor/bin/sail artisan homechecker:generate-mcp-tools and commit app/Mcp/schema/tools.json and app/Mcp/schema/tool-schemas.json.';

    expect(generatedCatalog()['tools'] === $manifest->load())->toBe(true, $message)
        ->and(generatedCatalog()['schemas'] === $manifest->bodySchemas())->toBe(true, $message)
        ->and($catalog->encode(generatedCatalog()['tools']) === file_get_contents($manifest->path()))->toBe(true, $message)
        ->and($catalog->encode(generatedCatalog()['schemas']) === file_get_contents($manifest->schemasPath()))->toBe(true, $message);
});

it('carries what a call needs to build its api request', function (): void {
    $tool = generatedTool('homechecker_member_incomes_create');

    expect($tool['route'])->toBe('member-incomes.store')
        ->and($tool['method'])->toBe('POST')
        ->and($tool['uri'])->toBe('api/v1/members/{member}/incomes')
        ->and($tool['path'])->toBe(['member'])
        ->and($tool['query'])->toBe([])
        ->and($tool['has_body'])->toBe(true)
        ->and($tool['inputSchema']['required'])->toBe(['member', 'body'])
        ->and($tool['inputSchema']['properties']['body']['required'])->toBe(['amount_minor', 'currency', 'valid_from'])
        ->and(generatedTool('homechecker_household_show')['has_body'])->toBe(false)
        ->and(json_encode(generatedCatalog(), JSON_THROW_ON_ERROR))->not->toContain('$ref');
});

it('marks reads, idempotent updates and creates', function (): void {
    expect(generatedTool('homechecker_household_show')['annotations'])->toBe(['readOnlyHint' => true, 'destructiveHint' => false, 'idempotentHint' => false, 'openWorldHint' => false])
        ->and(generatedTool('homechecker_household_update')['annotations'])->toBe(['readOnlyHint' => false, 'destructiveHint' => true, 'idempotentHint' => true, 'openWorldHint' => false])
        ->and(generatedTool('homechecker_member_incomes_create')['annotations'])->toBe(['readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => false, 'openWorldHint' => false]);
});

it('marks the tools that can reach the exchange rate source or the AI provider as open world', function (): void {
    $openWorld = ['homechecker_months_open', 'homechecker_months_close', 'homechecker_month_lines_create', 'homechecker_month_lines_update', 'homechecker_ledger_entries_create', 'homechecker_ledger_entries_update', 'homechecker_invoice_imports_upload', 'homechecker_invoice_imports_confirm'];

    foreach ($openWorld as $name) {
        expect(generatedTool($name)['annotations']['openWorldHint'])->toBe(true, $name.' can call the rate source');
    }

    expect(ToolMap::openWorld())->toEqualCanonicalizing(['months.store', 'months.close', 'month-lines.store', 'month-lines.update', 'ledger-entries.store', 'ledger-entries.update', 'invoice-imports.store', 'invoice-imports.confirm', 'personal-months.store', 'personal-months.update', 'personal-months.close', 'personal-months.reopen', 'personal-month-lines.store', 'personal-month-lines.update', 'personal-debt-payments.store', 'personal-expenses.store', 'personal-expenses.update', 'personal-expenses.share'])
        ->and(generatedTool('homechecker_month_lines_delete')['annotations']['openWorldHint'])->toBe(false)
        ->and(generatedTool('homechecker_ledger_entries_delete')['annotations']['openWorldHint'])->toBe(false)
        ->and(generatedTool('homechecker_ledger_entries_list')['annotations']['openWorldHint'])->toBe(false)
        ->and(generatedTool('homechecker_invoice_imports_discard')['annotations']['openWorldHint'])->toBe(false)
        ->and(generatedTool('homechecker_invoice_imports_file')['annotations']['openWorldHint'])->toBe(false);
});

it('marks a try as a read, and a plan that can take the place of later ones as destructive', function (): void {
    $hints = fn (string $name): array => array_slice(generatedTool($name)['annotations'], 0, 2);

    expect($hints('homechecker_personal_debts_try'))->toBe(['readOnlyHint' => true, 'destructiveHint' => false])
        ->and($hints('homechecker_personal_debt_instalment_show'))->toBe(['readOnlyHint' => true, 'destructiveHint' => false])
        ->and($hints('homechecker_personal_debt_plans_create'))->toBe(['readOnlyHint' => false, 'destructiveHint' => true])
        ->and($hints('homechecker_personal_debt_rates_create'))->toBe(['readOnlyHint' => false, 'destructiveHint' => false]);
});

it('marks sharing an expense as destructive, since it is deleted and shown to others', function (): void {
    expect(array_slice(generatedTool('homechecker_personal_expenses_share')['annotations'], 0, 2))->toBe(['readOnlyHint' => false, 'destructiveHint' => true])
        ->and(array_slice(generatedTool('homechecker_personal_expenses_update')['annotations'], 0, 2))->toBe(['readOnlyHint' => false, 'destructiveHint' => false]);
});

it('hints only routes that exist, and never one as both read-only and destructive', function (): void {
    $routes = array_keys(ToolMap::NAMES);

    expect(array_values(array_diff([...ToolMap::readOnly(), ...ToolMap::destructive(), ...ToolMap::openWorld()], $routes)))->toBe([])
        ->and(array_values(array_intersect(ToolMap::readOnly(), ToolMap::destructive())))->toBe([]);
});

it('describes every tool from the controller documentation', function (): void {
    foreach (generatedCatalog()['tools'] as $tool) {
        expect(mb_trim($tool['title']))->not->toBe('', $tool['name'].' has no title')
            ->and($tool['description'])->toStartWith($tool['title'])
            ->and(mb_strlen($tool['description']))->toBeGreaterThan(mb_strlen($tool['title']) + 20, $tool['name'].' has only its endpoint name as description')
            ->and($tool['inputSchema']['type'])->toBe('object')
            ->and($tool['inputSchema']['additionalProperties'] ?? null)->toBe(false, $tool['name'].' accepts undeclared arguments');
    }
});

it('writes the manifest with the command to the path it is given', function (): void {
    $catalog = resolve(ToolCatalog::class);
    $manifest = resolve(ToolManifest::class);
    $committed = file_get_contents($manifest->path());
    $committedSchemas = file_get_contents($manifest->schemasPath());
    $path = sys_get_temp_dir().'/homechecker-mcp-tools-'.uniqid().'.json';
    $schemasPath = Str::replaceLast('.json', '.schemas.json', $path);

    try {
        $this->artisan('homechecker:generate-mcp-tools', ['--path' => $path])
            ->expectsOutput(sprintf('Wrote %d tools to %s and %d full body schemas to %s.', count(ToolMap::NAMES), $path, count(generatedCatalog()['schemas']), $schemasPath))
            ->assertSuccessful();

        expect(file_get_contents($path))->toBe($catalog->encode(generatedCatalog()['tools']))
            ->and(file_get_contents($schemasPath))->toBe($catalog->encode(generatedCatalog()['schemas']))
            ->and(file_get_contents($manifest->path()))->toBe($committed)
            ->and(file_get_contents($manifest->schemasPath()))->toBe($committedSchemas);
    } finally {
        File::delete([$path, $schemasPath]);
    }
});

it('trims what is nested below a body field and points to the full schema', function (): void {
    $body = [
        'type' => 'object',
        'properties' => [
            'name' => ['type' => 'string'],
            'lines' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['label' => ['type' => 'string'], 'amount' => ['type' => 'integer']], 'required' => ['label']]],
        ],
    ];

    $lean = resolve(LeanSchema::class)->lean('homechecker_cost_create', $body);

    expect($lean['properties']['name'])->toBe(['type' => 'string'])
        ->and($lean['properties']['lines']['items'])->toBe(['type' => 'object'])
        ->and($lean['properties']['lines']['description'])->toBe('Fields: label*, amount.')
        ->and($lean['description'])->toContain('homechecker_cost_create')->toContain('homechecker://schema/tools/homechecker_cost_create')
        ->and(resolve(LeanSchema::class)->lean('homechecker_me_update', ['type' => 'object', 'properties' => ['locale' => ['type' => 'string']]]))->toBe(['type' => 'object', 'properties' => ['locale' => ['type' => 'string']]]);
});

it('does not offer the fields of a member that only the browser changes', function (): void {
    expect(array_keys(generatedTool('homechecker_members_update')['inputSchema']['properties']['body']['properties']))->toBe(['name', 'locale']);
});
