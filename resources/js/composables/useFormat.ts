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
