import { router } from '@inertiajs/vue3';
import type { ChartSeries } from '@/components/charts/chartData';
import { formatDecimal } from '@/composables/useFormat';
import type { MoneyAmount } from '@/composables/useFormat';
import { index } from '@/routes/statistics-pages';
import type { PageProps } from '@/typefinder/pages';

export type StatisticsProps = PageProps['statistics/Index'];
export type StatisticsTab = StatisticsProps['tab'];

/** The tabs of the statistics page, in the order it shows them. */
export const TABS: StatisticsTab[] = [
    'overview',
    'categories',
    'items',
    'changes',
    'year-over-year',
    'utilities',
    'interest',
];

/** The tabs that read a range of months (`from` and `to`). */
export const RANGE_TABS: StatisticsTab[] = [
    'overview',
    'categories',
    'items',
    'utilities',
    'interest',
];

export type StatisticsQuery = {
    tab?: StatisticsTab;
    from?: string | null;
    to?: string | null;
    since?: string | null;
    year?: number | null;
    group?: string | null;
};

/** The query string of a visit: what is set, and no tab for the default one. */
export function statisticsQuery(
    query: StatisticsQuery,
): Record<string, string | number> {
    const kept: Record<string, string | number> = {};

    for (const [key, value] of Object.entries(query)) {
        if (value === null || value === undefined || value === '') {
            continue;
        }

        if (key === 'tab' && value === 'overview') {
            continue;
        }

        kept[key] = value;
    }

    return kept;
}

/**
 * Visits the statistics page with a query. The requests in flight are cancelled first, so the answer to an earlier tab or
 * range can never arrive after, and replace, the one that was asked for last; the prefetches are left, since they are for
 * links the person has not followed and stay valid. (Inertia 3 itself cancels the deferred requests of a page a visit leaves,
 * the sidebar link and the breadcrumb included; this is for the requests it does not know are stale.)
 */
export function visitStatistics(query: StatisticsQuery): void {
    router.cancelAll({ prefetch: false });
    router.get(
        index({ query: statisticsQuery(query) }),
        {},
        { preserveState: true, preserveScroll: true },
    );
}

/** The months of a `YYYY-MM` range as numbers, the first the earlier. Whether `from` is not after `to`. */
export const rangeIsOrdered = (from: string, to: string): boolean =>
    from === '' || to === '' || from <= to;

/**
 * An amount with its sign always written: "+1 200,00 kr", "−300,00 kr", "0,00 kr". Minor units, so the
 * number of fraction digits comes from the currency.
 */
export function formatSignedMoney(money: MoneyAmount, locale: string): string {
    const probe = new Intl.NumberFormat(locale, {
        style: 'currency',
        currency: money.currency,
    });
    const digits = probe.resolvedOptions().maximumFractionDigits ?? 2;

    return new Intl.NumberFormat(locale, {
        style: 'currency',
        currency: money.currency,
        signDisplay: 'exceptZero',
    }).format(money.minor / 10 ** digits);
}

/**
 * A percentage the API gave as a string ("12.50", "-3.00", null) written with its sign and the decimal mark of the
 * language: "+12,50 %". Pure string work, never a float.
 */
export function signedPercent(percent: string | null, locale: string): string {
    if (percent === null) {
        return '–';
    }

    const negative = percent.startsWith('-');
    const magnitude = negative ? percent.slice(1) : percent;
    const written = formatDecimal(magnitude, locale);
    const zero = /^0*(?:\.0*)?$/.test(magnitude);

    return `${zero ? '' : negative ? '−' : '+'}${written} %`;
}

/** Which way an amount moved: up, down or not at all. */
export const direction = (minor: number): 'up' | 'down' | 'flat' =>
    minor > 0 ? 'up' : minor < 0 ? 'down' : 'flat';

/** A month key as a short label for a chart axis: "dec. 26", "Dec 26". Read as UTC. */
export function formatMonthShort(key: string, locale: string): string {
    const date = new Date(`${key.slice(0, 7)}-01T00:00:00Z`);

    if (Number.isNaN(date.getTime())) {
        return key;
    }

    return new Intl.DateTimeFormat(locale, {
        month: 'short',
        year: '2-digit',
        timeZone: 'UTC',
    }).format(date);
}

/**
 * The months a utility has something to show in: those its costs count in, and those it was used in, which are one month
 * earlier for a utility that is paid the month after it is used.
 */
export function utilityMonths(item: {
    months: string[];
    readings: { used_month: string }[];
}): string[] {
    return [
        ...new Set([
            ...item.months,
            ...item.readings.map((reading) => reading.used_month),
        ]),
    ].sort();
}

/** The name of a month of the year (1 to 12) in a language: "dec.", "Dec". */
export function monthName(number: string, locale: string): string {
    return new Intl.DateTimeFormat(locale, {
        month: 'short',
        timeZone: 'UTC',
    }).format(new Date(Date.UTC(2000, Number(number) - 1, 1)));
}

type Money = { minor: number };

/**
 * The series of a stacked bar chart of the groups of an overview: one per group (in the order given, the largest first),
 * a point for each month the group has an amount in.
 */
export function groupSeries(
    months: { month: string; groups: { name: string; total: Money }[] }[],
    groups: { name: string }[],
): ChartSeries[] {
    return groups.map((group) => ({
        name: group.name,
        points: months.flatMap((month) => {
            const found = month.groups.find(
                (entry) => entry.name === group.name,
            );

            return found === undefined
                ? []
                : [{ x: month.month, y: found.total.minor }];
        }),
    }));
}

/** The transfers of an overview that were set by hand, each with its month, in the order of the months and their people. */
export function overriddenTransfers<Member extends { overridden: boolean }>(
    months: { month: string; members: Member[] }[],
): { month: string; member: Member }[] {
    return months.flatMap(({ month, members }) =>
        members
            .filter((member) => member.overridden)
            .map((member) => ({ month, member })),
    );
}
