import type { MoneyAmount } from '@/composables/useFormat';
import type { MonthLineResource } from '@/typefinder/resources';

/**
 * The month key (YYYY-MM) `delta` months after `key`, or before it when
 * `delta` is negative. Pure arithmetic on the year and month, no Date.
 */
export function shiftMonth(key: string, delta: number): string {
    const [year = 0, month = 1] = key.split('-').map(Number);
    const index = year * 12 + (month - 1) + delta;
    const shiftedYear = Math.floor(index / 12);
    const shiftedMonth = (index % 12) + 1;

    return `${shiftedYear}-${String(shiftedMonth).padStart(2, '0')}`;
}

export type LineGroup = {
    name: string;
    lines: MonthLineResource[];
    /** The sum of the lines' base amounts; a line not converted yet counts nothing, as in the month's totals. */
    subtotal: MoneyAmount;
};

/**
 * The lines of a month under their groups, in the order the groups first
 * appear. Each subtotal adds integer minor units in the base currency.
 */
export function groupLines(
    lines: MonthLineResource[],
    baseCurrency: string,
): LineGroup[] {
    const groups = new Map<string, LineGroup>();

    for (const line of lines) {
        const group = groups.get(line.group) ?? {
            name: line.group,
            lines: [],
            subtotal: { minor: 0, currency: baseCurrency },
        };

        group.lines.push(line);
        group.subtotal.minor += line.base?.minor ?? 0;
        groups.set(line.group, group);
    }

    return [...groups.values()];
}

/** Whether a line is in another currency than the base currency. */
export const isForeign = (line: MonthLineResource): boolean =>
    line.original.currency !== line.shared.currency;

/** The name of someone in the household, also of a member who is no longer active; empty for an id it does not have. */
export const memberName = (
    members: { id: number; name: string }[],
    id: number,
): string => members.find((member) => member.id === id)?.name ?? '';
