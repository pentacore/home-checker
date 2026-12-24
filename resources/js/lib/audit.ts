import type { MoneyAmount } from '@/composables/useFormat';

/** One value of an audit entry, ready to show: an amount, or plain text. */
export type ChangeValue =
    | { kind: 'money'; money: MoneyAmount }
    | { kind: 'null' }
    | { kind: 'bool'; value: boolean }
    | { kind: 'text'; text: string };

/**
 * One changed column of an audit entry. A side the entry does not have is null: a creation has no `before`, a
 * deletion no `after`.
 */
export type ChangeRow = {
    column: string;
    label: string;
    before: ChangeValue | null;
    after: ChangeValue | null;
};

/**
 * The columns whose `_minor` amount is always in the household's base currency: a month's frozen figures and the
 * household's own rounding step. Every other amount column is in the currency of its record, so it is shown as money
 * only when the entry itself says which.
 */
const baseCurrencyColumns = new Set([
    'partner_rounding_minor',
    'shared_total_minor',
    'calculated_transfer_minor',
    'transfer_override_minor',
    'base_minor',
    'from_savings_minor',
    'partner_part_minor',
    // The names since the figures of a month are stored per person; the entries before then keep the ones above.
    'transfer_rounding_minor',
    'fixed_minor',
    'calculated_minor',
    'override_minor',
]);

const isRecord = (value: unknown): value is Record<string, unknown> =>
    typeof value === 'object' && value !== null && !Array.isArray(value);

/**
 * The columns of one side as an object. PHP sends an empty array, not an empty object, for a side with nothing.
 */
const sideOf = (values: unknown): Record<string, unknown> =>
    isRecord(values) ? values : {};

/** Columns that have been replaced since the entry was recorded, by the name that says the same today. */
const renamedColumns: Record<string, string> = {
    partner_id: 'member_id',
    partner_rounding_minor: 'transfer_rounding_minor',
    partner_ratio: 'ratio',
    partner_part_minor: 'part_minor',
};

/** `from_savings_minor` as "From savings minor": the column read as words, nothing dropped; a replaced column by its present name. */
export function humanizeColumn(column: string): string {
    const words = (renamedColumns[column] ?? column)
        .replaceAll('_', ' ')
        .trim();

    return words.charAt(0).toUpperCase() + words.slice(1);
}

/**
 * The currency an amount column is in on one side: the base currency for a column that is always in it (whatever
 * `currency` the entry carries, since that is the currency of the record's own amounts), else the `currency` of that
 * side, else the one the other side carries (only changed columns are recorded), else unknown.
 */
function currencyOf(
    column: string,
    own: Record<string, unknown>,
    other: Record<string, unknown>,
    baseCurrency: string,
): string | null {
    if (baseCurrencyColumns.has(column)) {
        return baseCurrency;
    }

    for (const side of [own, other]) {
        const currency = side.currency;

        if (typeof currency === 'string' && /^[A-Z]{3}$/.test(currency)) {
            return currency;
        }
    }

    return null;
}

function valueOf(
    column: string,
    value: unknown,
    currency: string | null,
): ChangeValue {
    if (value === null || value === undefined) {
        return { kind: 'null' };
    }

    if (typeof value === 'boolean') {
        return { kind: 'bool', value };
    }

    if (
        column.endsWith('_minor') &&
        typeof value === 'number' &&
        Number.isInteger(value) &&
        currency !== null
    ) {
        return { kind: 'money', money: { minor: value, currency } };
    }

    return {
        kind: 'text',
        text: typeof value === 'string' ? value : JSON.stringify(value),
    };
}

/**
 * The changed columns of an audit entry, before and after, in the order they were recorded (the columns before the
 * change first, then those only the new side has). An amount is money when its currency is certain and a plain
 * number otherwise; nothing is left out and nothing is cut short.
 */
export function changeRows(
    oldValues: unknown,
    newValues: unknown,
    baseCurrency: string,
): ChangeRow[] {
    const before = sideOf(oldValues);
    const after = sideOf(newValues);
    const columns = [
        ...new Set([...Object.keys(before), ...Object.keys(after)]),
    ];

    return columns.map((column) => ({
        column,
        label: humanizeColumn(column),
        before: Object.hasOwn(before, column)
            ? valueOf(
                  column,
                  before[column],
                  currencyOf(column, before, after, baseCurrency),
              )
            : null,
        after: Object.hasOwn(after, column)
            ? valueOf(
                  column,
                  after[column],
                  currencyOf(column, after, before, baseCurrency),
              )
            : null,
    }));
}
