<script setup lang="ts">
import { Pencil } from '@lucide/vue';
import { computed } from 'vue';
import StackedBarChart from '@/components/charts/StackedBarChart.vue';
import StatisticsEmpty from '@/components/statistics/StatisticsEmpty.vue';
import { Badge } from '@/components/ui/badge';
import { formatMoney, formatMonth } from '@/composables/useFormat';
import type { MoneyAmount } from '@/composables/useFormat';
import { useTranslate } from '@/composables/useTranslate';
import { formatMoneyCompact } from '@/lib/mortgage';
import { plural } from '@/lib/plural';
import { formatMonthShort, groupSeries } from '@/lib/statistics';
import type { OverviewResource } from '@/typefinder/resources';

/**
 * The closed months of the range: what each group cost as stacked bars (with the month's total in the numbers under
 * them), who carried what with the months whose transfer was set by hand flagged, and everything added up over the range.
 * Every figure is the frozen amount of a closed month, so each total can be explained by its lines.
 */
const props = defineProps<{
    overview: OverviewResource;
    members: { id: number; name: string }[];
    locale: string;
}>();

const { t } = useTranslate();

const months = computed(() => props.overview.months);
const groups = computed(() => props.overview.totals.groups);
const currency = computed(() => props.overview.totals.total.currency);
const exact = (minor: number): string =>
    formatMoney({ minor, currency: currency.value });
const money = (amount: MoneyAmount): string => formatMoney(amount);
const axis = (minor: number): string =>
    formatMoneyCompact({ minor, currency: currency.value }, props.locale);

const nameOf = (id: number): string =>
    props.members.find((member) => member.id === id)?.name ?? '';

const series = computed(() => groupSeries(months.value, groups.value));
const overridden = computed(() =>
    months.value.filter((month) => month.transfer_overridden),
);

/** The month's name when the person in the role was not the household's today. */
const differs = (id: number | null, today: number | null): string =>
    id !== null && today !== null && id !== today ? nameOf(id) : '';
</script>

<template>
    <StatisticsEmpty v-if="months.length === 0" reason="range" />

    <div v-else class="space-y-8" data-testid="overview-panel">
        <section class="space-y-3" aria-labelledby="overview-groups">
            <h2 id="overview-groups" class="text-base font-medium">
                {{ t('What each group cost') }}
            </h2>
            <p class="max-w-prose text-sm text-muted-foreground">
                {{
                    t(
                        'Each bar is a closed month, split by the cost group its lines were in when the month closed. The full cost of a month, with what was paid from savings, is in the table.',
                    )
                }}
            </p>
            <StackedBarChart
                :series="series"
                :label="
                    t('The cost of each closed month by group, :from to :to', {
                        from: formatMonth(months[0]?.month ?? ''),
                        to: formatMonth(months[months.length - 1]?.month ?? ''),
                    })
                "
                :format-value="exact"
                :format-axis="axis"
                :format-x="(label) => formatMonthShort(label, locale)"
                :x-heading="t('Month')"
                :total-label="t('Total')"
                :other-label="t('Other groups')"
            />
        </section>

        <section class="space-y-3" aria-labelledby="overview-people">
            <h2 id="overview-people" class="text-base font-medium">
                {{ t('Who carried what') }}
            </h2>
            <p class="max-w-prose text-sm text-muted-foreground">
                {{
                    t(
                        'The payer pays what is left of the shared amount after the partner has transferred theirs: payer + partner = shared, in every month. A transfer that was set by hand instead of calculated is marked.',
                    )
                }}
            </p>
            <div
                class="overflow-x-auto rounded-lg border"
                tabindex="0"
                :aria-label="t('Who carried what')"
                data-testid="overview-table"
            >
                <table class="w-full min-w-[44rem] text-sm">
                    <thead class="bg-muted/50 text-left text-muted-foreground">
                        <tr>
                            <th scope="col" class="px-3 py-2 font-medium">
                                {{ t('Month') }}
                            </th>
                            <th
                                scope="col"
                                class="px-3 py-2 text-right font-medium"
                            >
                                {{ t('Total') }}
                            </th>
                            <th
                                scope="col"
                                class="px-3 py-2 text-right font-medium"
                            >
                                {{ t('From savings') }}
                            </th>
                            <th
                                scope="col"
                                class="px-3 py-2 text-right font-medium"
                            >
                                {{ t('Shared') }}
                            </th>
                            <th
                                scope="col"
                                class="px-3 py-2 text-right font-medium"
                            >
                                {{ t('The payer pays') }}
                            </th>
                            <th
                                scope="col"
                                class="px-3 py-2 text-right font-medium"
                            >
                                {{ t('The partner transfers') }}
                            </th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr
                            v-for="month in months"
                            :key="month.month"
                            class="border-t align-top"
                            :data-month="month.month"
                            :data-override="month.transfer_overridden"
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
                                {{ money(month.total) }}
                            </td>
                            <td
                                class="px-3 py-2 text-right whitespace-nowrap tabular-nums"
                            >
                                {{ money(month.from_savings) }}
                            </td>
                            <td
                                class="px-3 py-2 text-right whitespace-nowrap tabular-nums"
                            >
                                {{ money(month.shared) }}
                            </td>
                            <td
                                class="px-3 py-2 text-right whitespace-nowrap tabular-nums"
                            >
                                {{ money(month.payer_part) }}
                                <span
                                    v-if="
                                        differs(
                                            month.payer_id,
                                            overview.payer_id,
                                        )
                                    "
                                    class="block text-xs text-muted-foreground"
                                >
                                    {{
                                        differs(
                                            month.payer_id,
                                            overview.payer_id,
                                        )
                                    }}
                                </span>
                            </td>
                            <td
                                class="px-3 py-2 text-right whitespace-nowrap tabular-nums"
                            >
                                {{ money(month.partner_part) }}
                                <span
                                    v-if="
                                        differs(
                                            month.partner_id,
                                            overview.partner_id,
                                        )
                                    "
                                    class="block text-xs text-muted-foreground"
                                >
                                    {{
                                        differs(
                                            month.partner_id,
                                            overview.partner_id,
                                        )
                                    }}
                                </span>
                                <Badge
                                    v-if="month.transfer_overridden"
                                    variant="outline"
                                    class="mt-1"
                                    data-testid="override-flag"
                                >
                                    <Pencil />
                                    {{ t('Set by hand') }}
                                </Badge>
                            </td>
                        </tr>
                    </tbody>
                    <tfoot class="border-t-2 bg-muted/30 font-medium">
                        <tr data-testid="overview-totals">
                            <th scope="row" class="px-3 py-2 text-left">
                                {{
                                    plural(
                                        t,
                                        overview.totals.months.length,
                                        'The only month',
                                        'All :count months',
                                    )
                                }}
                            </th>
                            <td
                                class="px-3 py-2 text-right whitespace-nowrap tabular-nums"
                            >
                                {{ money(overview.totals.total) }}
                            </td>
                            <td
                                class="px-3 py-2 text-right whitespace-nowrap tabular-nums"
                            >
                                {{ money(overview.totals.from_savings) }}
                            </td>
                            <td
                                class="px-3 py-2 text-right whitespace-nowrap tabular-nums"
                            >
                                {{ money(overview.totals.shared) }}
                            </td>
                            <td
                                class="px-3 py-2 text-right whitespace-nowrap tabular-nums"
                            >
                                {{ money(overview.totals.payer_part) }}
                            </td>
                            <td
                                class="px-3 py-2 text-right whitespace-nowrap tabular-nums"
                            >
                                {{ money(overview.totals.partner_part) }}
                            </td>
                        </tr>
                    </tfoot>
                </table>
            </div>

            <ul
                v-if="overridden.length > 0"
                class="space-y-1 text-sm text-muted-foreground"
                data-testid="override-notes"
            >
                <li v-for="month in overridden" :key="month.month">
                    {{
                        t(
                            ':month: the transfer was set by hand to :set; the rules had calculated :calculated.',
                            {
                                month: formatMonth(month.month),
                                set: money(month.transfer),
                                calculated: money(month.transfer_calculated),
                            },
                        )
                    }}
                    <template v-if="month.transfer_override_reason">
                        {{
                            t('Reason: :reason', {
                                reason: month.transfer_override_reason,
                            })
                        }}
                    </template>
                </li>
            </ul>
        </section>

        <section class="space-y-3" aria-labelledby="overview-totals">
            <h2 id="overview-totals" class="text-base font-medium">
                {{ t('Totals by group') }}
            </h2>
            <div
                class="overflow-x-auto rounded-lg border"
                tabindex="0"
                :aria-label="t('Totals by group')"
                data-testid="group-totals"
            >
                <table class="w-full min-w-[20rem] text-sm">
                    <thead class="bg-muted/50 text-left text-muted-foreground">
                        <tr>
                            <th scope="col" class="px-3 py-2 font-medium">
                                {{ t('Group') }}
                            </th>
                            <th
                                scope="col"
                                class="px-3 py-2 text-right font-medium"
                            >
                                {{ t('Total') }}
                            </th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr
                            v-for="group in groups"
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
                                {{ money(group.total) }}
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </section>
    </div>
</template>
