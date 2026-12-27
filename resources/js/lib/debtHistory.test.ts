import { describe, expect, it, vi } from 'vite-plus/test';
import {
    barSeries,
    beginsText,
    belowPlanSum,
    belowPlanText,
    differenceNote,
    expectedWord,
    formatChange,
    headline,
    historyColumns,
    inPeriod,
    joinMarks,
    lineSeries,
    loansWithOlder,
    missingNow,
    nextOlderMonth,
    olderRefusal,
    owedNow,
    planWord,
    readOlder,
    unknownReason,
} from '@/lib/debtHistory';
import type {
    DebtHistory,
    HistoryDebtMonth,
    HistoryMonth,
    HistoryPoint,
} from '@/lib/debtHistory';
import type { Debt } from '@/lib/debts';

vi.mock('@inertiajs/vue3', () => ({
    usePage: () => ({ props: { locale: 'en', translations: {} } }),
}));

/** The English text with its values in place, as `useTranslate` gives it without a translation. */
const t = (key: string, values: Record<string, string | number> = {}): string =>
    key.replace(/:(\w+)/g, (all, name: string) => String(values[name] ?? all));

const sek = (minor: number) => ({ minor, currency: 'SEK' });

/** With ordinary spaces, whatever Intl puts between a code and its number. */
const plain = (text: string | null): string | null =>
    text?.replace(/\s/g, ' ') ?? null;

const PRESENT = '2026-12';

const month = (
    key: string,
    figures: Partial<Record<keyof HistoryMonth, number>> = {},
    changes: Partial<HistoryMonth> = {},
): HistoryMonth => {
    const amount = (name: keyof HistoryMonth) => sek(figures[name] ?? 0);

    return {
        month: key,
        by_plan: false,
        expected: false,
        owed_before: amount('owed_before'),
        started: amount('started'),
        moved: amount('moved'),
        new: amount('new'),
        corrections: amount('corrections'),
        costs: amount('costs'),
        paid: amount('paid'),
        overpaid: amount('overpaid'),
        planned: amount('planned'),
        owed_after: amount('owed_after'),
        change: amount('change'),
        ...changes,
    };
};

const debtMonth = (
    name: string,
    figures: Partial<Record<keyof HistoryMonth, number>> = {},
    changes: Partial<HistoryMonth> = {},
): HistoryDebtMonth => ({
    ...month(PRESENT, figures, changes),
    id: name,
    name,
});

const point = (
    key: string,
    minor: number,
    kind: HistoryPoint['kind'] = 'known',
    missing: string[] = [],
): HistoryPoint => ({ month: key, owed: sek(minor), kind, missing });

const history = (changes: Partial<DebtHistory> = {}): DebtHistory => ({
    currency: 'SEK',
    months: [
        month('2026-11', { owed_after: 9910000, change: 220000 }),
        month(PRESENT, {
            owed_after: 9700000,
            planned: 270000,
            paid: 330000,
            change: -210000,
        }),
    ],
    periods: {
        '12': { from: '2026-09', change: sek(-140000) },
        all: { from: '2024-01', change: sek(-900000) },
    },
    costs_this_year: sek(1430000),
    above_plan: sek(90000),
    below_plan: [],
    line: [point('2026-11', 9910000), point(PRESENT, 9700000)],
    joins: [],
    ...changes,
});

const debt = (name: string, currency = 'SEK', is_new = false) => ({
    id: name,
    name,
    currency,
    is_new,
});

describe('inPeriod', () => {
    const long = history({
        months: [month('2025-12'), month('2026-01'), month(PRESENT)],
        older: [
            { id: 'a', month: '2025-06', amount: sek(1), change: null },
            { id: 'b', month: '2026-02', amount: sek(1), change: null },
        ],
        line: [
            point('2025-11', 3),
            point('2025-12', 2),
            point(PRESENT, 1),
            point('2027-01', 0, 'coming'),
        ],
    });

    it('has the present month and the eleven before it, and where the line starts from', () => {
        const { months, older, line } = inPeriod(long, '12', PRESENT);

        expect(months.map((one) => one.month)).toEqual(['2026-01', PRESENT]);
        expect(older.map(({ id }) => id)).toEqual(['b']);
        expect(line?.map((one) => one.month)).toEqual([
            '2025-12',
            PRESENT,
            '2027-01',
        ]);
    });

    it('has all of it', () => {
        const { months, older, line } = inPeriod(long, 'all', PRESENT);

        expect([months.length, older.length, line?.length]).toEqual([3, 2, 4]);
    });

    it('has no line when there is none', () => {
        const none = history({ line: null, months: null });

        expect(inPeriod(none, 'all', PRESENT)).toEqual({
            months: [],
            older: [],
            line: null,
        });
    });
});

describe('headline', () => {
    const say = (
        changes: Partial<DebtHistory> = {},
        owner: string | null = null,
        period: '12' | 'all' = '12',
    ) => plain(headline(t, history(changes), period, PRESENT, owner));

    it('says what is owed after the payment of the month, and the difference', () => {
        expect(say()).toBe(
            'You owe SEK 97,000.00 after the payment in December, SEK 1,400.00 less than in September.',
        );
    });

    it('goes by the period', () => {
        expect(say({}, null, 'all')).toContain(
            'SEK 9,000.00 less than in January 2024.',
        );
    });

    it('names the owner for someone else', () => {
        expect(say({}, 'Sam')).toMatch(/^Sam owes /);
    });

    it('says when it goes by the plan, and when purchases are only expected', () => {
        const months = [
            month(
                PRESENT,
                { owed_after: 100000, planned: 50000, paid: 50000 },
                { by_plan: true, expected: true },
            ),
        ];

        expect(say({ months })).toBe(
            'You owe SEK 1,000.00 after the payment in December, by plan, with expected purchases, SEK 1,400.00 less than in September.',
        );
    });

    it('speaks of the end of a month without a payment', () => {
        expect(
            say({ months: [month(PRESENT, { owed_after: 100000 })] }),
        ).toContain('SEK 1,000.00 at the end of December');
    });

    it('says more and as much', () => {
        const from = (minor: number) => ({
            periods: {
                '12': { from: '2026-09', change: sek(minor) },
                all: { from: '2026-09', change: sek(minor) },
            },
        });

        expect(say(from(5000))).toContain('SEK 50.00 more than in September.');
        expect(say(from(0))).toContain('the same as in September.');
    });

    it('owes nothing when the last month with something is over', () => {
        const over = history({ months: [month('2026-10')] });

        expect(owedNow(over, PRESENT)).toEqual(sek(0));
        expect(plain(headline(t, over, '12', PRESENT, null))).toMatch(
            /^You owe SEK 0\.00, /,
        );
    });

    it('is nothing when a figure is not known', () => {
        expect(say({ months: null })).toBeNull();
        expect(say({ months: [] })).toBeNull();
        expect(say({ periods: { '12': null, all: null } })).toBeNull();
    });
});

describe('what is not known', () => {
    const none = { months: null, line: null, joins: null };

    it('names the currency that lacks a rate, from those of the debts', () => {
        const debts = [debt('Billånet'), debt('Kortet', 'EUR')];

        expect(unknownReason(t, history(none), debts, true)).toBe(
            'An exchange rate is missing for EUR.',
        );
        expect(
            unknownReason(
                t,
                history(none),
                [...debts, debt('Tredje', 'NOK')],
                true,
            ),
        ).toBe(
            'An exchange rate is missing for at least one of these currencies: EUR, NOK.',
        );
    });

    it('tells of one that has grown past counting', () => {
        const grown = history({ costs_this_year: null });

        expect(unknownReason(t, grown, [], true)).toContain('A debt has grown');
        expect(unknownReason(t, grown, [], false)).toContain(
            'The debt has grown',
        );
        expect(unknownReason(t, history(), [], true)).toBeNull();
    });

    it('names what the present figure lacks', () => {
        const line = [point(PRESENT, 1, 'partial', ['Kreditkort'])];

        expect(missingNow(history({ line }), PRESENT, [])).toEqual([
            'Kreditkort',
        ]);
        expect(missingNow(history(), PRESENT, [])).toEqual([]);
    });

    it('goes by the months without a line, and leaves out what is new later', () => {
        const months = [month(PRESENT, {}, { debts: [debtMonth('Billånet')] })];

        expect(
            missingNow(history({ line: null, months }), PRESENT, [
                debt('Billånet'),
                debt('Kortet', 'EUR'),
                debt('Nytt', 'SEK', true),
            ]),
        ).toEqual(['Kortet']);
    });
});

describe('planWord', () => {
    it('says by plan, partly when some of it is really paid, and nothing when all is', () => {
        const mixed = month(
            PRESENT,
            {},
            {
                by_plan: true,
                debts: [
                    debtMonth('A', { paid: 1 }),
                    debtMonth('B', { paid: 1 }, { by_plan: true }),
                ],
            },
        );

        expect(planWord(t, month(PRESENT, {}, { by_plan: true }))).toBe(
            'by plan',
        );
        expect(planWord(t, mixed)).toBe('partly by plan');
        expect(planWord(t, month(PRESENT))).toBeNull();
    });
});

describe('expectedWord', () => {
    it('says that some of what is new is entered', () => {
        const card = debtMonth('Kreditkort', { new: 600 }, { expected: true });
        const of = (...debts: HistoryDebtMonth[]) =>
            expectedWord(t, month(PRESENT, {}, { expected: true, debts }));

        expect(of(card, debtMonth('Billånet'))).toBe('expected');
        expect(of(card, debtMonth('Soffan', { new: 1 }))).toBe(
            'partly expected',
        );
        expect(expectedWord(t, month(PRESENT))).toBeNull();
    });
});

describe('differenceNote', () => {
    it('says what the difference leaves out', () => {
        const note = (figures: Partial<Record<keyof HistoryMonth, number>>) =>
            differenceNote(t, [month(PRESENT, figures)], '2026-09', PRESENT);

        expect(note({})).toBeNull();
        expect(note({ started: 1 })).toBe(
            'What began to be followed after September is not in the difference.',
        );
        expect(note({ moved: -1 })).toBe(
            'What moved or began to be followed after September is not in the difference.',
        );
    });
});

describe('lineSeries', () => {
    const points = [
        point('2026-08', 5),
        point('2026-09', 4, 'between'),
        point('2026-10', 3, 'partial', ['Kreditkort']),
        point('2026-11', 6),
        point('2027-01', 2, 'coming'),
    ];

    it('draws a guess between two balances in full among all debts, and dotted on a debt by itself', () => {
        const all = lineSeries(t, points, true);
        const one = lineSeries(t, points, false);

        expect(all.map(({ name }) => name)).toEqual([
            'Owed after',
            'Without Kreditkort',
            'Forecast',
        ]);
        expect(one.map(({ name }) => name)).toContain('Between two balances');
        expect(
            one.find(({ name }) => name === 'Between two balances')?.dotted,
        ).toBe(true);
        expect(all.map(({ dotted, dashed }) => [dotted, dashed])).toEqual([
            [undefined, undefined],
            [true, undefined],
            [undefined, true],
        ]);
    });

    it('joins one way to the next without telling a figure twice', () => {
        const series = lineSeries(t, points, true);
        const told = series.flatMap((one) =>
            one.points.filter(({ isJoint }) => isJoint !== true),
        );
        const partial = series[1];

        expect(told.map(({ x }) => x).sort()).toEqual(
            points.map((one) => one.month),
        );
        expect(partial?.points.map(({ x }) => x)).toEqual([
            '2026-09',
            '2026-10',
            '2026-11',
        ]);
        expect(partial?.points[1]?.note).toBe('not counting Kreditkort');
    });

    it('has a common name when different debts are missing', () => {
        const [series] = lineSeries(
            t,
            [
                point('2026-10', 1, 'partial', ['A', 'B']),
                point('2026-11', 1, 'partial', ['B']),
            ],
            true,
        );

        expect(series?.name).toBe('Something is missing');
    });
});

describe('joinMarks', () => {
    const joins = [{ month: '2026-10', name: 'Kreditkort' }];
    const debts = [debt('Kreditkort')];
    const text = (changes: Partial<DebtHistory>, isAll = true) =>
        joinMarks(t, history({ joins, ...changes }), PRESENT, debts, isAll)[0]
            ?.text;

    it('began to be followed where the month has it', () => {
        const months = [
            month('2026-10', {}, { debts: [debtMonth('Kreditkort')] }),
        ];

        expect(text({ months })).toBe('Kreditkort began to be followed');
    });

    it('is only included where its older balances begin, or it is still to come', () => {
        expect(text({ months: [] })).toBe('Kreditkort is included from here');
        expect(
            text({ joins: [{ month: '2027-02', name: 'Kreditkort' }] }),
        ).toBe('Kreditkort is included from here');
    });

    it('began to be followed when it is a loan, which no month names', () => {
        expect(text({ joins: [{ month: '2026-10', name: 'Lån B' }] })).toBe(
            'Lån B began to be followed',
        );
        expect(text({}, false)).toBe('Kreditkort began to be followed');
    });
});

describe('barSeries', () => {
    it('has what is paid below the line, with 0 in a month that is not listed', () => {
        const [added, costs, paid] = barSeries(
            t,
            [
                month('2026-10', { new: 7, costs: 2, paid: 5 }),
                month(PRESENT, { paid: 6 }, { by_plan: true, expected: true }),
            ],
            PRESENT,
        );

        expect(paid?.below).toBe(true);
        expect(paid?.points).toEqual([
            { x: '2026-10', y: 5 },
            { x: '2026-11', y: 0 },
            { x: PRESENT, y: 6, faded: true, note: 'by plan' },
        ]);
        expect(added?.points.at(-1)).toEqual({
            x: PRESENT,
            y: 0,
            faded: true,
            note: 'expected',
        });
        expect(costs?.points[0]?.y).toBe(2);
        expect(barSeries(t, [], PRESENT)).toEqual([]);
    });
});

describe('historyColumns', () => {
    const keys = (months: HistoryMonth[]) =>
        historyColumns(t, months).map(({ key }) => key);

    it('has corrections and the like only when there are any, in a debt of a month too', () => {
        expect(keys([month(PRESENT)])).toEqual([
            'owed_after',
            'paid',
            'costs',
            'new',
            'change',
        ]);
        expect(
            keys([
                month(
                    PRESENT,
                    { started: 1 },
                    { debts: [debtMonth('A', { corrections: -1 })] },
                ),
            ]),
        ).toEqual([
            'owed_after',
            'paid',
            'costs',
            'new',
            'corrections',
            'started',
            'change',
        ]);
    });
});

describe('below the plan', () => {
    it('goes by the debts of the month and not by its total', () => {
        const mixed = month(
            PRESENT,
            { paid: 300, planned: 200 },
            {
                debts: [
                    debtMonth('Billånet', { paid: 50, planned: 100 }),
                    debtMonth('Kreditkort', { paid: 250, planned: 100 }),
                    debtMonth('Lån C', { planned: 9 }, { by_plan: true }),
                ],
            },
        );

        expect(belowPlanText(t, mixed, [PRESENT])).toBe(
            'Less than planned: Billånet',
        );
        expect(belowPlanText(t, mixed, [])).toBeNull();
        expect(belowPlanText(t, month(PRESENT), [PRESENT])).toBe(
            'Less than planned',
        );
    });

    it('counts the months and names the latest', () => {
        expect(belowPlanSum(t, [], PRESENT)).toBeNull();
        expect(belowPlanSum(t, ['2026-08'], PRESENT)).toBe('1 month (August)');
        expect(belowPlanSum(t, ['2025-08', '2026-08'], PRESENT)).toBe(
            '2 months (August, August 2025)',
        );
        expect(
            belowPlanSum(
                t,
                Array.from({ length: 8 }, (_, n) => `2026-0${n + 1}`),
                PRESENT,
            ),
        ).toMatch(/^8 months \(August, .* and 2 more\)$/);
    });
});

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
        expect(olderRefusal(t, mixed)).toBeNull();
    });

    it('says why there is nothing to enter', () => {
        expect(
            olderRefusal(t, collected(loan({ came_with_move: true }))),
        ).toContain('no loan of its own');
        expect(olderRefusal(t, collected(loan({ is_new: true })))).toContain(
            'marked as new',
        );
        expect(
            olderRefusal(t, { kind: 'loan', is_new: true } as Debt),
        ).toContain('marked as new');
        expect(
            olderRefusal(t, { kind: 'loan', is_new: false } as Debt),
        ).toBeNull();
    });

    it('suggests the month before those there are', () => {
        expect(nextOlderMonth('2026-02', [])).toBe('2026-01');
        expect(nextOlderMonth('2026-02', ['2026-01', '2025-11'])).toBe(
            '2025-12',
        );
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

it('writes a change with its sign', () => {
    expect(plain(formatChange(sek(5000)))).toBe('+SEK 50.00');
    expect(plain(formatChange(sek(0)))).toBe('SEK 0.00');
    expect(formatChange(sek(-5000))).toMatch(/^[-−]/);
});

it('says when a history that has not begun does', () => {
    const line = [point('2027-02', 1, 'coming')];

    expect(beginsText(t, history({ line }))).toBe(
        'There is no history yet. It begins in February 2027.',
    );
    expect(beginsText(t, history({ line: [] }))).toBeNull();
});
