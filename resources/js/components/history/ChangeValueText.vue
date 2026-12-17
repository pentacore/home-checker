<script setup lang="ts">
import { formatMoney } from '@/composables/useFormat';
import { useTranslate } from '@/composables/useTranslate';
import type { ChangeValue } from '@/lib/audit';

/**
 * One value of an audit entry as text: money as money, a missing value and a yes or no in words, anything else as it
 * was recorded, in full. A long value wraps; it is never cut short.
 */
defineProps<{
    value: ChangeValue;
}>();

const { t } = useTranslate();
</script>

<template>
    <span v-if="value.kind === 'money'" class="whitespace-nowrap">
        {{ formatMoney(value.money) }}
    </span>
    <span
        v-else-if="value.kind === 'null'"
        class="text-muted-foreground italic"
    >
        {{ t('empty') }}
    </span>
    <span v-else-if="value.kind === 'bool'">
        {{ value.value ? t('Yes') : t('No') }}
    </span>
    <span v-else class="[overflow-wrap:anywhere]">{{ value.text }}</span>
</template>
