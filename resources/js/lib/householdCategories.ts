import type { DrawnMonth } from '@/lib/expenses';
import { shiftMonth } from '@/lib/months';
import type { CategoriesResource } from '@/typefinder/resources';

export type HouseholdMonth = CategoriesResource['months'][number];

/**
 * The household's months in the shape one's own are drawn in, the earliest first. A month between two of them that was never
 * opened is there without a total, so that the months stand at their true distance and are not compared across it.
 */
export function householdMonths(
    months: HouseholdMonth[],
    currentMonth: string,
): DrawnMonth[] {
    const first = months[0]?.month;
    const last = months.at(-1)?.month;
    const drawn: DrawnMonth[] = [];

    if (first === undefined || last === undefined) {
        return drawn;
    }

    for (let key = first; key <= last; key = shiftMonth(key, 1)) {
        const opened = months.find(({ month }) => month === key);

        drawn.push({
            month: key,
            running: key === currentMonth,
            total: opened?.total ?? null,
            missing: [],
            incomplete: opened?.incomplete ?? false,
            rows: (opened?.rows ?? []).map(({ category_id, amount }) => ({
                kind: category_id === null ? 'uncategorised' : 'category',
                category_id,
                amount,
            })),
        });
    }

    return drawn;
}

/** The month that is chosen as long as it is one of them, else the present one or the last before it. */
export function monthToShow(
    months: Pick<HouseholdMonth, 'month'>[],
    chosen: string | null,
    currentMonth: string,
): string | null {
    const keys = months.map(({ month }) => month);

    return chosen !== null && keys.includes(chosen)
        ? chosen
        : (keys.findLast((key) => key <= currentMonth) ?? keys.at(-1) ?? null);
}
