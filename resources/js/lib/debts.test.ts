import { describe, expect, it, vi } from 'vite-plus/test';
import {
    balanceFromPayments,
    curve,
    dueSuggestion,
    endedOwingText,
    endSuggestion,
    borrowedIn,
    forecastFor,
    keepTyped,
    monthBeside,
    outcomeOf,
    owedAtStart,
    paidChoices,
    planInForce,
    planText,
    readPlan,
    replaceProblem,
    paidText,
    rateInForce,
    startingChoice,
    trialDifferences,
    wayLabel,
    waysFor,
} from '@/lib/debts';
import type {
    Debt,
    DebtForecast,
    DebtPayable,
    DebtPlan,
    DebtTrial,
} from '@/lib/debts';

vi.mock('@inertiajs/vue3', () => ({
    usePage: () => ({ props: { locale: 'en', translations: {} } }),
}));

/** The English text with its values in place, as `useTranslate` gives it without a translation. */
const t = (key: string, values: Record<string, string | number> = {}): string =>
    key.replace(/:(\w+)/g, (all, name: string) => String(values[name] ?? all));

const sek = (minor: number) => ({ minor, currency: 'SEK' });

/** With ordinary spaces, whatever Intl puts between a code and its number. */
const plain = (text: string): string => text.replace(/\s/g, ' ');

const forecast = (changes: Partial<DebtForecast> = {}): DebtForecast => ({
    outcome: 'paid_off',
    payoff_month: '2028-10',
    payments: 23,
    interest: sek(242696),
    settles_at: null,
    after_12_months: { owed: sek(985399), interest: sek(185399) },
    ...changes,
});

const never = forecast({
    outcome: 'never',
    payoff_month: null,
    payments: null,
    interest: null,
});

const plan = (changes: Partial<DebtPlan> = {}): DebtPlan => ({
    id: 'plan',
    from: '2026-12',
    way: 'same',
    amount: sek(100000),
    lowest_percent: null,
    interval: 'month',
    due_from: '2026-12',
    purchases: sek(0),
    ...changes,
});

const trial = (changes: Partial<DebtTrial> = {}): DebtTrial => ({
    counted_from: '2026-12',
    now: forecast({ in_use: false }),
    tried: forecast({ in_use: false, payoff_month: '2028-02' }),
    months_earlier: 8,
    interest_less: sek(85293),
    replaces: [],
    loans: [],
    ...changes,
});

const debt = (changes: Partial<Pick<Debt, 'plans' | 'balances'>> = {}) => ({
    plans: [plan()],
    balances: [
        {
            id: 'balance',
            month: '2026-12',
            amount: sek(2000000),
            borrowed: sek(0),
        },
    ],
    ...changes,
});

describe('balanceFromPayments', () => {
    it('is the payment less the fee, as many times as are left', () => {
        // The sofa: 6 payments of 505, of which 5 is a fee.
        expect(balanceFromPayments('6', 50500, 500)).toBe(300000);
        expect(balanceFromPayments(' 1 ', 50500, 0)).toBe(50500);
    });

    it('is not known without a whole number, or when the fee takes all', () => {
        for (const left of ['', '0', '-1', '1,5', '1.5', 'sex', '99999']) {
            expect(balanceFromPayments(left, 50500, 500)).toBeNull();
        }

        expect(balanceFromPayments('6', 500, 500)).toBeNull();
        expect(balanceFromPayments('6', null, 0)).toBeNull();
        expect(
            balanceFromPayments('9999', Number.MAX_SAFE_INTEGER, 0),
        ).toBeNull();
    });
});

describe('outcomeOf', () => {
    it('says when it is paid off, and warns when it never is', () => {
        expect(outcomeOf(t, forecast(), false)).toEqual({
            text: 'paid off in October 2028',
            warning: false,
        });
        expect(outcomeOf(t, never, false)).toEqual({
            text: 'Never paid off with this payment',
            warning: true,
        });
    });

    it('gives no last month to a card in use', () => {
        expect(outcomeOf(t, forecast(), true)).toEqual({
            text: 'used on and on',
            warning: false,
        });
    });

    it('says what a bill settles at, also when that is not known', () => {
        const settles = forecast({
            outcome: 'settles',
            settles_at: sek(925014),
        });
        const known = outcomeOf(t, settles, true);

        expect(plain(known.text)).toBe('the bill settles at SEK 9,250.14');
        expect(known.warning).toBe(false);
        expect(outcomeOf(t, { ...settles, settles_at: null }, true).text).toBe(
            'the bill keeps shrinking, but is never fully paid',
        );
    });

    it('says that it is part of another debt', () => {
        expect(outcomeOf(t, forecast({ outcome: 'moved' }), false)).toEqual({
            text: 'moved to another debt',
            warning: false,
        });
    });

    it('warns when the bill grows', () => {
        expect(outcomeOf(t, forecast({ outcome: 'grows' }), true)).toEqual({
            text: 'the bill grows with this payment',
            warning: true,
        });
    });
});

describe('endedOwingText', () => {
    const card = {
        ended_from: '2027-01',
        is_over: false,
        counted_from: null,
        left: sek(400000),
        forecast: never,
    };

    it('says what is owed on a card that has no payments left', () => {
        expect(plain(endedOwingText(t, card) ?? '')).toBe(
            'Ended from January 2027, but SEK 4,000.00 is still owed',
        );
    });

    it('gives no amount while there are payments left, as they change it', () => {
        expect(endedOwingText(t, { ...card, counted_from: '2026-12' })).toBe(
            'Ended from January 2027, but something will still be owed then',
        );
    });

    it('says nothing of a debt that is not ended, or that is paid by its end', () => {
        expect(endedOwingText(t, { ...card, ended_from: null })).toBeNull();
        expect(endedOwingText(t, { ...card, is_over: true })).toBeNull();
        expect(endedOwingText(t, { ...card, forecast: forecast() })).toBeNull();
    });
});

describe('trialDifferences', () => {
    const texts = (changes: Partial<DebtTrial>, isCard = false): string[] =>
        trialDifferences(t, trial(changes), isCard).map(plain);

    it('compares the last month and the interest', () => {
        expect(texts({})).toEqual([
            '8 months sooner',
            'SEK 852.93 less in interest',
        ]);
        expect(
            texts({ months_earlier: -1, interest_less: sek(-1000) }),
        ).toEqual(['1 month later', 'SEK 10.00 more in interest']);
        expect(texts({ months_earlier: 0, interest_less: sek(0) })).toEqual([
            'The same month',
            'the same interest',
        ]);
    });

    it('compares a card in use after a year', () => {
        expect(
            texts(
                {
                    tried: forecast({
                        in_use: true,
                        after_12_months: {
                            owed: sek(263170),
                            interest: sek(103170),
                        },
                    }),
                    months_earlier: null,
                    interest_less: null,
                },
                true,
            ),
        ).toEqual([
            // The bill before the payment, where the curve has what is left after it.
            'In 12 months: a bill of SEK 2,631.70 instead of SEK 9,853.99',
            'interest until then SEK 1,031.70 instead of SEK 1,853.99',
        ]);
    });

    it('has nothing to add when only one of them is ever paid off', () => {
        const unknown = { months_earlier: null, interest_less: null };

        expect(texts({ ...unknown, now: never })).toEqual([]);
        expect(texts({ ...unknown, tried: never })).toEqual([]);
    });

    it('says what is left of a loan that is never paid off', () => {
        expect(
            texts({
                months_earlier: null,
                interest_less: null,
                now: never,
                tried: never,
            })[0],
        ).toBe('In 12 months: SEK 9,853.99 left instead of SEK 9,853.99');
    });
});

describe('planText', () => {
    const text = (changes: Partial<DebtPlan>): string =>
        plain(planText(t, plan(changes), 'loan'));

    it('says how it is paid', () => {
        expect(text({})).toBe('SEK 1,000.00 a month');
        expect(text({ interval: 'quarter' })).toBe('SEK 1,000.00 a quarter');
        expect(text({ way: 'straight' })).toBe(
            'SEK 1,000.00 a month plus interest and fee',
        );
        expect(text({ way: 'full', amount: sek(0) })).toBe('all of the bill');
        expect(text({ way: 'lowest', lowest_percent: '3.50' })).toBe(
            '3.5 % of the bill, at least SEK 1,000.00',
        );
    });

    it('names the way of collected loans after the amount', () => {
        const minimum = plan({ way: 'minimum', amount: sek(0) });

        expect(plain(planText(t, plan({}), 'collected'))).toBe(
            'SEK 1,000.00 a month (fixed amount)',
        );
        expect(plain(planText(t, minimum, 'collected', sek(130000)))).toBe(
            'SEK 1,300.00 a month (lowest amount)',
        );
        expect(planText(t, minimum, 'collected')).toBe('The lowest amount');
    });

    it('says of a straight amortisation that interest and fee come on top', () => {
        expect(plain(paidText(t, 'straight', sek(150000), 'month'))).toBe(
            'SEK 1,500.00 a month plus interest and fee',
        );
        expect(plain(paidText(t, 'same', sek(150000), 'quarter'))).toBe(
            'SEK 1,500.00 a quarter',
        );
    });

    it('names the new purchases that are counted', () => {
        expect(text({ way: 'full', purchases: sek(200000) })).toBe(
            'all of the bill, with new purchases of SEK 2,000.00 a month',
        );
    });
});

describe('the months suggested', () => {
    const quarterly = debt({
        plans: [plan({ interval: 'quarter', due_from: '2026-11' })],
    });

    it('keeps the months of a quarterly payment', () => {
        expect(dueSuggestion(quarterly, '2026-12', 'quarter')).toBe('2027-02');
        expect(dueSuggestion(quarterly, '2027-02', 'quarter')).toBe('2027-02');
        expect(dueSuggestion(quarterly, '2027-03', 'quarter')).toBe('2027-05');
        expect(dueSuggestion(quarterly, '2027-06', 'quarter')).toBe('2027-08');
    });

    it('starts at once when it becomes monthly, or was', () => {
        expect(dueSuggestion(quarterly, '2026-12', 'month')).toBe('2026-12');
        expect(dueSuggestion(debt(), '2027-03', 'month')).toBe('2027-03');
        expect(dueSuggestion(debt(), '2027-03', 'quarter')).toBe('2027-03');
    });

    it('keeps the months of the payment in force in the chosen month', () => {
        // Every quarter from February now, and from June in March, June, September and December.
        const changed = debt({
            plans: [
                plan({ interval: 'quarter', due_from: '2027-02' }),
                plan({
                    from: '2027-06',
                    interval: 'quarter',
                    due_from: '2027-06',
                }),
            ],
        });

        expect(dueSuggestion(changed, '2027-03', 'quarter')).toBe('2027-05');
        expect(dueSuggestion(changed, '2027-07', 'quarter')).toBe('2027-09');
    });

    it('leaves what is no month as it is typed', () => {
        expect(dueSuggestion(quarterly, 'mars', 'quarter')).toBe('mars');
    });

    it('waits for a first payment that is later', () => {
        expect(
            dueSuggestion(
                debt({ plans: [plan({ due_from: '2027-02' })] }),
                '2026-12',
                'month',
            ),
        ).toBe('2027-02');
    });

    it('ends a card after its latest balance', () => {
        const card = debt({
            balances: [
                { id: 'a', month: '2026-10', amount: sek(1), borrowed: sek(0) },
                { id: 'b', month: '2026-12', amount: sek(0), borrowed: sek(0) },
            ],
        });

        expect(endSuggestion(card)).toBe('2027-01');
    });

    it('goes by the payment that is in force', () => {
        const [first, second] = [plan(), plan({ from: '2027-03' })];

        expect(planInForce([first, second], '2027-02')).toBe(first);
        expect(planInForce([first, second], '2027-03')).toBe(second);
        expect(planInForce([first, second], '2026-01')).toBe(first);
    });

    it('goes by the interest that is in force', () => {
        const rate = (from: string, percent: string) => ({
            id: from,
            from,
            percent,
            fee: sek(0),
        });
        const [first, second] = [rate('2026-12', '5'), rate('2027-06', '7')];

        expect(rateInForce([first, second], '2027-05')).toBe(first);
        expect(rateInForce([first, second], '2027-06')).toBe(second);
        expect(rateInForce([first, second], '2026-01')).toBe(first);
    });
});

describe('readPlan', () => {
    const fields = {
        way: 'same' as const,
        amount: '1 500',
        percent: '',
        interval: 'month' as const,
        dueFrom: '2027-01',
        purchases: '',
    };

    it('sends only what the kind and the way have', () => {
        expect(readPlan(t, 'loan', 'SEK', fields)).toEqual({
            errors: {},
            body: {
                way: 'same',
                amount_minor: 150000,
                interval: 'month',
                due_from: '2027-01',
            },
        });
        expect(
            readPlan(t, 'card', 'SEK', {
                ...fields,
                way: 'full',
                amount: 'skräp',
                purchases: '2000',
            }).body,
        ).toEqual({
            way: 'full',
            interval: 'month',
            due_from: '2027-01',
            purchases_minor: 200000,
        });
        expect(
            readPlan(t, 'card', 'SEK', {
                ...fields,
                way: 'lowest',
                percent: '3,5',
                purchases: '0',
            }).body,
        ).toEqual({
            way: 'lowest',
            amount_minor: 150000,
            lowest_percent: '3.5',
            interval: 'month',
            due_from: '2027-01',
            purchases_minor: 0,
        });
    });

    it('says beside each field what is missing', () => {
        const read = readPlan(t, 'card', 'SEK', {
            ...fields,
            way: 'lowest',
            amount: '',
            percent: '3,555',
            dueFrom: '',
        });

        expect(read.body).toBeNull();
        expect(Object.keys(read.errors).sort()).toEqual([
            'amount_minor',
            'due_from',
            'lowest_percent',
            'purchases_minor',
        ]);
    });

    it('reads collected loans, which are paid each month, without a word on when', () => {
        expect(readPlan(t, 'collected', 'SEK', fields)).toEqual({
            errors: {},
            body: { way: 'same', amount_minor: 150000 },
        });
        expect(
            readPlan(t, 'collected', 'SEK', {
                ...fields,
                way: 'minimum',
                amount: 'skräp',
                dueFrom: '',
            }),
        ).toEqual({ errors: {}, body: { way: 'minimum' } });
    });

    it('names the ways of collected loans as they are, and keeps those of other kinds', () => {
        expect(wayLabel(t, 'same', 'collected')).toBe('Fixed amount');
        expect(wayLabel(t, 'minimum', 'collected')).toBe('The lowest amount');
        expect(wayLabel(t, 'same', 'loan')).toBe('The same sum');
    });

    it('has the ways of each kind', () => {
        expect(waysFor('collected')).toEqual(['same', 'minimum']);
        expect(waysFor('card')).toEqual(['full', 'lowest', 'same']);
        expect(waysFor('instalment')).toEqual(['same', 'straight']);
    });
});

describe('replaceProblem', () => {
    const payments = [
        { id: 'a', name: 'Lån', currency: 'SEK' },
        { id: 'b', name: 'Musik', currency: 'EUR' },
    ];

    it('says why the payment that is picked cannot be replaced', () => {
        expect(replaceProblem(t, payments, 'a', 'SEK')).toBeNull();
        expect(replaceProblem(t, payments, 'a', 'EUR')).toBe(
            'The payment is in SEK and the debt in EUR. Choose No, or a payment in the same currency.',
        );
    });

    it('has nothing to say when none is picked', () => {
        expect(replaceProblem(t, payments, null, 'EUR')).toBeNull();
    });
});

describe('curve', () => {
    const left = (count: number, from = 0) =>
        Array.from({ length: count }, (_value, index) => ({
            month: `${2027 + Math.floor((index + from) / 12)}-${String(((index + from) % 12) + 1).padStart(2, '0')}`,
            left: sek(index),
        }));

    /** The same, but with nothing left after the last. */
    const paidOff = (count: number) =>
        left(count).map(({ month }, index) => ({
            month,
            left: sek(count - 1 - index),
        }));

    it('starts with what is owed before the first payment', () => {
        const { lines, openTo, longTo } = curve(
            [{ name: 'now', open: false, months: paidOff(2) }],
            sek(2000000),
        );

        expect([openTo, longTo]).toEqual([null, null]);
        expect(lines[0]?.points).toEqual([
            { x: '2026-12', y: 2000000 },
            { x: '2027-01', y: 1 },
            { x: '2027-02', y: 0 },
        ]);
    });

    it('starts with what is owed in the first month, not with a loan to come', () => {
        // Lån C, 10 000, starts in March: it is in what is left of the debt from now on.
        const month = (name: string, owed: number, after: number) => ({
            month: name,
            owed: sek(owed),
            interest: sek(0),
            fee: sek(0),
            due: true,
            planned: sek(0),
            paid: sek(0),
            left: sek(after),
        });
        const collected = {
            left: sek(3000000),
            counted_from: '2027-01',
            months: [
                month('2026-12', 2100000, 2000000),
                month('2027-01', 2000000, 1900000),
                month('2027-02', 1900000, 1800000),
            ],
        };
        const owed = owedAtStart(collected);
        const { lines } = curve(
            [
                { name: 'now', open: false, months: collected.months.slice(1) },
                { name: 'tried', open: false, months: paidOff(2) },
            ],
            owed,
        );

        expect(lines.map(({ points }) => points[0])).toEqual([
            { x: '2026-12', y: 2000000 },
            { x: '2026-12', y: 2000000 },
        ]);
        expect(owedAtStart({ ...collected, months: [] })).toEqual(sek(3000000));
    });

    it('cuts a debt without an end, so that it does not press the other flat', () => {
        const long = curve(
            [
                { name: 'now', open: true, months: left(600) },
                { name: 'tried', open: false, months: paidOff(90) },
            ],
            sek(1),
        );
        const alone = curve(
            [{ name: 'now', open: true, months: left(600) }],
            sek(1),
        );

        expect(long.lines.map(({ points }) => points.length)).toEqual([61, 91]);
        expect(long.openTo).toBe('2031-12');
        expect(alone.lines[0]?.points).toHaveLength(61);
    });

    it('says so when a debt that is paid off later has more months than there are', () => {
        // The server gives at most 600 months; something is still left after the last.
        const { lines, openTo, longTo } = curve(
            [{ name: 'now', open: false, months: left(600) }],
            sek(1),
        );

        expect(lines[0]?.points).toHaveLength(601);
        expect([openTo, longTo]).toEqual([null, '2076-12']);
    });

    it('has no line without months', () => {
        expect(
            curve([{ name: 'now', open: false, months: [] }], sek(1)).lines,
        ).toEqual([]);
    });
});

describe('what was paid', () => {
    const payable = (changes: Partial<DebtPayable> = {}): DebtPayable => ({
        month: '2026-12',
        due: true,
        note: null,
        planned: sek(100000),
        actual: null,
        all: sek(1212000),
        lowest: null,
        interest_waits: false,
        ...changes,
    });
    const amounts = (of: DebtPayable) =>
        paidChoices(of).map(({ choice, minor }) => [choice, minor]);

    it('has the plan, the lowest amounts, all of it and nothing', () => {
        expect(amounts(payable({ lowest: sek(80000) }))).toEqual([
            ['planned', 100000],
            ['lowest', 80000],
            ['all', 1212000],
            ['nothing', 0],
        ]);
    });

    it('has two with the same amount once', () => {
        expect(
            amounts(payable({ lowest: sek(100000), all: sek(100000) })),
        ).toEqual([
            ['planned', 100000],
            ['nothing', 0],
        ]);
        // A card with no bill.
        expect(amounts(payable({ planned: sek(0), all: sek(0) }))).toEqual([
            ['planned', 0],
        ]);
    });

    it('has no plan in a month without a payment, and does not call nothing the whole debt', () => {
        const extra = { due: false, planned: sek(0) };

        expect(amounts(payable(extra))).toEqual([
            ['all', 1212000],
            ['nothing', 0],
        ]);
        expect(amounts(payable({ ...extra, all: sek(0) }))).toEqual([
            ['nothing', 0],
        ]);
    });

    it('does not call nothing the lowest amounts', () => {
        expect(
            amounts(payable({ lowest: sek(0) })).map(([choice]) => choice),
        ).toEqual(['planned', 'all', 'nothing']);
    });

    it('starts with what is entered, or else the plan or an own amount', () => {
        expect(startingChoice(payable())).toBe('planned');
        expect(startingChoice(payable({ due: false }))).toBe('own');
        expect(startingChoice(payable({ actual: sek(1212000) }))).toBe('all');
        expect(startingChoice(payable({ actual: sek(0) }))).toBe('nothing');
        expect(startingChoice(payable({ actual: sek(5) }))).toBe('own');
    });

    it('names the year of a month only when it is another one', () => {
        expect(monthBeside('2026-12', '2026-01')).toBe('December');
        expect(monthBeside('2026-12', '2027-01')).toBe('December 2026');
    });
});

describe('forecastFor', () => {
    const debt = {
        currency: 'SEK',
        next_from: null,
        balances: [{ month: '2026-10' }],
        forecast: { outcome: 'paid_off' as const },
        months: [
            { month: '2026-10', owed: sek(300000), left: sek(200000) },
            { month: '2026-11', owed: sek(200000), left: sek(100000) },
            { month: '2026-12', owed: sek(100000), left: sek(0) },
        ],
    };

    it('is what is owed before the payment of the month', () => {
        expect(forecastFor(debt, '2026-11')).toEqual(sek(200000));
        expect(forecastFor(debt, '2027-05')).toEqual(sek(0));
    });

    it('is not the balance entered for the month itself', () => {
        const entered = {
            ...debt,
            balances: [{ month: '2026-10' }, { month: '2026-12' }],
            months: [
                ...debt.months.slice(0, 2),
                { month: '2026-12', owed: sek(900000), left: sek(800000) },
            ],
        };

        expect(forecastFor(entered, '2026-12')).toEqual(sek(100000));
    });

    it('is not known in the first month, nor after the months the page has', () => {
        expect(forecastFor(debt, '2026-10')).toBeNull();
        expect(forecastFor(debt, '')).toBeNull();
        expect(
            forecastFor({ ...debt, next_from: '2027-01' }, '2027-05'),
        ).toBeNull();
    });
});

describe('borrowedIn', () => {
    const balance = (month: string, borrowed: number) => ({
        month,
        amount: { minor: 100000, currency: 'SEK' },
        borrowed: { minor: borrowed, currency: 'SEK' },
    });

    it('is what a field holds for what the balance of a month has as borrowed', () => {
        const balances = [balance('2026-10', 0), balance('2026-12', 400050)];

        expect(borrowedIn(balances, '2026-12')).toBe('4000.50');
        expect(borrowedIn(balances, '2026-10')).toBe('');
        expect(borrowedIn(balances, '2026-11')).toBe('');
    });
});

describe('keepTyped', () => {
    it('takes what is stored for the new choice unless something else is typed', () => {
        expect(keepTyped('stored', 'stored', 'next')).toBe('next');
        expect(keepTyped('', '', 'next')).toBe('next');
        expect(keepTyped('typed', 'stored', 'next')).toBe('typed');
        // An empty field would take away what is stored there.
        expect(keepTyped(' ', 'stored', 'next')).toBe('next');
    });
});
