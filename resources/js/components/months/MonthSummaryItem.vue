<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { computed } from 'vue';
import MonthStatusBadge from '@/components/months/MonthStatusBadge.vue';
import { Badge } from '@/components/ui/badge';
import { formatMoney, formatMonth } from '@/composables/useFormat';
import { useTranslate } from '@/composables/useTranslate';
import { memberName } from '@/lib/months';
import { show } from '@/routes/month-pages';
import type { MonthResource } from '@/typefinder/resources';

/**
 * One month in a list, as a link to its page: its status, total and each person's transfer, and what needs attention.
 * On a wide screen the figures are a table to the right of the title: the last column has a fixed width, so the amounts
 * line up within a month and from one month to the next.
 */
const props = defineProps<{
    month: MonthResource;
    members: { id: number; name: string }[];
}>();

const { t } = useTranslate();

const overridden = computed(() =>
    props.month.transfers.filter((transfer) => transfer.override !== null),
);
</script>

<template>
    <Link
        :href="show(month.month)"
        class="flex flex-col gap-2 rounded-lg border p-3 transition-colors hover:bg-muted/50"
        :data-month="month.month"
    >
        <div
            class="flex flex-col gap-2 sm:flex-row sm:items-start sm:justify-between sm:gap-4"
        >
            <div class="flex flex-wrap items-center gap-2">
                <span class="font-medium">{{ formatMonth(month.month) }}</span>
                <MonthStatusBadge :status="month.status" />
                <Badge
                    v-if="month.totals.pending_conversions > 0"
                    variant="outline"
                    class="border-amber-500/50 text-amber-800 dark:text-amber-200"
                >
                    {{ t('Figures incomplete') }}
                </Badge>
            </div>
            <dl
                class="flex min-w-0 flex-wrap gap-x-4 gap-y-1 text-sm sm:grid sm:grid-cols-[minmax(0,auto)_auto_8rem] sm:gap-x-2"
            >
                <div class="flex gap-1 sm:contents">
                    <dt
                        class="text-muted-foreground sm:col-start-1 sm:text-right"
                    >
                        {{ t('Total') }}
                    </dt>
                    <dd class="whitespace-nowrap sm:text-right">
                        {{ formatMoney(month.totals.total) }}
                    </dd>
                </div>
                <div
                    v-for="transfer in month.transfers"
                    :key="transfer.member_id"
                    class="flex flex-wrap gap-x-1 sm:contents"
                    data-testid="summary-transfer"
                >
                    <dt
                        class="min-w-0 break-words text-muted-foreground sm:col-start-1 sm:text-right"
                    >
                        {{
                            t(':name transfers', {
                                name: memberName(members, transfer.member_id),
                            })
                        }}
                    </dt>
                    <dd class="font-medium whitespace-nowrap sm:text-right">
                        {{ formatMoney(transfer.effective) }}
                    </dd>
                    <dd
                        v-if="month.status !== 'planned'"
                        :class="
                            transfer.received_at
                                ? 'text-muted-foreground'
                                : 'text-amber-700 dark:text-amber-300'
                        "
                    >
                        {{
                            transfer.received_at
                                ? t('Received')
                                : t('Not received yet')
                        }}
                    </dd>
                </div>
            </dl>
        </div>
        <p
            v-for="transfer in overridden"
            :key="transfer.member_id"
            class="text-xs break-words text-muted-foreground"
            data-testid="override-reason"
        >
            {{
                t(':name: transfer set by hand: :reason', {
                    name: memberName(members, transfer.member_id),
                    reason: transfer.override_reason ?? '',
                })
            }}
        </p>
    </Link>
</template>
