import type { PageProps } from '@/typefinder/pages';
import type {
    CostGroupResource,
    CostItemResource,
} from '@/typefinder/resources';

export type CostItemRow = PageProps['costs/Index']['items'][number];
export type CostVersion = CostItemRow['versions'][number];

/** A month as a person types it, `YYYY-MM`; the browser's month input gives the same. */
const MONTH_KEY = /^\d{4}-(0[1-9]|1[0-2])$/;

export const isMonthKey = (value: string): boolean => MONTH_KEY.test(value);

/** The first day of a month key, which is what the API takes for `valid_from` and `last_month`. */
export const firstOfMonth = (key: string): string => `${key}-01`;

/** The month key of a first-of-month date from the API (`2026-11-01` is `2026-11`). */
export const monthOf = (date: string): string => date.slice(0, 7);

export type GroupWithItems = {
    group: CostGroupResource;
    items: CostItemRow[];
};

/**
 * The groups in their list order, each with its items by name. An item of a
 * group the page does not know is left out: the server sends only groups of
 * the household.
 */
export function itemsByGroup(
    groups: CostGroupResource[],
    items: CostItemRow[],
): GroupWithItems[] {
    return groups.map((group) => ({
        group,
        items: items.filter((item) => item.cost_group_id === group.id),
    }));
}

export type VersionState = 'current' | 'upcoming' | 'past';

/**
 * Where a version stands this month: the one in force (`current`), one that
 * starts later (`upcoming`), or an older one that a later version replaced
 * (`past`). Month keys compare as text.
 */
export function versionState(
    version: CostVersion,
    item: Pick<CostItemRow, 'current'>,
    currentMonth: string,
): VersionState {
    if (item.current?.id === version.id) {
        return 'current';
    }

    return monthOf(version.valid_from) > currentMonth ? 'upcoming' : 'past';
}

/** Whether the item has ended before the current month: it makes no line any more. */
export const hasEnded = (
    item: Pick<CostItemResource, 'last_month'>,
    currentMonth: string,
): boolean =>
    item.last_month !== null && monthOf(item.last_month) < currentMonth;
