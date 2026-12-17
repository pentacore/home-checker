<script setup lang="ts">
import { useHttp, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import ApiActionAlert from '@/components/ApiActionAlert.vue';
import LineChart from '@/components/charts/LineChart.vue';
import { Button } from '@/components/ui/button';
import { useApiAction } from '@/composables/useApiAction';
import { formatMoney, formatMonth } from '@/composables/useFormat';
import { useTranslate } from '@/composables/useTranslate';
import { formatMoneyCompact } from '@/lib/mortgage';
import type { MortgagePageProps } from '@/lib/mortgage';
import { show } from '@/routes/mortgage-projection';
import type { WrappedResource } from '@/typefinder/helpers';
import type { MortgageProjectionResource } from '@/typefinder/resources';

/**
 * The baseline by year: the balance and the interest and amortisation of each year as two charts and a table, with
 * when the loan is paid off and what it costs in interest. The months are not part of the page: they are asked of the
 * API when the person wants them, a window at a time.
 */
const props = defineProps<{
    projection: NonNullable<MortgagePageProps['projection']>;
}>();

const { t } = useTranslate();
const { message, run } = useApiAction();
const page = usePage();
const form = useHttp({});

const months = ref<MortgageProjectionResource['months']>([]);
const nextFrom = ref<string | null>(null);
const shown = ref(false);

const locale = computed(() => String(page.props.locale));
const currency = computed(() => props.projection.currency);
const writeAxis = (minor: number): string =>
    formatMoneyCompact({ minor, currency: currency.value }, locale.value);
const writeExact = (minor: number): string =>
    formatMoney({ minor, currency: currency.value });

const balance = computed(() => [
    {
        name: t('Balance at the end of the year'),
        points: props.projection.years.map((year) => ({
            x: String(year.year),
            y: year.balance_end.minor,
        })),
    },
]);

const flows = computed(() => {
    const series = [
        {
            name: t('Interest'),
            color: 'chart-1',
            points: props.projection.years.map((year) => ({
                x: String(year.year),
                y: year.interest.minor,
            })),
        },
        {
            name: t('Amortisation'),
            color: 'chart-2',
            points: props.projection.years.map((year) => ({
                x: String(year.year),
                y: year.amortisation.minor,
            })),
        },
    ];

    // The lump sums are a line of their own, and only when the baseline has any, so no figure is mixed with another.
    if (props.projection.years.some((year) => year.lump_sum.minor > 0)) {
        series.push({
            name: t('Lump sums'),
            color: 'chart-3',
            points: props.projection.years.map((year) => ({
                x: String(year.year),
                y: year.lump_sum.minor,
            })),
        });
    }

    return series;
});

/** What a month paid in all: interest, amortisation and a lump sum, whole minor units added. */
const paidIn = (month: MortgageProjectionResource['months'][number]): string =>
    formatMoney({
        minor:
            month.interest.minor +
            month.amortisation.minor +
            month.lump_sum.minor,
        currency: currency.value,
    });

function load(from: string | null): void {
    void run(async () => {
        const body = (await form.submit(
            show(from === null ? undefined : { query: { from } }),
        )) as WrappedResource<MortgageProjectionResource> | undefined;

        if (body !== undefined) {
            months.value =
                from === null
                    ? body.data.months
                    : [...months.value, ...body.data.months];
            nextFrom.value = body.data.next_from;
            shown.value = true;
        }

        return body;
    });
}
</script>

<template>
    <section
        class="space-y-5 rounded-xl border p-4"
        data-testid="projection-panel"
    >
        <header class="space-y-1">
            <h2 class="text-base font-medium">
                {{ t('The baseline, year by year') }}
            </h2>
            <p class="max-w-prose text-sm text-muted-foreground">
                {{
                    t(
                        'Calculated from the loan parts and the baseline what-ifs, and from the bank figures for the months that have them. Nothing about the future is stored.',
                    )
                }}
            </p>
        </header>

        <p
            v-if="projection.years.length === 0"
            class="text-sm text-muted-foreground"
            data-testid="no-projection"
        >
            {{
                t(
                    'Add a loan part with a rate to see the mortgage over the years.',
                )
            }}
        </p>

        <template v-else>
            <dl class="grid grid-cols-1 gap-x-6 gap-y-3 text-sm sm:grid-cols-2">
                <div>
                    <dt class="text-muted-foreground">{{ t('Paid off') }}</dt>
                    <dd class="text-lg font-medium" data-testid="payoff">
                        {{
                            projection.payoff_month
                                ? formatMonth(projection.payoff_month)
                                : t('Not within 100 years')
                        }}
                    </dd>
                </div>
                <div>
                    <dt class="text-muted-foreground">
                        {{ t('Interest in total') }}
                    </dt>
                    <dd
                        class="text-lg font-medium tabular-nums"
                        data-testid="total-interest"
                    >
                        {{ formatMoney(projection.total_interest) }}
                    </dd>
                </div>
            </dl>

            <div class="grid gap-6 lg:grid-cols-2">
                <div class="min-w-0 space-y-2">
                    <h3 class="text-sm font-medium">{{ t('Balance') }}</h3>
                    <LineChart
                        :series="balance"
                        :label="
                            t(
                                'The balance of the mortgage at the end of each year',
                            )
                        "
                        :x-heading="t('Year')"
                        :format-value="writeExact"
                        :format-axis="writeAxis"
                    />
                </div>
                <div class="min-w-0 space-y-2">
                    <h3 class="text-sm font-medium">
                        {{
                            t('Interest, amortisation and lump sums each year')
                        }}
                    </h3>
                    <LineChart
                        :series="flows"
                        :label="
                            t(
                                'The interest, the amortisation and the lump sums of the mortgage in each year',
                            )
                        "
                        :x-heading="t('Year')"
                        :format-value="writeExact"
                        :format-axis="writeAxis"
                    />
                </div>
            </div>

            <div
                class="max-h-96 overflow-auto rounded-lg border"
                tabindex="0"
                :aria-label="t('The baseline, year by year')"
                data-testid="years-table"
            >
                <table class="w-full min-w-[48rem] text-sm">
                    <thead class="sticky top-0 bg-background text-left">
                        <tr>
                            <th class="px-3 py-2 font-medium">
                                {{ t('Year') }}
                            </th>
                            <th class="px-3 py-2 text-right font-medium">
                                {{ t('Balance at the start') }}
                            </th>
                            <th class="px-3 py-2 text-right font-medium">
                                {{ t('Interest') }}
                            </th>
                            <th class="px-3 py-2 text-right font-medium">
                                {{ t('Amortisation') }}
                            </th>
                            <th class="px-3 py-2 text-right font-medium">
                                {{ t('Lump sums') }}
                            </th>
                            <th class="px-3 py-2 text-right font-medium">
                                {{ t('Paid in total') }}
                            </th>
                            <th class="px-3 py-2 text-right font-medium">
                                {{ t('Balance at the end') }}
                            </th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr
                            v-for="year in projection.years"
                            :key="year.year"
                            class="border-t"
                            :data-year="year.year"
                        >
                            <th
                                scope="row"
                                class="px-3 py-1.5 text-left font-normal"
                            >
                                {{ year.year }}
                            </th>
                            <td
                                class="px-3 py-1.5 text-right whitespace-nowrap tabular-nums"
                                data-field="balance_start"
                            >
                                {{ formatMoney(year.balance_start) }}
                            </td>
                            <td
                                class="px-3 py-1.5 text-right whitespace-nowrap tabular-nums"
                            >
                                {{ formatMoney(year.interest) }}
                            </td>
                            <td
                                class="px-3 py-1.5 text-right whitespace-nowrap tabular-nums"
                            >
                                {{ formatMoney(year.amortisation) }}
                            </td>
                            <td
                                class="px-3 py-1.5 text-right whitespace-nowrap tabular-nums"
                                data-field="lump_sum"
                            >
                                {{ formatMoney(year.lump_sum) }}
                            </td>
                            <td
                                class="px-3 py-1.5 text-right whitespace-nowrap tabular-nums"
                                data-field="paid"
                            >
                                {{ formatMoney(year.paid) }}
                            </td>
                            <td
                                class="px-3 py-1.5 text-right whitespace-nowrap tabular-nums"
                            >
                                {{ formatMoney(year.balance_end) }}
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <p
                class="max-w-prose text-sm text-muted-foreground"
                data-testid="years-reconcile"
            >
                {{
                    t(
                        "Each year adds up: the balance at the start, less the amortisation and the lump sums, is the balance at the end. Paid in total is the interest, the amortisation and the lump sums. A loan part that opens during a year is part of that year's starting balance.",
                    )
                }}
            </p>

            <div class="space-y-3">
                <ApiActionAlert :message="message" />
                <Button
                    v-if="!shown"
                    type="button"
                    size="sm"
                    variant="outline"
                    :disabled="form.processing"
                    data-testid="show-months"
                    @click="load(null)"
                >
                    {{ t('Show the months') }}
                </Button>

                <div
                    v-if="shown"
                    class="max-h-96 overflow-auto rounded-lg border"
                    tabindex="0"
                    :aria-label="t('Month by month')"
                    data-testid="months-table"
                >
                    <table class="w-full min-w-[42rem] text-sm">
                        <thead class="sticky top-0 bg-background text-left">
                            <tr>
                                <th class="px-3 py-2 font-medium">
                                    {{ t('Month') }}
                                </th>
                                <th class="px-3 py-2 text-right font-medium">
                                    {{ t('Interest') }}
                                </th>
                                <th class="px-3 py-2 text-right font-medium">
                                    {{ t('Amortisation') }}
                                </th>
                                <th class="px-3 py-2 text-right font-medium">
                                    {{ t('Lump sum') }}
                                </th>
                                <th class="px-3 py-2 text-right font-medium">
                                    {{ t('Paid in total') }}
                                </th>
                                <th class="px-3 py-2 text-right font-medium">
                                    {{ t('Balance at the end') }}
                                </th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr
                                v-for="month in months"
                                :key="month.month"
                                class="border-t"
                                :data-month="month.month"
                            >
                                <th
                                    scope="row"
                                    class="px-3 py-1.5 text-left font-normal whitespace-nowrap"
                                >
                                    {{ formatMonth(month.month) }}
                                </th>
                                <td
                                    class="px-3 py-1.5 text-right whitespace-nowrap tabular-nums"
                                >
                                    {{ formatMoney(month.interest) }}
                                </td>
                                <td
                                    class="px-3 py-1.5 text-right whitespace-nowrap tabular-nums"
                                >
                                    {{ formatMoney(month.amortisation) }}
                                </td>
                                <td
                                    class="px-3 py-1.5 text-right whitespace-nowrap tabular-nums"
                                >
                                    {{ formatMoney(month.lump_sum) }}
                                </td>
                                <td
                                    class="px-3 py-1.5 text-right whitespace-nowrap tabular-nums"
                                    data-field="paid"
                                >
                                    {{ paidIn(month) }}
                                </td>
                                <td
                                    class="px-3 py-1.5 text-right whitespace-nowrap tabular-nums"
                                >
                                    {{ formatMoney(month.balance) }}
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                <Button
                    v-if="shown && nextFrom"
                    type="button"
                    size="sm"
                    variant="outline"
                    :disabled="form.processing"
                    data-testid="more-months"
                    @click="load(nextFrom)"
                >
                    {{ t('Show later months') }}
                </Button>
            </div>
        </template>
    </section>
</template>
