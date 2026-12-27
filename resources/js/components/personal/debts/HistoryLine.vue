<script setup lang="ts">
import { usePage } from '@inertiajs/vue3';
import { computed } from 'vue';
import type { ChartMark } from '@/components/charts/chartData';
import LineChart from '@/components/charts/LineChart.vue';
import {
    formatMoney,
    formatMonth,
    formatMonthShort,
} from '@/composables/useFormat';
import { useTranslate } from '@/composables/useTranslate';
import { lineSeries } from '@/lib/debtHistory';
import type { HistoryPoint } from '@/lib/debtHistory';
import { formatMoneyCompact } from '@/lib/mortgage';

/** What was owed after each month, and by the forecast from here on. */
const props = defineProps<{
    points: HistoryPoint[];
    marks: ChartMark[];
    currency: string;
    /** Whether it is all debts, where a point between two older balances counts as a figure. */
    isAll: boolean;
}>();

const { t } = useTranslate();
const page = usePage();

const series = computed(() => lineSeries(t, props.points, props.isAll));
const labels = computed(() => props.points.map(({ month }) => month));

const label = computed(() =>
    t('What is owed after each month, from :from to :to.', {
        from: formatMonth(labels.value[0] ?? ''),
        to: formatMonth(labels.value.at(-1) ?? ''),
    }),
);

const write = (minor: number): string =>
    formatMoney({ minor, currency: props.currency });
const writeAxis = (minor: number): string =>
    formatMoneyCompact({ minor, currency: props.currency }, page.props.locale);
</script>

<template>
    <div class="space-y-2" data-testid="history-line">
        <h3 class="text-sm font-medium">{{ t('Owed after each month') }}</h3>
        <LineChart
            :series="series"
            :labels="labels"
            :marks="marks"
            :label="label"
            :format-value="write"
            :format-axis="writeAxis"
            :format-x="formatMonthShort"
            :x-heading="t('Month')"
        />
    </div>
</template>
