import type { Translate } from '@/composables/useTranslate';
import { isMonthKey } from '@/lib/costs';
import { amountError } from '@/lib/debts';
import type { Debt } from '@/lib/debts';
import { shiftMonth } from '@/lib/months';
import { parseMoneyInput } from '@/lib/parseMoneyInput';

/*
 * What was owed on a debt before it was followed here: which debts take it, and how it is read from the form.
 */

/** How many months back an older balance can be, as in the API. */
export const OLDER_MONTHS_BACK = 120;

/** The loans of a collected debt that its older balances are the sum of: those it began with that were owed before. */
export const loansWithOlder = (debt: Debt): Debt['loans'] =>
    debt.loans.filter(
        ({ terms, came_with_move, is_new }) =>
            terms[0]?.from === debt.plans[0]?.from &&
            came_with_move !== true &&
            !is_new,
    );

/** The first month of a debt: older balances are from before it. */
export const firstMonthOf = (debt: Debt): string =>
    (debt.kind === 'collected' ? debt.plans[0]?.from : debt.rates[0]?.from) ??
    '';

/** The earliest month an older balance can be from: ten years back from the present one, as in the API. */
export const earliestOlder = (currentMonth: string): string =>
    shiftMonth(currentMonth, -OLDER_MONTHS_BACK);

/** Why a debt takes no older balances, by the rules of the server; null when it does. */
export function olderRefusal(
    t: Translate,
    debt: Debt,
    currentMonth: string,
): string | null {
    const isNew = t(
        'The debt is marked as new, so it has no older balances. Change that first.',
    );
    const refusal =
        firstMonthOf(debt) <= earliestOlder(currentMonth)
            ? t(
                  'The debt began at least ten years ago, so there is no older month to enter.',
              )
            : null;

    if (debt.kind !== 'collected') {
        return debt.is_new === true ? isNew : refusal;
    }

    if (loansWithOlder(debt).length > 0) {
        return refusal;
    }

    return debt.loans.some(
        ({ terms, is_new }) => is_new && terms[0]?.from === firstMonthOf(debt),
    )
        ? isNew
        : t(
              'This debt has no loan of its own from its first month, so it takes no older balances. What was owed on a debt that was moved here is entered on that debt.',
          );
}

/** An older balance as it is typed. */
export type OlderInput = { key: number; month: string; amount: string };

export type OlderBody = { month: string; amount_minor: number };

/** Older balances as the API takes them; none of them when something is wrong, by the names it has for the fields. */
export function readOlder(
    t: Translate,
    rows: OlderInput[],
    currency: string,
): { balances: OlderBody[]; errors: Record<string, string> } {
    const errors: Record<string, string> = {};
    const balances = rows.map(({ month, amount }, index): OlderBody => {
        const minor = parseMoneyInput(amount, currency);

        if (!isMonthKey(month)) {
            errors[`balances.${index}.month`] = t('Choose a month.');
        } else if (rows.findIndex((row) => row.month === month) < index) {
            errors[`balances.${index}.month`] = t(
                'The month is there already.',
            );
        }

        if (minor === null) {
            errors[`balances.${index}.amount_minor`] = amountError(t);
        }

        return { month, amount_minor: minor ?? 0 };
    });

    return {
        balances: Object.keys(errors).length > 0 ? [] : balances,
        errors,
    };
}

/** The month before the first one that has a balance or a row, to suggest for the next; null when none is left to enter. */
export const nextOlderMonth = (
    firstMonth: string,
    taken: string[],
    earliest: string,
): string | null => {
    let month = shiftMonth(firstMonth, -1);

    while (taken.includes(month)) {
        month = shiftMonth(month, -1);
    }

    return month < earliest ? null : month;
};
