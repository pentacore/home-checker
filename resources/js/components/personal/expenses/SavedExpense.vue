<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { computed } from 'vue';
import { formatMonth } from '@/composables/useFormat';
import { useTranslate } from '@/composables/useTranslate';
import { expenses } from '@/routes/personal-pages';

/**
 * Says what was saved last, with the way to it when its day is in another month than the one shown: it would seem lost
 * otherwise. Stays in the page when it is empty, as a screen reader only reads what changes in a place it knows.
 */
const props = defineProps<{
    purchase: { text: string; day: string } | null;
    month: string;
}>();

const { t } = useTranslate();

const other = computed(() => {
    const month = props.purchase?.day.slice(0, 7);

    return month === undefined || month === props.month ? null : month;
});
</script>

<template>
    <p
        role="status"
        class="text-sm break-words empty:hidden"
        data-testid="saved"
    >
        <template v-if="purchase"
            >{{ t('Saved: :what', { what: purchase.text }) }}
            <Link
                v-if="other"
                :href="expenses(other)"
                class="whitespace-nowrap underline underline-offset-4"
                >{{ t('Show :month', { month: formatMonth(other) }) }}</Link
            ></template
        >
    </p>
</template>
