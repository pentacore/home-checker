import { formatMoney, formatMonth } from '@/composables/useFormat';
import type { MoneyAmount } from '@/composables/useFormat';
import type { Translate } from '@/composables/useTranslate';
import { RATE_LIMITS, amountError, rateError } from '@/lib/debts';
import type { Debt, DebtTrial } from '@/lib/debts';
import { parseDecimalInput } from '@/lib/decimalInput';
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
};

export type LoanBody = {
    name: string;
    balance_minor: number;
    percent: string;
    minimum_minor: number;
    came_with_move: boolean;
};

export type LoanBalanceBody = { loan_id: string; balance_minor: number };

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
});

/** A minimum may be left out: there is none then. */
const minimumMinor = (text: string, currency: string): number | null =>
    text.trim() === '' ? 0 : parseMoneyInput(text, currency);

/**
 * New loans as the API takes them, or none of them with what is wrong, by the names the API has for the fields
 * (`loans.0.name`).
 */
export function readLoans(
    t: Translate,
    rows: LoanInput[],
    currency: string,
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
        }

        return {
            name,
            balance_minor: balance ?? 0,
            percent: percent ?? '',
            minimum_minor: minimum ?? 0,
            came_with_move: row.cameWithMove,
        };
    });

    return { loans: Object.keys(errors).length > 0 ? [] : loans, errors };
}

/** The names the API has for the fields of so many new loans. */
export const loanFields = (count: number): string[] =>
    Array.from({ length: count }, (_value, index) =>
        ['name', 'balance_minor', 'percent', 'minimum_minor'].map(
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
 * the loan, and under `balances` when all are empty.
 */
export function readBalances(
    t: Translate,
    rows: { id: string; balance: string }[],
    currency: string,
): { balances: LoanBalanceBody[]; errors: Record<string, string> } {
    const errors: Record<string, string> = {};
    const balances: LoanBalanceBody[] = [];

    for (const { id, balance } of rows) {
        if (balance.trim() === '') {
            continue;
        }

        const minor = parseMoneyInput(balance, currency);

        if (minor === null) {
            errors[id] = amountError(t);
        } else {
            balances.push({ loan_id: id, balance_minor: minor });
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

/** What the lowest amounts typed for new loans come to; null while one of them cannot be read. */
export function minimumsOf(rows: LoanInput[], currency: string): number | null {
    let sum = 0;

    for (const { minimum } of rows) {
        const minor = minimumMinor(minimum, currency);

        if (minor === null) {
            return null;
        }

        sum += minor;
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

/**
 * What a loan owes before the payment of a month, by the server's forecast: what is left after it, with the payment back and the
 * interest off. Null when the loan has nothing in that month, or it is not among those the page has.
 */
export function forecastIn(
    months: Pick<Debt['months'][number], 'month' | 'loans'>[],
    loanId: string,
    month: string,
): MoneyAmount | null {
    const share = months
        .find((row) => row.month === month)
        ?.loans?.find(({ id }) => id === loanId);

    return share === undefined
        ? null
        : {
              ...share.left,
              minor: share.left.minor + share.paid.minor - share.interest.minor,
          };
}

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

/**
 * With the lowest amounts as the payment, each loan that owes something needs one. The errors go by the names the API has for
 * the fields.
 */
export const needMinimum = (
    t: Translate,
    loans: LoanBody[],
): Record<string, string> =>
    Object.fromEntries(
        loans.flatMap(({ balance_minor, minimum_minor }, index) =>
            balance_minor > 0 && minimum_minor === 0
                ? [
                      [
                          `loans.${index}.minimum_minor`,
                          t('Enter the lowest amount of the loan.'),
                      ],
                  ]
                : [],
        ),
    );
