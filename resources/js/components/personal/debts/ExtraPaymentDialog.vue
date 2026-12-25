<script setup lang="ts">
import { router, useHttp } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import ApiActionAlert from '@/components/ApiActionAlert.vue';
import TextField from '@/components/mortgage/TextField.vue';
import ChoiceField from '@/components/personal/ChoiceField.vue';
import CommentField from '@/components/personal/CommentField.vue';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { useApiAction } from '@/composables/useApiAction';
import { formatMonth } from '@/composables/useFormat';
import { useTranslate } from '@/composables/useTranslate';
import { amountError } from '@/lib/debts';
import { parseMoneyInput } from '@/lib/parseMoneyInput';
import { showFieldError } from '@/lib/showFieldError';
import { store } from '@/routes/personal-debt-payments';

/** An extra payment that was made on a debt in an open month that has no line of it. All of it goes to the debt. */
const props = defineProps<{
    month: string;
    debts: { id: string; name: string; currency: string }[];
}>();

const open = defineModel<boolean>('open', { required: true });
const emit = defineEmits<{ saved: [] }>();

const { t } = useTranslate();
const { message, run, clear } = useApiAction();

const localErrors = ref<Record<string, string>>({});
const formElement = ref<HTMLFormElement | null>(null);

let body: Record<string, unknown> = {};
const form = useHttp({}).transform(() => body);

const errorOf = (field: string): string | undefined =>
    localErrors.value[field] ??
    (form.errors as Record<string, string | undefined>)[field];

const debtId = ref('');
const amount = ref('');
const note = ref('');

const debt = computed(
    () => props.debts.find(({ id }) => id === debtId.value) ?? null,
);

watch(open, (isOpen) => {
    if (!isOpen) {
        return;
    }

    debtId.value = props.debts[0]?.id ?? '';
    amount.value = '';
    note.value = '';
    localErrors.value = {};
    form.clearErrors();
    clear();
});

async function save(): Promise<void> {
    if (debt.value === null || form.processing) {
        return;
    }

    const minor = parseMoneyInput(amount.value, debt.value.currency);
    const errors: Record<string, string> =
        minor === null ? { amount_minor: amountError(t) } : {};

    localErrors.value = errors;

    if (Object.keys(errors).length > 0) {
        await showFieldError(formElement.value);

        return;
    }

    body = {
        debt_id: debt.value.id,
        amount_minor: minor,
        note: note.value.trim() === '' ? null : note.value,
    };

    const saved = await run(() => form.submit(store({ month: props.month })), {
        fields: ['amount_minor', 'note', 'debt_id'],
        onSuccess: () => {
            open.value = false;
            // The button that was used may be gone by then.
            router.reload({ onSuccess: () => emit('saved') });
        },
    });

    if (!saved) {
        await showFieldError(formElement.value);
    }
}
</script>

<template>
    <Dialog v-model:open="open">
        <DialogContent class="max-h-[calc(100dvh-2rem)] overflow-y-auto">
            <form
                v-if="debt"
                ref="formElement"
                class="space-y-5"
                @submit.prevent="save"
            >
                <DialogHeader>
                    <DialogTitle class="px-4 break-words sm:px-0">
                        {{ t('Extra payment') }}
                    </DialogTitle>
                    <DialogDescription>
                        {{
                            t(
                                'Something extra you paid on a debt in :month. All of it goes to the debt.',
                                { month: formatMonth(month) },
                            )
                        }}
                    </DialogDescription>
                </DialogHeader>

                <ApiActionAlert :message="message" reveal />

                <ChoiceField
                    id="extra-debt"
                    v-model="debtId"
                    :label="t('Debt')"
                    :choices="
                        debts.map(({ id, name }) => ({
                            value: id,
                            label: name,
                        }))
                    "
                    :error="errorOf('debt_id')"
                />
                <TextField
                    id="extra-amount"
                    v-model="amount"
                    :label="t('Paid (:currency)', { currency: debt.currency })"
                    inputmode="decimal"
                    :error="errorOf('amount_minor')"
                />
                <CommentField
                    id="extra-note"
                    v-model="note"
                    :label="t('Comment for this month')"
                    :error="errorOf('note')"
                />

                <DialogFooter>
                    <Button
                        type="submit"
                        :disabled="form.processing"
                        data-testid="save-extra"
                    >
                        {{ t('Add') }}
                    </Button>
                </DialogFooter>
            </form>
        </DialogContent>
    </Dialog>
</template>
