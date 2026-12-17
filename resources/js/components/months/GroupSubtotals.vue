<script setup lang="ts">
import { computed } from 'vue';
import { formatMoney } from '@/composables/useFormat';
import { useTranslate } from '@/composables/useTranslate';
import { groupLines } from '@/lib/months';
import type { MonthLineResource } from '@/typefinder/resources';

/**
 * What each group of costs comes to in a month, in the base currency.
 */
const props = defineProps<{
    lines: MonthLineResource[];
    baseCurrency: string;
}>();

const { t } = useTranslate();

const groups = computed(() => groupLines(props.lines, props.baseCurrency));
</script>

<template>
    <section class="space-y-2">
        <h2 class="text-sm font-medium text-muted-foreground">
            {{ t('By group') }}
        </h2>
        <p v-if="groups.length === 0" class="text-sm text-muted-foreground">
            {{ t('No costs in this month.') }}
        </p>
        <ul v-else class="divide-y rounded-lg border text-sm">
            <li
                v-for="group in groups"
                :key="group.name"
                class="flex items-start justify-between gap-3 px-3 py-2"
            >
                <span class="min-w-0 break-words">{{ group.name }}</span>
                <span class="font-medium whitespace-nowrap">
                    {{ formatMoney(group.subtotal) }}
                </span>
            </li>
        </ul>
    </section>
</template>
