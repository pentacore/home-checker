<script setup lang="ts">
import { computed } from 'vue';
import { formatMoney } from '@/composables/useFormat';
import type { MoneyAmount } from '@/composables/useFormat';
import { useTranslate } from '@/composables/useTranslate';

/** Says under an amount that it is less than the loans want together. It can be paid all the same, so it stops nothing. */
const props = defineProps<{
    /** In minor units; null while it cannot be read. */
    amount: number | null;
    /** What the lowest amounts of the loans come to; null when that is not known, or there are none. */
    minimums: MoneyAmount | null;
}>();

const { t } = useTranslate();

const isBelow = computed(
    () =>
        props.amount !== null &&
        props.minimums !== null &&
        props.amount < props.minimums.minor,
);
</script>

<template>
    <!-- Always there, so that a screen reader hears the text when it comes. -->
    <div role="status" :class="{ 'sr-only': !isBelow }">
        <p
            v-if="isBelow && minimums"
            class="text-sm break-words text-amber-700 dark:text-amber-300"
            data-testid="below-minimums"
        >
            {{
                t(
                    "The amount is lower than the loans' lowest amounts together, :amount.",
                    { amount: formatMoney(minimums) },
                )
            }}
        </p>
    </div>
</template>
