<script setup lang="ts">
import { usePage } from '@inertiajs/vue3';
import { computed } from 'vue';
import StackedBarChart from '@/components/charts/StackedBarChart.vue';
import { formatMoney, formatMonthShort } from '@/composables/useFormat';
import { useTranslate } from '@/composables/useTranslate';
import { missingText, monthSeries } from '@/lib/expenses';
import type { Category, MonthOverview } from '@/lib/expenses';
import { formatMoneyCompact } from '@/lib/mortgage';
import type { Missing } from '@/typefinder/enums';

/**
 * Twelve months beside each other: what they came to, or what is chosen in its colour and the rest in grey. A month without a
 * total has none here either, and under the chart it says which those are and why.
 */
const props = defineProps<{
    months: MonthOverview[];
    chosen: string | null;
    categories: Category[];
    currency: string;
    currentMonth: string;
}>();

const { t } = useTranslate();
const page = usePage();

const series = computed(() =>
    monthSeries(
        t,
        props.months,
        props.chosen,
        props.categories,
        props.currentMonth,
    ),
);
const hasPoints = computed(() =>
    series.value.some(({ points }) => points.length > 0),
);
const withoutTotal = computed(() =>
    props.months.filter(({ total }) => total === null),
);

const REASONS: Missing[] = ['before_start', 'household', 'rate', 'debt'];

/** Each reason with the months it is about. */
const reasons = computed(() =>
    REASONS.map((reason) => ({
        reason,
        months: withoutTotal.value.filter(({ missing }) =>
            missing.includes(reason),
        ),
    }))
        .filter(({ months }) => months.length > 0)
        .map(({ reason, months }) => ({
            reason,
            text: `${monthsText(months)}: ${missingText(t, reason)}`,
        })),
);

function monthsText(months: MonthOverview[]): string {
    const first = months[0]?.month ?? '';
    const last = months.at(-1)?.month ?? '';
    const inARow =
        months.length > 2 &&
        props.months.findIndex(({ month }) => month === last) -
            props.months.findIndex(({ month }) => month === first) ===
            months.length - 1;

    return inARow
        ? `${formatMonthShort(first)} – ${formatMonthShort(last)}`
        : months.map(({ month }) => formatMonthShort(month)).join(', ');
}

const write = (minor: number): string =>
    formatMoney({ minor, currency: props.currency });

const writeAxis = (minor: number): string =>
    formatMoneyCompact({ minor, currency: props.currency }, page.props.locale);

const label = computed(() =>
    props.chosen === null
        ? t('Month by month: the total of each month')
        : t('Month by month: :name and everything else', {
              name: series.value[0]?.name ?? '',
          }),
);
</script>

<template>
    <div class="space-y-3" data-testid="month-columns">
        <StackedBarChart
            v-if="hasPoints"
            :series="series"
            :labels="months.map(({ month }) => month)"
            :unknown-totals="withoutTotal.map(({ month }) => month)"
            :label="label"
            :format-value="write"
            :format-axis="writeAxis"
            :format-x="(key) => formatMonthShort(key)"
            :x-heading="t('Month')"
            :total-label="chosen === null ? undefined : t('Total')"
            :faded-label="t('not a whole month')"
            :height="220"
        />
        <p v-else class="text-sm text-muted-foreground">
            {{ t('No month has a total to show yet.') }}
        </p>
        <ul
            v-if="reasons.length > 0"
            class="space-y-1 text-xs break-words text-muted-foreground"
            data-testid="without-total"
        >
            <li>{{ t('Without a total:') }}</li>
            <li
                v-for="{ reason, text } in reasons"
                :key="reason"
                :data-reason="reason"
            >
                {{ text }}
            </li>
        </ul>
    </div>
</template>
