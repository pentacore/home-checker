<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import MonthStatusBadge from '@/components/months/MonthStatusBadge.vue';
import { Badge } from '@/components/ui/badge';
import { formatMoney, formatMonth } from '@/composables/useFormat';
import { useTranslate } from '@/composables/useTranslate';
import { show } from '@/routes/month-pages';
import type { MonthResource } from '@/typefinder/resources';

/**
 * One month in a list, as a link to its page: its status, total and transfer, and what needs attention.
 */
defineProps<{
    month: MonthResource;
}>();

const { t } = useTranslate();
</script>

<template>
    <Link
        :href="show(month.month)"
        class="flex flex-col gap-2 rounded-lg border p-3 transition-colors hover:bg-muted/50 sm:flex-row sm:flex-wrap sm:items-center sm:justify-between"
        :data-month="month.month"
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
        <dl class="flex flex-wrap gap-x-4 gap-y-1 text-sm">
            <div class="flex gap-1">
                <dt class="text-muted-foreground">{{ t('Total') }}</dt>
                <dd class="whitespace-nowrap">
                    {{ formatMoney(month.totals.total) }}
                </dd>
            </div>
            <div class="flex gap-1">
                <dt class="text-muted-foreground">{{ t('Transfer') }}</dt>
                <dd class="font-medium whitespace-nowrap">
                    {{ formatMoney(month.transfer.effective) }}
                </dd>
            </div>
            <div v-if="month.status !== 'planned'">
                <dt class="sr-only">{{ t('Received') }}</dt>
                <dd
                    :class="
                        month.transfer.received_at
                            ? 'text-muted-foreground'
                            : 'text-amber-700 dark:text-amber-300'
                    "
                >
                    {{
                        month.transfer.received_at
                            ? t('Received')
                            : t('Not received yet')
                    }}
                </dd>
            </div>
        </dl>
        <p
            v-if="month.transfer.override"
            class="text-xs break-words text-muted-foreground sm:basis-full"
            data-testid="override-reason"
        >
            {{
                t('Transfer set by hand: :reason', {
                    reason: month.transfer.override_reason ?? '',
                })
            }}
        </p>
    </Link>
</template>
