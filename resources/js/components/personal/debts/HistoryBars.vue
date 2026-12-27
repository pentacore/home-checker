<script setup lang="ts">
import { usePage } from '@inertiajs/vue3';
import { computed } from 'vue';
import StackedBarChart from '@/components/charts/StackedBarChart.vue';
import { formatMoney, formatMonthShort } from '@/composables/useFormat';
import { useTranslate } from '@/composables/useTranslate';
import { barSeries } from '@/lib/debtHistory';
import type { HistoryMonth } from '@/lib/debtHistory';
import { formatMoneyCompact } from '@/lib/mortgage';

/** What made the debts larger month by month, above the line, and what was paid, below it. */
const props = defineProps<{
    months: HistoryMonth[];
    /** The last month to have a place, also when nothing is listed for it. */
    until: string;
    currency: string;
}>();

const { t } = useTranslate();
const page = usePage();

const series = computed(() => barSeries(t, props.months, props.until));

const write = (minor: number): string =>
    formatMoney({ minor, currency: props.currency });
const writeAxis = (minor: number): string =>
    formatMoneyCompact({ minor, currency: props.currency }, page.props.locale);
</script>

<template>
    <div class="space-y-2" data-testid="history-bars">
        <h3 class="text-sm font-medium">
            {{ t('Paid and new each month') }}
        </h3>
        <StackedBarChart
            :series="series"
            :label="
                t(
                    'What was paid each month below the line, and new debt and interest above it.',
                )
            "
            :format-value="write"
            :format-axis="writeAxis"
            :format-x="formatMonthShort"
            :x-heading="t('Month')"
            :faded-label="t('by plan or expected')"
            :height="220"
        />
    </div>
</template>
