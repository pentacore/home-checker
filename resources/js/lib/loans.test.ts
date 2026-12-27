import { describe, expect, it, vi } from 'vite-plus/test';
import {
    forecastIn,
    loanDifferences,
    loanForecastFor,
    markMoved,
    minimumsOf,
    moveProblem,
    readBalances,
    readInstalment,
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
    isNew: false,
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
    is_new: false,
    balances: [
        {
            id: 'balance',
            month: '2027-01',
            amount: sek(4000000),
            borrowed: sek(0),
        },
    ],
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
                        isNew: true,
                    }),
                    row({ name: 'Lån C', isNew: true }),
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
                    is_new: false,
                },
                {
                    name: 'Lån B',
                    balance_minor: 1500050,
                    percent: '14',
                    minimum_minor: 90000,
                    came_with_move: true,
                    // What was a debt before is not new, whatever was chosen.
                    is_new: false,
                },
                {
                    name: 'Lån C',
                    balance_minor: 4000000,
                    percent: '14',
                    minimum_minor: 90000,
                    came_with_move: false,
                    is_new: true,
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

describe('readLoans with the lowest amounts as the payment', () => {
    it('tells of a missing minimum along with what else is wrong', () => {
        const { errors } = readLoans(
            t,
            [
                row({ name: '', minimum: '' }),
                row({ balance: '0', minimum: '' }),
            ],
            'SEK',
            true,
        );

        expect(errors).toEqual({
            'loans.0.name': 'Enter a name.',
            'loans.0.minimum_minor': 'Enter the lowest amount of the loan.',
        });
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

    it('takes what is borrowed with it, and says when that is no amount', () => {
        const rows = (borrowed: string) => [
            { id: 'a', balance: '39 000', borrowed },
        ];

        expect(readBalances(t, rows('500'), 'SEK').balances).toEqual([
            { loan_id: 'a', balance_minor: 3900000, borrowed_minor: 50000 },
        ]);
        expect(readBalances(t, rows(' '), 'SEK').balances).toEqual([
            { loan_id: 'a', balance_minor: 3900000 },
        ]);
        expect(Object.keys(readBalances(t, rows('5x'), 'SEK').errors)).toEqual([
            'borrowed.a',
        ]);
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

    it('counts no more than is owed, as the server does', () => {
        expect(
            minimumsOf(
                [row(), row({ balance: '500' }), row({ balance: '' })],
                'SEK',
            ),
        ).toBe(90000 + 50000 + 90000);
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
    const share = {
        id: 'a',
        owed: sek(4000000),
        interest: sek(46667),
        paid: sek(140000),
        left: sek(3906667),
    };
    const debt = {
        currency: 'SEK',
        months: [
            { month: '2027-01', loans: [share] },
            { month: '2027-02', loans: [] },
        ],
        next_from: null,
        forecast: { outcome: 'paid_off' as const },
    };

    it('is what the server says the loan owes before the payment of the month', () => {
        expect(forecastIn(debt, loan(), '2027-01')).toEqual(sek(4000000));
    });

    it('is 0 once the loan is cleared, also after the last month of the debt', () => {
        expect(forecastIn(debt, loan(), '2027-02')).toEqual(sek(0));
        expect(forecastIn(debt, loan(), '2030-01')).toEqual(sek(0));
    });

    it('is not known before the loan, nor after the months the page has', () => {
        const more = { ...debt, next_from: '2027-03' };
        const never = { ...debt, forecast: { outcome: 'never' as const } };

        expect(forecastIn(debt, loan(), '2026-12')).toBeNull();
        expect(forecastIn(debt, loan(), '')).toBeNull();
        expect(forecastIn(more, loan(), '2030-01')).toBeNull();
        expect(forecastIn(never, loan(), '2030-01')).toBeNull();
    });
});

describe('loanForecastFor', () => {
    const at = (month: string, owed: number, left: number) => ({
        month,
        loans: [
            {
                id: 'a',
                owed: sek(owed),
                interest: sek(0),
                paid: sek(0),
                left: sek(left),
            },
        ],
    });
    const debt = {
        currency: 'SEK',
        months: [at('2027-01', 4000000, 3900000), at('2027-02', 5000000, 1)],
        next_from: null,
        forecast: { outcome: 'paid_off' as const },
    };
    const [first] = loan().balances;

    it('is the forecast, and not a balance entered for the month itself', () => {
        const entered = loan({
            balances: [first!, { ...first!, month: '2027-02' }],
        });

        expect(loanForecastFor(debt, loan(), '2027-02')).toEqual(sek(5000000));
        expect(loanForecastFor(debt, entered, '2027-02')).toEqual(sek(3900000));
    });

    it('is not known in the first month of the loan', () => {
        expect(loanForecastFor(debt, loan(), first!.month)).toBeNull();
        expect(loanForecastFor(debt, loan(), '')).toBeNull();
    });
});

describe('moveProblem', () => {
    const debt = { id: 'a', name: 'Lån', currency: 'SEK', from: '2027-01' };

    it('says why a debt cannot move', () => {
        expect(moveProblem(t, debt, '2027-01', 'SEK')).toBeNull();
        expect(moveProblem(t, debt, '2026-12', 'SEK')).toBe(
            'Can move from January 2027, after what is entered on it.',
        );
        expect(moveProblem(t, debt, '2027-01', 'EUR')).toBe(
            'The debt is in SEK, so it cannot move to loans in EUR.',
        );
    });

    it('leaves a month that is not one to its own field', () => {
        expect(moveProblem(t, debt, '', 'SEK')).toBeNull();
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

describe('readInstalment', () => {
    const typed = (changes: Record<string, string> = {}) =>
        readInstalment(t, 'SEK', {
            original: '10 000',
            percent: '12',
            months: '24',
            paid: '',
            ...changes,
        });

    it('gives what is typed as the API takes it', () => {
        expect(typed()).toEqual({
            body: {
                original_minor: 1000000,
                currency: 'SEK',
                percent: '12',
                months: 24,
            },
            errors: {},
        });
        expect(typed({ percent: '6,25', paid: ' 0 ' }).body).toMatchObject({
            percent: '6.25',
            paid: 0,
        });
    });

    it.each(['original', 'percent', 'months'])(
        'waits for %s without calling it wrong',
        (field) => {
            expect(typed({ [field]: ' ' })).toEqual({ body: null, errors: {} });
        },
    );

    it.each([
        [{ original: '0' }, 'original_minor', 'Enter an amount above zero'],
        [{ original: 'mycket' }, 'original_minor', 'Enter an amount like'],
        [{ percent: '1,00001' }, 'percent', 'Enter a percent like'],
        [{ months: '0' }, 'months', 'Enter a whole number from 1 to 600.'],
        [{ months: '601' }, 'months', 'Enter a whole number from 1 to 600.'],
        [{ months: '1,5' }, 'months', 'Enter a whole number from 1 to 600.'],
        [{ paid: '25' }, 'paid', 'Enter a whole number from 0 to 24.'],
        [{ paid: '-1' }, 'paid', 'Enter a whole number from 0 to 24.'],
        [{ paid: 'x', months: '' }, 'paid', 'Enter a whole number.'],
    ])('says what is wrong with %o', (changes, field, text) => {
        const { body, errors } = typed(changes);

        expect(body).toBeNull();
        expect(Object.keys(errors)).toEqual([field]);
        expect(errors[field]).toContain(text);
    });
});
