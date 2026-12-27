import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vite-plus/test';
import LineChart from '@/components/charts/LineChart.vue';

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
        name: 'Baseline',
        points: [
            { x: '2026', y: 280000000 },
            { x: '2027', y: 270000000 },
            { x: '2028', y: 255000000 },
        ],
    },
    {
        name: 'Rates up',
        color: 'chart-3',
        points: [
            { x: '2027', y: 271234567 },
            { x: '2028', y: 262000000 },
        ],
    },
];

describe('LineChart', () => {
    it('labels the picture for a screen reader', () => {
        const wrapper = mount(LineChart, {
            props: { series, label: 'The balance by year' },
        });

        const picture = wrapper.get('[role="img"]');

        expect(picture.attributes('aria-label')).toBe('The balance by year');
    });

    it('holds every number in a table under the chart, exactly written', () => {
        const wrapper = mount(LineChart, {
            props: {
                series,
                label: 'The balance by year',
                formatValue: money,
                xHeading: 'Year',
            },
        });

        const table = wrapper.get('[data-testid="line-chart-data"] table');
        const headings = table.findAll('thead th').map((th) => th.text());
        const rows = table
            .findAll('tbody tr')
            .map((tr) => tr.findAll('th, td').map((cell) => cell.text()));

        expect(headings).toEqual(['Year', 'Baseline', 'Rates up']);
        // The exact figure, never a rounded one, and a dash where a series has no value for the label.
        expect(rows).toEqual([
            ['2026', '2800000.00 kr', '–'],
            ['2027', '2700000.00 kr', '2712345.67 kr'],
            ['2028', '2550000.00 kr', '2620000.00 kr'],
        ]);
    });

    it('keeps the table in the page and the legend only for more than one series', () => {
        const one = mount(LineChart, {
            props: { series: [series[0]!], label: 'One' },
        });
        const two = mount(LineChart, {
            props: { series, label: 'Two' },
        });

        expect(one.find('[data-testid="line-chart-legend"]').exists()).toBe(
            false,
        );
        expect(
            two
                .findAll('[data-testid="line-chart-legend"] li')
                .map((li) => li.text()),
        ).toEqual(['Baseline', 'Rates up']);
        expect(one.get('details').attributes('open')).toBeUndefined();
    });

    it('says what the table is in the language of the page', () => {
        const wrapper = mount(LineChart, {
            props: { series, label: 'The balance' },
        });

        expect(wrapper.get('summary').text()).toBe('Visa siffrorna');
    });

    it('writes the labels with the formatter given', () => {
        const wrapper = mount(LineChart, {
            props: {
                series,
                label: 'The balance',
                formatX: (label: string) => `år ${label}`,
            },
        });

        expect(wrapper.findAll('tbody th').map((th) => th.text())).toEqual([
            'år 2026',
            'år 2027',
            'år 2028',
        ]);
    });

    it('gives six series six colours, so no two lines of a comparison look alike', () => {
        const six = Array.from({ length: 6 }, (_, n) => ({
            name: `Scenario ${n + 1}`,
            points: [{ x: '2027', y: 1000 * (n + 1) }],
        }));
        const wrapper = mount(LineChart, {
            props: { series: six, label: 'Six' },
        });
        const swatches = wrapper
            .findAll('[data-testid="line-chart-legend"] li span')
            .map((swatch) => swatch.attributes('style'));

        expect(swatches).toHaveLength(6);
        expect(new Set(swatches).size).toBe(6);
    });

    const cells = (wrapper: ReturnType<typeof mount>): string[][] =>
        wrapper
            .findAll('tbody tr')
            .map((tr) => tr.findAll('th, td').map((cell) => cell.text()));

    it('tells a point that only joins two lines nowhere, and a note after its figure', () => {
        const wrapper = mount(LineChart, {
            props: {
                series: [
                    { name: 'Known', points: [{ x: '2027', y: 3 }] },
                    {
                        name: 'Partial',
                        dotted: true,
                        points: [
                            { x: '2026', y: 2, note: 'without A' },
                            { x: '2027', y: 3, isJoint: true },
                        ],
                    },
                ],
                labels: ['2026', '2027'],
                label: 'Joined',
            },
        });

        expect(cells(wrapper)).toEqual([
            ['2026', '–', '2 (without A)'],
            ['2027', '3', '–'],
        ]);
    });

    it('shows in the legend how each line is drawn', () => {
        const wrapper = mount(LineChart, {
            props: {
                series: [
                    { name: 'Known', points: [{ x: '2026', y: 1 }] },
                    {
                        name: 'Forecast',
                        dashed: true,
                        points: [{ x: '2027', y: 1 }],
                    },
                    {
                        name: 'Partial',
                        dotted: true,
                        points: [{ x: '2028', y: 1 }],
                    },
                ],
                label: 'Three',
            },
        });
        const dashes = wrapper
            .findAll('[data-testid="line-chart-legend"] line')
            .map((line) => line.attributes('stroke-dasharray'));

        expect(dashes[0]).toBeUndefined();
        expect(new Set(dashes).size).toBe(3);
    });

    it('tells in words what is marked, for the labels it has', () => {
        const wrapper = mount(LineChart, {
            props: {
                series: [series[0]!],
                label: 'Marked',
                marks: [
                    { x: '2027', text: 'A joined' },
                    { x: '1999', text: 'Long ago' },
                ],
                formatX: (label: string) => `år ${label}`,
            },
        });

        expect(
            wrapper
                .findAll('[data-testid="line-chart-marks"] li')
                .map((li) => li.text()),
        ).toEqual(['år 2027: A joined']);
    });
});
