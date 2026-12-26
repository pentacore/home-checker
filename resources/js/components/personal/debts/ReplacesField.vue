<script setup lang="ts">
import { computed, watch } from 'vue';
import ChoiceField from '@/components/personal/ChoiceField.vue';
import { useTranslate } from '@/composables/useTranslate';
import type { ReplaceablePayment } from '@/lib/debts';

/**
 * The payment that a new debt takes the place of, when it is among the person's payments already. One that is picked stays
 * picked when the currency changes: that it cannot be replaced then is for the form to say, as `error`.
 */
const props = defineProps<{
    id: string;
    /** Those in any currency. Without one in that of the debt there is nothing to ask. */
    payments: ReplaceablePayment[];
    /** The currency of the debt. */
    currency: string;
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

const candidates = computed(() =>
    props.payments.filter(
        ({ id, currency }) => id === model.value || currency === props.currency,
    ),
);

// One that has been deleted can be counted no longer.
watch(
    () => props.payments,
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
            alerts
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
