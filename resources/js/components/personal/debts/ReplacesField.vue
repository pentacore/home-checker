<script setup lang="ts">
import { computed, watch } from 'vue';
import ChoiceField from '@/components/personal/ChoiceField.vue';
import { useTranslate } from '@/composables/useTranslate';

/** The payment that a new debt takes the place of, when it is among the person's payments already. */
const props = defineProps<{
    id: string;
    /** Those in the currency of the debt. Without any there is nothing to ask. */
    candidates: { id: string; name: string }[];
    error?: string;
}>();

/** Null for none. */
const model = defineModel<string | null>({ required: true });

const { t } = useTranslate();

/** What stands for no payment in the list: a choice cannot be empty. */
const NONE = 'none';

const chosen = computed({
    get: () => model.value ?? NONE,
    set: (value: string) => {
        model.value = value === NONE ? null : value;
    },
});

watch(
    () => props.candidates,
    (list) => {
        if (!list.some(({ id }) => id === model.value)) {
            model.value = null;
        }
    },
);
</script>

<template>
    <div v-if="candidates.length > 0" class="space-y-2">
        <ChoiceField
            :id="id"
            v-model="chosen"
            :label="t('Already among My payments')"
            :choices="[
                { value: NONE, label: t('No') },
                ...candidates.map((payment) => ({
                    value: payment.id,
                    label: payment.name,
                })),
            ]"
            :error="error"
        />
        <p class="text-sm text-muted-foreground">
            {{
                t(
                    'Choose the payment if it is there. The debt takes its place, so that nothing is counted twice.',
                )
            }}
        </p>
    </div>
</template>
