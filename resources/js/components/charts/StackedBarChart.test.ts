import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vite-plus/test';
import { foldSeries, seriesColor } from '@/components/charts/chartData';
import StackedBarChart from '@/components/charts/StackedBarChart.vue';

vi.mock('@inertiajs/vue3', () => ({
    usePage: () => ({
        props: {
            locale: 'en',
            translations: { 'Show the numbers': 'Visa siffrorna' },
        },
    }),
}));

class FakeResizeObserver {
    observe(): void {}
    unobserve(): void {}
    disconnect(): void {}
}

vi.stubGlobal('ResizeObserver', FakeResizeObserver);

// jsdom draws no text, so it cannot measure any: Unovis asks the SVG text for its width and box.
Object.defineProperties(SVGElement.prototype, {
    getComputedTextLength: { value: () => 40, configurable: true },
    getBBox: {
        value: () => ({ x: 0, y: 0, width: 40, height: 12 }),
        configurable: true,
    },
});

const money = (minor: number): string => `${(minor / 100).toFixed(2)} kr`;

const series = [
    {
        name: 'Boende',
        points: [
            { x: '2026-10', y: 904550 },
            { x: '2026-11', y: 904550 },
        ],
    },
    {
        name: 'Mat',
        color: 'chart-3',
        points: [
            { x: '2026-10', y: 500000 },
            { x: '2026-11', y: 520001 },
        ],
    },
];

/** Eight groups, the sizes 8 to 1 (in thousands), so the three smallest are the last three. */
const many = Array.from({ length: 8 }, (_, n) => ({
    name: `Group ${n + 1}`,
    points: [
        { x: '2026-10', y: (8 - n) * 100000 },
        { x: '2026-11', y: (8 - n) * 100000 + 1 },
    ],
}));

const cells = (wrapper: ReturnType<typeof mount>): string[][] =>
    wrapper
        .findAll('[data-testid="stacked-bar-data"] tbody tr')
        .map((tr) => tr.findAll('th, td').map((cell) => cell.text()));

describe('StackedBarChart', () => {
    it('labels the picture for a screen reader', () => {
        const wrapper = mount(StackedBarChart, {
            props: { series, label: 'The cost by group and month' },
        });

        expect(wrapper.get('[role="img"]').attributes('aria-label')).toBe(
            'The cost by group and month',
        );
    });

    it('holds every number in a table under the chart, exactly written, with the total of each month', () => {
        const wrapper = mount(StackedBarChart, {
            props: {
                series,
                label: 'The cost',
                formatValue: money,
                xHeading: 'Month',
                totalLabel: 'Total',
            },
        });

        const headings = wrapper
            .findAll('[data-testid="stacked-bar-data"] thead th')
            .map((th) => th.text());

        expect(headings).toEqual(['Month', 'Boende', 'Mat', 'Total']);
        // The exact figure, never a rounded one; the total is the sum of the cells, in whole minor units.
        expect(cells(wrapper)).toEqual([
            ['2026-10', '9045.50 kr', '5000.00 kr', '14045.50 kr'],
            ['2026-11', '9045.50 kr', '5200.01 kr', '14245.51 kr'],
        ]);
    });

    it('writes what is drawn below zero as an amount, and a note before the common word for faded', () => {
        const wrapper = mount(StackedBarChart, {
            props: {
                series: [
                    series[0]!,
                    {
                        name: 'Paid',
                        below: true,
                        points: [
                            { x: '2026-10', y: 1000, faded: true, note: 'n' },
                            { x: '2026-11', y: 1000, faded: true },
                        ],
                    },
                ],
                label: 'Both ways',
                formatValue: money,
                fadedLabel: 'common',
            },
        });

        expect(cells(wrapper).map((row) => row[2])).toEqual([
            '10.00 kr (n)',
            '10.00 kr (common)',
        ]);
    });

    it('leaves the total out unless asked, and a dash where a series has no value', () => {
        const wrapper = mount(StackedBarChart, {
            props: {
                series: [
                    series[0]!,
                    { name: 'Resor', points: [{ x: '2026-11', y: 1000 }] },
                ],
                label: 'The cost',
                formatValue: money,
            },
        });

        expect(
            wrapper
                .findAll('[data-testid="stacked-bar-data"] thead th')
                .map((th) => th.text()),
        ).toEqual(['', 'Boende', 'Resor']);
        expect(cells(wrapper)).toEqual([
            ['2026-10', '9045.50 kr', '–'],
            ['2026-11', '9045.50 kr', '10.00 kr'],
        ]);
    });

    it('draws six series as they are, with a legend of six', () => {
        const wrapper = mount(StackedBarChart, {
            props: { series: many.slice(0, 6), label: 'Six' },
        });

        expect(
            wrapper
                .findAll('[data-testid="stacked-bar-legend"] li')
                .map((li) => li.text()),
        ).toEqual([
            'Group 1',
            'Group 2',
            'Group 3',
            'Group 4',
            'Group 5',
            'Group 6',
        ]);
        expect(wrapper.find('[data-testid="stacked-bar-other"]').exists()).toBe(
            false,
        );
    });

    it('folds the smallest of more than six series into one, named in the legend, and keeps every one in the table', () => {
        const wrapper = mount(StackedBarChart, {
            props: {
                series: many,
                label: 'Eight',
                otherLabel: 'Other groups',
                formatValue: money,
            },
        });

        // The five largest and one that stands for the other three: never more than six, the tokens there are.
        expect(
            wrapper
                .findAll('[data-testid="stacked-bar-legend"] li')
                .map((li) => li.text()),
        ).toEqual([
            'Group 1',
            'Group 2',
            'Group 3',
            'Group 4',
            'Group 5',
            'Other groups',
        ]);
        expect(wrapper.get('[data-testid="stacked-bar-other"]').text()).toBe(
            'Other groups: Group 6, Group 7, Group 8',
        );

        // The table still has a column for each of the eight, with the exact figures.
        const headings = wrapper
            .findAll('[data-testid="stacked-bar-data"] thead th')
            .map((th) => th.text());

        expect(headings).toEqual(['', ...many.map((entry) => entry.name)]);
        expect(cells(wrapper)[0]).toEqual([
            '2026-10',
            '8000.00 kr',
            '7000.00 kr',
            '6000.00 kr',
            '5000.00 kr',
            '4000.00 kr',
            '3000.00 kr',
            '2000.00 kr',
            '1000.00 kr',
        ]);
    });

    it('says which bars are lighter and flags their figures in the table', () => {
        const wrapper = mount(StackedBarChart, {
            props: {
                series: [
                    {
                        name: 'Interest',
                        points: [
                            { x: '2026-11', y: 100 },
                            { x: '2026-12', y: 110, faded: true },
                        ],
                    },
                ],
                label: 'Interest',
                formatValue: money,
                fadedLabel: 'projected',
            },
        });

        expect(wrapper.get('[data-testid="stacked-bar-faded"]').text()).toBe(
            'Lighter bars: projected',
        );
        expect(cells(wrapper)).toEqual([
            ['2026-11', '1.00 kr'],
            ['2026-12', '1.10 kr (projected)'],
        ]);
    });

    it('writes the labels with the formatter given and says what the table is in the language of the page', () => {
        const wrapper = mount(StackedBarChart, {
            props: {
                series,
                label: 'The cost',
                formatX: (label: string) => `månad ${label}`,
            },
        });

        expect(wrapper.get('summary').text()).toBe('Visa siffrorna');
        expect(cells(wrapper).map((row) => row[0])).toEqual([
            'månad 2026-10',
            'månad 2026-11',
        ]);
    });
});

describe('foldSeries', () => {
    it('keeps the series when there are no more than the most', () => {
        expect(foldSeries(many.slice(0, 6), 6, 'Other').drawn).toHaveLength(6);
        expect(foldSeries(many.slice(0, 6), 6, 'Other').folded).toEqual([]);
    });

    it('adds the rest together per label, exactly, and leaves the input alone', () => {
        const before = JSON.stringify(many);
        const { drawn, folded } = foldSeries(many, 6, 'Other');
        const other = drawn.at(-1);

        expect(drawn.map((entry) => entry.name)).toEqual([
            'Group 1',
            'Group 2',
            'Group 3',
            'Group 4',
            'Group 5',
            'Other',
        ]);
        expect(folded).toEqual(['Group 6', 'Group 7', 'Group 8']);
        // 3000 + 2000 + 1000 for the first month, and one more for each of the three in the second.
        expect(other?.points).toEqual([
            { x: '2026-10', y: 600000, faded: false },
            { x: '2026-11', y: 600003, faded: false },
        ]);
        expect(JSON.stringify(many)).toBe(before);
    });

    it('ranks by size, not by position', () => {
        const shuffled = [...many].reverse();
        const { drawn } = foldSeries(shuffled, 6, 'Other');

        expect(drawn.map((entry) => entry.name)).toEqual([
            'Group 5',
            'Group 4',
            'Group 3',
            'Group 2',
            'Group 1',
            'Other',
        ]);
    });

    it('has a row for a label no series has a point at, and no total where it is not known', () => {
        const wrapper = mount(StackedBarChart, {
            props: {
                series,
                labels: ['2026-09', '2026-10', '2026-11'],
                unknownTotals: ['2026-09', '2026-11'],
                label: 'The cost',
                formatValue: money,
                totalLabel: 'Total',
            },
        });

        expect(cells(wrapper)).toEqual([
            ['2026-09', '–', '–', '–'],
            ['2026-10', '9045.50 kr', '5000.00 kr', '14045.50 kr'],
            ['2026-11', '9045.50 kr', '5200.01 kr', '–'],
        ]);
    });

    it('draws a muted series grey, whatever its colour', () => {
        const color = 'var(--chart-3)';

        expect(seriesColor({ name: 'Mat', color, points: [] }, 0)).toBe(color);
        expect(
            seriesColor({ name: 'Mat', color, muted: true, points: [] }, 0),
        ).toContain('var(--muted-foreground)');
    });
});
