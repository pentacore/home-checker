import { firstOfMonth, isMonthKey, monthOf } from '@/lib/costs';
import { parseMoneyInput } from '@/lib/parseMoneyInput';
import type { ContributionKind } from '@/typefinder/enums';
import type { PageProps } from '@/typefinder/pages';

export type MemberRow = PageProps['settings/Members']['members'][number];
export type Contribution = NonNullable<MemberRow['contribution']>;

/** What a person types to choose a contribution. */
export type ContributionInput = {
    kind: ContributionKind;
    /** The first month, `YYYY-MM`. */
    month: string;
    amount: string;
    income: string;
};

/** The parts of the input that cannot be sent as they are. */
export type ContributionProblem = 'month' | 'amount' | 'income';

/**
 * What the server refuses anyway, so no button offers it: you cannot shut yourself out, and the payer stays an active
 * manager. The last manager is always the one who looks at the page.
 */
export const mayLoseAccess = (member: MemberRow): boolean =>
    member.active && !member.is_you && !member.is_payer;

/** The month a change is suggested from: this month, or the one after the latest closed month if that is later. */
export function firstOpenMonth(
    currentMonth: string,
    latestClosedMonth: string | null,
): string {
    if (latestClosedMonth === null || latestClosedMonth < currentMonth) {
        return currentMonth;
    }

    return monthAfter(latestClosedMonth);
}

/** The first month a change can apply from, also one that has passed: closed months never change. */
export const earliestStart = (
    latestClosedMonth: string | null,
): string | undefined =>
    latestClosedMonth === null ? undefined : monthAfter(latestClosedMonth);

/** The month after a month key: `2026-12` gives `2027-01`. */
export function monthAfter(key: string): string {
    const year = Number(key.slice(0, 4));
    const month = Number(key.slice(5, 7));

    return month === 12
        ? `${year + 1}-01`
        : `${year}-${String(month + 1).padStart(2, '0')}`;
}

/** The month before a month key: `2027-01` gives `2026-12`. */
export function monthBefore(key: string): string {
    const year = Number(key.slice(0, 4));
    const month = Number(key.slice(5, 7));

    return month === 1
        ? `${year - 1}-12`
        : `${year}-${String(month - 1).padStart(2, '0')}`;
}

/**
 * The last month of someone who is deactivated and contributes until then, `YYYY-MM`; null when they have ended already.
 */
export function contributesUntil(
    member: Pick<MemberRow, 'active' | 'contribution' | 'planned'>,
): string | null {
    const versions = [member.contribution, ...member.planned];
    const last = versions.findLastIndex(
        (version) => version !== null && version.kind !== 'none',
    );
    const end = versions[last + 1];

    return member.active || last === -1 || !end
        ? null
        : monthBefore(monthOf(end.valid_from));
}

/** Whether the person has to tell an income with a share from this month: costs are split by income. */
export const needsIncome = (
    input: Pick<ContributionInput, 'kind' | 'month'>,
    incomeFrom: string | null,
): boolean =>
    input.kind === 'share' &&
    (incomeFrom === null ||
        (isMonthKey(input.month) && incomeFrom > firstOfMonth(input.month)));

/** The amounts to send, in minor units, or the parts that have to be corrected first. */
export function readContribution(
    input: ContributionInput,
    currency: string,
    incomeFrom: string | null,
):
    | { problems: ContributionProblem[] }
    | {
          problems: [];
          amounts: { amount_minor?: number; income_minor?: number };
      } {
    const problems: ContributionProblem[] = [];
    const amounts: { amount_minor?: number; income_minor?: number } = {};

    if (!isMonthKey(input.month)) {
        problems.push('month');
    }

    if (input.kind === 'fixed') {
        const minor = parseMoneyInput(input.amount, currency);

        if (minor === null || minor < 1) {
            problems.push('amount');
        } else {
            amounts.amount_minor = minor;
        }
    }

    if (needsIncome(input, incomeFrom)) {
        const minor = parseMoneyInput(input.income, currency);

        if (minor === null) {
            problems.push('income');
        } else {
            amounts.income_minor = minor;
        }
    }

    return problems.length > 0 ? { problems } : { problems: [], amounts };
}

/** A part of the row about contributions: what, and from which month when that is worth telling. */
export type ContributionLine = {
    contribution: Contribution | null;
    from: string | null;
};

/**
 * What the row says about a member's contribution. The one in force has no date, since it only says that it applies.
 * Each change ahead has its month. Someone who starts later is shown by that alone, not as contributing nothing.
 */
export function contributionLines(
    member: Pick<MemberRow, 'contribution' | 'planned'>,
): ContributionLine[] {
    const planned = member.planned.map((contribution) => ({
        contribution,
        from: monthOf(contribution.valid_from),
    }));
    const contributes = (member.contribution?.kind ?? 'none') !== 'none';

    return contributes || planned.length === 0
        ? [{ contribution: member.contribution, from: null }, ...planned]
        : planned;
}
