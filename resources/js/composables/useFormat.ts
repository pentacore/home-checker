import { usePage } from '@inertiajs/vue3';

export type MoneyAmount = {
    minor: number;
    currency: string;
};

const currentLocale = (): string => usePage().props.locale;

/**
 * Formats an amount held in minor units. The number of fraction digits comes
 * from the currency (2 for SEK, 0 for JPY), never from a fixed 100.
 */
export function formatMoney(money: MoneyAmount, locale?: string): string {
    const formatter = new Intl.NumberFormat(locale ?? currentLocale(), {
        style: 'currency',
        currency: money.currency,
    });
    const fractionDigits =
        formatter.resolvedOptions().maximumFractionDigits ?? 2;

    return formatter.format(money.minor / 10 ** fractionDigits);
}

/**
 * Formats a date-only ISO string (YYYY-MM-DD). It is read and written as UTC,
 * so the calendar day never moves with the viewer's timezone.
 */
export function formatDate(iso: string, locale?: string): string {
    const date = new Date(`${iso.slice(0, 10)}T00:00:00Z`);

    if (Number.isNaN(date.getTime())) {
        return iso;
    }

    return new Intl.DateTimeFormat(locale ?? currentLocale(), {
        dateStyle: 'long',
        timeZone: 'UTC',
    }).format(date);
}

/**
 * Formats a moment (an ISO 8601 timestamp) in the household's own time,
 * Europe/Stockholm, whatever the viewer's timezone: "17 dec. 2026 11:04:05".
 */
export function formatDateTime(iso: string, locale?: string): string {
    const date = new Date(iso);

    if (Number.isNaN(date.getTime())) {
        return iso;
    }

    return new Intl.DateTimeFormat(locale ?? currentLocale(), {
        dateStyle: 'medium',
        timeStyle: 'medium',
        timeZone: 'Europe/Stockholm',
    }).format(date);
}

/**
 * Formats a month key (YYYY-MM) as its month and year, "augusti 2026" in
 * Swedish and "August 2026" in English. Read as UTC, like formatDate.
 */
export function formatMonth(key: string, locale?: string): string {
    const date = new Date(`${key.slice(0, 7)}-01T00:00:00Z`);

    if (Number.isNaN(date.getTime())) {
        return key;
    }

    return new Intl.DateTimeFormat(locale ?? currentLocale(), {
        month: 'long',
        year: 'numeric',
        timeZone: 'UTC',
    }).format(date);
}

/**
 * Formats a decimal string such as "11.4825000000" (an exchange rate, a price
 * per kWh, a quantity), with the trailing zeros dropped and the decimal mark
 * of the language. Pure string work: the decimal is never read as a float.
 */
export function formatDecimal(value: string, locale?: string): string {
    const match = /^(\d+)(?:\.(\d*))?$/.exec(value.trim());

    if (match === null) {
        return value;
    }

    const [, whole = '', fraction = ''] = match;
    const trimmed = fraction.replace(/0+$/, '');

    if (trimmed === '') {
        return whole;
    }

    const decimal =
        new Intl.NumberFormat(locale ?? currentLocale())
            .formatToParts(1.5)
            .find((part) => part.type === 'decimal')?.value ?? '.';

    return `${whole}${decimal}${trimmed}`;
}

/** Formats an exchange rate; see formatDecimal. */
export const formatRate = formatDecimal;
