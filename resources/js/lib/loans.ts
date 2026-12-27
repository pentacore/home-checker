import { formatMoney, formatMonth } from '@/composables/useFormat';
import type { MoneyAmount } from '@/composables/useFormat';
import type { Translate } from '@/composables/useTranslate';
import { isMonthKey } from '@/lib/costs';
import { RATE_LIMITS, amountError, rateError } from '@/lib/debts';
import type { Debt, DebtTrial } from '@/lib/debts';
import { parseDecimalInput } from '@/lib/decimalInput';
import { shiftMonth } from '@/lib/months';
import { parseMoneyInput } from '@/lib/parseMoneyInput';
import type { PersonalDebtLoanResource } from '@/typefinder/resources';

/*
 * What the pages say and read about the loans of a collected debt. How a payment is divided among them is the server's alone.
 */

export type Loan = PersonalDebtLoanResource;

/** The most loans a debt can have, as in the API. */
export const MAX_LOANS = 20;

/** A new loan as it is typed. */
export type LoanInput = {
    /** Tells the loans of a form apart while they come and go. */
    key: number;
    name: string;
    balance: string;
    percent: string;
    minimum: string;
    /** Whether it was, or was part of, a debt that moves. */
    cameWithMove: boolean;
    /** Whether it was taken in its first month; one that came with a move never was. */
    isNew: boolean;
};

export type LoanBody = {
    name: string;
    balance_minor: number;
    percent: string;
    minimum_minor: number;
    came_with_move: boolean;
    is_new: boolean;
};

export type LoanBalanceBody = {
    loan_id: string;
    balance_minor: number;
    borrowed_minor?: number;
};

/** A debt that can move, with the first month it can. */
export type MovableDebt = {
    id: string;
    name: string;
    currency: string;
    from: string;
};

/** An empty loan. It counts as one that came with a debt that moves until the person says that it did not. */
export const emptyLoan = (key: number): LoanInput => ({
    key,
    name: '',
    balance: '',
    percent: '',
    minimum: '',
    cameWithMove: true,
    isNew: false,
});

/** A minimum may be left out: there is none then. */
const minimumMinor = (text: string, currency: string): number | null =>
    text.trim() === '' ? 0 : parseMoneyInput(text, currency);

/**
 * New loans as the API takes them, or none of them with what is wrong, by the names the API has for the fields
 * (`loans.0.name`). With the lowest amounts as the payment, each loan that owes something needs one.
 */
export function readLoans(
    t: Translate,
    rows: LoanInput[],
    currency: string,
    needsMinimum = false,
): { loans: LoanBody[]; errors: Record<string, string> } {
    const errors: Record<string, string> = {};

    const loans = rows.map((row, index) => {
        const name = row.name.trim();
        const balance = parseMoneyInput(row.balance, currency);
        const percent = parseDecimalInput(row.percent, RATE_LIMITS);
        const minimum = minimumMinor(row.minimum, currency);

        if (name === '') {
            errors[`loans.${index}.name`] = t('Enter a name.');
        }

        if (balance === null) {
            errors[`loans.${index}.balance_minor`] = amountError(t);
        }

        if (percent === null) {
            errors[`loans.${index}.percent`] = rateError(t);
        }

        if (minimum === null) {
            errors[`loans.${index}.minimum_minor`] = amountError(t);
        } else if (needsMinimum && minimum === 0 && balance !== 0) {
            errors[`loans.${index}.minimum_minor`] = t(
                'Enter the lowest amount of the loan.',
            );
        }

        return {
            name,
            balance_minor: balance ?? 0,
            percent: percent ?? '',
            minimum_minor: minimum ?? 0,
            came_with_move: row.cameWithMove,
            is_new: row.isNew && !row.cameWithMove,
        };
    });

    return { loans: Object.keys(errors).length > 0 ? [] : loans, errors };
}

/** What is typed to work out the lowest amount of a loan from. */
export type InstalmentInput = {
    original: string;
    percent: string;
    months: string;
    /** How many payments are made; empty when it is not said. */
    paid: string;
};

export type InstalmentBody = {
    original_minor: number;
    currency: string;
    percent: string;
    months: number;
    paid?: number;
};

/** What was worked out, as the fields of a loan hold it. The balance is null when the payments made are not known. */
export type UsedInstalment = {
    percent: string;
    minimum: string;
    balance: string | null;
};

/** The longest time a loan is worked out for, as in the API. */
const MAX_INSTALMENT_MONTHS = 600;

/** A whole number of months or payments; null when it is not one. */
const parseCount = (text: string): number | null => {
    const compact = text.replace(/\s/g, '');

    return /^\d{1,4}$/.test(compact) ? Number(compact) : null;
};

/**
 * What to work out a lowest amount from as the API takes it, or null while something is missing or wrong. A field that is still
 * empty is not wrong yet.
 */
export function readInstalment(
    t: Translate,
    currency: string,
    input: InstalmentInput,
): { body: InstalmentBody | null; errors: Record<string, string> } {
    const errors: Record<string, string> = {};
    const isTyped = (text: string): boolean => text.trim() !== '';

    const original = parseMoneyInput(input.original, currency);
    const percent = parseDecimalInput(input.percent, RATE_LIMITS);
    const months = parseCount(input.months);
    const paid = parseCount(input.paid);

    if (isTyped(input.original) && (original === null || original === 0)) {
        errors.original_minor =
            original === null
                ? amountError(t)
                : t('Enter an amount above zero, like 100 or 50,50.');
    }

    if (isTyped(input.percent) && percent === null) {
        errors.percent = rateError(t);
    }

    const isTime =
        months !== null && months > 0 && months <= MAX_INSTALMENT_MONTHS;

    if (isTyped(input.months) && !isTime) {
        errors.months = t('Enter a whole number from 1 to :max.', {
            max: MAX_INSTALMENT_MONTHS,
        });
    }

    if (isTyped(input.paid) && (paid === null || (isTime && paid > months))) {
        errors.paid = isTime
            ? t('Enter a whole number from 0 to :max.', { max: months })
            : t('Enter a whole number.');
    }

    if (
        Object.keys(errors).length > 0 ||
        original === null ||
        percent === null ||
        months === null
    ) {
        return { body: null, errors };
    }

    return {
        body: {
            original_minor: original,
            currency,
            percent,
            months,
            ...(paid === null ? {} : { paid }),
        },
        errors,
    };
}

/** The names the API has for the fields of so many new loans. */
export const loanFields = (count: number): string[] =>
    Array.from({ length: count }, (_value, index) =>
        ['name', 'balance_minor', 'percent', 'minimum_minor', 'is_new'].map(
            (field) => `loans.${index}.${field}`,
        ),
    ).flat();

/** Which loans came with the debts that move: none when none does, and a single loan without being asked about. */
export const markMoved = (rows: LoanInput[], moves: string[]): LoanInput[] =>
    rows.map((row) => ({
        ...row,
        cameWithMove:
            moves.length > 0 && (rows.length === 1 || row.cameWithMove),
    }));

/**
 * New balances as the API takes them, without the loans whose field is empty. Or none of them with what is wrong, by the id of
 * the loan (`borrowed.` before it for what is borrowed), and under `balances` when all are empty.
 */
export function readBalances(
    t: Translate,
    rows: {
        id: string;
        balance: string;
        /** What is said to be borrowed; left out where it is not asked. */
        borrowed?: string;
    }[],
    currency: string,
): { balances: LoanBalanceBody[]; errors: Record<string, string> } {
    const errors: Record<string, string> = {};
    const balances: LoanBalanceBody[] = [];

    for (const { id, balance, borrowed = '' } of rows) {
        if (balance.trim() === '') {
            continue;
        }

        const minor = parseMoneyInput(balance, currency);
        const isBorrowed = borrowed.trim() !== '';
        const added = isBorrowed ? parseMoneyInput(borrowed, currency) : 0;

        if (added === null) {
            errors[`borrowed.${id}`] = amountError(t);
        }

        if (minor === null) {
            errors[id] = amountError(t);
        } else if (added !== null) {
            balances.push({
                loan_id: id,
                balance_minor: minor,
                ...(isBorrowed ? { borrowed_minor: added } : {}),
            });
        }
    }

    if (Object.keys(errors).length > 0) {
        return { balances: [], errors };
    }

    return balances.length > 0
        ? { balances, errors }
        : {
              balances,
              errors: {
                  balances: t('Enter the balance of at least one loan.'),
              },
          };
}

/**
 * What the lowest amounts typed for new loans come to; null while one of them cannot be read. No loan counts for more than is
 * owed on it, by the server's rule.
 */
export function minimumsOf(rows: LoanInput[], currency: string): number | null {
    let sum = 0;

    for (const { minimum, balance } of rows) {
        const minor = minimumMinor(minimum, currency);

        if (minor === null) {
            return null;
        }

        sum += Math.min(minor, parseMoneyInput(balance, currency) ?? minor);
    }

    return sum;
}

/** Whether a loan has not started in the month the debt is counted from: it owes something, but gets nothing of the payment. */
const isToStart = (loan: Loan): boolean =>
    loan.gets === null && loan.left.minor > 0;

/** What a loan gets of the next payment, or why it gets nothing. */
export function sharesText(t: Translate, loan: Loan): string {
    const [first] = loan.balances;

    if (loan.gets !== null) {
        const gets = t('gets :amount now', { amount: formatMoney(loan.gets) });

        return loan.minimum.minor > 0
            ? `${gets}, ${t('at least :amount', { amount: formatMoney(loan.minimum) })}`
            : gets;
    }

    return isToStart(loan) && first !== undefined
        ? t('starts in :month', { month: formatMonth(first.month) })
        : t('nothing left to pay');
}

/** The first month of a loan, that of its first balance. */
export const startOf = (loan: Pick<Loan, 'balances'>): string =>
    loan.balances[0]?.month ?? '';

/**
 * What a loan owes before the payment of a month, by the server's forecast: 0 once it is cleared. Null when it is not known:
 * before the loan starts, or after the months the page has of a debt that goes on.
 */
export function forecastIn(
    debt: Pick<Debt, 'currency' | 'next_from'> & {
        forecast: Pick<Debt['forecast'], 'outcome'>;
        months: Pick<Debt['months'][number], 'month' | 'loans'>[];
    },
    loan: Pick<Loan, 'id' | 'balances'>,
    month: string,
): MoneyAmount | null {
    if (!isMonthKey(month) || month < startOf(loan)) {
        return null;
    }

    const row = debt.months.find((one) => one.month === month);
    const isAfterAll =
        debt.next_from === null &&
        debt.forecast.outcome === 'paid_off' &&
        debt.months.every((one) => one.month < month);

    if (row === undefined && !isAfterAll) {
        return null;
    }

    return (
        row?.loans?.find(({ id }) => id === loan.id)?.owed ?? {
            minor: 0,
            currency: debt.currency,
        }
    );
}

/**
 * What a new balance of a loan is compared with, as `forecastFor` has it for a debt: a balance entered for the month itself is
 * no forecast, so what the month before ended with is there instead.
 */
export function loanForecastFor(
    debt: Parameters<typeof forecastIn>[0],
    loan: Parameters<typeof forecastIn>[1],
    month: string,
): MoneyAmount | null {
    if (!isMonthKey(month) || month <= startOf(loan)) {
        return null;
    }

    const before = loan.balances.some((balance) => balance.month === month)
        ? debt.months.find((one) => one.month === shiftMonth(month, -1))
        : undefined;

    return before === undefined
        ? forecastIn(debt, loan, month)
        : (before.loans?.find(({ id }) => id === loan.id)?.left ?? {
              minor: 0,
              currency: debt.currency,
          });
}

/** Why a debt cannot move to loans in a currency from a month on; null when it can. A month that is not one says so itself. */
export function moveProblem(
    t: Translate,
    debt: MovableDebt,
    month: string,
    currency: string,
): string | null {
    if (debt.currency !== currency) {
        return t(
            'The debt is in :currency, so it cannot move to loans in :other.',
            { currency: debt.currency, other: currency },
        );
    }

    return isMonthKey(month) && debt.from > month
        ? t('Can move from :month, after what is entered on it.', {
              month: formatMonth(debt.from),
          })
        : null;
}

/** What is wrong with the debts that are picked to move, by names that no field of the API has; empty when they can. */
export const readMoves = (
    t: Translate,
    movable: MovableDebt[],
    moves: string[],
    month: string,
    currency: string,
): Record<string, string> =>
    Object.fromEntries(
        movable
            .filter(({ id }) => moves.includes(id))
            .map((debt) => [
                `move.${debt.id}`,
                moveProblem(t, debt, month, currency),
            ])
            .filter((entry): entry is [string, string] => entry[1] !== null),
    );

/** When each loan is paid off with the payment that is tried, and when it is now. */
export const loanDifferences = (
    t: Translate,
    loans: DebtTrial['loans'],
): { id: string; name: string; text: string }[] =>
    loans.map(({ id, name, now, tried }) => {
        if (tried === null) {
            return { id, name, text: t('never paid off') };
        }

        const month = formatMonth(tried);
        const text =
            now === null
                ? t('paid off in :month', { month })
                : now === tried
                  ? t('paid off in :month, as now', { month })
                  : t('paid off in :month instead of :now', {
                        month,
                        now: formatMonth(now),
                    });

        return { id, name, text };
    });
