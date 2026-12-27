<?php

declare(strict_types=1);

namespace App\Mcp;

/**
 * The MCP tool of every `/api/v1` route: one tool per operation, named `homechecker_<group>_<verb>`.
 *
 * A released tool name is stable; a new API route gets an entry here and a regenerated manifest (`homechecker:generate-mcp-tools`).
 */
final class ToolMap
{
    /**
     * Route name to tool name.
     *
     * @var array<string, string>
     */
    public const array NAMES = [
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
    ];

    /**
     * The name the household's history gives a tool. Everyone who reads the ledger reads the history, so an entry that was made
     * of a private expense is told there as any other: that it was one is nobody else's to know.
     */
    public static function auditedAs(string $tool): string
    {
        return $tool === self::NAMES['personal-expenses.share'] ? self::NAMES['ledger-entries.store'] : $tool;
    }

    /**
     * Routes that change nothing although they are not GET: validations, dry runs and previews, such as trying another payment of a debt or working out what a loan costs each month.
     *
     * @return list<string>
     */
    public static function readOnly(): array
    {
        return ['personal-debts.try', 'personal-debt-instalment.show'];
    }

    /**
     * Routes that are not DELETE and can still delete or overwrite data, or show others what only the caller saw: an import, a restore, a clear of every row. A DELETE route is destructive without being listed. Confirming an invoice overwrites the actual amount of a line and can reopen and close a month. A change of payer deletes what the old payer had planned to contribute later, and a new plan of a debt, when asked to, every later one. Sharing an own expense deletes it and shows its text and amount to everyone who sees the ledger, and cannot be undone.
     *
     * @return list<string>
     */
    public static function destructive(): array
    {
        return ['household.update', 'invoice-imports.confirm', 'personal-debt-plans.store', 'personal-expenses.share'];
    }

    /**
     * Routes whose tool reaches outside the application (`openWorldHint`), such as one that makes it call another system: opening or closing a month, adding or changing a month line and adding or replacing a ledger entry, adding, changing or sharing an own expense and confirming an invoice in another currency than its line fetch the exchange rate of a foreign currency from the rate source, and uploading an invoice sends the PDF on to the configured AI provider to be read. A changed personal month is answered in full, with its foreign amounts converted.
     *
     * @return list<string>
     */
    public static function openWorld(): array
    {
        return ['months.store', 'months.close', 'month-lines.store', 'month-lines.update', 'ledger-entries.store', 'ledger-entries.update', 'invoice-imports.store', 'invoice-imports.confirm', 'personal-months.store', 'personal-months.update', 'personal-months.close', 'personal-months.reopen', 'personal-month-lines.store', 'personal-month-lines.update', 'personal-debt-payments.store', 'personal-expenses.store', 'personal-expenses.update', 'personal-expenses.share'];
    }
}
