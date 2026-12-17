<script setup lang="ts">
import VisAxis from '@unovis/vue/components/axis';
import VisCrosshair from '@unovis/vue/components/crosshair';
import VisLine from '@unovis/vue/components/line';
import VisTooltip from '@unovis/vue/components/tooltip';
import VisXYContainer from '@unovis/vue/containers/xy-container';
import { computed } from 'vue';
import { useTranslate } from '@/composables/useTranslate';

/**
 * A themed line chart over Unovis: one line per series, over a shared list of x labels (dates, years, anything that
 * reads as a label), with its numbers always reachable as a table under the chart. It knows nothing about what it
 * draws: the caller gives the series and how a value is written.
 *
 * - Colour is a Tailwind chart token (`chart-1` to `chart-6`, read from the CSS variables, so light and dark follow the
 *   theme) or any CSS colour; a series without one takes the next token.
 * - The chart is a picture for the eye and says what it shows in `label`, its `aria-label`; the table under it holds every value
 *   written by `formatValue` (an exact figure, so money is written in full there), so nothing is only in the picture.
 * - The values are numbers for the picture only (minor units of money are fine); `formatAxis` may round them off.
 * - It fills the width of its container and never widens the page; the table scrolls inside its own box.
 */
export type ChartPoint = {
    /** The label of the point on the x axis; a series may skip a label the others have. */
    x: string;
    y: number;
};

export type ChartSeries = {
    name: string;
    /** `chart-1` to `chart-6`, or a CSS colour; the next token of the theme when left out. */
    color?: string;
    points: ChartPoint[];
};

const props = withDefaults(
    defineProps<{
        series: ChartSeries[];
        /** What the chart shows, for a screen reader (its `aria-label`): the chart itself is a picture. */
        label: string;
        /** Writes a value exactly, for the table and the tooltip. */
        formatValue?: (value: number) => string;
        /** Writes a value on the y axis, short; the exact writer when left out. */
        formatAxis?: (value: number) => string;
        /** Writes an x label for the axis, the table and the tooltip; the label itself when left out. */
        formatX?: (label: string) => string;
        /** The heading of the first column of the table. */
        xHeading?: string;
        height?: number;
        /** The table starts open when set. */
        tableOpen?: boolean;
    }>(),
    {
        formatValue: (value: number): string => String(value),
        formatAxis: undefined,
        formatX: (label: string): string => label,
        xHeading: '',
        height: 260,
        tableOpen: false,
    },
);

const { t } = useTranslate();

const TOKENS = [
    'chart-1',
    'chart-2',
    'chart-3',
    'chart-4',
    'chart-5',
    'chart-6',
];

/** The CSS colour of a series. */
const colorOf = (series: ChartSeries, index: number): string => {
    const color = series.color ?? TOKENS[index % TOKENS.length] ?? 'chart-1';

    return TOKENS.includes(color) ? `var(--${color})` : color;
};

/** The x labels of every series, in the order they first appear. */
const labels = computed<string[]>(() => {
    const seen = new Set<string>();

    for (const series of props.series) {
        for (const point of series.points) {
            seen.add(point.x);
        }
    }

    return [...seen];
});

type Row = { index: number; label: string; values: (number | null)[] };

/** One row per label with each series' value in it (null where the series has none). */
const rows = computed<Row[]>(() => {
    const lookup = props.series.map(
        (series) => new Map(series.points.map((point) => [point.x, point.y])),
    );

    return labels.value.map((label, index) => ({
        index,
        label,
        values: lookup.map((points) => points.get(label) ?? null),
    }));
});

const writeAxis = (value: number): string =>
    (props.formatAxis ?? props.formatValue)(value);

const writeValue = (value: number | null): string =>
    value === null ? '' : props.formatValue(value);

/** A few evenly spread labels, so that they never run into each other on a phone. */
const tickValues = computed<number[]>(() => {
    const count = labels.value.length;
    const widest = Math.max(
        0,
        ...labels.value.map((label) => props.formatX(label).length),
    );
    const most = widest > 6 ? 4 : 6;

    if (count <= most) {
        return labels.value.map((_label, index) => index);
    }

    const step = (count - 1) / (most - 1);

    return [
        ...new Set(
            Array.from({ length: most }, (_v, i) => Math.round(i * step)),
        ),
    ];
});

const tickLabel = (value: number | Date): string =>
    typeof value === 'number' && Number.isInteger(value)
        ? props.formatX(labels.value[value] ?? '')
        : '';

const escapeHtml = (text: string): string =>
    text
        .replaceAll('&', '&amp;')
        .replaceAll('<', '&lt;')
        .replaceAll('>', '&gt;')
        .replaceAll('"', '&quot;');

/** The tooltip of the point under the pointer: its label and every series' value there. */
const tooltip = (row: Row): string => {
    const lines = props.series
        .map((series, index) => ({
            series,
            value: row.values[index] ?? null,
            index,
        }))
        .filter((entry) => entry.value !== null)
        .map(
            (entry) =>
                `<div style="display:flex;gap:.5rem;align-items:center"><span style="width:.6rem;height:.6rem;border-radius:9999px;background:${colorOf(entry.series, entry.index)}"></span><span>${escapeHtml(entry.series.name)}: <strong>${escapeHtml(writeValue(entry.value))}</strong></span></div>`,
        )
        .join('');

    return `<div style="font-size:.75rem"><div style="font-weight:600;margin-bottom:.25rem">${escapeHtml(props.formatX(row.label))}</div>${lines}</div>`;
};

const x = (row: Row): number => row.index;
</script>

<template>
    <figure class="min-w-0 space-y-3" data-testid="line-chart">
        <div
            role="img"
            :aria-label="label"
            class="chart-theme w-full min-w-0 overflow-hidden"
            data-testid="line-chart-canvas"
        >
            <VisXYContainer
                :data="rows"
                :height="height"
                :margin="{ top: 8, right: 8, bottom: 0, left: 0 }"
            >
                <VisLine
                    v-for="(entry, index) in series"
                    :key="entry.name + index"
                    :x="x"
                    :y="(row: Row) => row.values[index] ?? undefined"
                    :color="colorOf(entry, index)"
                    :line-width="2"
                />
                <VisAxis
                    type="x"
                    :tick-values="tickValues"
                    :tick-format="tickLabel"
                    :grid-line="false"
                    :tick-line="false"
                    :domain-line="false"
                />
                <VisAxis
                    type="y"
                    :tick-format="writeAxis"
                    :num-ticks="4"
                    :domain-line="false"
                    :tick-line="false"
                />
                <VisCrosshair
                    :template="tooltip"
                    :color="'var(--muted-foreground)'"
                />
                <VisTooltip />
            </VisXYContainer>
        </div>

        <ul
            v-if="series.length > 1"
            class="flex flex-wrap gap-x-4 gap-y-1 text-xs text-muted-foreground"
            data-testid="line-chart-legend"
        >
            <li
                v-for="(entry, index) in series"
                :key="entry.name + index"
                class="flex items-center gap-1.5 break-words"
            >
                <span
                    class="size-2.5 shrink-0 rounded-full"
                    :style="{ background: colorOf(entry, index) }"
                    aria-hidden="true"
                />
                {{ entry.name }}
            </li>
        </ul>

        <details
            :open="tableOpen"
            class="rounded-lg border text-sm"
            data-testid="line-chart-data"
        >
            <summary class="cursor-pointer px-3 py-2 font-medium">
                {{ t('Show the numbers') }}
            </summary>
            <div
                class="max-h-80 overflow-auto border-t"
                tabindex="0"
                :aria-label="label"
            >
                <table class="w-full text-sm">
                    <thead class="sticky top-0 bg-background text-left">
                        <tr>
                            <th scope="col" class="px-3 py-2 font-medium">
                                {{ xHeading }}
                            </th>
                            <th
                                v-for="(entry, index) in series"
                                :key="entry.name + index"
                                scope="col"
                                class="px-3 py-2 text-right font-medium"
                            >
                                {{ entry.name }}
                            </th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr
                            v-for="row in rows"
                            :key="row.label"
                            class="border-t"
                        >
                            <th
                                scope="row"
                                class="px-3 py-1.5 text-left font-normal whitespace-nowrap"
                            >
                                {{ formatX(row.label) }}
                            </th>
                            <td
                                v-for="(_entry, index) in series"
                                :key="index"
                                class="px-3 py-1.5 text-right whitespace-nowrap tabular-nums"
                            >
                                {{
                                    writeValue(row.values[index] ?? null) || '–'
                                }}
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </details>
    </figure>
</template>

<style scoped>
.chart-theme {
    --vis-axis-tick-label-color: var(--muted-foreground);
    --vis-axis-grid-color: var(--border);
    --vis-crosshair-line-stroke-color: var(--muted-foreground);
    --vis-tooltip-background-color: var(--popover);
    --vis-tooltip-border-color: var(--border);
    --vis-tooltip-text-color: var(--popover-foreground);
    --vis-axis-tick-label-font-size: 11px;
}
</style>
