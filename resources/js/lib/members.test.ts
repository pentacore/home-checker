import { describe, expect, it } from 'vite-plus/test';
import {
    contributesUntil,
    contributionLines,
    earliestStart,
    firstOpenMonth,
    mayLoseAccess,
    needsIncome,
    readContribution,
} from '@/lib/members';
import type { Contribution, MemberRow } from '@/lib/members';

const contribution = (
    kind: Contribution['kind'],
    valid_from: string,
): Contribution => ({
    id: 1,
    kind,
    amount: kind === 'fixed' ? { minor: 150000, currency: 'SEK' } : null,
    valid_from,
});

const member = (with_: Partial<MemberRow>): MemberRow => ({
    id: 2,
    name: 'Alex',
    email: 'alex@example.com',
    locale: 'sv',
    role: 'manager',
    active: true,
    deactivated_at: null,
    is_you: false,
    is_payer: false,
    has_two_factor: false,
    contribution: null,
    planned: [],
    income_from: null,
    ...with_,
});

describe('mayLoseAccess', () => {
    it('is not for yourself, the payer or someone who is out already', () => {
        expect(mayLoseAccess(member({}))).toBe(true);
        expect(mayLoseAccess(member({ is_you: true }))).toBe(false);
        expect(mayLoseAccess(member({ is_payer: true }))).toBe(false);
        expect(mayLoseAccess(member({ active: false }))).toBe(false);
    });
});

describe('firstOpenMonth', () => {
    it('is this month unless it is closed', () => {
        expect(firstOpenMonth('2026-12', null)).toBe('2026-12');
        expect(firstOpenMonth('2026-12', '2026-11')).toBe('2026-12');
        expect(firstOpenMonth('2026-12', '2026-12')).toBe('2027-01');
        expect(firstOpenMonth('2026-09', '2026-09')).toBe('2026-10');
    });
});

describe('earliestStart', () => {
    it('is the month after the latest closed one, also when that is in the past', () => {
        expect(earliestStart('2026-10')).toBe('2026-11');
        expect(earliestStart('2026-12')).toBe('2027-01');
    });

    it('is not bounded when no month is closed', () => {
        expect(earliestStart(null)).toBeUndefined();
    });
});

describe('contributesUntil', () => {
    const share = contribution('share', '1000-01-01');
    const fixed = contribution('fixed', '2027-02-01');
    const none = contribution('none', '2027-01-01');

    it('is the last month of someone deactivated who still contributes', () => {
        const until = (with_: Partial<MemberRow>) =>
            contributesUntil(member({ active: false, ...with_ }));

        expect(until({ contribution: share, planned: [none] })).toBe('2026-12');
        expect(
            until({
                contribution: null,
                planned: [fixed, contribution('none', '2027-04-01')],
            }),
        ).toBe('2027-03');
    });

    it('is nothing for someone who has ended or who is active', () => {
        expect(
            contributesUntil(member({ active: false, contribution: none })),
        ).toBeNull();
        expect(contributesUntil(member({ active: false }))).toBeNull();
        expect(
            contributesUntil(member({ contribution: share, planned: [none] })),
        ).toBeNull();
    });
});

describe('needsIncome', () => {
    it('asks on a share when no income is in force on the first of the month', () => {
        const share = { kind: 'share', month: '2027-01' } as const;

        expect(needsIncome(share, null)).toBe(true);
        expect(needsIncome(share, '2027-01-02')).toBe(true);
        expect(needsIncome(share, '2027-01-01')).toBe(false);
        expect(needsIncome({ ...share, kind: 'fixed' }, null)).toBe(false);
        expect(needsIncome({ ...share, kind: 'none' }, null)).toBe(false);
    });
});

describe('readContribution', () => {
    const input = {
        kind: 'fixed',
        month: '2027-01',
        amount: '1 500',
        income: 'x',
    } as const;

    it('sends only what belongs to the kind', () => {
        expect(readContribution(input, 'SEK', null)).toEqual({
            problems: [],
            amounts: { amount_minor: 150000 },
        });
        expect(
            readContribution({ ...input, kind: 'none' }, 'SEK', null),
        ).toEqual({ problems: [], amounts: {} });
        expect(
            readContribution(
                { ...input, kind: 'share', income: '25 000,50' },
                'SEK',
                null,
            ),
        ).toEqual({ problems: [], amounts: { income_minor: 2500050 } });
        expect(
            readContribution({ ...input, kind: 'share' }, 'SEK', '2026-08-01'),
        ).toEqual({ problems: [], amounts: {} });
    });

    it('names what has to be corrected', () => {
        expect(
            readContribution({ ...input, month: '', amount: '0' }, 'SEK', null),
        ).toEqual({ problems: ['month', 'amount'] });
        expect(
            readContribution({ ...input, kind: 'share' }, 'SEK', null),
        ).toEqual({ problems: ['income'] });
    });
});

describe('contributionLines', () => {
    const fromStart = contribution('share', '1000-01-01');
    const later = contribution('fixed', '2027-03-01');

    it('shows no date for what applies now', () => {
        expect(
            contributionLines({ contribution: fromStart, planned: [] }),
        ).toEqual([{ contribution: fromStart, from: null }]);
    });

    it('shows the month of a change ahead', () => {
        expect(
            contributionLines({ contribution: fromStart, planned: [later] }),
        ).toEqual([
            { contribution: fromStart, from: null },
            { contribution: later, from: '2027-03' },
        ]);
    });

    it('shows only the start of someone who contributes nothing yet', () => {
        const none = contribution('none', '2026-01-01');

        for (const now of [none, null]) {
            expect(
                contributionLines({ contribution: now, planned: [later] }),
            ).toEqual([{ contribution: later, from: '2027-03' }]);
        }
    });

    it('says when nothing was ever chosen', () => {
        expect(contributionLines({ contribution: null, planned: [] })).toEqual([
            { contribution: null, from: null },
        ]);
    });
});
