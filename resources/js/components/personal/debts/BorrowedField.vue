<script setup lang="ts">
import { computed } from 'vue';
import TextField from '@/components/mortgage/TextField.vue';
import { formatMoney } from '@/composables/useFormat';
import type { MoneyAmount } from '@/composables/useFormat';
import { useTranslate } from '@/composables/useTranslate';

/** How much of a balance is newly borrowed: asked when it is higher than the forecast. */
const props = defineProps<{
    id: string;
    /** What the forecast has. */
    forecast: MoneyAmount;
    /** What is typed, in minor units. */
    balance: number;
    error?: string;
}>();

const borrowed = defineModel<string>({ required: true });

const { t } = useTranslate();

const difference = computed(() =>
    formatMoney({
        ...props.forecast,
        minor: props.balance - props.forecast.minor,
    }),
);
</script>

<template>
    <TextField
        :id="id"
        v-model="borrowed"
        :label="t('Have you borrowed more?')"
        inputmode="decimal"
        :hint="
            t(
                'It is :amount more than the forecast. Enter how much of it you have borrowed, or leave it empty if you have not.',
                { amount: difference },
            )
        "
        :error="error"
    />
</template>
