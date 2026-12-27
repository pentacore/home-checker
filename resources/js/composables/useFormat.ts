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
 * Formats an amount whose currency code a person is still typing. A complete
 * code gives what formatMoney does; an empty or partial one ("", "E", "EU"),
 * which Intl refuses, gives the plain number with the typed text after it
 * ("12.50 EU"), so a half-typed currency never throws while a page renders.
 */
export function formatMoneyLoose(money: MoneyAmount, locale?: string): string {
    try {
        return formatMoney(money, locale);
    } catch (error) {
        if (!(error instanceof RangeError)) {
            throw error;
        }

        const digits = 2;
        const text = String(Math.trunc(Math.abs(money.minor))).padStart(
            digits + 1,
            '0',
        );
        const sign = money.minor < 0 ? '-' : '';
        const plain = `${sign}${text.slice(0, -digits)}.${text.slice(-digits)}`;

        return `${plain} ${money.currency}`.trim();
    }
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
 * Formats a date-only ISO string without its year, for a list where the month is said already: "5 dec." in Swedish and
 * "Dec 5" in English. Read as UTC, like formatDate.
 */
export function formatDayShort(iso: string, locale?: string): string {
    const date = new Date(`${iso.slice(0, 10)}T00:00:00Z`);

    if (Number.isNaN(date.getTime())) {
        return iso;
    }

    return new Intl.DateTimeFormat(locale ?? currentLocale(), {
        day: 'numeric',
        month: 'short',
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
 * Formats a moment like formatDateTime but to the minute, for a text where
 * the second says nothing: "17 dec. 2026 11:04".
 */
export function formatDateMinute(iso: string, locale?: string): string {
    const date = new Date(iso);

    if (Number.isNaN(date.getTime())) {
        return iso;
    }

    return new Intl.DateTimeFormat(locale ?? currentLocale(), {
        dateStyle: 'medium',
        timeStyle: 'short',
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
 * The name of the month of a month key (YYYY-MM) without its year, "november" in Swedish and "November" in English,
 * for a text beside something that already says the year.
 */
export function formatMonthName(key: string, locale?: string): string {
    const date = new Date(`${key.slice(0, 7)}-01T00:00:00Z`);

    if (Number.isNaN(date.getTime())) {
        return key;
    }

    return new Intl.DateTimeFormat(locale ?? currentLocale(), {
        month: 'long',
        timeZone: 'UTC',
    }).format(date);
}

/**
 * A month key (YYYY-MM) as short as a narrow column needs it, "jan. 2027" in Swedish and "Jan 2027" in English.
 */
export function formatMonthShort(key: string, locale?: string): string {
    const date = new Date(`${key.slice(0, 7)}-01T00:00:00Z`);

    if (Number.isNaN(date.getTime())) {
        return key;
    }

    return new Intl.DateTimeFormat(locale ?? currentLocale(), {
        month: 'short',
        year: 'numeric',
        timeZone: 'UTC',
    }).format(date);
}

/** Names after each other, "A, B och C" in Swedish and "A, B, and C" in English. */
export const formatList = (names: string[], locale?: string): string =>
    new Intl.ListFormat(locale ?? currentLocale()).format(names);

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
