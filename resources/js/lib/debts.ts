import type { ChartPoint } from '@/components/charts/chartData';
import {
    formatDecimal,
    formatMoney,
    formatMonth,
    formatMonthName,
} from '@/composables/useFormat';
import type { MoneyAmount } from '@/composables/useFormat';
import type { Translate } from '@/composables/useTranslate';
import { isMonthKey } from '@/lib/costs';
import { parseDecimalInput } from '@/lib/decimalInput';
import { shiftMonth } from '@/lib/months';
import { moneyInputValue, parseMoneyInput } from '@/lib/parseMoneyInput';
import { plural } from '@/lib/plural';
import type { DebtKind, PaymentWay } from '@/typefinder/enums';
import type {
    PersonalDebtForecastResource,
    PersonalDebtPayableResource,
    PersonalDebtResource,
    PersonalDebtSummaryResource,
    PersonalDebtTrialResource,
} from '@/typefinder/resources';
import type { RouteDefinition } from '@/wayfinder';

/*
 * What the pages about debts say. The forecast itself is the server's alone: nothing here works out a payment, interest or
 * a month to come.
 */

export type Debt = PersonalDebtResource;
export type DebtSummary = PersonalDebtSummaryResource;
export type DebtForecast = PersonalDebtForecastResource;
export type DebtTrial = PersonalDebtTrialResource;
export type DebtPlan = Debt['plans'][number];
export type DebtRate = Debt['rates'][number];

/** How often a debt can be paid. */
export type DebtInterval = 'month' | 'quarter';

/** The most decimals the API takes of a yearly rate, and of how much of a bill is paid. */
export const RATE_LIMITS = { whole: 3, decimals: 4 };
const PERCENT_LIMITS = { whole: 3, decimals: 2 };

/** The kinds with one balance and one rate. Collected loans have a form of their own. */
export const KINDS: DebtKind[] = ['card', 'student', 'instalment', 'loan'];

export const kindLabel = (t: Translate, kind: DebtKind): string =>
    ({
        card: t('Credit card'),
        student: t('Student loan'),
        instalment: t('Instalment plan'),
        loan: t('Other loan'),
        collected: t('Collected loans'),
    })[kind];

export const wayLabel = (
    t: Translate,
    way: PaymentWay,
    kind: DebtKind,
): string =>
    ({
        // With loans that are paid together it is the sum of them all that stays.
        same: kind === 'collected' ? t('Fixed amount') : t('The same sum'),
        straight: t('Straight amortisation'),
        full: t('The whole bill'),
        lowest: t('The lowest amount'),
        minimum: t('The lowest amount'),
    })[way];

/** The ways a kind can be paid, the most likely first. */
export function waysFor(kind: DebtKind): PaymentWay[] {
    switch (kind) {
        case 'card':
            return ['full', 'lowest', 'same'];
        case 'collected':
            return ['same', 'minimum'];
        default:
            return ['same', 'straight'];
    }
}

/** Whether an amount is typed for a way of paying: not for one that goes by the bill or by the loans. */
export const hasAmount = (way: PaymentWay): boolean =>
    way !== 'full' && way !== 'minimum';

/** An amount with how often it is paid. */
export const amountText = (
    t: Translate,
    amount: MoneyAmount,
    interval: string,
): string =>
    interval === 'quarter'
        ? t(':amount a quarter', { amount: formatMoney(amount) })
        : t(':amount a month', { amount: formatMoney(amount) });

/** The same for a way with one amount: with straight amortisation the interest and the fee come on top of it. */
export const paidText = (
    t: Translate,
    way: PaymentWay,
    amount: MoneyAmount,
    interval: string,
): string =>
    way === 'straight'
        ? t(':payment plus interest and fee', {
              payment: amountText(t, amount, interval),
          })
        : amountText(t, amount, interval);

/**
 * How a debt is paid, on one line. With the lowest amounts of collected loans the sum changes, so it is only told where the
 * present one is given.
 */
export function planText(
    t: Translate,
    plan: DebtPlan,
    kind: DebtKind,
    present: MoneyAmount | null = null,
): string {
    const { way, amount, interval } = plan;

    if (kind === 'collected') {
        const sum = way === 'minimum' ? present : amount;

        if (sum === null) {
            return wayLabel(t, way, kind);
        }

        const values = { amount: amountText(t, sum, interval) };

        return way === 'minimum'
            ? t(':amount (lowest amount)', values)
            : t(':amount (fixed amount)', values);
    }

    const paid = {
        same: () => paidText(t, way, amount, interval),
        straight: () => paidText(t, way, amount, interval),
        full: () => t('all of the bill'),
        lowest: () =>
            t(':percent % of the bill, at least :amount', {
                percent: formatDecimal(plan.lowest_percent ?? '0'),
                amount: formatMoney(plan.amount),
            }),
        minimum: () => wayLabel(t, way, kind),
    }[plan.way]();

    return plan.purchases.minor > 0
        ? t(':payment, with new purchases of :amount a month', {
              payment: paid,
              amount: formatMoney(plan.purchases),
          })
        : paid;
}

/** The text with a capital first, for where it stands by itself. */
export const capitalised = (text: string): string =>
    text.charAt(0).toUpperCase() + text.slice(1);

/** Where a debt goes, and whether that is something to warn about. */
export function outcomeOf(
    t: Translate,
    forecast: DebtForecast,
    inUse: boolean,
): { text: string; warning: boolean } {
    switch (forecast.outcome) {
        case 'never':
            return {
                text: t('Never paid off with this payment'),
                warning: true,
            };
        case 'grows':
            return {
                text: t('the bill grows with this payment'),
                warning: true,
            };
        case 'settles':
            return {
                text:
                    forecast.settles_at === null
                        ? t('the bill keeps shrinking, but is never fully paid')
                        : t('the bill settles at :amount', {
                              amount: formatMoney(forecast.settles_at),
                          }),
                warning: false,
            };
        case 'moved':
            return { text: t('moved to another debt'), warning: false };
        case 'paid_off':
            return {
                text:
                    inUse || forecast.payoff_month === null
                        ? t('used on and on')
                        : t('paid off in :month', {
                              month: formatMonth(forecast.payoff_month),
                          }),
                warning: false,
            };
    }
}

/** Whether it is a card that is ended though something is owed on it, or will be by then: less was paid than planned. */
export const owesAfterEnd = (
    debt: Pick<DebtSummary, 'ended_from' | 'is_over' | 'forecast'>,
): boolean =>
    debt.ended_from !== null &&
    !debt.is_over &&
    debt.forecast.outcome !== 'paid_off';

/**
 * What to warn of on such a card, in place of where its payments lead; null for any other debt. What is left counts the
 * payments made, so it is the amount only when no more of them come.
 */
export function endedOwingText(
    t: Translate,
    debt: Pick<
        DebtSummary,
        'ended_from' | 'is_over' | 'forecast' | 'counted_from' | 'left'
    >,
): string | null {
    if (debt.ended_from === null || !owesAfterEnd(debt)) {
        return null;
    }

    const month = formatMonth(debt.ended_from);

    return debt.counted_from === null
        ? t('Ended from :month, but :amount is still owed', {
              month,
              amount: formatMoney(debt.left),
          })
        : t('Ended from :month, but something will still be owed then', {
              month,
          });
}

/** What the interest comes to until the last payment; null when there is none, or it says nothing. */
export const interestText = (
    t: Translate,
    forecast: DebtForecast,
    inUse: boolean,
): string | null =>
    forecast.interest === null || inUse
        ? null
        : t('interest :amount', { amount: formatMoney(forecast.interest) });

/**
 * How a payment that is tried differs from the present one, by what the server compared: the last month and the interest, or
 * what is owed after a year where there is no last month to compare. Nothing when only one of them is ever paid off, which
 * the outcomes say. After a year it is the bill of a card that is compared, before it is paid: the curve has what is left
 * after the payment.
 */
export function trialDifferences(
    t: Translate,
    trial: DebtTrial,
    isCard: boolean,
): string[] {
    const { now, tried, months_earlier: earlier, interest_less: less } = trial;

    if (earlier !== null && less !== null) {
        const count = Math.abs(earlier);
        const amount = formatMoney({ ...less, minor: Math.abs(less.minor) });

        return [
            earlier === 0
                ? t('The same month')
                : earlier > 0
                  ? plural(t, count, '1 month sooner', ':count months sooner')
                  : plural(t, count, '1 month later', ':count months later'),
            less.minor === 0
                ? t('the same interest')
                : less.minor > 0
                  ? t(':amount less in interest', { amount })
                  : t(':amount more in interest', { amount }),
        ];
    }

    const isNever = [now, tried].map(({ outcome }) => outcome === 'never');

    if (isNever[0] !== isNever[1]) {
        return [];
    }

    const owed = {
        tried: formatMoney(tried.after_12_months.owed),
        now: formatMoney(now.after_12_months.owed),
    };

    return [
        isCard
            ? t('In 12 months: a bill of :tried instead of :now', owed)
            : t('In 12 months: :tried left instead of :now', owed),
        t('interest until then :tried instead of :now', {
            tried: formatMoney(tried.after_12_months.interest),
            now: formatMoney(now.after_12_months.interest),
        }),
    ];
}

/**
 * What is left of an instalment without interest, by the number of payments left: each less its fee. Null when that is not
 * known, or no whole amount.
 */
export function balanceFromPayments(
    left: string,
    paymentMinor: number | null,
    feeMinor: number | null,
): number | null {
    const count = /^\d{1,4}$/.test(left.trim()) ? Number(left.trim()) : 0;

    if (
        count === 0 ||
        paymentMinor === null ||
        feeMinor === null ||
        paymentMinor <= feeMinor
    ) {
        return null;
    }

    const balance = count * (paymentMinor - feeMinor);

    return Number.isSafeInteger(balance) ? balance : null;
}

/** Whether a month comes after all of a debt that is paid off, so that nothing is owed then. */
export const isAfterLast = (
    debt: Pick<Debt, 'next_from'> & {
        forecast: Pick<DebtForecast, 'outcome'>;
        months: Pick<Debt['months'][number], 'month'>[];
    },
    month: string,
): boolean =>
    debt.next_from === null &&
    debt.forecast.outcome === 'paid_off' &&
    debt.months.every((one) => one.month < month);

/**
 * What a debt that is no card owes before the payment of a month by the forecast, which a new balance is compared with. A
 * balance entered for the month itself is no forecast, so it is left out: what the month before ended with is there. Null
 * when it is not known, and in the first month, which has nothing before it.
 */
export function forecastFor(
    debt: Pick<Debt, 'currency' | 'next_from'> & {
        balances: Pick<Debt['balances'][number], 'month'>[];
        forecast: Pick<DebtForecast, 'outcome'>;
        months: Pick<Debt['months'][number], 'month' | 'owed' | 'left'>[];
    },
    month: string,
): MoneyAmount | null {
    const first = debt.balances[0]?.month;

    if (!isMonthKey(month) || first === undefined || month <= first) {
        return null;
    }

    const at = (key: string) => debt.months.find((one) => one.month === key);
    const isEntered = debt.balances.some((one) => one.month === month);

    return (
        (isEntered ? at(shiftMonth(month, -1))?.left : undefined) ??
        at(month)?.owed ??
        (isAfterLast(debt, month)
            ? { minor: 0, currency: debt.currency }
            : null)
    );
}

/** What a field holds for what the balance of a month has as borrowed: nothing without such a balance, or when it has none. */
export function borrowedIn(
    balances: Pick<Debt['balances'][number], 'month' | 'borrowed'>[],
    month: string,
): string {
    const borrowed = balances.find((one) => one.month === month)?.borrowed;

    return borrowed === undefined || borrowed.minor === 0
        ? ''
        : moneyInputValue(borrowed.minor, borrowed.currency);
}

/**
 * What a field holds when another month is chosen: what is stored for that month, but what is typed stays. Only text that
 * differs from what is stored for the month one leaves is typed.
 */
export const keepTyped = (
    value: string,
    storedBefore: string,
    storedNow: string,
): string =>
    value.trim() === '' || value === storedBefore ? storedNow : value;

/** What is in force in a month: the latest that has started by then, else the first. */
export const inForce = <T extends { from: string }>(
    all: T[],
    month: string,
): T | undefined => all.findLast(({ from }) => from <= month) ?? all[0];

export const planInForce = (
    plans: DebtPlan[],
    month: string,
): DebtPlan | undefined => inForce(plans, month);

export const rateInForce = (
    rates: DebtRate[],
    month: string,
): DebtRate | undefined => inForce(rates, month);

/**
 * The due month to suggest for a payment that starts in a month: the next one of the payment in force then, so that a
 * quarterly payment keeps its months. One that changes how often it is paid is due at once.
 */
export function dueSuggestion(
    debt: Pick<Debt, 'plans'>,
    from: string,
    interval: DebtInterval,
): string {
    const plan = planInForce(debt.plans, from);

    if (!isMonthKey(from) || plan?.interval !== interval) {
        return from;
    }

    const step = interval === 'quarter' ? 3 : 1;
    let due = plan.due_from;

    while (due < from) {
        due = shiftMonth(due, step);
    }

    return due;
}

/** The month to suggest for ending a card: the one after its latest balance, the first it can be. */
export const endSuggestion = (debt: Pick<Debt, 'balances'>): string =>
    shiftMonth(debt.balances.at(-1)?.month ?? '', 1);

/** How a debt is paid, as it is typed. */
export type PlanInput = {
    way: PaymentWay;
    amount: string;
    percent: string;
    interval: DebtInterval;
    dueFrom: string;
    /** For a card: the new purchases expected each month. */
    purchases: string;
};

export type PlanBody = {
    way: PaymentWay;
    amount_minor?: number;
    lowest_percent?: string;
    /** Neither is there for collected loans, which are paid every month from the first. */
    interval?: DebtInterval;
    due_from?: string;
    purchases_minor?: number;
};

/** What an amount field says when it cannot be read. */
export const amountError = (t: Translate): string =>
    t(
        'Enter an amount like 12 500 or 12500,50, with at most the decimals the currency has.',
    );

/** What a field for a yearly rate says when it cannot be read. */
export const rateError = (t: Translate): string =>
    t(
        'Enter a percent like 12 or 6,25, from 0 to 100 with at most 4 decimals.',
    );

/**
 * What is typed about the payment as the API takes it, with only the fields that the kind and the way have, or null with what
 * is wrong, by the names the API has for the fields.
 */
export function readPlan(
    t: Translate,
    kind: DebtKind,
    currency: string,
    input: PlanInput,
): { body: PlanBody | null; errors: Record<string, string> } {
    const errors: Record<string, string> = {};
    const amount = parseMoneyInput(input.amount, currency);
    const percent = parseDecimalInput(input.percent, PERCENT_LIMITS);
    const purchases = parseMoneyInput(input.purchases, currency);

    if (hasAmount(input.way) && amount === null) {
        errors.amount_minor = amountError(t);
    }

    if (input.way === 'lowest' && percent === null) {
        errors.lowest_percent = t(
            'Enter a percent like 70 or 1,5, from 0 to 100 with at most 2 decimals.',
        );
    }

    if (kind !== 'collected' && !isMonthKey(input.dueFrom)) {
        errors.due_from = t('Choose a month.');
    }

    if (kind === 'card' && purchases === null) {
        errors.purchases_minor = t(
            'Enter an amount, or 0 to count without new purchases.',
        );
    }

    if (Object.keys(errors).length > 0) {
        return { body: null, errors };
    }

    return {
        errors,
        body: {
            way: input.way,
            ...(hasAmount(input.way) ? { amount_minor: amount ?? 0 } : {}),
            ...(input.way === 'lowest' && percent !== null
                ? { lowest_percent: percent }
                : {}),
            ...(kind === 'collected'
                ? {}
                : { interval: input.interval, due_from: input.dueFrom }),
            ...(kind === 'card' ? { purchases_minor: purchases ?? 0 } : {}),
        },
    };
}

/**
 * What is owed before the first payment to come, where the curve starts. What is left of collected loans is more than that when
 * one of them starts later.
 */
export const owedAtStart = (
    debt: Pick<Debt, 'left' | 'counted_from' | 'months'>,
): MoneyAmount =>
    debt.months.find(({ month }) => month === debt.counted_from)?.owed ??
    debt.left;

/** One of the person's payments, which a new debt can take the place of. */
export type ReplaceablePayment = { id: string; name: string; currency: string };

/** Why the payment that is picked cannot be replaced by a debt in a currency; null when it can, or none is picked. */
export function replaceProblem(
    t: Translate,
    payments: ReplaceablePayment[],
    picked: string | null,
    currency: string,
): string | null {
    const payment = payments.find(({ id }) => id === picked);

    return payment === undefined || payment.currency === currency
        ? null
        : t(
              'The payment is in :currency and the debt in :other. Choose No, or a payment in the same currency.',
              { currency: payment.currency, other: currency },
          );
}

/** What a debt may ask before something is removed from it, and where to go on after. */
export type Removal = {
    title: string;
    description: string;
    target: RouteDefinition<'delete'>;
    /** The word on the button; "Remove" when none is given. */
    confirm?: string;
    /** The id of the heading that takes the focus once it is gone; none when the debt itself goes. */
    focus: string | null;
};

/** The most months to show of a debt that has no end. */
const OPEN_MONTHS = 60;

/** One way of paying, month by month; `open` when it has no last payment. */
type CurveInput = {
    name: string;
    color?: string;
    open: boolean;
    months: { month: string; left: MoneyAmount }[];
};

/**
 * The lines of the curve: what is owed before the first payment, then what is left after each. A line without an end is cut
 * after five years: what has grown for longer would press the other one flat. `openTo` is the last month it shows. `longTo`
 * is that of a line that does have an end, but later than the months the server gives. Both are null when nothing is cut.
 */
export function curve(
    ways: CurveInput[],
    owed: MoneyAmount,
): {
    lines: { name: string; color?: string; points: ChartPoint[] }[];
    openTo: string | null;
    longTo: string | null;
} {
    let openTo: string | null = null;
    let longTo: string | null = null;

    const lines = ways.flatMap(({ name, color, open, months }) => {
        const [first] = months;
        const shown = open ? months.slice(0, OPEN_MONTHS) : months;

        if (first === undefined) {
            return [];
        }

        const last = shown.at(-1) ?? first;

        if (shown.length < months.length) {
            openTo = last.month;
        } else if (!open && last.left.minor > 0) {
            longTo = last.month;
        }

        return [
            {
                name,
                ...(color === undefined ? {} : { color }),
                points: [
                    { x: shiftMonth(first.month, -1), y: owed.minor },
                    ...shown.map(({ month, left }) => ({
                        x: month,
                        y: left.minor,
                    })),
                ],
            },
        ];
    });

    return { lines, openTo, longTo };
}

/** What can be chosen as paid on a debt in an open month. */
export type DebtPayable = PersonalDebtPayableResource;

/** A month as a button names it: with its year only when that is not the present one. */
export const monthBeside = (month: string, currentMonth: string): string =>
    month.slice(0, 4) === currentMonth.slice(0, 4)
        ? formatMonthName(month)
        : formatMonth(month);

/** The debt the dialog for what was paid is about. */
export type PaidDebt = {
    id: string;
    name: string;
    currency: string;
    isCard: boolean;
    /** The open months to choose among, the one to start with first. */
    payable: DebtPayable[];
};

/** A debt of the signed-in person as that dialog takes it. */
export const paidDebt = (debt: DebtSummary): PaidDebt => ({
    id: debt.id,
    name: debt.name,
    currency: debt.currency,
    isCard: debt.kind === 'card',
    payable: debt.payable ?? [],
});

export type PaidChoice = 'planned' | 'lowest' | 'all' | 'nothing' | 'own';

/**
 * The amounts to choose among as paid in a month; an own amount is always there besides them. Two with the same amount are
 * there once, as the first of them.
 */
export function paidChoices(
    payable: DebtPayable,
): { choice: PaidChoice; minor: number }[] {
    const choices: { choice: PaidChoice; minor: number }[] = [
        ...(payable.due
            ? [{ choice: 'planned' as const, minor: payable.planned.minor }]
            : []),
        // Nothing at all is called neither the lowest amounts nor the whole debt.
        ...(payable.lowest && payable.lowest.minor > 0
            ? [{ choice: 'lowest' as const, minor: payable.lowest.minor }]
            : []),
        ...(payable.all.minor > 0
            ? [{ choice: 'all' as const, minor: payable.all.minor }]
            : []),
        { choice: 'nothing', minor: 0 },
    ];

    return choices.filter(
        ({ minor }, index) =>
            choices.findIndex((other) => other.minor === minor) === index,
    );
}

/** What is chosen from the start: what is entered now, or else the plan, or an own amount when nothing is planned. */
export function startingChoice(payable: DebtPayable): PaidChoice {
    const { actual } = payable;

    if (actual === null) {
        return payable.due ? 'planned' : 'own';
    }

    return (
        paidChoices(payable).find(({ minor }) => minor === actual.minor)
            ?.choice ?? 'own'
    );
}
