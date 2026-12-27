<script setup lang="ts">
import VisAxis from '@unovis/vue/components/axis';
import VisCrosshair from '@unovis/vue/components/crosshair';
import VisPlotline from '@unovis/vue/components/plotline';
import VisStackedBar from '@unovis/vue/components/stacked-bar';
import VisTooltip from '@unovis/vue/components/tooltip';
import VisXYContainer from '@unovis/vue/containers/xy-container';
import { computed } from 'vue';
import {
    escapeHtml,
    fadedColor,
    foldSeries,
    labelsOf,
    seriesColor,
    tickIndexes,
} from '@/components/charts/chartData';
import type { ChartSeries } from '@/components/charts/chartData';
import { useTranslate } from '@/composables/useTranslate';

/**
 * A themed stacked bar chart over Unovis, the same API as `LineChart`: one bar per x label, a segment for each series,
 * with its numbers always reachable as a table under the chart. It knows nothing about what it draws: the caller gives the
 * series and how a value is written.
 *
 * - Colour is a Tailwind chart token (`chart-1` to `chart-6`, so light and dark follow the theme) or any CSS colour.
 * - The chart is a picture for the eye and says what it shows in `label`, its `aria-label`; the table under it holds every
 *   value written by `formatValue` (an exact figure), so nothing is only in the picture. `totalLabel` adds a column with
 *   the sum of each row.
 * - Only `maxSeries` series are drawn (there are six chart tokens): when there are more, the largest stay and the rest are
 *   added into one series, `otherLabel`, whose members the legend names. The table keeps a column for every series.
 * - A point with `faded` is drawn lighter (a figure that is not final); the legend says so with `fadedLabel` and the table
 *   writes it after the figure, so the difference is never colour alone.
 *   A point with a `note` has its own words there instead.
 * - A series with `below` is drawn below zero, though its values are positive and written so.
 * - A series with `muted` is grey, for the rest beside the one that is looked at.
 * - It fills the width of its container and never widens the page; the table scrolls inside its own box.
 */
const props = withDefaults(
    defineProps<{
        series: ChartSeries[];
        /** The x labels in their order, for those that no series has a point at; those of the series when left out. */
        labels?: string[];
        /** The labels where the sum is not all there is: the table and the tooltip then have no total there. */
        unknownTotals?: string[];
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
        /** The heading of a column with the sum of each row; no such column when left out. */
        totalLabel?: string;
        /** What the series folded into one are called, when there are more than `maxSeries`. */
        otherLabel?: string;
        /** How many series are drawn at most. */
        maxSeries?: number;
        /** What a faded point is, such as "projected"; says so in the legend and after the figure in the table. */
        fadedLabel?: string;
        height?: number;
        /** The table starts open when set. */
        tableOpen?: boolean;
    }>(),
    {
        labels: undefined,
        unknownTotals: () => [],
        formatValue: (value: number): string => String(value),
        formatAxis: undefined,
        formatX: (label: string): string => label,
        xHeading: '',
        totalLabel: undefined,
        otherLabel: 'Other',
        maxSeries: 6,
        fadedLabel: undefined,
        height: 260,
        tableOpen: false,
    },
);

const { t } = useTranslate();

const labels = computed<string[]>(() => props.labels ?? labelsOf(props.series));

/** The series that are drawn, and the names of those folded into the last of them. */
const folding = computed(() =>
    foldSeries(props.series, props.maxSeries, props.otherLabel),
);
const drawn = computed(() => folding.value.drawn);

/** The values of every series by label: what the table writes, nothing folded. */
const lookup = computed(() =>
    props.series.map(
        (series) => new Map(series.points.map((point) => [point.x, point])),
    ),
);

type Row = {
    index: number;
    label: string;
    /** What each series has at the label: the exact value, null where it has none. */
    values: (number | null)[];
    /** What there is to say after each figure: its note, or that it is faded; null for nothing. */
    notes: (string | null)[];
    /** What each drawn series has at the label, 0 where it has none. */
    bars: number[];
    /** Whether each drawn series' bar at the label is faded. */
    fadedBars: boolean[];
    /** Null where it is not known. */
    total: number | null;
};

const rows = computed<Row[]>(() => {
    const drawnLookup = drawn.value.map(
        (series) => new Map(series.points.map((point) => [point.x, point])),
    );

    return labels.value.map((label, index) => {
        const points = lookup.value.map((map) => map.get(label));

        return {
            index,
            label,
            values: points.map((point) => point?.y ?? null),
            notes: points.map(
                (point) =>
                    point?.note ??
                    (point?.faded === true ? (props.fadedLabel ?? null) : null),
            ),
            bars: drawnLookup.map((map) => map.get(label)?.y ?? 0),
            fadedBars: drawnLookup.map((map) => map.get(label)?.faded === true),
            total: props.unknownTotals.includes(label)
                ? null
                : points.reduce((sum, point) => sum + (point?.y ?? 0), 0),
        };
    });
});

const colors = computed<string[]>(() =>
    drawn.value.map((series, index) => seriesColor(series, index)),
);

/** With something below zero both ways are amounts, as they are written in the table. */
const hasBelow = computed(() => drawn.value.some(({ below }) => below));

const writeAxis = (value: number): string =>
    (props.formatAxis ?? props.formatValue)(
        hasBelow.value ? Math.abs(value) : value,
    );

const writeValue = (value: number | null): string =>
    value === null ? '' : props.formatValue(value);

const tickValues = computed<number[]>(() =>
    tickIndexes(labels.value, props.formatX),
);

const tickLabel = (value: number | Date): string =>
    typeof value === 'number' && Number.isInteger(value)
        ? props.formatX(labels.value[value] ?? '')
        : '';

/** The tooltip of the bar under the pointer: its label and every drawn series' value there. */
const tooltip = (row: Row): string => {
    const lines = drawn.value
        .map((series, index) => ({
            series,
            value: row.bars[index] ?? 0,
            index,
        }))
        .filter((entry) => entry.value !== 0)
        .map(
            (entry) =>
                `<div style="display:flex;gap:.5rem;align-items:center"><span style="width:.6rem;height:.6rem;border-radius:9999px;background:${colors.value[entry.index]}"></span><span>${escapeHtml(entry.series.name)}: <strong>${escapeHtml(writeValue(entry.value))}</strong></span></div>`,
        )
        .join('');
    const total =
        props.totalLabel === undefined || row.total === null
            ? ''
            : `<div style="margin-top:.25rem">${escapeHtml(props.totalLabel)}: <strong>${escapeHtml(writeValue(row.total))}</strong></div>`;

    return `<div style="font-size:.75rem"><div style="font-weight:600;margin-bottom:.25rem">${escapeHtml(props.formatX(row.label))}</div>${lines}${total}</div>`;
};

const x = (row: Row): number => row.index;
const y = computed(() =>
    drawn.value.map(
        ({ below }, index) =>
            (row: Row) =>
                (row.bars[index] ?? 0) * (below === true ? -1 : 1),
    ),
);
const barColor = (row: Row, index: number): string => {
    const color = colors.value[index] ?? 'var(--chart-1)';

    return row.fadedBars[index] ? fadedColor(color) : color;
};
</script>

<template>
    <figure class="min-w-0 space-y-3" data-testid="stacked-bar-chart">
        <div
            role="img"
            :aria-label="label"
            class="chart-theme w-full min-w-0 overflow-hidden"
            data-testid="stacked-bar-canvas"
        >
            <VisXYContainer
                :data="rows"
                :height="height"
                :margin="{ top: 8, right: 8, bottom: 0, left: 0 }"
            >
                <VisStackedBar
                    :x="x"
                    :y="y"
                    :color="barColor"
                    :bar-padding="0.25"
                    :bar-max-width="hasBelow ? 96 : undefined"
                />
                <VisPlotline
                    v-if="hasBelow"
                    :value="0"
                    color="var(--muted-foreground)"
                    :line-width="1"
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
            v-if="drawn.length > 1"
            class="flex flex-wrap gap-x-4 gap-y-1 text-xs text-muted-foreground"
            data-testid="stacked-bar-legend"
        >
            <li
                v-for="(entry, index) in drawn"
                :key="entry.name + index"
                class="flex items-center gap-1.5 break-words"
            >
                <span
                    class="size-2.5 shrink-0 rounded-sm"
                    :style="{ background: colors[index] }"
                    aria-hidden="true"
                />
                {{ entry.name }}
            </li>
        </ul>
        <p
            v-if="folding.folded.length > 0"
            class="text-xs break-words text-muted-foreground"
            data-testid="stacked-bar-other"
        >
            {{ otherLabel }}: {{ folding.folded.join(', ') }}
        </p>
        <p
            v-if="
                fadedLabel !== undefined &&
                series.some((entry) =>
                    entry.points.some((point) => point.faded),
                )
            "
            class="text-xs text-muted-foreground"
            data-testid="stacked-bar-faded"
        >
            {{ t('Lighter bars: :label', { label: fadedLabel }) }}
        </p>

        <details
            :open="tableOpen"
            class="rounded-lg border text-sm"
            data-testid="stacked-bar-data"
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
                            <th
                                v-if="totalLabel !== undefined"
                                scope="col"
                                class="px-3 py-2 text-right font-medium"
                            >
                                {{ totalLabel }}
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
                                <template v-if="row.values[index] === null">
                                    –
                                </template>
                                <template v-else
                                    >{{ writeValue(row.values[index] ?? null)
                                    }}<span
                                        v-if="row.notes[index]"
                                        class="text-xs text-muted-foreground"
                                    >
                                        ({{ row.notes[index] }})</span
                                    ></template
                                >
                            </td>
                            <td
                                v-if="totalLabel !== undefined"
                                class="px-3 py-1.5 text-right font-medium whitespace-nowrap tabular-nums"
                            >
                                {{
                                    row.total === null
                                        ? '–'
                                        : writeValue(row.total)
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
