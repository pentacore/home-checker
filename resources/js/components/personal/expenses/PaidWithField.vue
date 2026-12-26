<script setup lang="ts">
import { computed } from 'vue';
import ChoiceField from '@/components/personal/ChoiceField.vue';
import { useTranslate } from '@/composables/useTranslate';
import type { Card } from '@/lib/expenses';

/** What paid something: an account or cash, or one of the person's own cards. */
const props = defineProps<{
    id: string;
    cards: Pick<Card, 'id' | 'name'>[];
    error?: string;
}>();

/** The id of the card; null for none. */
const model = defineModel<string | null>({ required: true });

const { t } = useTranslate();

/** What stands for no card: a choice cannot be empty. */
const NONE = 'none';

const choices = computed(() => [
    { value: NONE, label: t('account or cash') },
    ...props.cards.map(({ id, name }) => ({ value: id, label: name })),
]);

const value = computed({
    get: () => model.value ?? NONE,
    set: (chosen: string) => {
        model.value = chosen === NONE ? null : chosen;
    },
});
</script>

<template>
    <div class="space-y-2">
        <ChoiceField
            :id="id"
            v-model="value"
            :label="t('Paid with')"
            :choices="choices"
            :error="error"
        />
        <p v-if="model !== null" class="text-xs text-muted-foreground">
            {{
                t(
                    'It leaves your money with the bill of the card, not now. Only you see which card it was, and those you share your expenses with.',
                )
            }}
        </p>
    </div>
</template>
