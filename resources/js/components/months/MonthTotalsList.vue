<script setup lang="ts">
import { computed } from 'vue';
import PendingConversionsAlert from '@/components/months/PendingConversionsAlert.vue';
import { formatMoney } from '@/composables/useFormat';
import { useTranslate } from '@/composables/useTranslate';
import type { MonthTotalsResource } from '@/typefinder/resources';

/**
 * What a month adds up to, with a warning while figures wait for an exchange rate. When the others transfer more than the
 * month shares, the payer has a surplus and it is shown as such, not as a negative cost.
 */
const props = defineProps<{
    totals: MonthTotalsResource;
}>();

const { t } = useTranslate();

const surplus = computed(() => props.totals.payer_remainder.minor < 0);
</script>

<template>
    <div class="space-y-3">
        <PendingConversionsAlert :count="totals.pending_conversions" />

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
                <dt class="text-muted-foreground">
                    {{ surplus ? t('Surplus') : t('The payer pays') }}
                </dt>
                <dd
                    class="text-base font-semibold break-words sm:text-lg"
                    data-testid="payer-remainder"
                >
                    {{
                        formatMoney({
                            ...totals.payer_remainder,
                            minor: Math.abs(totals.payer_remainder.minor),
                        })
                    }}
                </dd>
            </div>
        </dl>
    </div>
</template>
