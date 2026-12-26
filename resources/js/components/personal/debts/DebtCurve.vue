<script setup lang="ts">
import { usePage } from '@inertiajs/vue3';
import { computed } from 'vue';
import LineChart from '@/components/charts/LineChart.vue';
import {
    formatMoney,
    formatMonth,
    formatMonthShort,
} from '@/composables/useFormat';
import { useTranslate } from '@/composables/useTranslate';
import { curve, outcomeOf, owedAtStart } from '@/lib/debts';
import type { Debt, DebtTrial } from '@/lib/debts';
import { formatMoneyCompact } from '@/lib/mortgage';

/**
 * What is left month by month as the debt is paid now, and beside it with the payment that is tried. The colour stays with
 * the way of paying, whether there is one line or two. All figures are the server's, and all of them are in the table too.
 */
const props = defineProps<{ debt: Debt; trial: DebtTrial | null }>();

const { t } = useTranslate();
const page = usePage();

const drawn = computed(() => {
    const { debt, trial } = props;
    const from = debt.counted_from;
    const nowMonths =
        trial?.now.months ??
        debt.months.filter(({ month }) => from !== null && month >= from);

    return curve(
        [
            {
                name: t('As it is paid now'),
                color: 'chart-1',
                open: debt.forecast.outcome !== 'paid_off',
                months: nowMonths,
            },
            ...(trial === null
                ? []
                : [
                      {
                          name: t('As tried'),
                          color: 'chart-2',
                          open: trial.tried.outcome !== 'paid_off',
                          months: trial.tried.months ?? [],
                      },
                  ]),
        ],
        owedAtStart(debt),
    );
});

const label = computed(() => {
    const now = t('What is left of the debt month by month: :outcome.', {
        outcome: outcomeOf(t, props.debt.forecast, props.debt.in_use).text,
    });

    return props.trial === null
        ? now
        : `${now} ${t('As tried: :outcome.', {
              outcome: outcomeOf(
                  t,
                  props.trial.tried,
                  props.trial.tried.in_use ?? false,
              ).text,
          })}`;
});

const write = (minor: number): string =>
    formatMoney({ minor, currency: props.debt.currency });
const writeAxis = (minor: number): string =>
    formatMoneyCompact(
        { minor, currency: props.debt.currency },
        page.props.locale,
    );
</script>

<template>
    <section
        v-if="drawn.lines.length > 0"
        class="space-y-3"
        data-testid="debt-curve"
    >
        <h2 class="text-base font-medium">
            {{ t('Left after each month') }}
        </h2>
        <LineChart
            :series="drawn.lines"
            :label="label"
            :format-value="write"
            :format-axis="writeAxis"
            :format-x="formatMonthShort"
            :x-heading="t('Month')"
        />
        <p v-if="drawn.openTo" class="text-sm text-muted-foreground">
            {{
                t(
                    'A debt that is never fully paid is shown to :month, and goes on after it.',
                    { month: formatMonth(drawn.openTo) },
                )
            }}
        </p>
        <p v-if="drawn.longTo" class="text-sm text-muted-foreground">
            {{
                t(
                    'A debt that takes very long to pay off is shown to :month, and goes on after it.',
                    { month: formatMonth(drawn.longTo) },
                )
            }}
        </p>
    </section>
</template>
