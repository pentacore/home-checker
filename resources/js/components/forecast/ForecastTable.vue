<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { computed } from 'vue';
import MonthStatusBadge from '@/components/months/MonthStatusBadge.vue';
import { Badge } from '@/components/ui/badge';
import { formatMoney, formatMonth } from '@/composables/useFormat';
import { useTranslate } from '@/composables/useTranslate';
import { memberName } from '@/lib/months';
import { show } from '@/routes/month-pages';
import type { PageProps } from '@/typefinder/pages';

/**
 * The months month by month: what each costs, what is shared and what each person transfers, with the figure's
 * footing beside it: a planned month says how many of its lines are estimates, a stored month is shown as it is. The
 * table scrolls inside its own box on a narrow screen, never the page, and keeps its header in view.
 */
const props = defineProps<{
    months: PageProps['forecast/Index']['months'];
    estimates: PageProps['forecast/Index']['estimates'];
    members: PageProps['forecast/Index']['members'];
}>();

const { t } = useTranslate();

/** Whether anyone transfers anything in any of the months; a person living alone has no such column. */
const hasTransfers = computed(() =>
    props.months.some((month) => month.transfers.length > 0),
);

const estimateOf = (month: string) =>
    props.estimates.find((entry) => entry.month === month) ?? null;

/** What a planned month rests on, as the parts that apply. */
const footing = (month: string): string[] => {
    const estimate = estimateOf(month);

    if (estimate === null) {
        return [];
    }

    return [
        estimate.estimated > 0
            ? t(':count estimated from the last readings', {
                  count: estimate.estimated,
              })
            : '',
        estimate.no_data > 0
            ? t(':count without readings, counted as zero', {
                  count: estimate.no_data,
              })
            : '',
        estimate.foreign > 0
            ? t(":count in a foreign currency, at today's rate", {
                  count: estimate.foreign,
              })
            : '',
    ].filter((part) => part !== '');
};
</script>

<template>
    <div
        class="max-h-[75vh] overflow-auto rounded-lg border"
        tabindex="0"
        :aria-label="t('Forecast')"
        data-testid="forecast-table"
    >
        <table class="w-full min-w-[46rem] text-sm">
            <thead class="sticky top-0 z-10 bg-muted text-left">
                <tr class="text-muted-foreground">
                    <th scope="col" class="px-3 py-2 font-medium">
                        {{ t('Month') }}
                    </th>
                    <th scope="col" class="px-3 py-2 font-medium">
                        {{ t('Status') }}
                    </th>
                    <th scope="col" class="px-3 py-2 text-right font-medium">
                        {{ t('Total') }}
                    </th>
                    <th scope="col" class="px-3 py-2 text-right font-medium">
                        {{ t('Shared') }}
                    </th>
                    <th
                        v-if="hasTransfers"
                        scope="col"
                        class="px-3 py-2 text-right font-medium"
                    >
                        {{ t('Transfer') }}
                    </th>
                    <th scope="col" class="px-3 py-2 font-medium">
                        {{ t('Basis') }}
                    </th>
                </tr>
            </thead>
            <tbody>
                <tr
                    v-for="month in months"
                    :key="month.month"
                    class="border-t align-top"
                    :data-month="month.month"
                    :data-status="month.status"
                >
                    <th scope="row" class="px-3 py-2 text-left font-medium">
                        <Link
                            :href="show(month.month)"
                            class="whitespace-nowrap underline-offset-4 hover:underline"
                        >
                            {{ formatMonth(month.month) }}
                        </Link>
                    </th>
                    <td class="px-3 py-2">
                        <MonthStatusBadge :status="month.status" />
                    </td>
                    <td class="px-3 py-2 text-right whitespace-nowrap">
                        {{ formatMoney(month.totals.total) }}
                    </td>
                    <td class="px-3 py-2 text-right whitespace-nowrap">
                        {{ formatMoney(month.totals.shared) }}
                    </td>
                    <td
                        v-if="hasTransfers"
                        class="max-w-64 px-3 py-2 text-right"
                    >
                        <template v-if="month.transfers.length === 0">
                            –
                        </template>
                        <ul v-else class="space-y-1">
                            <li
                                v-for="transfer in month.transfers"
                                :key="transfer.member_id"
                                data-testid="forecast-transfer"
                            >
                                <span class="break-words text-muted-foreground">
                                    {{
                                        memberName(members, transfer.member_id)
                                    }}
                                </span>
                                {{ ' ' }}
                                <span class="font-medium whitespace-nowrap">
                                    {{ formatMoney(transfer.effective) }}
                                </span>
                                <p
                                    v-if="transfer.override"
                                    class="mt-1 text-xs break-words text-muted-foreground"
                                    data-testid="override-reason"
                                >
                                    {{
                                        t('Transfer set by hand: :reason', {
                                            reason:
                                                transfer.override_reason ?? '',
                                        })
                                    }}
                                </p>
                            </li>
                        </ul>
                    </td>
                    <td class="px-3 py-2">
                        <div class="flex flex-wrap items-center gap-1">
                            <Badge
                                v-if="estimateOf(month.month)"
                                variant="outline"
                                class="border-sky-500/50 text-sky-800 dark:text-sky-200"
                                data-testid="estimate-mark"
                            >
                                {{ t('Estimate') }}
                            </Badge>
                            <Badge
                                v-if="month.totals.pending_conversions > 0"
                                variant="outline"
                                class="border-amber-500/50 text-amber-800 dark:text-amber-200"
                            >
                                {{ t('Figures incomplete') }}
                            </Badge>
                            <span
                                v-if="
                                    month.status !== 'planned' &&
                                    month.totals.pending_conversions === 0
                                "
                                class="text-xs text-muted-foreground"
                            >
                                {{ t('As stored') }}
                            </span>
                        </div>
                        <p
                            v-if="footing(month.month).length > 0"
                            class="mt-1 text-xs break-words text-muted-foreground"
                            data-testid="estimate-footing"
                        >
                            {{ footing(month.month).join('; ') }}
                        </p>
                    </td>
                </tr>
            </tbody>
        </table>
    </div>
</template>
