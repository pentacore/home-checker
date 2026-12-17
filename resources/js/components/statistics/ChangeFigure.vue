<script setup lang="ts">
import { ArrowDown, ArrowUp, Minus } from '@lucide/vue';
import { computed } from 'vue';
import type { MoneyAmount } from '@/composables/useFormat';
import { useTranslate } from '@/composables/useTranslate';
import { direction, formatSignedMoney, signedPercent } from '@/lib/statistics';

/**
 * How an amount moved: an arrow, the signed amount and, when there is one, the signed percentage. A cost that went up is
 * red and one that went down is green, but the colour is never the only signal: the arrow, the plus or minus sign and a
 * hidden word for a screen reader say the same.
 */
const props = defineProps<{
    change: MoneyAmount;
    /** The percentage as the API gave it (a string, null when there is none); left out to show none. */
    percent?: string | null;
    locale: string;
}>();

const { t } = useTranslate();

const moved = computed(() => direction(props.change.minor));
</script>

<template>
    <span
        class="inline-flex items-center justify-end gap-1 whitespace-nowrap tabular-nums"
        :class="{
            'text-red-700 dark:text-red-400': moved === 'up',
            'text-emerald-700 dark:text-emerald-400': moved === 'down',
            'text-muted-foreground': moved === 'flat',
        }"
        :data-direction="moved"
    >
        <ArrowUp
            v-if="moved === 'up'"
            class="size-3.5 shrink-0"
            aria-hidden="true"
        />
        <ArrowDown
            v-else-if="moved === 'down'"
            class="size-3.5 shrink-0"
            aria-hidden="true"
        />
        <Minus v-else class="size-3.5 shrink-0" aria-hidden="true" />
        <span class="sr-only">
            {{
                moved === 'up'
                    ? t('Increase')
                    : moved === 'down'
                      ? t('Decrease')
                      : t('No change')
            }}
        </span>
        <span data-testid="change-amount">{{
            formatSignedMoney(change, locale)
        }}</span>
        <span v-if="percent !== undefined" class="text-xs">
            ({{ signedPercent(percent, locale) }})
        </span>
    </span>
</template>
