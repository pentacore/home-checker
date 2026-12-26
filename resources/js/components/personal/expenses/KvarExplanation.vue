<script setup lang="ts">
import { computed } from 'vue';
import { formatMoney } from '@/composables/useFormat';
import { useTranslate } from '@/composables/useTranslate';
import { explanationTerms } from '@/lib/expenses';
import type { MonthOverview } from '@/lib/expenses';

/** Why the total is not what left one's money that month, term by term down to the total. Nothing when the two are the same. */
const props = defineProps<{ month: MonthOverview }>();

const { t } = useTranslate();

const terms = computed(() => explanationTerms(t, props.month.explanation));
</script>

<template>
    <details
        v-if="month.total !== null && terms.length > 0"
        class="rounded-lg border text-sm"
        data-testid="explanation"
    >
        <summary class="cursor-pointer px-3 py-2 font-medium">
            {{ t('Why is it not the same as Left?') }}
        </summary>
        <div class="space-y-3 border-t px-3 py-3">
            <p class="text-muted-foreground">
                {{
                    t(
                        'Left is about money that comes and goes. The categories are about what was your own to pay.',
                    )
                }}
            </p>
            <table class="w-full">
                <caption class="sr-only">
                    {{ t('Why is it not the same as Left?') }}
                </caption>
                <tbody>
                    <tr v-for="term in terms" :key="term.key">
                        <th
                            scope="row"
                            class="py-1 pr-3 text-left font-normal break-words"
                        >
                            {{ term.label }}
                        </th>
                        <td
                            class="py-1 text-right whitespace-nowrap tabular-nums"
                            :data-term="term.key"
                        >
                            {{ formatMoney(term.amount) }}
                        </td>
                    </tr>
                    <tr class="border-t font-medium">
                        <th scope="row" class="py-1.5 pr-3 text-left">
                            {{ t('Total') }}
                        </th>
                        <td
                            class="py-1.5 text-right whitespace-nowrap tabular-nums"
                            data-term="total"
                        >
                            {{ formatMoney(month.total) }}
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
    </details>
</template>
