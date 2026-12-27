<script setup lang="ts">
import VisAxis from '@unovis/vue/components/axis';
import VisCrosshair from '@unovis/vue/components/crosshair';
import VisLine from '@unovis/vue/components/line';
import VisPlotline from '@unovis/vue/components/plotline';
import VisScatter from '@unovis/vue/components/scatter';
import VisTooltip from '@unovis/vue/components/tooltip';
import VisXYContainer from '@unovis/vue/containers/xy-container';
import { computed } from 'vue';
import {
    colorOf as themeColor,
    dashOf,
    escapeHtml,
    labelsOf,
    tickIndexes,
} from '@/components/charts/chartData';
import type {
    ChartMark,
    ChartPoint,
    ChartSeries,
} from '@/components/charts/chartData';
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
 * - A series can be `dashed` or `dotted`, which the legend shows, and a point with nothing beside it in its series is a dot.
 * - The `note` of a point stands after its figure in the table and the tooltip. A point that `isJoint` is only drawn.
 * - Each of `marks` is a line across the chart, and is told in words under it.
 * - It fills the width of its container and never widens the page; the table scrolls inside its own box.
 */
const props = withDefaults(
    defineProps<{
        series: ChartSeries[];
        /** The x labels in their order; as the series first have them when left out. */
        labels?: string[];
        marks?: ChartMark[];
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
        labels: undefined,
        marks: () => [],
        formatValue: (value: number): string => String(value),
        formatAxis: undefined,
        formatX: (label: string): string => label,
        xHeading: '',
        height: 260,
        tableOpen: false,
    },
);

const { t } = useTranslate();

/** The CSS colour of a series. */
const colorOf = (series: ChartSeries, index: number): string =>
    themeColor(series.color, index);

const labels = computed<string[]>(() => props.labels ?? labelsOf(props.series));

type Row = {
    index: number;
    label: string;
    /** What is drawn, with what only joins two lines. */
    values: (number | null)[];
    /** What is told. */
    figures: (ChartPoint | null)[];
    /** What has nothing beside it to draw a line to. */
    dots: (number | null)[];
};

/** One row per label with each series' value in it (null where the series has none). */
const rows = computed<Row[]>(() => {
    const lookup = props.series.map(
        (series) => new Map(series.points.map((point) => [point.x, point])),
    );
    const isAt = (points: Map<string, ChartPoint>, index: number): boolean =>
        points.has(labels.value[index] ?? '');

    return labels.value.map((label, index) => {
        const points = lookup.map((all) => all.get(label) ?? null);

        return {
            index,
            label,
            values: points.map((point) => point?.y ?? null),
            figures: points.map((point) =>
                point?.isJoint === true ? null : point,
            ),
            dots: points.map((point, place) => {
                const all = lookup[place];

                return point === null ||
                    all === undefined ||
                    isAt(all, index - 1) ||
                    isAt(all, index + 1)
                    ? null
                    : point.y;
            }),
        };
    });
});

/** The series with a dot somewhere. */
const dotted = computed(() =>
    props.series
        .map((entry, index) => ({ entry, index }))
        .filter(({ index }) =>
            rows.value.some(({ dots }) => dots[index] !== null),
        ),
);

/** The marks that have a place on the axis, by that place. */
const placedMarks = computed(() =>
    props.marks
        .map((mark) => ({ ...mark, index: labels.value.indexOf(mark.x) }))
        .filter(({ index }) => index >= 0),
);
const markedPlaces = computed(() => [
    ...new Set(placedMarks.value.map(({ index }) => index)),
]);

const writeAxis = (value: number): string =>
    (props.formatAxis ?? props.formatValue)(value);

const writeFigure = ({ y, note }: ChartPoint): string =>
    note === undefined
        ? props.formatValue(y)
        : `${props.formatValue(y)} (${note})`;

const tickValues = computed<number[]>(() =>
    tickIndexes(labels.value, props.formatX),
);

const tickLabel = (value: number | Date): string =>
    typeof value === 'number' && Number.isInteger(value)
        ? props.formatX(labels.value[value] ?? '')
        : '';

/** The tooltip of the point under the pointer: its label, every series' value there and what is marked. */
const tooltip = (row: Row): string => {
    const lines = props.series
        .map((series, index) => ({
            series,
            point: row.figures[index] ?? null,
            index,
        }))
        .flatMap(({ series, point, index }) =>
            point === null ? [] : [{ series, point, index }],
        )
        .map(
            (entry) =>
                `<div style="display:flex;gap:.5rem;align-items:center"><span style="width:.6rem;height:.6rem;border-radius:9999px;background:${colorOf(entry.series, entry.index)}"></span><span>${escapeHtml(entry.series.name)}: <strong>${escapeHtml(writeFigure(entry.point))}</strong></span></div>`,
        )
        .join('');
    const marked = placedMarks.value
        .filter(({ index }) => index === row.index)
        .map(({ text }) => `<div>${escapeHtml(text)}</div>`)
        .join('');

    return `<div style="font-size:.75rem"><div style="font-weight:600;margin-bottom:.25rem">${escapeHtml(props.formatX(row.label))}</div>${lines}${marked}</div>`;
};

const x = (row: Row): number => row.index;

/** The legend then shows the lines themselves, and they are straight, so that one goes on where another ends. */
const hasDashes = computed(() =>
    props.series.some((series) => dashOf(series) !== undefined),
);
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
                <VisPlotline
                    v-for="place in markedPlaces"
                    :key="`mark-${place}`"
                    axis="x"
                    :value="place"
                    color="var(--muted-foreground)"
                    :line-width="1"
                    :line-style="[3, 3]"
                />
                <VisLine
                    v-for="(entry, index) in series"
                    :key="entry.name + index"
                    :x="x"
                    :y="(row: Row) => row.values[index] ?? undefined"
                    :color="colorOf(entry, index)"
                    :line-width="2"
                    :line-dash-array="dashOf(entry)"
                    :curve-type="hasDashes ? 'linear' : 'monotoneX'"
                />
                <VisScatter
                    v-for="{ entry, index } in dotted"
                    :key="`dots-${entry.name}${index}`"
                    :duration="0"
                    :x="x"
                    :y="(row: Row) => row.dots[index] ?? undefined"
                    :color="colorOf(entry, index)"
                    :size="8"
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
            v-if="series.length > 1 || hasDashes"
            class="flex flex-wrap gap-x-4 gap-y-1 text-xs text-muted-foreground"
            data-testid="line-chart-legend"
        >
            <li
                v-for="(entry, index) in series"
                :key="entry.name + index"
                class="flex items-center gap-1.5 break-words"
            >
                <svg
                    v-if="hasDashes"
                    class="h-2.5 w-6 shrink-0"
                    viewBox="0 0 24 10"
                    aria-hidden="true"
                >
                    <line
                        x1="0"
                        y1="5"
                        x2="24"
                        y2="5"
                        :stroke="colorOf(entry, index)"
                        stroke-width="2"
                        :stroke-dasharray="dashOf(entry)?.join(' ')"
                    />
                </svg>
                <span
                    v-else
                    class="size-2.5 shrink-0 rounded-full"
                    :style="{ background: colorOf(entry, index) }"
                    aria-hidden="true"
                />
                {{ entry.name }}
            </li>
        </ul>

        <ul
            v-if="placedMarks.length > 0"
            class="space-y-1 text-xs text-muted-foreground"
            data-testid="line-chart-marks"
        >
            <li
                v-for="(mark, index) in placedMarks"
                :key="index"
                class="flex items-start gap-1.5"
            >
                <svg
                    class="h-4 w-1 shrink-0"
                    viewBox="0 0 4 16"
                    aria-hidden="true"
                >
                    <line
                        x1="2"
                        y1="0"
                        x2="2"
                        y2="16"
                        stroke="currentColor"
                        stroke-dasharray="3 3"
                    />
                </svg>
                <span class="min-w-0 break-words">
                    {{ formatX(mark.x) }}: {{ mark.text }}
                </span>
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
                                <template v-if="row.figures[index]"
                                    >{{ formatValue(row.figures[index].y)
                                    }}<span
                                        v-if="row.figures[index].note"
                                        class="text-xs text-muted-foreground"
                                    >
                                        ({{ row.figures[index].note }})</span
                                    ></template
                                >
                                <template v-else>–</template>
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
