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
import {
    formatMonthShort,
    groupSeries,
    overriddenTransfers,
} from '@/lib/statistics';
import type { OverviewResource } from '@/typefinder/resources';

/**
 * The closed months of the range: what each group cost as stacked bars (with the month's total in the numbers under
 * them), what each person who took part carried with the transfers set by hand flagged, and everything added up over the
 * range.
 * Every figure is the frozen amount of a closed month, so each total can be explained by its lines.
 */
const props = defineProps<{
    overview: OverviewResource;
    locale: string;
}>();

const { t } = useTranslate();

const months = computed(() => props.overview.months);
const people = computed(() => props.overview.people);
const groups = computed(() => props.overview.totals.groups);
const currency = computed(() => props.overview.totals.total.currency);
const exact = (minor: number): string =>
    formatMoney({ minor, currency: currency.value });
const money = (amount: MoneyAmount): string => formatMoney(amount);
const axis = (minor: number): string =>
    formatMoneyCompact({ minor, currency: currency.value }, props.locale);

const series = computed(() => groupSeries(months.value, groups.value));
const overridden = computed(() => overriddenTransfers(months.value));
const nameOf = (id: number): string =>
    people.value.find((person) => person.member_id === id)?.name ?? '';

/** Each month with what each person of the range carries in it; none for a person the month does not have. */
const rows = computed(() =>
    months.value.map((month) => ({
        month,
        hasOverride: month.members.some((member) => member.overridden),
        cells: people.value.map((person) => ({
            id: person.member_id,
            member: month.members.find(
                (member) => member.member_id === person.member_id,
            ),
        })),
    })),
);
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
                        'The payer pays what is left of the shared amount after the others have transferred theirs, so the amounts of a month add up to the shared amount. A transfer that was set by hand instead of calculated is marked.',
                    )
                }}
            </p>
            <div
                class="overflow-x-auto rounded-lg border"
                tabindex="0"
                :aria-label="t('Who carried what')"
                data-testid="overview-table"
            >
                <table class="sticky-first-column w-full min-w-[44rem] text-sm">
                    <thead class="bg-muted/50 text-left text-muted-foreground">
                        <tr>
                            <th scope="col" class="px-3 py-2 font-medium">
                                {{ t('Month') }}
                            </th>
                            <th
                                scope="col"
                                class="px-2 py-2 text-right font-medium"
                            >
                                {{ t('Total') }}
                            </th>
                            <th
                                scope="col"
                                class="px-2 py-2 text-right font-medium"
                            >
                                {{ t('From savings') }}
                            </th>
                            <th
                                scope="col"
                                class="px-2 py-2 text-right font-medium"
                            >
                                {{ t('Shared') }}
                            </th>
                            <th
                                v-for="person in people"
                                :key="person.member_id"
                                scope="col"
                                class="px-2 py-2 text-right align-bottom font-medium"
                                :data-member="person.member_id"
                            >
                                <span
                                    class="ml-auto block w-max max-w-36 break-words"
                                >
                                    {{ person.name }}
                                </span>
                                <span
                                    v-if="
                                        person.member_id === overview.payer_id
                                    "
                                    class="block text-xs font-normal"
                                >
                                    {{ t('Pays the bills') }}
                                </span>
                            </th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr
                            v-for="{ month, hasOverride, cells } in rows"
                            :key="month.month"
                            class="border-t align-top"
                            :data-month="month.month"
                            :data-override="hasOverride"
                        >
                            <th
                                scope="row"
                                class="px-3 py-2 text-left font-medium whitespace-nowrap"
                            >
                                {{ formatMonth(month.month) }}
                            </th>
                            <td
                                class="px-2 py-2 text-right whitespace-nowrap tabular-nums"
                            >
                                {{ money(month.total) }}
                            </td>
                            <td
                                class="px-2 py-2 text-right whitespace-nowrap tabular-nums"
                            >
                                {{ money(month.from_savings) }}
                            </td>
                            <td
                                class="px-2 py-2 text-right whitespace-nowrap tabular-nums"
                            >
                                {{ money(month.shared) }}
                            </td>
                            <td
                                v-for="{ id, member } in cells"
                                :key="id"
                                class="px-2 py-2 text-right whitespace-nowrap tabular-nums"
                                :data-member="id"
                            >
                                <template v-if="member">
                                    {{ money(member.amount) }}
                                    <span
                                        v-if="
                                            member.role === 'payer' &&
                                            id !== overview.payer_id
                                        "
                                        class="block text-xs text-muted-foreground"
                                    >
                                        {{ t('Paid the bills') }}
                                    </span>
                                    <span
                                        v-if="member.overridden"
                                        class="block"
                                    >
                                        <Badge
                                            variant="outline"
                                            class="mt-1"
                                            data-testid="override-flag"
                                        >
                                            <Pencil />
                                            {{ t('Set by hand') }}
                                        </Badge>
                                    </span>
                                </template>
                                <template v-else>
                                    <span aria-hidden="true">–</span>
                                    <span class="sr-only">
                                        {{ t('Not part of this month') }}
                                    </span>
                                </template>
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
                                class="px-2 py-2 text-right whitespace-nowrap tabular-nums"
                            >
                                {{ money(overview.totals.total) }}
                            </td>
                            <td
                                class="px-2 py-2 text-right whitespace-nowrap tabular-nums"
                            >
                                {{ money(overview.totals.from_savings) }}
                            </td>
                            <td
                                class="px-2 py-2 text-right whitespace-nowrap tabular-nums"
                            >
                                {{ money(overview.totals.shared) }}
                            </td>
                            <td
                                v-for="member in overview.totals.members"
                                :key="member.member_id"
                                class="px-2 py-2 text-right whitespace-nowrap tabular-nums"
                                :data-member="member.member_id"
                            >
                                {{ money(member.amount) }}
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
                <li
                    v-for="{ month, member } in overridden"
                    :key="`${month}-${member.member_id}`"
                    class="break-words"
                >
                    {{
                        t(
                            ':month: the transfer from :name was set by hand to :set; the rules had calculated :calculated.',
                            {
                                month: formatMonth(month),
                                name: nameOf(member.member_id),
                                set: money(member.amount),
                                calculated: member.calculated
                                    ? money(member.calculated)
                                    : '',
                            },
                        )
                    }}
                    <template v-if="member.override_reason">
                        {{
                            t('Reason: :reason', {
                                reason: member.override_reason,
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
