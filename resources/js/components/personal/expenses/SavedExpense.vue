<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { computed } from 'vue';
import { formatMonth } from '@/composables/useFormat';
import { useTranslate } from '@/composables/useTranslate';
import type { SavedPurchase } from '@/lib/expenses';
import { expenses } from '@/routes/personal-pages';

/**
 * Says what was saved, with the way to it when its day is in another month than the one shown: it would seem lost
 * otherwise. Stays in the page when it is empty, as a screen reader only reads what changes in a place it knows.
 */
const props = defineProps<{
    purchases: SavedPurchase[];
    month: string;
}>();

const { t } = useTranslate();

const lines = computed(() =>
    props.purchases.map(({ text, day }) => {
        const month = day.slice(0, 7);

        return { text, other: month === props.month ? null : month };
    }),
);
</script>

<template>
    <div
        role="status"
        class="text-sm break-words empty:hidden"
        data-testid="saved"
    >
        <p v-for="({ text, other }, index) in lines" :key="index">
            {{ t('Saved: :what', { what: text }) }}
            <Link
                v-if="other"
                :href="expenses(other)"
                class="whitespace-nowrap underline underline-offset-4"
                >{{ t('Show :month', { month: formatMonth(other) }) }}</Link
            >
        </p>
    </div>
</template>
