import { describe, expect, it, vi } from 'vite-plus/test';
import type { Debt } from '@/lib/debts';
import {
    earliestOlder,
    loansWithOlder,
    nextOlderMonth,
    olderRefusal,
    readOlder,
} from '@/lib/olderBalances';

vi.mock('@inertiajs/vue3', () => ({
    usePage: () => ({ props: { locale: 'en', translations: {} } }),
}));

/** The English text with its values in place, as `useTranslate` gives it without a translation. */
const t = (key: string, values: Record<string, string | number> = {}): string =>
    key.replace(/:(\w+)/g, (all, name: string) => String(values[name] ?? all));

const PRESENT = '2026-12';

describe('older balances', () => {
    const loan = (changes = {}) => ({
        id: 'a',
        name: 'Lån A',
        is_new: false,
        came_with_move: false,
        terms: [{ from: '2026-10' }],
        ...changes,
    });
    const collected = (...loans: object[]) =>
        ({
            kind: 'collected',
            is_new: null,
            plans: [{ from: '2026-10' }],
            loans,
        }) as unknown as Debt;

    const single = (from: string, is_new = false) =>
        ({ kind: 'loan', is_new, rates: [{ from }] }) as unknown as Debt;

    it('goes ten years back from the present month, as the server does', () => {
        expect(earliestOlder(PRESENT)).toBe('2016-12');
        expect(olderRefusal(t, single('2017-01'), PRESENT)).toBeNull();
        expect(olderRefusal(t, single('2016-12'), PRESENT)).toContain(
            'at least ten years ago',
        );
    });

    it('takes those of the loans it began with, which did not come with a move and are not new', () => {
        const mixed = collected(
            loan(),
            loan({ name: 'Senare', terms: [{ from: '2026-11' }] }),
            loan({ name: 'Flyttat', came_with_move: true }),
            loan({ name: 'Nytt', is_new: true }),
        );

        expect(loansWithOlder(mixed).map(({ name }) => name)).toEqual([
            'Lån A',
        ]);
        expect(olderRefusal(t, mixed, PRESENT)).toBeNull();
    });

    it('says why there is nothing to enter', () => {
        expect(
            olderRefusal(t, collected(loan({ came_with_move: true })), PRESENT),
        ).toContain('no loan of its own');
        expect(
            olderRefusal(t, collected(loan({ is_new: true })), PRESENT),
        ).toContain('marked as new');
        expect(olderRefusal(t, single('2026-10', true), PRESENT)).toContain(
            'marked as new',
        );
        expect(olderRefusal(t, single('2026-10'), PRESENT)).toBeNull();
    });

    it('suggests the month before those there are', () => {
        expect(nextOlderMonth('2026-02', [], '2016-12')).toBe('2026-01');
        expect(
            nextOlderMonth('2026-02', ['2026-01', '2025-11'], '2016-12'),
        ).toBe('2025-12');
    });

    it('suggests no month before the earliest one allowed', () => {
        expect(nextOlderMonth('2017-02', ['2017-01'], '2016-12')).toBe(
            '2016-12',
        );
        expect(
            nextOlderMonth('2017-02', ['2016-12', '2017-01'], '2016-12'),
        ).toBeNull();
        expect(nextOlderMonth('2016-12', [], '2016-12')).toBeNull();
    });
});

describe('readOlder', () => {
    const row = (month: string, amount: string, key = 1) => ({
        key,
        month,
        amount,
    });

    it('gives several months at once', () => {
        expect(
            readOlder(
                t,
                [row('2026-08', '12 500'), row('2026-06', '0')],
                'SEK',
            ),
        ).toEqual({
            errors: {},
            balances: [
                { month: '2026-08', amount_minor: 1250000 },
                { month: '2026-06', amount_minor: 0 },
            ],
        });
    });

    it('says at the row what is wrong, and gives nothing to save', () => {
        const { balances, errors } = readOlder(
            t,
            [
                row('2026-08', '1'),
                row('2026-08', '1'),
                row('', '1'),
                row('2026-05', 'x'),
            ],
            'SEK',
        );

        expect(balances).toEqual([]);
        expect(Object.keys(errors)).toEqual([
            'balances.1.month',
            'balances.2.month',
            'balances.3.amount_minor',
        ]);
    });
});
