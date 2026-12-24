<script setup lang="ts">
import { computed } from 'vue';
import LineChart from '@/components/charts/LineChart.vue';
import ChangeFigure from '@/components/statistics/ChangeFigure.vue';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { formatMoney, formatMonth } from '@/composables/useFormat';
import { useTranslate } from '@/composables/useTranslate';
import { formatMoneyCompact } from '@/lib/mortgage';
import { monthName } from '@/lib/statistics';
import type { YearOverYearResource } from '@/typefinder/resources';

/**
 * A year against the year before it, month by month, over the months that are closed in both: the number of months that
 * could be compared is stated, since a month closed in only one of the years takes no part. The group figures are sums
 * over those months, so they add up to the difference of the totals.
 */
const props = defineProps<{
    comparison: YearOverYearResource;
    year: number | null;
    years: number[];
    locale: string;
}>();

const emit = defineEmits<{ pick: [year: number] }>();

const { t } = useTranslate();

const currency = computed(() => props.comparison.totals.total.currency);
const exact = (minor: number): string =>
    formatMoney({ minor, currency: currency.value });
const axis = (minor: number): string =>
    formatMoneyCompact({ minor, currency: currency.value }, props.locale);

/**
 * The years to pick from: the years with a closed month, and the year asked for when it is none of them (1950 in the address),
 * so the picker shows what the page shows instead of a blank. Latest first.
 */
const options = computed(() =>
    props.year === null || props.years.includes(props.year)
        ? props.years
        : [...props.years, props.year].sort((a, b) => b - a),
);

/** The two years as lines over the months of the year (01 to 12). */
const series = computed(() => [
    {
        name: String(props.comparison.year ?? ''),
        points: props.comparison.months.map((month) => ({
            x: month.month.slice(5, 7),
            y: month.total.minor,
        })),
    },
    {
        name: String(props.comparison.previous_year ?? ''),
        points: props.comparison.months.map((month) => ({
            x: month.month.slice(5, 7),
            y: month.previous_total.minor,
        })),
    },
]);
</script>

<template>
    <div class="space-y-6" data-testid="year-panel">
        <div class="grid max-w-xs gap-2">
            <Label for="statistics-year">{{ t('Year') }}</Label>
            <Select
                :model-value="year === null ? undefined : String(year)"
                @update:model-value="emit('pick', Number($event))"
            >
                <SelectTrigger id="statistics-year" class="w-full">
                    <SelectValue />
                </SelectTrigger>
                <SelectContent>
                    <SelectItem
                        v-for="option in options"
                        :key="option"
                        :value="String(option)"
                    >
                        {{ option }}
                    </SelectItem>
                </SelectContent>
            </Select>
        </div>

        <template v-if="comparison.year !== null">
            <p
                class="max-w-prose text-sm text-muted-foreground"
                data-testid="months-compared"
            >
                {{
                    t(
                        ':year against :previous: :count months closed in both years were compared. A month closed in only one of them is left out.',
                        {
                            year: comparison.year,
                            previous: comparison.previous_year ?? '',
                            count: comparison.months_compared,
                        },
                    )
                }}
            </p>

            <p
                v-if="comparison.months_compared === 0"
                class="rounded-xl border border-dashed p-6 text-sm text-muted-foreground"
                data-testid="statistics-empty"
                data-reason="no-matching-months"
            >
                {{
                    t(
                        'No month is closed in both years, so there is nothing to compare. Choose another year.',
                    )
                }}
            </p>

            <template v-else>
                <dl
                    class="grid grid-cols-2 gap-x-6 gap-y-3 text-sm sm:grid-cols-4"
                    data-testid="year-summary"
                >
                    <div>
                        <dt class="text-muted-foreground">
                            {{ comparison.year }}
                        </dt>
                        <dd class="text-lg font-medium tabular-nums">
                            {{ formatMoney(comparison.totals.total) }}
                        </dd>
                    </div>
                    <div>
                        <dt class="text-muted-foreground">
                            {{ comparison.previous_year }}
                        </dt>
                        <dd class="text-lg font-medium tabular-nums">
                            {{ formatMoney(comparison.totals.previous_total) }}
                        </dd>
                    </div>
                    <div class="col-span-2">
                        <dt class="text-muted-foreground">
                            {{ t('Difference') }}
                        </dt>
                        <dd
                            class="text-lg font-medium"
                            data-testid="year-difference"
                        >
                            <ChangeFigure
                                :change="comparison.totals.difference"
                                :percent="comparison.totals.change_percent"
                                :locale="locale"
                            />
                        </dd>
                    </div>
                </dl>

                <section class="space-y-3" aria-labelledby="year-months">
                    <h2 id="year-months" class="text-base font-medium">
                        {{ t('Month by month') }}
                    </h2>
                    <LineChart
                        :series="series"
                        :label="
                            t(
                                'The cost of each month in :year against :previous',
                                {
                                    year: comparison.year,
                                    previous: comparison.previous_year ?? '',
                                },
                            )
                        "
                        :format-value="exact"
                        :format-axis="axis"
                        :format-x="(label) => monthName(label, locale)"
                        :x-heading="t('Month')"
                    />
                    <div
                        class="overflow-x-auto rounded-lg border"
                        tabindex="0"
                        :aria-label="t('Month by month')"
                        data-testid="year-table"
                    >
                        <table
                            class="sticky-first-column w-full min-w-[36rem] text-sm"
                        >
                            <thead
                                class="bg-muted/50 text-left text-muted-foreground"
                            >
                                <tr>
                                    <th
                                        scope="col"
                                        class="px-3 py-2 font-medium"
                                    >
                                        {{ t('Month') }}
                                    </th>
                                    <th
                                        scope="col"
                                        class="px-3 py-2 text-right font-medium"
                                    >
                                        {{ comparison.year }}
                                    </th>
                                    <th
                                        scope="col"
                                        class="px-3 py-2 text-right font-medium"
                                    >
                                        {{ comparison.previous_year }}
                                    </th>
                                    <th
                                        scope="col"
                                        class="px-3 py-2 text-right font-medium"
                                    >
                                        {{ t('Difference') }}
                                    </th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr
                                    v-for="month in comparison.months"
                                    :key="month.month"
                                    class="border-t"
                                    :data-month="month.month"
                                >
                                    <th
                                        scope="row"
                                        class="px-3 py-2 text-left font-medium whitespace-nowrap"
                                    >
                                        {{ formatMonth(month.month) }}
                                    </th>
                                    <td
                                        class="px-3 py-2 text-right whitespace-nowrap tabular-nums"
                                    >
                                        {{ formatMoney(month.total) }}
                                    </td>
                                    <td
                                        class="px-3 py-2 text-right whitespace-nowrap tabular-nums"
                                    >
                                        {{ formatMoney(month.previous_total) }}
                                    </td>
                                    <td class="px-3 py-2 text-right">
                                        <ChangeFigure
                                            :change="month.difference"
                                            :percent="month.change_percent"
                                            :locale="locale"
                                        />
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </section>

                <section class="space-y-3" aria-labelledby="year-groups">
                    <h2 id="year-groups" class="text-base font-medium">
                        {{ t('By group') }}
                    </h2>
                    <div
                        class="overflow-x-auto rounded-lg border"
                        tabindex="0"
                        :aria-label="t('By group')"
                        data-testid="year-groups"
                    >
                        <table
                            class="sticky-first-column w-full min-w-[36rem] text-sm"
                        >
                            <thead
                                class="bg-muted/50 text-left text-muted-foreground"
                            >
                                <tr>
                                    <th
                                        scope="col"
                                        class="px-3 py-2 font-medium"
                                    >
                                        {{ t('Group') }}
                                    </th>
                                    <th
                                        scope="col"
                                        class="px-3 py-2 text-right font-medium"
                                    >
                                        {{ comparison.year }}
                                    </th>
                                    <th
                                        scope="col"
                                        class="px-3 py-2 text-right font-medium"
                                    >
                                        {{ comparison.previous_year }}
                                    </th>
                                    <th
                                        scope="col"
                                        class="px-3 py-2 text-right font-medium"
                                    >
                                        {{ t('Difference') }}
                                    </th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr
                                    v-for="group in comparison.groups"
                                    :key="group.name"
                                    class="border-t"
                                >
                                    <th
                                        scope="row"
                                        class="px-3 py-2 text-left font-medium break-words"
                                    >
                                        {{ group.name }}
                                    </th>
                                    <td
                                        class="px-3 py-2 text-right whitespace-nowrap tabular-nums"
                                    >
                                        {{ formatMoney(group.total) }}
                                    </td>
                                    <td
                                        class="px-3 py-2 text-right whitespace-nowrap tabular-nums"
                                    >
                                        {{ formatMoney(group.previous_total) }}
                                    </td>
                                    <td class="px-3 py-2 text-right">
                                        <ChangeFigure
                                            :change="group.difference"
                                            :percent="group.change_percent"
                                            :locale="locale"
                                        />
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </section>
            </template>
        </template>
    </div>
</template>
