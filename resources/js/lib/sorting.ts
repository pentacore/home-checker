import { intervalMonths } from '@/lib/personal';
import type { Payment, PersonalLine } from '@/lib/personal';

/** `added` is the order things were added in, and `date` the month a payment is due next. */
export type SortKey = 'added' | 'date' | 'amount' | 'name';
export type SortDirection = 'asc' | 'desc';
export type Sorting = { key: SortKey; direction: SortDirection };

export const DEFAULT_SORTING: Sorting = { key: 'added', direction: 'asc' };

/** The way round a list is first shown: the largest amounts first, and the rest from the start. */
export const firstDirection = (key: SortKey): SortDirection =>
    key === 'amount' ? 'desc' : 'asc';

/** A stored choice, or the order things were added in when it is none of those the list has. */
export function parseSorting(text: string, keys: SortKey[]): Sorting {
    const [key, direction] = text.split(':');
    const known = keys.find((candidate) => candidate === key);

    return known && (direction === 'asc' || direction === 'desc')
        ? { key: known, direction }
        : DEFAULT_SORTING;
}

export const writeSorting = ({ key, direction }: Sorting): string =>
    `${key}:${direction}`;

type Value = string | number | null;

/**
 * The rows by a value, in a copy. Rows without a value come last whichever way round it is, and equal rows keep the order
 * they were added in.
 */
function sortBy<T>(
    rows: T[],
    valueOf: (row: T) => Value,
    direction: SortDirection,
    locale: string,
): T[] {
    const sign = direction === 'asc' ? 1 : -1;
    const { compare } = new Intl.Collator(locale, { numeric: true });

    return rows
        .map((row) => ({ row, value: valueOf(row) }))
        .sort((a, b) => {
            if (a.value === null || b.value === null) {
                return Number(a.value === null) - Number(b.value === null);
            }

            return (
                sign *
                (typeof a.value === 'number' && typeof b.value === 'number'
                    ? a.value - b.value
                    : compare(String(a.value), String(b.value)))
            );
        })
        .map(({ row }) => row);
}

const inOrderAdded = <T>(rows: T[], direction: SortDirection): T[] =>
    direction === 'asc' ? [...rows] : rows.toReversed();

/** What a payment costs a month, so that a yearly one can be compared with a monthly. One made once counts in full. */
const perMonth = ({ amount, interval }: Payment): number =>
    amount.minor / (intervalMonths(interval) ?? 1);

/**
 * Payments in the order chosen. There is no rate to compare currencies by, so by amount each currency is kept together,
 * the household's first.
 */
export function sortPayments(
    payments: Payment[],
    { key, direction }: Sorting,
    baseCurrency: string,
    locale: string,
): Payment[] {
    switch (key) {
        case 'added':
            return inOrderAdded(payments, direction);
        case 'name':
            return sortBy(payments, ({ name }) => name, direction, locale);
        case 'date':
            return sortBy(
                payments,
                ({ next_month }) => next_month,
                direction,
                locale,
            );
        case 'amount':
            return sortBy(
                sortBy(payments, perMonth, direction, locale),
                ({ amount }) =>
                    amount.currency === baseCurrency ? '' : amount.currency,
                'asc',
                locale,
            );
    }
}

/**
 * What a line counts. That of a card without its bill is a guess, so it is not known until something is paid or the month is
 * closed.
 */
const counted = (
    { base, actual, asks_for_bill }: PersonalLine,
    isClosed: boolean,
): Value =>
    asks_for_bill && actual === null && !isClosed
        ? null
        : (base?.minor ?? null);

/** The lines of a month in the order chosen, by the amount each counts in the household's currency. */
export function sortLines(
    lines: PersonalLine[],
    { key, direction }: Sorting,
    locale: string,
    isClosed: boolean,
): PersonalLine[] {
    switch (key) {
        case 'name':
            return sortBy(lines, ({ name }) => name, direction, locale);
        case 'amount':
            return sortBy(
                lines,
                (line) => counted(line, isClosed),
                direction,
                locale,
            );
        default:
            // Every line is of the same month, so there is no other date to go by.
            return inOrderAdded(lines, direction);
    }
}
