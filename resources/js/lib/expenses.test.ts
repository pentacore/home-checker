import { describe, expect, it, vi } from 'vite-plus/test';
import {
    allEntries,
    categoryColor,
    changedCategory,
    chosenKey,
    comparedWith,
    differenceText,
    explanationTerms,
    kindOf,
    missingNotes,
    monthSeries,
    inNoRow,
    percentText,
    rowKey,
    rowName,
    rowsWith,
    worthTelling,
    suggestedCategory,
    usableCards,
    whoSees,
} from '@/lib/expenses';
import type { MonthOverview, OverviewRow } from '@/lib/expenses';
import type { PersonalSharedExpenseResource } from '@/typefinder/resources';

const locale = vi.hoisted(() => ({ value: 'sv' }));

vi.mock('@inertiajs/vue3', () => ({
    usePage: () => ({ props: { locale: locale.value, translations: {} } }),
}));

const t = (key: string, replace: Record<string, string | number> = {}) =>
    Object.entries(replace).reduce(
        (text, [name, value]) => text.replace(`:${name}`, String(value)),
        key,
    );

/** Intl writes hard spaces and a real minus sign. */
const plain = (text: string | null | undefined): string =>
    (text ?? '').replace(/[\u00a0\u202f]/g, ' ').replace('\u2212', '-');

const sek = (minor: number) => ({ minor, currency: 'SEK' });

const month = (changes: Partial<MonthOverview> = {}): MonthOverview => ({
    month: '2026-10',
    running: false,
    total: sek(1199000),
    missing: [],
    incomplete: false,
    without_figure: [],
    shares_unknown: false,
    counts_ledger: true,
    explanation: null,
    rows: [],
    ...changes,
});

const row = (changes: Partial<OverviewRow> = {}): OverviewRow => ({
    kind: 'category',
    category_id: 1,
    amount: sek(350000),
    ...changes,
});

const categories = [
    { id: 4, name: 'Mat', removed: false },
    { id: 2, name: 'Nöjen', removed: false },
    { id: 9, name: 'Resor', removed: true },
];

describe('percentText', () => {
    it.each([
        [600000, 1199000, '50 %'],
        [350000, 1199000, '29 %'],
        [1199000, 1199000, '100 %'],
        // Something is never nothing, nor all of it as long as there is more.
        [500, 1199000, '< 1 %'],
        [1198000, 1199000, '> 99 %'],
        [11990, 1199000, '1 %'],
        [0, 1199000, '0 %'],
    ])('writes %i of %i as %s', (part, total, text) => {
        expect(plain(percentText(part, sek(total)))).toBe(text);
    });

    it('says nothing where a share means nothing', () => {
        expect(percentText(100, null)).toBeNull();
        expect(percentText(100, sek(0))).toBeNull();
        expect(percentText(-100, sek(1000))).toBeNull();
        // More than all of it, when something below zero is in the total.
        expect(percentText(1100, sek(1000))).toBeNull();
    });
});

describe('comparedWith', () => {
    const before = month({ month: '2026-09', total: sek(1124000) });

    it('gives the difference between two whole months', () => {
        expect(comparedWith([before, month()], '2026-12')).toEqual({
            difference: sek(75000),
            month: '2026-09',
        });
    });

    it.each([
        ['the month runs', before, month({ running: true })],
        ['a figure is missing', before, month({ incomplete: true })],
        [
            'there is no total',
            before,
            month({ total: null, missing: ['household'] }),
        ],
        [
            'the one before lacks a figure',
            { ...before, incomplete: true },
            month(),
        ],
        [
            'the one before has no total',
            { ...before, total: null, missing: ['before_start' as const] },
            month(),
        ],
        ['the month is to come', before, month({ month: '2027-01' })],
        [
            'the ledger counts in the month but not in the one before',
            { ...before, counts_ledger: false },
            month(),
        ],
        [
            'the ledger counts in the one before but not in the month',
            before,
            month({ counts_ledger: false }),
        ],
    ])('gives none when %s', (_why, first, second) => {
        expect(comparedWith([first, second], '2026-12')).toBeNull();
    });

    it('compares two months where the ledger does not count', () => {
        expect(
            comparedWith(
                [
                    { ...before, counts_ledger: false },
                    month({ counts_ledger: false }),
                ],
                '2026-12',
            ),
        ).toEqual({ difference: sek(75000), month: '2026-09' });
    });

    it('gives none for a single month', () => {
        expect(comparedWith([month()], '2026-12')).toBeNull();
        expect(comparedWith([], '2026-12')).toBeNull();
    });

    it('says it in words', () => {
        const say = (minor: number) =>
            plain(
                differenceText(t, { difference: sek(minor), month: '2026-11' }),
            );

        expect(say(75000)).toBe('750,00 kr more than in november');
        expect(say(-75000)).toBe('750,00 kr less than in november');
        expect(say(0)).toBe('As much as in november');
    });
});

describe('explanationTerms', () => {
    const none = {
        out: sek(1229000),
        laid_out: sek(0),
        lent_and_repaid: sek(0),
        share_of_others: sek(0),
        card_purchases: sek(0),
        bills_left_out: sek(0),
        changed: sek(0),
    };

    it('leaves out what is zero', () => {
        expect(
            explanationTerms(t, { ...none, laid_out: sek(30000) }).map(
                ({ key, amount }) => [key, amount.minor],
            ),
        ).toEqual([
            ['out', 1229000],
            ['laid_out', -30000],
        ]);
    });

    it('is nothing when nothing differs', () => {
        expect(explanationTerms(t, none)).toEqual([]);
        expect(explanationTerms(t, null)).toEqual([]);
        expect(explanationTerms(t, undefined)).toEqual([]);
    });

    it('adds up to the total, with every sign as it counts', () => {
        const terms = explanationTerms(t, {
            out: sek(1000001),
            laid_out: sek(20),
            lent_and_repaid: sek(300),
            share_of_others: sek(4000),
            card_purchases: sek(50000),
            bills_left_out: sek(600000),
            changed: sek(-7),
        });

        expect(terms).toHaveLength(7);
        expect(terms.reduce((sum, { amount }) => sum + amount.minor, 0)).toBe(
            1000001 - 20 - 300 + 4000 + 50000 - 600000 - 7,
        );
        expect(terms.every(({ label }) => label !== '')).toBe(true);
    });
});

describe('missingNotes', () => {
    it.each([
        ['household', "The household's part: the month is not ready yet."],
        ['rate', 'An exchange rate is missing right now.'],
        [
            'debt',
            'A debt is too large to work out what is paid on it this month.',
        ],
        [
            'before_start',
            'Only the expenses are shown: the rest is known from the first personal month.',
        ],
    ] as const)('says what %s is', (reason, text) => {
        expect(
            missingNotes(t, month({ total: null, missing: [reason] })),
        ).toEqual([text]);
    });

    it('names what has no figure, and what is one row', () => {
        expect(
            missingNotes(
                t,
                month({
                    incomplete: true,
                    without_figure: ['El', 'Vatten'],
                    shares_unknown: true,
                }),
            ),
        ).toEqual([
            'No figure yet, so it counts as zero: El, Vatten.',
            "The household's costs cannot be divided by category yet, so they are one row.",
        ]);
    });

    it('tells that something is missing also without its name', () => {
        expect(missingNotes(t, month({ incomplete: true }))).toEqual([
            "A part of the household's costs has no figure yet and counts as zero.",
        ]);
    });

    it('is silent about a whole month', () => {
        expect(missingNotes(t, month())).toEqual([]);
    });
});

describe('rows', () => {
    it('names and keys every kind', () => {
        const named = (changes: Partial<OverviewRow>) => {
            const one = row({ category_id: null, ...changes });

            return [rowKey(one), rowName(t, one, categories)];
        };

        expect(named({ category_id: 4 })).toEqual(['4', 'Mat']);
        expect(named({ category_id: 9 })).toEqual(['9', 'Resor']);
        expect(named({ kind: 'uncategorised' })).toEqual([
            'uncategorised',
            'Without a category',
        ]);
        expect(named({ kind: 'household' })).toEqual([
            'household',
            'The household',
        ]);
        expect(named({ kind: 'adjustment' })).toEqual([
            'adjustment',
            'Rounding and adjustment',
        ]);
        expect(named({ kind: 'ledger' })).toEqual(['ledger', 'Ledger']);
    });

    it('reads the choice from the address, and nothing that is none', () => {
        const read = (url: string) => chosenKey(url, categories);

        expect(read('/personal/expenses?category=4')).toBe('4');
        expect(read('/personal/expenses/2026-11?category=household')).toBe(
            'household',
        );
        expect(read('/personal/expenses')).toBeNull();
        expect(read('/personal/expenses?category=77')).toBeNull();
        expect(read('/personal/expenses?category=<b>')).toBeNull();
        expect(kindOf('4')).toBe('category');
        expect(kindOf('ledger')).toBe('ledger');
    });

    it('lists the entries by day, what has none last', () => {
        const entry = (name: string, day: string | null) => ({
            day,
            name,
            amount: sek(100),
            source: 'expense' as const,
            id: name,
            calculated: false,
        });
        const months = month({
            rows: [
                row({
                    category_id: 4,
                    entries: [entry('b', '2026-10-05'), entry('d', null)],
                }),
                row({ category_id: 2, entries: [entry('a', '2026-10-09')] }),
            ],
        });

        expect(allEntries(months, null).map(({ entry: { name } }) => name)) //
            .toEqual(['a', 'b', 'd']);
        expect(allEntries(months, '2').map(({ entry: { name } }) => name)) //
            .toEqual(['a']);
        expect(allEntries(months, 'ledger')).toEqual([]);
    });
});

describe('rowsWith', () => {
    it('adds what is chosen as zero where the month is known', () => {
        const known = month({ rows: [row()] });

        expect(rowsWith(known, '9')).toEqual([
            row(),
            { kind: 'category', category_id: 9, amount: sek(0) },
        ]);
    });

    it('never calls it zero where the month is not known', () => {
        const unknown = month({
            total: null,
            missing: ['household'],
            rows: [row()],
        });

        expect(rowsWith(unknown, '9').at(-1)).toEqual({
            kind: 'category',
            category_id: 9,
            amount: null,
        });
        // What is there is known as far as it goes.
        expect(rowsWith(unknown, '1')).toEqual([row()]);
        expect(rowsWith(unknown, null)).toEqual([row()]);
    });
});

describe('inNoRow', () => {
    const entry = (changes: Partial<PersonalSharedExpenseResource> = {}) => ({
        id: 5,
        occurred_on: '2026-10-09',
        description: 'Biljett',
        category_id: 2,
        paid: true,
        share: sek(0),
        total: sek(60000),
        card: null,
        upcoming: false,
        counts: true,
        ...changes,
    });
    const shared = [
        entry(),
        entry({ id: 6, category_id: null }),
        entry({ id: 7, share: sek(100) }),
        entry({ id: 8, paid: false, total: null }),
    ];
    const idsOf = (chosen: string | null) =>
        inNoRow(shared, chosen).map(({ entry: { id } }) => id);

    it('gives what one paid without a share of it', () => {
        expect(idsOf(null)).toEqual([5, 6]);
        expect(inNoRow(shared, null)[0]?.entry).toMatchObject({
            day: '2026-10-09',
            name: 'Biljett',
            amount: sek(0),
            source: 'ledger',
        });
    });

    it('gives every one of a month where the ledger does not count, and says so', () => {
        const uncounted = [
            entry({ share: sek(100), counts: false }),
            entry({ id: 9, paid: false, share: sek(200), counts: false }),
        ];

        expect(
            inNoRow([...uncounted, shared[2]!], null).map(
                ({ entry: { id, amount } }) => [id, amount.minor],
            ),
        ).toEqual([
            [5, 100],
            [9, 200],
        ]);
    });

    it('goes by the category that is chosen', () => {
        expect(idsOf('2')).toEqual([5]);
        expect(idsOf('uncategorised')).toEqual([6]);
        expect(idsOf('household')).toEqual([]);
    });

    it('stands among the others by its day, and counts in no row', () => {
        const rows = [
            row({
                entries: [
                    {
                        day: '2026-10-12',
                        name: 'Mat',
                        amount: sek(350000),
                        source: 'expense',
                        id: 'a',
                        calculated: false,
                    },
                ],
            }),
        ];
        const whole = month({ rows });

        expect(
            allEntries(whole, null, shared).map(({ entry: { name } }) => name),
        ).toEqual(['Mat', 'Biljett', 'Biljett']);
        expect(rowsWith(whole, null)).toEqual(rows);
    });
});

describe('worthTelling', () => {
    const here = { text: 'Bröd', day: '2026-12-17' };
    const there = { text: 'Bok', day: '2027-01-05' };

    it('tells of the last one, and of each that is in another month', () => {
        expect(worthTelling([], '2026-12')).toEqual([]);
        expect(worthTelling([here], '2026-12')).toEqual([here]);
        expect(worthTelling([here, here], '2026-12')).toEqual([here]);
        expect(worthTelling([there, here], '2026-12')).toEqual([there, here]);
        expect(worthTelling([here, there], '2026-12')).toEqual([there]);
    });
});

describe('categoryColor', () => {
    it('stays with the category however the list is ordered', () => {
        const ids = [4, 2, 9];
        const before = ids.map((id) => categoryColor(categories, id));
        const after = ids.map((id) =>
            categoryColor([...categories].reverse(), id),
        );

        expect(after).toEqual(before);
        expect(new Set(before).size).toBe(3);
        // By their age: a new category changes none of those there are.
        expect(categoryColor(categories, 2)).toBe('var(--chart-1)');
        expect(categoryColor([...categories, { id: 12 }], 9)).toBe(before[2]);
    });

    it('has a colour of its own for each of fifteen', () => {
        const many = Array.from({ length: 15 }, (_unused, index) => ({
            id: index + 1,
            name: '',
        }));

        expect(
            new Set(many.map(({ id }) => categoryColor(many, id))).size,
        ).toBe(15);
    });

    it('is neutral for what is no category', () => {
        expect(categoryColor(categories, null)).toBe('var(--muted-foreground)');
    });
});

describe('changedCategory', () => {
    it('sends nothing of a category that was not touched', () => {
        expect(changedCategory(null, null)).toEqual({});
        expect(changedCategory(4, 4)).toEqual({});
        expect(changedCategory(4, null)).toEqual({ category_id: 4 });
        expect(changedCategory(null, 4)).toEqual({ category_id: null });
    });
});

describe('monthSeries', () => {
    const months = [
        month({
            month: '2026-09',
            total: null,
            missing: ['before_start'],
            rows: [row({ category_id: 4, amount: sek(100) })],
        }),
        month({
            month: '2026-10',
            total: sek(1000),
            rows: [
                row({ category_id: 4, amount: sek(400) }),
                row({ category_id: 2, amount: sek(600) }),
            ],
        }),
        month({ month: '2026-11', total: sek(700), rows: [] }),
        month({
            month: '2026-12',
            running: true,
            total: sek(500),
            rows: [row({ category_id: 4, amount: sek(500) })],
        }),
    ];

    it('shows the totals, and no bar where there is none', () => {
        expect(monthSeries(t, months, null, categories, '2026-12')).toEqual([
            {
                name: 'Total',
                color: 'var(--primary)',
                points: [
                    { x: '2026-10', y: 1000, faded: false },
                    { x: '2026-11', y: 700, faded: false },
                    { x: '2026-12', y: 500, faded: true },
                ],
            },
        ]);
    });

    it('shows a chosen category and the rest in grey', () => {
        expect(monthSeries(t, months, '4', categories, '2026-12')).toEqual([
            {
                name: 'Mat',
                color: categoryColor(categories, 4),
                points: [
                    // What is known of it, though the month has no total.
                    { x: '2026-09', y: 100, faded: true },
                    { x: '2026-10', y: 400, faded: false },
                    { x: '2026-11', y: 0, faded: false },
                    { x: '2026-12', y: 500, faded: true },
                ],
            },
            {
                name: 'Everything else',
                muted: true,
                points: [
                    { x: '2026-10', y: 600, faded: false },
                    { x: '2026-11', y: 700, faded: false },
                    { x: '2026-12', y: 0, faded: true },
                ],
            },
        ]);
    });

    it('never calls it zero where the month is not known', () => {
        const [chosen] = monthSeries(t, months, '2', categories, '2026-12');

        expect(chosen?.points.map(({ x }) => x)).toEqual([
            '2026-10',
            '2026-11',
            '2026-12',
        ]);
    });
});

describe('the form', () => {
    const cards = [
        { id: 'a', name: 'Kortet', from: '2026-03', until: '2026-11' },
        { id: 'b', name: 'Nya kortet', from: '2026-11', until: null },
    ];

    it('offers the cards that are in use in the month of the day', () => {
        const names = (day: string) =>
            usableCards(cards, day).map(({ name }) => name);

        expect(names('2026-02-28')).toEqual([]);
        expect(names('2026-03-01')).toEqual(['Kortet']);
        expect(names('2026-10-31')).toEqual(['Kortet']);
        expect(names('2026-11-01')).toEqual(['Nya kortet']);
        expect(names('')).toEqual([]);
    });

    it('suggests the category of the same text', () => {
        const suggestions = [{ description: 'Bio Rio', category_id: 2 }];

        expect(suggestedCategory(suggestions, '  bio rio ')).toBe(2);
        expect(suggestedCategory(suggestions, 'bio')).toBeNull();
        expect(suggestedCategory(suggestions, '')).toBeNull();
    });

    it('names those who will see it: all managers, and whoever has a part', () => {
        const party = (
            id: number,
            name: string,
            type: 'member' | 'contact' = 'member',
        ) => ({ type, id, name, active: true });
        const parties = [
            party(1, 'Sam'),
            party(2, 'Alex'),
            party(3, 'Kim'),
            party(4, 'Robin', 'contact'),
        ];

        expect(whoSees(parties, [2], 1, ['member:1', 'member:2'])).toEqual([
            'Alex',
        ]);
        // A contact cannot sign in, so they see nothing.
        expect(whoSees(parties, [2], 1, ['member:3', 'contact:4'])).toEqual([
            'Alex',
            'Kim',
        ]);
    });
});
