import type { MoneyAmount } from '@/composables/useFormat';
import { parseDecimalInput, parseSignedDecimalInput } from '@/lib/decimalInput';
import { moneyInputValue, parseMoneyInput } from '@/lib/parseMoneyInput';
import type { PageProps } from '@/typefinder/pages';
import type { AmortisationRuleResource } from '@/typefinder/resources';

export type MortgagePageProps = PageProps['mortgage/Index'];
export type YearRow = NonNullable<
    MortgagePageProps['projection']
>['years'][number];

/** The machine keys of the amortisation status, in the order they are shown. */
export const STATUS_WARNINGS = [
    'no_valuation',
    'no_rule',
    'no_band',
    'below_requirement',
    'crossing_ahead',
    'valuation_old',
] as const;

export type StatusWarning = (typeof STATUS_WARNINGS)[number];

export const isStatusWarning = (key: string): key is StatusWarning =>
    (STATUS_WARNINGS as readonly string[]).includes(key);

/** How many months ahead a fixed rate that ends counts as ending soon. */
export const BINDING_WARNING_MONTHS = 6;

/**
 * A date-only string (`YYYY-MM-DD`) moved by whole months, the day cut back to the end of a shorter month, read and
 * written as UTC so the calendar day never moves with the viewer's timezone.
 */
export function addMonths(date: string, months: number): string {
    const [year = 0, month = 1, day = 1] = date
        .slice(0, 10)
        .split('-')
        .map(Number);
    const target = new Date(Date.UTC(year, month - 1 + months, 1));
    const last = new Date(
        Date.UTC(target.getUTCFullYear(), target.getUTCMonth() + 1, 0),
    ).getUTCDate();

    target.setUTCDate(Math.min(day, last));

    return target.toISOString().slice(0, 10);
}

export type BindingState = 'none' | 'ended' | 'soon' | 'later';

/**
 * Where a part's rate binding stands today: none (no end date: a variable rate), ended (the day has passed, so the
 * bank has moved the rate on or will), soon (it ends within six months), or later. The end day itself is the last
 * bound day, so it is not yet ended.
 */
export function bindingState(
    endsOn: string | null,
    today: string,
): BindingState {
    if (endsOn === null) {
        return 'none';
    }

    if (endsOn < today) {
        return 'ended';
    }

    return endsOn <= addMonths(today, BINDING_WARNING_MONTHS)
        ? 'soon'
        : 'later';
}

/** A percent string as hundredths of a percent, as an integer: "70" is 7000, "1.5" is 150. Never a float. */
export function hundredths(percent: string): number {
    const [whole = '0', fraction = ''] = percent.trim().split('.');

    return Number(whole + fraction.slice(0, 2).padEnd(2, '0'));
}

/**
 * Whether a crossing lowers the requirement: the band entered requires less than the band before it (today's requirement for
 * the first crossing, the crossing before it for the next). Compared as hundredths, never as floats.
 */
export function crossingLowers(
    previousPercent: string,
    newPercent: string,
): boolean {
    return hundredths(newPercent) < hundredths(previousPercent);
}

/** Whether a percent string (digits, at most 4 decimals) lies between 0 and 100, checked on the text, not as a float. */
export function isPercentInRange(percent: string): boolean {
    return /^(?:\d{1,2}(?:\.\d+)?|100(?:\.0+)?)$/.test(percent);
}

/** A decimal string without trailing zeros: "1.0700" is "1.07", "2.0000" is "2". Pure string work. */
export function trimDecimal(value: string): string {
    if (!value.includes('.')) {
        return value;
    }

    return value.replace(/0+$/, '').replace(/\.$/, '');
}

export type Generation = {
    validFrom: string;
    source: string;
    /** The bands, the lowest edge first. */
    bands: AmortisationRuleResource[];
    /** `in_force` on today's date, `upcoming` when it starts later, `replaced` when a later generation is in force. */
    state: 'in_force' | 'upcoming' | 'replaced';
    /** A generation with no band from zero leaves a loan to value uncovered; the status flags it. */
    complete: boolean;
};

/**
 * The rule rows grouped into their generations (every row of a day), the latest day first. The generation in force on
 * a day is the latest one that starts on or before it.
 */
export function generationsOf(
    rules: AmortisationRuleResource[],
    today: string,
): Generation[] {
    const days = [...new Set(rules.map((rule) => rule.valid_from))]
        .sort()
        .reverse();
    const inForce = days.find((day) => day <= today) ?? null;

    return days.map((day) => {
        const bands = rules
            .filter((rule) => rule.valid_from === day)
            .slice()
            .sort(
                (a, b) =>
                    hundredths(a.ltv_over_percent) -
                    hundredths(b.ltv_over_percent),
            );

        return {
            validFrom: day,
            source: bands[0]?.source ?? '',
            bands,
            state:
                day === inForce
                    ? 'in_force'
                    : day > today
                      ? 'upcoming'
                      : 'replaced',
            complete: bands.some(
                (band) => hundredths(band.ltv_over_percent) === 0,
            ),
        };
    });
}

export type BandInput = { ltv_over_percent: string; required_percent: string };

/**
 * The bands of a generation in the order they are posted: the highest edge first and the band from zero last. The API
 * takes one band a call and a generation is every row of its day, so a generation that stops half-way is flagged as
 * incomplete only while the band from zero is missing; posting that band last keeps a partial generation flagged
 * instead of silently requiring nothing where its higher bands are missing.
 */
export function postingOrder<T extends { ltv_over_percent: string }>(
    bands: T[],
): T[] {
    return bands
        .slice()
        .sort(
            (a, b) =>
                hundredths(b.ltv_over_percent) - hundredths(a.ltv_over_percent),
        );
}

export type BandsResult = { saved: number; failed: boolean };

/**
 * Posts the bands one at a time in posting order and stops at the first one that is refused. `post` says whether a band
 * was accepted. `saved` is how many were accepted, which are in the household's rules whatever happened to the rest.
 */
export async function postBands<T extends { ltv_over_percent: string }>(
    bands: T[],
    post: (band: T) => Promise<boolean>,
): Promise<BandsResult> {
    let saved = 0;

    for (const band of postingOrder(bands)) {
        if (!(await post(band))) {
            return { saved, failed: true };
        }

        saved++;
    }

    return { saved, failed: false };
}

/** The Tailwind chart token of a scenario in a comparison. */
export const scenarioColor = (index: number): string =>
    `chart-${(index % 6) + 1}`;

/**
 * An amount for a chart axis, short ("2,8 mn kr"): the figure is for a person to glance at, never to add up. The
 * exact amount is written by formatMoney in the table under the chart.
 */
export function formatMoneyCompact(money: MoneyAmount, locale: string): string {
    const formatter = new Intl.NumberFormat(locale, {
        style: 'currency',
        currency: money.currency,
        notation: 'compact',
        maximumFractionDigits: 1,
    });
    const digits = new Intl.NumberFormat(locale, {
        style: 'currency',
        currency: money.currency,
    }).resolvedOptions().maximumFractionDigits;

    return formatter.format(money.minor / 10 ** (digits ?? 2));
}

/** The last month of each calendar year in a list of `{month: 'YYYY-MM'}` rows, in order. */
export function lastOfEachYear<T extends { month: string }>(rows: T[]): T[] {
    const kept = new Map<string, T>();

    for (const row of rows) {
        kept.set(row.month.slice(0, 4), row);
    }

    return [...kept.values()];
}

export type AssumptionKind =
    | 'rate_change'
    | 'amortisation_change'
    | 'lump_sum'
    | 'valuation';

export type AssumptionMode = 'rate' | 'delta' | 'amount' | 'growth';

/** One what-if of a scenario as the editor holds it: the text of each field as it is typed. */
export type AssumptionRow = {
    key: number;
    type: AssumptionKind;
    /** The loan part's id, or `all` (a rate change may be for every part). */
    part: string;
    /** A month, `YYYY-MM`. */
    month: string;
    mode: AssumptionMode;
    value: string;
};

/** An assumption as the API shows and takes it. */
export type StoredAssumption = Record<
    string,
    number | string | null | undefined
>;

export const ASSUMPTION_KINDS: AssumptionKind[] = [
    'rate_change',
    'amortisation_change',
    'lump_sum',
    'valuation',
];

/** The editor rows of a scenario's assumptions (the keys are given by the caller). */
export function rowsFromAssumptions(
    assumptions: StoredAssumption[],
    currency: string,
    nextKey: () => number,
): AssumptionRow[] {
    const rows: AssumptionRow[] = [];

    for (const entry of assumptions) {
        const type = entry.type as AssumptionKind;
        const month = String(
            entry.type === 'lump_sum' ? entry.month : entry.from_month,
        ).slice(0, 7);
        const part =
            entry.part_id === null || entry.part_id === undefined
                ? 'all'
                : String(entry.part_id);
        const money = (minor: unknown): string =>
            moneyInputValue(Number(minor), currency);

        if (type === 'rate_change') {
            rows.push({
                key: nextKey(),
                type,
                part,
                month,
                mode: entry.rate === null ? 'delta' : 'rate',
                value: trimDecimal(String(entry.rate ?? entry.delta ?? '')),
            });
        } else if (type === 'amortisation_change') {
            rows.push({
                key: nextKey(),
                type,
                part,
                month,
                mode: 'amount',
                value: money(entry.monthly_amortisation_minor),
            });
        } else if (type === 'lump_sum') {
            rows.push({
                key: nextKey(),
                type,
                part,
                month,
                mode: 'amount',
                value: money(entry.amount_minor),
            });
        } else if (type === 'valuation') {
            rows.push({
                key: nextKey(),
                type,
                part: 'all',
                month,
                mode: entry.amount_minor === null ? 'growth' : 'amount',
                value:
                    entry.amount_minor === null
                        ? trimDecimal(String(entry.annual_growth_percent ?? ''))
                        : money(entry.amount_minor),
            });
        }
    }

    return rows;
}

export type RowProblems = Record<
    number,
    { part?: true; month?: true; value?: true }
>;

export type AssumptionsResult =
    | { ok: true; assumptions: Record<string, unknown>[] }
    | { ok: false; problems: RowProblems };

/**
 * The API body of the editor rows, or what is wrong with which row. Money is read as minor units, rates and growth
 * stay strings; nothing is a float.
 */
export function assumptionsFromRows(
    rows: AssumptionRow[],
    currency: string,
): AssumptionsResult {
    const problems: RowProblems = {};
    const assumptions: Record<string, unknown>[] = [];

    for (const row of rows) {
        const problem: RowProblems[number] = {};
        const month = /^\d{4}-(0[1-9]|1[0-2])$/.test(row.month)
            ? `${row.month}-01`
            : null;
        const needsPart =
            row.type === 'amortisation_change' || row.type === 'lump_sum';
        const part = row.part === 'all' ? null : Number(row.part);

        if (month === null) {
            problem.month = true;
        }

        if (needsPart && (part === null || !Number.isSafeInteger(part))) {
            problem.part = true;
        }

        if (row.type === 'rate_change') {
            const value =
                row.mode === 'delta'
                    ? parseSignedDecimalInput(row.value, {
                          whole: 3,
                          decimals: 4,
                      })
                    : parseDecimalInput(row.value, { whole: 3, decimals: 4 });

            if (
                value === null ||
                (row.mode === 'rate' && !isPercentInRange(value)) ||
                (row.mode === 'delta' &&
                    !isPercentInRange(value.replace('-', '')))
            ) {
                problem.value = true;
            }

            if (Object.keys(problem).length === 0) {
                assumptions.push({
                    type: row.type,
                    part_id: part,
                    from_month: month,
                    rate: row.mode === 'rate' ? value : null,
                    delta: row.mode === 'delta' ? value : null,
                });
            }
        } else if (row.type === 'valuation' && row.mode === 'growth') {
            const value = parseSignedDecimalInput(row.value, {
                whole: 3,
                decimals: 4,
            });

            if (value === null || !isPercentInRange(value.replace('-', ''))) {
                problem.value = true;
            }

            if (Object.keys(problem).length === 0) {
                assumptions.push({
                    type: row.type,
                    from_month: month,
                    annual_growth_percent: value,
                });
            }
        } else {
            const minor = parseMoneyInput(row.value, currency);

            // A lump sum and a value are above zero; an amortisation may be zero.
            if (
                minor === null ||
                (row.type !== 'amortisation_change' && minor === 0)
            ) {
                problem.value = true;
            }

            if (Object.keys(problem).length === 0) {
                if (row.type === 'amortisation_change') {
                    assumptions.push({
                        type: row.type,
                        part_id: part,
                        from_month: month,
                        monthly_amortisation_minor: minor,
                    });
                } else if (row.type === 'lump_sum') {
                    assumptions.push({
                        type: row.type,
                        part_id: part,
                        month,
                        amount_minor: minor,
                    });
                } else {
                    assumptions.push({
                        type: row.type,
                        from_month: month,
                        amount_minor: minor,
                    });
                }
            }
        }

        if (Object.keys(problem).length > 0) {
            problems[row.key] = problem;
        }
    }

    return Object.keys(problems).length === 0
        ? { ok: true, assumptions }
        : { ok: false, problems };
}

/** The fields an assumption of any type can have, as the API names them. */
const ASSUMPTION_FIELDS: Record<string, keyof RowServerErrors[number]> = {
    type: 'other',
    part_id: 'part',
    from_month: 'month',
    month: 'month',
    rate: 'value',
    delta: 'value',
    monthly_amortisation_minor: 'value',
    amount_minor: 'value',
    annual_growth_percent: 'value',
};

/** What the API refused about one row of what-ifs, by the field of the row it belongs to. */
export type RowServerErrors = Record<
    number,
    { part?: string; month?: string; value?: string; other?: string }
>;

/** The error keys the API can name for the first `count` assumptions, to show next to the rows. */
export function assumptionErrorKeys(count: number): string[] {
    const keys: string[] = [];

    for (let index = 0; index < count; index++) {
        for (const field of Object.keys(ASSUMPTION_FIELDS)) {
            keys.push(`assumptions.${index}.${field}`);
        }
    }

    return keys;
}

/**
 * The errors the API gave for `assumptions.N.field`, sorted to the row N and its field. The message names its field by the
 * path ("The assumptions.0.rate field ..."), which means nothing to a person, so the path is replaced by the label of
 * the field the row shows.
 */
export function rowErrorsFrom(
    errors: Record<string, string | undefined>,
    labels: { part: string; month: string; value: string; other: string },
): RowServerErrors {
    const found: RowServerErrors = {};

    for (const [key, message] of Object.entries(errors)) {
        const match = /^assumptions\.(\d+)\.([a-z_]+)$/.exec(key);
        const place = match ? ASSUMPTION_FIELDS[match[2] ?? ''] : undefined;

        if (!match || place === undefined || message === undefined) {
            continue;
        }

        const row = (found[Number(match[1])] ??= {});

        row[place] ??= message.replace(
            /assumptions\.\d+\.[a-z_]+/g,
            labels[place].toLowerCase(),
        );
    }

    return found;
}

/**
 * A short fingerprint of data: it is the same for the same data and changes when any of it changes. A panel keyed by it
 * starts over when the figures it was loaded for change, so what it fetched before is never shown beside new figures.
 */
export function fingerprint(data: unknown): string {
    const text = JSON.stringify(data) ?? '';
    let hash = 5381;

    for (let index = 0; index < text.length; index++) {
        hash = ((hash << 5) + hash + text.charCodeAt(index)) | 0;
    }

    return `${text.length}-${(hash >>> 0).toString(36)}`;
}
