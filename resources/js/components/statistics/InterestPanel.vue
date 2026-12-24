<script setup lang="ts">
import { computed } from 'vue';
import StackedBarChart from '@/components/charts/StackedBarChart.vue';
import StatisticsEmpty from '@/components/statistics/StatisticsEmpty.vue';
import { Badge } from '@/components/ui/badge';
import { formatMoney, formatMonth } from '@/composables/useFormat';
import { useTranslate } from '@/composables/useTranslate';
import { formatMoneyCompact } from '@/lib/mortgage';
import { formatMonthShort } from '@/lib/statistics';
import type { InterestResource } from '@/typefinder/resources';

/**
 * The mortgage's interest and amortisation month by month, past and future: a month is the bank's figures when every
 * loan part reported them and the baseline projection otherwise. The two are told apart by a lighter bar, a line in the
 * legend and a word in the table, never by colour alone. A month where only some parts have bank figures is lighter too (its
 * figure is not final), so the legend says "projected or partly projected" and the table tells the two apart. The amortisation is the instalment: a lump sum is not in it.
 */
const props = defineProps<{
    interest: InterestResource;
    locale: string;
}>();

const { t } = useTranslate();

type Month = InterestResource['months'][number];

/** Where a month's figures come from: every part's from the bank, some parts', or none. */
const basisOf = (month: Month): 'actual' | 'partly' | 'projected' =>
    month.actual
        ? 'actual'
        : month.parts.some((part) => part.actual)
          ? 'partly'
          : 'projected';

const basisLabel = (basis: 'actual' | 'partly' | 'projected'): string =>
    ({
        actual: t('Bank figures'),
        partly: t('Partly bank figures'),
        projected: t('Projected'),
    })[basis];

const currency = computed(() => props.interest.currency);
const exact = (minor: number): string =>
    formatMoney({ minor, currency: currency.value });
const axis = (minor: number): string =>
    formatMoneyCompact({ minor, currency: currency.value }, props.locale);

const series = computed(() => [
    {
        name: t('Interest'),
        color: 'chart-1',
        points: props.interest.months.map((month) => ({
            x: month.month,
            y: month.interest.minor,
            faded: !month.actual,
        })),
    },
    {
        name: t('Amortisation'),
        color: 'chart-2',
        points: props.interest.months.map((month) => ({
            x: month.month,
            y: month.amortisation.minor,
            faded: !month.actual,
        })),
    },
]);

const partName = (id: number): string =>
    props.interest.parts.find((part) => part.id === id)?.name ?? '';
</script>

<template>
    <StatisticsEmpty v-if="interest.parts.length === 0" reason="mortgage" />
    <StatisticsEmpty
        v-else-if="interest.months.length === 0"
        reason="mortgage-range"
    />

    <div v-else class="space-y-8" data-testid="interest-panel">
        <p
            class="max-w-prose text-sm text-muted-foreground"
            data-testid="lump-sum-note"
        >
            {{
                t(
                    'Amortisation here is the instalment each month. A lump sum paid off in a what-if is not included. Months the bank has reported are its figures; every other month is the baseline projection, and nothing about the future is stored.',
                )
            }}
        </p>

        <dl
            class="grid grid-cols-2 gap-x-6 gap-y-3 text-sm sm:grid-cols-4"
            data-testid="interest-summary"
        >
            <div>
                <dt class="text-muted-foreground">{{ t('Interest') }}</dt>
                <dd class="text-lg font-medium tabular-nums">
                    {{ formatMoney(interest.totals.interest) }}
                </dd>
            </div>
            <div>
                <dt class="text-muted-foreground">{{ t('Amortisation') }}</dt>
                <dd class="text-lg font-medium tabular-nums">
                    {{ formatMoney(interest.totals.amortisation) }}
                </dd>
            </div>
            <div>
                <dt class="text-muted-foreground">{{ t('Payment') }}</dt>
                <dd class="text-lg font-medium tabular-nums">
                    {{ formatMoney(interest.totals.payment) }}
                </dd>
            </div>
            <div>
                <dt class="text-muted-foreground">{{ t('Bank figures') }}</dt>
                <dd class="text-lg font-medium" data-testid="actual-months">
                    {{
                        t(':actual of :count months', {
                            actual: interest.totals.actual_months.length,
                            count: interest.totals.months.length,
                        })
                    }}
                </dd>
            </div>
        </dl>

        <section class="space-y-3" aria-labelledby="interest-chart">
            <h2 id="interest-chart" class="text-base font-medium">
                {{ t('Interest and amortisation by month') }}
            </h2>
            <StackedBarChart
                :series="series"
                :label="
                    t(
                        'The mortgage interest and amortisation of each month, :from to :to',
                        {
                            from: formatMonth(interest.from),
                            to: formatMonth(interest.to),
                        },
                    )
                "
                :format-value="exact"
                :format-axis="axis"
                :format-x="(label) => formatMonthShort(label, locale)"
                :x-heading="t('Month')"
                :total-label="t('Payment')"
                :faded-label="t('Projected or partly projected')"
            />
        </section>

        <section class="space-y-3" aria-labelledby="interest-table">
            <h2 id="interest-table" class="text-base font-medium">
                {{ t('Month by month') }}
            </h2>
            <div
                class="overflow-x-auto rounded-lg border"
                tabindex="0"
                :aria-label="t('Month by month')"
                data-testid="interest-table"
            >
                <table class="sticky-first-column w-full min-w-[40rem] text-sm">
                    <thead class="bg-muted/50 text-left text-muted-foreground">
                        <tr>
                            <th scope="col" class="px-3 py-2 font-medium">
                                {{ t('Month') }}
                            </th>
                            <th
                                scope="col"
                                class="px-3 py-2 text-right font-medium"
                            >
                                {{ t('Interest') }}
                            </th>
                            <th
                                scope="col"
                                class="px-3 py-2 text-right font-medium"
                            >
                                {{ t('Amortisation') }}
                            </th>
                            <th
                                scope="col"
                                class="px-3 py-2 text-right font-medium"
                            >
                                {{ t('Payment') }}
                            </th>
                            <th scope="col" class="px-3 py-2 font-medium">
                                {{ t('Basis') }}
                            </th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr
                            v-for="month in interest.months"
                            :key="month.month"
                            class="border-t"
                            :data-month="month.month"
                            :data-basis="basisOf(month)"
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
                                {{ formatMoney(month.interest) }}
                            </td>
                            <td
                                class="px-3 py-2 text-right whitespace-nowrap tabular-nums"
                            >
                                {{ formatMoney(month.amortisation) }}
                            </td>
                            <td
                                class="px-3 py-2 text-right whitespace-nowrap tabular-nums"
                            >
                                {{ formatMoney(month.payment) }}
                            </td>
                            <td class="px-3 py-2">
                                <Badge
                                    :variant="
                                        month.actual ? 'default' : 'outline'
                                    "
                                    data-testid="basis"
                                >
                                    {{ basisLabel(basisOf(month)) }}
                                </Badge>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <details
                class="rounded-lg border text-sm"
                data-testid="interest-parts"
            >
                <summary class="cursor-pointer px-3 py-2 font-medium">
                    {{ t('By loan part') }}
                </summary>
                <div
                    class="max-h-96 overflow-auto border-t"
                    tabindex="0"
                    :aria-label="t('By loan part')"
                >
                    <table
                        class="sticky-first-column w-full min-w-[40rem] text-sm"
                    >
                        <!-- Opaque, since the rows pass beneath: the tint of the other heads, mixed with the page. -->
                        <thead
                            class="sticky top-0 z-10 bg-[color-mix(in_oklab,var(--muted)_50%,var(--background))] text-left text-muted-foreground"
                        >
                            <tr>
                                <th scope="col" class="px-3 py-2 font-medium">
                                    {{ t('Month') }}
                                </th>
                                <th scope="col" class="px-3 py-2 font-medium">
                                    {{ t('Loan part') }}
                                </th>
                                <th
                                    scope="col"
                                    class="px-3 py-2 text-right font-medium"
                                >
                                    {{ t('Interest') }}
                                </th>
                                <th
                                    scope="col"
                                    class="px-3 py-2 text-right font-medium"
                                >
                                    {{ t('Amortisation') }}
                                </th>
                                <th scope="col" class="px-3 py-2 font-medium">
                                    {{ t('Basis') }}
                                </th>
                            </tr>
                        </thead>
                        <tbody>
                            <template
                                v-for="month in interest.months"
                                :key="month.month"
                            >
                                <tr
                                    v-for="part in month.parts"
                                    :key="part.part_id"
                                    class="border-t"
                                >
                                    <th
                                        scope="row"
                                        class="px-3 py-1.5 text-left font-normal whitespace-nowrap"
                                    >
                                        {{ formatMonth(month.month) }}
                                    </th>
                                    <td class="px-3 py-1.5 break-words">
                                        {{ partName(part.part_id) }}
                                    </td>
                                    <td
                                        class="px-3 py-1.5 text-right whitespace-nowrap tabular-nums"
                                    >
                                        {{ formatMoney(part.interest) }}
                                    </td>
                                    <td
                                        class="px-3 py-1.5 text-right whitespace-nowrap tabular-nums"
                                    >
                                        {{ formatMoney(part.amortisation) }}
                                    </td>
                                    <td class="px-3 py-1.5">
                                        {{
                                            part.actual
                                                ? t('Bank figures')
                                                : t('Projected')
                                        }}
                                    </td>
                                </tr>
                            </template>
                        </tbody>
                    </table>
                </div>
            </details>
        </section>
    </div>
</template>
