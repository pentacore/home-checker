<script setup lang="ts">
import { computed } from 'vue';
import { formatMoney } from '@/composables/useFormat';
import { useTranslate } from '@/composables/useTranslate';
import { categoryColor, percentText, rowKey, rowName } from '@/lib/expenses';
import type { Category, ShownRow } from '@/lib/expenses';
import { UNKNOWN } from '@/lib/personal';
import type { MoneyResource } from '@/typefinder/resources';

/**
 * What a month went to, a bar for each category with its name, its amount and its share of the total. Each is a button that
 * chooses it, and gives the choice up again. The bars are drawn against the largest of them. The slot is for
 * what can be done about that which has no category.
 */
const props = defineProps<{
    rows: ShownRow[];
    categories: Category[];
    /** Null when it is not known: then there are no shares of it either. */
    total: MoneyResource | null;
}>();

const chosen = defineModel<string | null>({ required: true });

const { t } = useTranslate();

const largest = computed(() =>
    Math.max(1, ...props.rows.map(({ amount }) => amount?.minor ?? 0)),
);

const bars = computed(() =>
    props.rows.map((row) => ({
        key: rowKey(row),
        name: rowName(t, row, props.categories),
        amount: row.amount ? formatMoney(row.amount) : UNKNOWN,
        percent: row.amount && percentText(row.amount.minor, props.total),
        color: categoryColor(props.categories, row.category_id),
        // What is below zero has no bar: its amount says so.
        width: `${(Math.max(0, row.amount?.minor ?? 0) * 100) / largest.value}%`,
    })),
);

const choose = (key: string): void => {
    chosen.value = chosen.value === key ? null : key;
};
</script>

<template>
    <ul class="-mx-2 space-y-0.5" data-testid="category-bars">
        <li v-for="bar in bars" :key="bar.key">
            <button
                type="button"
                class="grid w-full items-baseline gap-x-3 gap-y-1.5 rounded-md px-2 py-2 text-left text-sm outline-none hover:bg-muted/60 focus-visible:ring-[3px] focus-visible:ring-ring/50"
                :class="[
                    total
                        ? 'grid-cols-[minmax(0,1fr)_auto_3.25rem]'
                        : 'grid-cols-[minmax(0,1fr)_auto]',
                    {
                        'bg-muted': chosen === bar.key,
                        'text-muted-foreground':
                            chosen !== null && chosen !== bar.key,
                    },
                ]"
                :aria-pressed="chosen === bar.key"
                :data-bar="bar.key"
                @click="choose(bar.key)"
            >
                <span
                    class="break-words"
                    :class="{ 'font-medium': chosen === bar.key }"
                    >{{ bar.name }}</span
                >
                <span class="font-medium whitespace-nowrap tabular-nums">{{
                    bar.amount
                }}</span>
                <span
                    v-if="total"
                    class="text-right whitespace-nowrap text-muted-foreground tabular-nums"
                    >{{ bar.percent ?? '' }}</span
                >
                <span
                    class="col-span-full h-2 rounded-r-sm"
                    :class="{
                        'opacity-40': chosen !== null && chosen !== bar.key,
                    }"
                    :style="{
                        width: bar.width,
                        minWidth: bar.width === '0%' ? undefined : '2px',
                        background: bar.color,
                    }"
                    aria-hidden="true"
                />
            </button>
            <div v-if="bar.key === 'uncategorised'" class="px-2 pb-1">
                <slot name="uncategorised" />
            </div>
        </li>
    </ul>
</template>
