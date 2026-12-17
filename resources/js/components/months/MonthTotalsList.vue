<script setup lang="ts">
import { formatMoney } from '@/composables/useFormat';
import { useTranslate } from '@/composables/useTranslate';
import type { MonthTotalsResource } from '@/typefinder/resources';

defineProps<{
    totals: MonthTotalsResource;
}>();

const { t } = useTranslate();
</script>

<template>
    <dl class="grid grid-cols-2 content-start gap-3 text-sm">
        <div class="rounded-lg border p-3">
            <dt class="text-muted-foreground">{{ t('Total') }}</dt>
            <dd
                class="text-base font-semibold break-words sm:text-lg"
                data-testid="total"
            >
                {{ formatMoney(totals.total) }}
            </dd>
        </div>
        <div class="rounded-lg border p-3">
            <dt class="text-muted-foreground">{{ t('From savings') }}</dt>
            <dd class="text-base font-semibold break-words sm:text-lg">
                {{ formatMoney(totals.from_savings) }}
            </dd>
        </div>
        <div class="rounded-lg border p-3">
            <dt class="text-muted-foreground">{{ t('Shared') }}</dt>
            <dd class="text-base font-semibold break-words sm:text-lg">
                {{ formatMoney(totals.shared) }}
            </dd>
        </div>
        <div class="rounded-lg border p-3">
            <dt class="text-muted-foreground">{{ t('The payer pays') }}</dt>
            <dd class="text-base font-semibold break-words sm:text-lg">
                {{ formatMoney(totals.payer_remainder) }}
            </dd>
        </div>
    </dl>
</template>
