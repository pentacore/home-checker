import { useTranslate } from '@/composables/useTranslate';
import { humanizeColumn } from '@/lib/audit';

/**
 * The words for what an audit entry holds: the kind of record, the channel, the event and the changed columns. A value the app does not
 * know yet is shown as it was recorded, read as words, never left blank.
 */
export function useAuditLabels(): {
    typeLabel: (type: string) => string;
    channelLabel: (channel: string) => string;
    eventLabel: (event: string) => string;
    columnLabel: (column: string) => string;
} {
    const { t } = useTranslate();

    const typeLabel = (type: string): string =>
        ({
            household: t('Household'),
            user: t('Member'),
            member_income: t('Income'),
            member_contribution: t('Contribution'),
            category: t('Category'),
            cost_group: t('Cost group'),
            cost_item: t('Cost'),
            cost_item_version: t('Cost version'),
            utility_reading: t('Utility reading'),
            cost_month: t('Month'),
            cost_month_line: t('Month line'),
            cost_month_member: t('Person in a month'),
        })[type] ?? humanizeColumn(type);

    const channelLabel = (channel: string): string =>
        ({
            web: t('Web'),
            api: t('API'),
            mcp: t('MCP'),
            cli: t('Console'),
        })[channel] ?? channel;

    const eventLabel = (event: string): string =>
        ({
            created: t('Created'),
            updated: t('Updated'),
            deleted: t('Deleted'),
            member_added: t('Member added'),
            account_changed: t('Account changed'),
            two_factor_removed: t('Two-factor login removed'),
            deactivated: t('Deactivated'),
            reactivated: t('Reactivated'),
            link_created: t('Password link created'),
            link_used: t('Password link used'),
        })[event] ?? humanizeColumn(event);

    const columnLabel = (column: string): string =>
        ({
            paid_month_after: t('Paid the month after it is used'),
        })[column] ?? humanizeColumn(column);

    return { typeLabel, channelLabel, eventLabel, columnLabel };
}
