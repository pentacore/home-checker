import type { SharePart } from '@/composables/useShareSplit';
import { parsePartyKey } from '@/lib/ledger';
import type { SplitMode } from '@/typefinder/enums';
import type { PersonalExpenseResource } from '@/typefinder/resources';

/** A purchase as it was typed, when all of it can be read. */
export type Purchase = {
    day: string;
    description: string;
    minor: number;
    currency: string;
    /** Typed by hand; null for the rate of the day. */
    rate: string | null;
    category: number | null;
    /** The id of the card that paid; null for an account or cash. */
    card: string | null;
};

/** A decimal string without the zeros at its end. */
export const withoutZeros = (decimal: string): string =>
    decimal.replace(/(\.\d*?)0+$/, '$1').replace(/\.$/, '');

export const categoryChange = (
    expense: PersonalExpenseResource,
    category: number | null,
): Record<string, unknown> =>
    category === expense.category_id ? {} : { category_id: category };

/** The rate to send, when it is not what the API keeps by itself: a rate typed by hand goes with its currency. */
function rateChange(
    expense: PersonalExpenseResource,
    { rate, currency }: Purchase,
    baseCurrency: string,
): Record<string, unknown> {
    if (currency === baseCurrency) {
        return {};
    }

    const there =
        currency === expense.total.currency && expense.rate_overridden
            ? expense.rate
            : null;

    return (rate && withoutZeros(rate)) === (there && withoutZeros(there))
        ? {}
        : { rate };
}

/** What differs from the expense there is, so that nothing changed elsewhere is put back. */
export function changesOf(
    expense: PersonalExpenseResource,
    purchase: Purchase,
    baseCurrency: string,
): Record<string, unknown> {
    const { day, description, minor, currency, category, card } = purchase;
    const isOther =
        minor !== expense.total.minor || currency !== expense.total.currency;

    return {
        ...(day === expense.spent_on ? {} : { spent_on: day }),
        ...(description === expense.description ? {} : { description }),
        ...(isOther ? { total_minor: minor, currency } : {}),
        ...rateChange(expense, purchase, baseCurrency),
        ...categoryChange(expense, category),
        ...(card === (expense.card?.id ?? null) ? {} : { debt_id: card }),
    };
}

/** An own expense as the API takes it. */
export const ownBody = (purchase: Purchase): Record<string, unknown> => ({
    spent_on: purchase.day,
    description: purchase.description,
    total_minor: purchase.minor,
    currency: purchase.currency,
    ...(purchase.rate === null ? {} : { rate: purchase.rate }),
    category_id: purchase.category,
    debt_id: purchase.card,
});

/** An entry of the ledger as the API takes it. The card is not there: it is private, and the ledger does not know it. */
export const entryBody = (
    purchase: Purchase,
    shares: { payerKey: string; mode: SplitMode; parts: SharePart[] | null },
): Record<string, unknown> => ({
    kind: 'expense',
    occurred_on: purchase.day,
    description: purchase.description,
    payer: parsePartyKey(shares.payerKey),
    total_minor: purchase.minor,
    currency: purchase.currency,
    rate: purchase.rate,
    split: shares.mode,
    parts: shares.parts,
    category_id: purchase.category,
});

/** The id of an entry in the answer that made it; null when there is none to read. */
export const idOf = (answer: unknown): number | null => {
    const id = (answer as { data?: { id?: unknown } | null } | null | undefined)
        ?.data?.id;

    return typeof id === 'number' ? id : null;
};
