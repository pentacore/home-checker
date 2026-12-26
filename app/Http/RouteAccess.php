<?php

declare(strict_types=1);

namespace App\Http;

/**
 * Which routes each role may use, by route name. Only `CONTRIBUTOR` decides anything: `EnforceRole` refuses a contributor
 * every route that is not in it, so a forgotten route is closed. `MANAGER` says that a route is closed on purpose, and a
 * test fails for a route that is in neither list.
 *
 * A route belongs in `CONTRIBUTOR` only when everything it answers a contributor with is about the caller, or is what
 * someone shares with them of their own personal page, or the names of the household's categories: no income, cost,
 * mortgage, total or figure of anyone else, and no change to anything but the caller's own settings and personal page.
 */
final class RouteAccess
{
    /**
     * Open to everyone who is signed in, contributors included.
     *
     * @var list<string>
     */
    public const array CONTRIBUTOR = [
        // The person's own settings and what concerns them in the API.
        'me.show',
        'me.update',
        'my-contributions.index',
        'my-transfers.index',
        'my-ledger-entries.index',
        'my-ledger-balances.index',

        // The names their own expenses are sorted under, common to the household.
        'categories.index',

        // The person's own page, and what others share with them: every route with an `{owner}`
        // asks App\Personal\PersonalAccess.
        'personal-months.index',
        'personal-months.store',
        'personal-months.show',
        'personal-months.update',
        'personal-months.close',
        'personal-months.reopen',
        'personal-month-lines.store',
        'personal-month-lines.update',
        'personal-month-lines.destroy',
        'personal-debt-payments.store',
        'personal-coming.index',
        'personal-payments.index',
        'personal-payments.store',
        'personal-payments.update',
        'personal-payments.destroy',
        'personal-payment-prices.store',
        'personal-payment-prices.destroy',
        'personal-debts.index',
        'personal-debts.store',
        'personal-debts.show',
        'personal-debts.update',
        'personal-debts.destroy',
        'personal-debts.try',
        'personal-debt-balances.store',
        'personal-debt-balances.destroy',
        'personal-debt-rates.store',
        'personal-debt-rates.destroy',
        'personal-debt-plans.store',
        'personal-debt-plans.destroy',
        'personal-pay.index',
        'personal-pay.store',
        'personal-pay.destroy',
        'personal-expenses.index',
        'personal-expenses.coming',
        'personal-expenses.store',
        'personal-expenses.update',
        'personal-expenses.destroy',
        'personal-card-marks.update',
        'personal-overview.show',
        'personal-shares.index',
        'personal-shares.update',
        'personal-shared.index',
        'personal-shared.payments',
        'personal-shared.months',
        'personal-shared.month',
        'personal-shared.coming',
        'personal-shared.debts',
        'personal-shared.debt',
        'personal-shared.expenses',
        'personal-shared.overview',
        'personal-pages.month',
        'personal-pages.payments',
        'personal-pages.expenses',
        'personal-pages.categories',
        'personal-pages.debts',
        'personal-pages.debt',
        'personal-pages.shared',
        'personal-pages.shared-payments',
        'personal-pages.shared-month',
        'personal-pages.shared-debts',
        'personal-pages.shared-debt',
        'personal-pages.shared-expenses',

        // The home page and the ledger, which are pages of their own for a contributor: the controllers branch on the role.
        'dashboard',
        'ledger-pages.index',

        // The way in, and the settings of one's own.
        'home',
        'settings',
        'profile.edit',
        'profile.update',
        'security.edit',
        'user-password.update',
        'appearance.edit',
        'api-tokens.index',
        'api-tokens.store',
        'api-tokens.destroy',
        'notices.seen',

        // Signing in and out, the password, two-factor authentication and passkeys (Fortify and Sanctum): each is about the caller only.
        'login',
        'login.store',
        'logout',
        'password.request',
        'password.email',
        'password.reset',
        'password.update',
        'password.confirm',
        'password.confirm.store',
        'password.confirmation',
        'verification.notice',
        'verification.verify',
        'verification.send',
        'two-factor.login',
        'two-factor.login.store',
        'two-factor.enable',
        'two-factor.confirm',
        'two-factor.disable',
        'two-factor.qr-code',
        'two-factor.secret-key',
        'two-factor.recovery-codes',
        'two-factor.regenerate-recovery-codes',
        'passkey.login-options',
        'passkey.login',
        'passkey.confirm-options',
        'passkey.confirm',
        'passkey.registration-options',
        'passkey.store',
        'passkey.destroy',
        'well-known.passkeys',
        // About the person the link is for, whoever opens it.
        'member-links.show',
        'member-links.store',
        'sanctum.csrf-cookie',
    ];

    /**
     * For managers only.
     *
     * @var list<string>
     */
    public const array MANAGER = [
        // The pages.
        'month-pages.index',
        'month-pages.show',
        'cost-pages.index',
        'utility-pages.index',
        'invoice-pages.index',
        'invoice-pages.review',
        'forecast-pages.index',
        'history-pages.index',
        'mortgage-pages.index',
        'statistics-pages.index',
        'household-settings.edit',
        'category-settings.edit',
        'member-settings.index',
        'member-settings.store',
        'member-settings.account',
        'member-settings.link',
        'member-settings.two-factor',
        'member-settings.deactivate',
        'member-settings.reactivate',

        // The API.
        'household.show',
        'household.update',
        'members.index',
        'members.update',
        'member-incomes.index',
        'member-incomes.store',
        'member-incomes.destroy',
        'member-contributions.index',
        'member-contributions.update',
        'member-contributions.destroy',
        'categories.store',
        'categories.update',
        'categories.destroy',
        'cost-groups.index',
        'cost-groups.store',
        'cost-groups.update',
        'cost-groups.destroy',
        'contacts.index',
        'contacts.store',
        'contacts.update',
        'contacts.destroy',
        // It writes an entry in the ledger.
        'personal-expenses.share',
        'ledger-parties.index',
        'ledger-entries.index',
        'ledger-entries.show',
        'ledger-entries.store',
        'ledger-entries.update',
        'ledger-entries.destroy',
        'ledger-balances.index',
        'cost-items.index',
        'cost-items.show',
        'cost-items.store',
        'cost-items.update',
        'cost-items.destroy',
        'cost-item-versions.index',
        'cost-item-versions.store',
        'cost-item-versions.destroy',
        'utility-readings.index',
        'utility-readings.update',
        'months.index',
        'months.show',
        'months.store',
        'months.close',
        'months.reopen',
        'month-transfers.update',
        'month-lines.store',
        'month-lines.update',
        'month-lines.destroy',
        'invoice-imports.index',
        'invoice-imports.show',
        'invoice-imports.file',
        'invoice-imports.store',
        'invoice-imports.confirm',
        'invoice-imports.destroy',
        'property.show',
        'property.update',
        'property-valuations.index',
        'property-valuations.store',
        'property-valuations.destroy',
        'mortgage.show',
        'mortgage.update',
        'mortgage-parts.store',
        'mortgage-parts.update',
        'mortgage-parts.destroy',
        'mortgage-part-terms.index',
        'mortgage-part-terms.store',
        'mortgage-part-terms.destroy',
        'mortgage-actuals.index',
        'mortgage-actuals.update',
        'mortgage-actuals.destroy',
        'mortgage-scenarios.index',
        'mortgage-scenarios.store',
        'mortgage-scenarios.update',
        'mortgage-scenarios.destroy',
        'mortgage-projection.show',
        'mortgage-projection.compare',
        'amortisation-rules.index',
        'amortisation-rules.store',
        'amortisation-rules.destroy',
        'amortisation-status.show',
        'forecast.show',
        'statistics.overview',
        'statistics.items',
        'statistics.changes',
        'statistics.year-over-year',
        'statistics.utilities',
        'statistics.interest',
        'statistics.categories',
        'audit.index',
    ];

    /**
     * Whether a contributor may use the route; never one without a name.
     */
    public static function isOpenToContributors(?string $name): bool
    {
        return $name !== null && in_array($name, self::CONTRIBUTOR, true);
    }
}
