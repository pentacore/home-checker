import { describe, expect, it, vi } from 'vite-plus/test';
import {
    forecastIn,
    loanDifferences,
    markMoved,
    minimumsOf,
    readBalances,
    readLoans,
    sharesText,
} from '@/lib/loans';
import type { Loan, LoanInput } from '@/lib/loans';

vi.mock('@inertiajs/vue3', () => ({
    usePage: () => ({ props: { locale: 'en', translations: {} } }),
}));

/** The English text with its values in place, as `useTranslate` gives it without a translation. */
const t = (key: string, values: Record<string, string | number> = {}): string =>
    key.replace(/:(\w+)/g, (all, name: string) => String(values[name] ?? all));

const sek = (minor: number) => ({ minor, currency: 'SEK' });

/** With ordinary spaces, whatever Intl puts between a code and its number. */
const plain = (text: string): string => text.replace(/\s/g, ' ');

const row = (changes: Partial<LoanInput> = {}): LoanInput => ({
    key: 1,
    name: 'Lån A',
    balance: '40 000',
    percent: '14',
    minimum: '900',
    cameWithMove: false,
    ...changes,
});

const loan = (changes: Partial<Loan> = {}): Loan => ({
    id: 'a',
    name: 'Lån A',
    left: sek(4000000),
    percent: '14.0000',
    minimum: sek(90000),
    gets: sek(140000),
    payoff_month: '2029-11',
    cleared_in: null,
    is_cleared: false,
    balances: [{ id: 'balance', month: '2027-01', amount: sek(4000000) }],
    terms: [
        {
            id: 'terms',
            from: '2027-01',
            percent: '14.0000',
            minimum: sek(90000),
        },
    ],
    ...changes,
});

describe('readLoans', () => {
    it('gives the loans as the API takes them', () => {
        expect(
            readLoans(
                t,
                [
                    row({ name: ' Lån A ', percent: '14,25' }),
                    row({
                        name: 'Lån B',
                        balance: '15000,50',
                        cameWithMove: true,
                    }),
                ],
                'SEK',
            ),
        ).toEqual({
            errors: {},
            loans: [
                {
                    name: 'Lån A',
                    balance_minor: 4000000,
                    percent: '14.25',
                    minimum_minor: 90000,
                    came_with_move: false,
                },
                {
                    name: 'Lån B',
                    balance_minor: 1500050,
                    percent: '14',
                    minimum_minor: 90000,
                    came_with_move: true,
                },
            ],
        });
    });

    it('reads a minimum that is left out as none', () => {
        const { loans, errors } = readLoans(t, [row({ minimum: ' ' })], 'SEK');

        expect(errors).toEqual({});
        expect(loans[0]?.minimum_minor).toBe(0);
    });

    it('says beside each field of each loan what is wrong', () => {
        const { loans, errors } = readLoans(
            t,
            [
                row(),
                row({
                    name: ' ',
                    balance: '',
                    percent: '14,12345',
                    minimum: 'x',
                }),
                row({ balance: '1,234' }),
            ],
            'SEK',
        );

        expect(loans).toEqual([]);
        expect(Object.keys(errors).sort()).toEqual([
            'loans.1.balance_minor',
            'loans.1.minimum_minor',
            'loans.1.name',
            'loans.1.percent',
            'loans.2.balance_minor',
        ]);
    });
});

describe('markMoved', () => {
    const marks = (rows: LoanInput[], moves: string[]): boolean[] =>
        markMoved(rows, moves).map(({ cameWithMove }) => cameWithMove);

    it('marks no loan when no debt moves', () => {
        expect(marks([row({ cameWithMove: true })], [])).toEqual([false]);
    });

    it('keeps the choice, and needs none for a single loan', () => {
        const rows = [row({ cameWithMove: true }), row()];

        expect(marks(rows, ['debt'])).toEqual([true, false]);
        expect(marks([row()], ['debt'])).toEqual([true]);
    });
});

describe('readBalances', () => {
    it('leaves out what is empty, and keeps a 0', () => {
        expect(
            readBalances(
                t,
                [
                    { id: 'a', balance: '39 000' },
                    { id: 'b', balance: ' ' },
                    { id: 'c', balance: '0' },
                ],
                'SEK',
            ),
        ).toEqual({
            errors: {},
            balances: [
                { loan_id: 'a', balance_minor: 3900000 },
                { loan_id: 'c', balance_minor: 0 },
            ],
        });
    });

    it('names the loan with a wrong amount, and gives nothing to save', () => {
        const { balances, errors } = readBalances(
            t,
            [
                { id: 'a', balance: '39 000' },
                { id: 'b', balance: '12x' },
            ],
            'SEK',
        );

        expect(balances).toEqual([]);
        expect(Object.keys(errors)).toEqual(['b']);
    });

    it('wants at least one', () => {
        expect(readBalances(t, [{ id: 'a', balance: '' }], 'SEK')).toEqual({
            balances: [],
            errors: { balances: 'Enter the balance of at least one loan.' },
        });
    });
});

describe('minimumsOf', () => {
    it('adds them up, with none for one that is left out', () => {
        expect(
            minimumsOf(
                [row(), row({ minimum: '' }), row({ minimum: '400' })],
                'SEK',
            ),
        ).toBe(130000);
    });

    it('is not known while one cannot be read', () => {
        expect(minimumsOf([row(), row({ minimum: '4x' })], 'SEK')).toBeNull();
    });
});

describe('sharesText', () => {
    it('says what a loan gets of the payment, and the least it has to', () => {
        expect(plain(sharesText(t, loan()))).toBe(
            'gets SEK 1,400.00 now, at least SEK 900.00',
        );
        expect(plain(sharesText(t, loan({ minimum: sek(0) })))).toBe(
            'gets SEK 1,400.00 now',
        );
    });

    it('says when one that has not started does', () => {
        expect(sharesText(t, loan({ gets: null }))).toBe(
            'starts in January 2027',
        );
    });

    it('says that nothing is left on one that gets nothing more', () => {
        expect(sharesText(t, loan({ gets: null, left: sek(0) }))).toBe(
            'nothing left to pay',
        );
    });
});

describe('forecastIn', () => {
    const months = [
        {
            month: '2027-01',
            loans: [
                {
                    id: 'a',
                    interest: sek(46667),
                    paid: sek(140000),
                    left: sek(3906667),
                },
            ],
        },
        { month: '2027-02', loans: [] },
    ];

    it('is what the loan owes before the payment of the month', () => {
        expect(forecastIn(months, 'a', '2027-01')).toEqual(sek(4000000));
    });

    it('is not there for a month or a loan the server gives nothing of', () => {
        expect(forecastIn(months, 'a', '2027-02')).toBeNull();
        expect(forecastIn(months, 'a', '2030-01')).toBeNull();
        expect(forecastIn(months, 'b', '2027-01')).toBeNull();
    });
});

describe('loanDifferences', () => {
    const text = (
        now: string | null,
        tried: string | null,
    ): string | undefined =>
        loanDifferences(t, [{ id: 'a', name: 'Lån A', now, tried }])[0]?.text;

    it('says when each loan is paid off, and when it is now', () => {
        expect(text('2029-11', '2028-10')).toBe(
            'paid off in October 2028 instead of November 2029',
        );
        expect(text('2029-11', '2029-11')).toBe(
            'paid off in November 2029, as now',
        );
        expect(text(null, '2028-10')).toBe('paid off in October 2028');
        expect(text('2029-11', null)).toBe('never paid off');
    });
});
