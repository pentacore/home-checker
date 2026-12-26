import { formatMoney, formatMonth } from '@/composables/useFormat';
import type { MoneyAmount } from '@/composables/useFormat';
import type { Translate } from '@/composables/useTranslate';
import { isMonthKey } from '@/lib/costs';
import type { PaymentInterval } from '@/typefinder/enums';
import type {
    PersonalLineResource,
    PersonalMonthFiguresResource,
    PersonalMonthResource,
    PersonalMonthSummaryResource,
    SharedMonthResource,
    SharedPagePaymentResource,
} from '@/typefinder/resources';

/** A month of one's own, or of someone who shares theirs: what both have. */
export type PersonalMonth = PersonalMonthFiguresResource;
export type PersonalLine = PersonalLineResource;
/** A payment of one's own, or without `shared` that of someone who shares their whole page. */
export type Payment = SharedPagePaymentResource & { shared?: boolean };
export type PaymentPrice = Payment['prices'][number];

/** What stands where a figure is not known. It is never a zero. */
export const UNKNOWN = '–';

/** The most characters the API takes: `App\Personal\PersonalLimits` has the same numbers. */
export const NAME_LENGTH = 100;
export const COMMENT_LENGTH = 500;

export const INTERVALS: PaymentInterval[] = [
    'month',
    'quarter',
    'half_year',
    'year',
    'once',
];

export const intervalLabel = (
    t: Translate,
    interval: PaymentInterval,
): string =>
    ({
        month: t('Every month'),
        quarter: t('Every quarter'),
        half_year: t('Every half-year'),
        year: t('Every year'),
        once: t('Once'),
    })[interval];

/** A figure of a month as it is written, and whether more goes out than comes in. */
export const figure = (
    amount: MoneyAmount | null,
): { text: string; shortfall: boolean } => ({
    text: amount === null ? UNKNOWN : formatMoney(amount),
    shortfall: amount !== null && amount.minor < 0,
});

/** What a month lacks for its figure; `spread-rate` is only of the figure where payments are spread out. */
export type UnknownReason = 'pay' | 'household' | 'rate' | 'spread-rate';

/** Whether a line counts and no rate can be had for it. One that is not due has no amount either, and lacks nothing. */
export const lacksRate = (line: PersonalLine): boolean =>
    line.counts && line.base === null;

/** Why it is not known what is left of a month: everything it lacks, or nothing when it is known. */
export function unknownReasons(month: PersonalMonth): UnknownReason[] {
    if (month.left !== null) {
        return [];
    }

    // Without any pay, a month with other money in still has a figure. `App\Personal\MonthCalculator` has the same rule.
    const hasMoney =
        (month.pay.actual ?? month.pay.planned) !== null ||
        month.lines.some(
            (line) =>
                line.counts &&
                line.direction === 'in' &&
                (line.actual ?? line.planned).minor !== 0,
        );

    const reasons: UnknownReason[] = [];

    if (!hasMoney) {
        reasons.push('pay');
    }

    if (month.household.state === 'not_ready') {
        reasons.push('household');
    }

    if (month.lines.some(lacksRate)) {
        reasons.push('rate');
    }

    return reasons;
}

/** Why only the spread figure is not known. What both lack is said of the first one. */
export const unknownSpreadReasons = (month: PersonalMonth): UnknownReason[] =>
    month.left !== null && month.spread === null ? ['spread-rate'] : [];

/** Whether the household's part can still be another one, so that closing the month has to be confirmed. */
export const householdCanChange = (month: PersonalMonth): boolean =>
    month.household.state === 'amount' && !month.household.closed;

export type MonthSpending = {
    /** What left the person's money. */
    expenses: MoneyAmount | null;
    /** The part of `expenses` that is still to come. */
    upcoming: MoneyAmount | null;
    onCard: MoneyAmount | null;
    /** What was borrowed and paid back to them. */
    movesIn: MoneyAmount | null;
    /** What they lent and paid back. */
    movesOut: MoneyAmount | null;
    /** All that the ledger adds, below zero for money out: for a reader who does not see what is behind it. */
    ledger: MoneyAmount | null;
};

/**
 * What the expenses and the ledger do to a month. Each is null when it does not count in the month or the reader is not shown
 * it: a page of someone else has less of it than one's own.
 */
export function spendingOf(
    month: PersonalMonth | PersonalMonthResource | SharedMonthResource,
): MonthSpending {
    const {
        expenses = null,
        upcoming = null,
        on_card: onCard = null,
        moves = null,
        moves_out: movesOut = null,
        ledger = null,
    } = month as Partial<PersonalMonthResource & SharedMonthResource>;

    return {
        expenses,
        upcoming,
        onCard,
        movesIn:
            moves === null || movesOut === null
                ? null
                : {
                      minor: moves.minor + movesOut.minor,
                      currency: moves.currency,
                  },
        movesOut,
        ledger,
    };
}

/** The lines of a month to come that are worth a name: what does not come back every month. */
export const inOtherMonths = (month: PersonalMonth): PersonalLine[] =>
    month.lines.filter((line) => line.interval !== 'month');

/** The months before and after one, of those there is a page for; the list has the latest first. */
export function monthsBeside(
    months: PersonalMonthSummaryResource[],
    key: string,
): { previous: string | null; next: string | null } {
    const index = months.findIndex(({ month }) => month === key);

    return {
        previous: months[index + 1]?.month ?? null,
        next: index > 0 ? (months[index - 1]?.month ?? null) : null,
    };
}

/** The month a new price is suggested from: the next one the payment is due, else the last one it was. */
export const suggestedPriceMonth = (payment: Payment): string =>
    payment.next_month ??
    payment.last_payment ??
    payment.prices.at(-1)?.from ??
    '';

/** The prices that start after the last month of the payment, so nothing is ever paid at them. */
export const neverUsed = (payment: Payment): PaymentPrice[] =>
    payment.prices.filter(
        ({ from }) => payment.last_month !== null && from > payment.last_month,
    );

/** The same as `App\Personal\PaymentInterval::months()`. */
const MONTHS: Record<PaymentInterval, number | null> = {
    month: 1,
    quarter: 3,
    half_year: 6,
    year: 12,
    once: null,
};

/** The months from one payment to the next, or null for what is paid once. */
export const intervalMonths = (interval: PaymentInterval): number | null =>
    MONTHS[interval];

const monthNumber = (key: string): number =>
    Number(key.slice(0, 4)) * 12 + Number(key.slice(5, 7));

/**
 * Whether a price that starts in a month moves the coming payments: they are counted from that month, and it is not one
 * the payment is due in anyway. `App\Personal\PaymentSchedule` has the rule itself.
 */
export function movesSchedule(payment: Payment, from: string): boolean {
    const inForce = payment.prices.findLast((price) => price.from <= from);

    if (!isMonthKey(from) || inForce === undefined) {
        return false;
    }

    const months = MONTHS[inForce.interval];
    const passed = monthNumber(from) - monthNumber(inForce.from);

    return months === null ? passed !== 0 : passed % months !== 0;
}

/** A currency code as the API takes it, or null for what is none. */
export function currencyCode(text: string): string | null {
    const code = text.trim().toUpperCase();

    return /^[A-Z]{3}$/.test(code) ? code : null;
}

/** What is said of a payment on one line: the amount, how often, and the months of the next and the last payment. */
export function paymentFacts(
    t: Translate,
    payment: Pick<
        Payment,
        'amount' | 'interval' | 'next_month' | 'last_payment'
    >,
): string[] {
    const { amount, interval, next_month: next, last_payment: last } = payment;
    const facts = [formatMoney(amount), intervalLabel(t, interval)];

    if (next !== null) {
        const month = formatMonth(next);

        facts.push(
            interval === 'once'
                ? t('to be paid in :month', { month })
                : t('next in :month', { month }),
        );
    }

    if (last !== null && interval !== 'once') {
        facts.push(t('last payment :month', { month: formatMonth(last) }));
    } else if (next === null) {
        facts.push(t('nothing more is due'));
    }

    return facts;
}

/**
 * What a new price does besides the amount: it becomes the last payment (`last`) when it is paid once, or moves the later
 * ones (`moves`). Null when neither, or when there is no month to go by.
 */
export function priceEffect(
    payment: Payment,
    from: string,
    interval: PaymentInterval,
): 'last' | 'moves' | null {
    if (!isMonthKey(from) || from < (payment.prices[0]?.from ?? '')) {
        return null;
    }

    if (interval === 'once') {
        return 'last';
    }

    return movesSchedule(payment, from) ? 'moves' : null;
}

/** Whether a payment is made once and never again: it has one price, in one month. */
export const isOneOff = (payment: Payment): boolean =>
    payment.prices[0]?.interval === 'once';
