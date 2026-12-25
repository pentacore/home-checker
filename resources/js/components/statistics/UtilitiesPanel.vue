<script setup lang="ts">
import LineChart from '@/components/charts/LineChart.vue';
import StatisticsEmpty from '@/components/statistics/StatisticsEmpty.vue';
import { Badge } from '@/components/ui/badge';
import {
    formatDecimal,
    formatMoney,
    formatMonth,
} from '@/composables/useFormat';
import { useTranslate } from '@/composables/useTranslate';
import { formatMoneyCompact } from '@/lib/mortgage';
import { formatMonthShort, utilityMonths } from '@/lib/statistics';
import type { UtilitiesResource } from '@/typefinder/resources';

/**
 * Each utility over the range: what its readings said and what its closed months counted, with the average. A reading
 * is in the utility's own currency and a closed amount in the household's, so the two are only drawn together when
 * the currency is the same. What was used is shown in its own month, which for a utility paid the month after is the one
 * before the month its amounts are in.
 */
const props = defineProps<{
    utilities: UtilitiesResource;
    baseCurrency: string;
    locale: string;
}>();

const { t } = useTranslate();

type Item = UtilitiesResource['items'][number];

const amountOf = (item: Item, month: string) =>
    item.amounts.find((point) => point.month === month)?.amount;
const readingOf = (item: Item, month: string) =>
    item.readings.find((reading) => reading.month === month);

const paidMonthAfter = (item: Item): boolean =>
    item.readings.some((reading) => reading.used_month !== reading.month);

const quantityLabel = (item: Item): string =>
    item.kind === 'electricity' ? t('kWh') : t('Quantity');

/** What was used in a month: the kilowatt hours, or the quantity in the utility's unit. */
const usedOf = (item: Item, month: string): string => {
    const reading = item.readings.find(
        (candidate) => candidate.used_month === month,
    );
    const value =
        reading?.inputs[item.kind === 'electricity' ? 'kwh' : 'quantity'];

    if (typeof value !== 'string') {
        return '–';
    }

    return `${formatDecimal(value, props.locale)} ${item.kind === 'electricity' ? t('kWh') : (item.unit ?? '')}`.trim();
};

/** The chart is in the household's currency: the closed amounts are, and the readings only join when theirs is the same. */
const axis = (minor: number): string =>
    formatMoneyCompact({ minor, currency: props.baseCurrency }, props.locale);
const exact = (minor: number): string =>
    formatMoney({ minor, currency: props.baseCurrency });

const seriesOf = (item: Item) => {
    const lines = [
        {
            name: t('Closed amount'),
            points: item.amounts.map((point) => ({
                x: point.month,
                y: point.amount.minor,
            })),
        },
    ];

    if (item.currency === props.baseCurrency) {
        lines.push({
            name: t('Reading total'),
            points: item.readings.map((reading) => ({
                x: reading.month,
                y: reading.total.minor,
            })),
        });
    }

    return lines;
};
</script>

<template>
    <StatisticsEmpty v-if="utilities.months.length === 0" reason="range" />

    <div v-else class="space-y-8" data-testid="utilities-panel">
        <p class="max-w-prose text-sm text-muted-foreground">
            {{
                t(
                    'A reading counts once its month is closed; the amount is what that month counted for the utility. The averages are over the months that have a value.',
                )
            }}
        </p>

        <section
            v-for="item in utilities.items"
            :key="item.item_id"
            class="space-y-4 rounded-xl border p-4"
            :aria-labelledby="`utility-${item.item_id}`"
            :data-utility="item.name"
        >
            <header class="flex flex-wrap items-center gap-2">
                <h2
                    :id="`utility-${item.item_id}`"
                    class="text-base font-medium break-words"
                >
                    {{ item.name }}
                </h2>
                <Badge variant="outline">{{ item.group }}</Badge>
                <Badge variant="secondary">
                    {{
                        item.kind === 'electricity'
                            ? t('Electricity')
                            : t('Metered')
                    }}
                </Badge>
            </header>

            <dl class="grid grid-cols-1 gap-x-6 gap-y-3 text-sm sm:grid-cols-2">
                <div>
                    <dt class="text-muted-foreground">
                        {{ t('Average closed amount') }}
                    </dt>
                    <dd
                        class="text-lg font-medium tabular-nums"
                        data-testid="average-amount"
                    >
                        {{
                            item.average_amount
                                ? formatMoney(item.average_amount)
                                : '–'
                        }}
                    </dd>
                </div>
                <div>
                    <dt class="text-muted-foreground">
                        {{ t('Average reading total') }}
                    </dt>
                    <dd
                        class="text-lg font-medium tabular-nums"
                        data-testid="average-reading"
                    >
                        {{
                            item.average_reading_total
                                ? formatMoney(item.average_reading_total)
                                : '–'
                        }}
                    </dd>
                </div>
            </dl>

            <LineChart
                :series="seriesOf(item)"
                :label="
                    t('The closed amounts and readings of :name', {
                        name: item.name,
                    })
                "
                :format-value="exact"
                :format-axis="axis"
                :format-x="(label) => formatMonthShort(label, locale)"
                :x-heading="t('Month')"
            />

            <p
                v-if="paidMonthAfter(item)"
                class="max-w-prose text-sm text-muted-foreground"
                data-testid="utility-paid-after"
            >
                {{
                    t(
                        'The usage is shown in the month it was used and the amounts in the month they are paid: what was used in November is part of the amount for December.',
                    )
                }}
            </p>

            <div
                class="overflow-x-auto rounded-lg border"
                tabindex="0"
                :aria-label="item.name"
                :data-testid="`utility-table-${item.item_id}`"
            >
                <table class="sticky-first-column w-full min-w-[32rem] text-sm">
                    <thead class="bg-muted/50 text-left text-muted-foreground">
                        <tr>
                            <th scope="col" class="px-3 py-2 font-medium">
                                {{ t('Month') }}
                            </th>
                            <th
                                scope="col"
                                class="px-3 py-2 text-right font-medium"
                            >
                                {{
                                    paidMonthAfter(item)
                                        ? t(':quantity (used)', {
                                              quantity: quantityLabel(item),
                                          })
                                        : quantityLabel(item)
                                }}
                            </th>
                            <th
                                scope="col"
                                class="px-3 py-2 text-right font-medium"
                            >
                                {{
                                    paidMonthAfter(item)
                                        ? t('Reading total (paid)')
                                        : t('Reading total')
                                }}
                            </th>
                            <th
                                scope="col"
                                class="px-3 py-2 text-right font-medium"
                            >
                                {{
                                    paidMonthAfter(item)
                                        ? t('Closed amount (paid)')
                                        : t('Closed amount')
                                }}
                            </th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr
                            v-for="month in utilityMonths(item)"
                            :key="month"
                            class="border-t"
                            :data-month="month"
                        >
                            <th
                                scope="row"
                                class="px-3 py-2 text-left font-medium whitespace-nowrap"
                            >
                                {{ formatMonth(month) }}
                            </th>
                            <td
                                class="px-3 py-2 text-right whitespace-nowrap tabular-nums"
                            >
                                {{ usedOf(item, month) }}
                            </td>
                            <td
                                class="px-3 py-2 text-right whitespace-nowrap tabular-nums"
                            >
                                {{
                                    readingOf(item, month)
                                        ? formatMoney(
                                              readingOf(item, month)!.total,
                                          )
                                        : '–'
                                }}
                            </td>
                            <td
                                class="px-3 py-2 text-right whitespace-nowrap tabular-nums"
                            >
                                {{
                                    amountOf(item, month)
                                        ? formatMoney(amountOf(item, month)!)
                                        : '–'
                                }}
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </section>
    </div>
</template>
