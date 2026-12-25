<script setup lang="ts">
import { router, useHttp } from '@inertiajs/vue3';
import { ref, watch } from 'vue';
import ApiActionAlert from '@/components/ApiActionAlert.vue';
import InputError from '@/components/InputError.vue';
import AmountFields from '@/components/personal/AmountFields.vue';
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
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useApiAction } from '@/composables/useApiAction';
import { useTranslate } from '@/composables/useTranslate';
import { parseMoneyInput } from '@/lib/parseMoneyInput';
import { NAME_LENGTH, currencyCode } from '@/lib/personal';
import { store } from '@/routes/personal-month-lines';
import type { PaymentDirection } from '@/typefinder/enums';

/** Adds a line to an open month for something that is in that month only, such as a present. */
const props = defineProps<{ month: string; baseCurrency: string }>();

const open = defineModel<boolean>('open', { required: true });

const emit = defineEmits<{ saved: [] }>();

const { t } = useTranslate();
const { message, run, clear } = useApiAction();

const amountText = ref('');
const currencyText = ref(props.baseCurrency);
const localErrors = ref<{ name?: string; amount?: string; currency?: string }>(
    {},
);

const form = useHttp({
    name: '',
    direction: 'out' as PaymentDirection,
    amount_minor: 0,
    currency: props.baseCurrency,
    note: '',
}).transform((data) => ({
    ...data,
    note: data.note.trim() === '' ? null : data.note,
}));

watch(open, (isOpen) => {
    if (!isOpen) {
        return;
    }

    form.reset();
    form.clearErrors();
    amountText.value = '';
    currencyText.value = props.baseCurrency;
    localErrors.value = {};
    clear();
});

function save(): void {
    const currency = currencyCode(currencyText.value);
    const amount =
        currency === null ? null : parseMoneyInput(amountText.value, currency);

    localErrors.value = {
        ...(form.name.trim() === '' ? { name: t('Enter a name.') } : {}),
        ...(currency === null
            ? { currency: t('Enter a currency code like SEK.') }
            : amount === null
              ? {
                    amount: t(
                        'Enter an amount like 12 500 or 12500,50, with at most the decimals the currency has.',
                    ),
                }
              : {}),
    };

    if (
        Object.keys(localErrors.value).length > 0 ||
        currency === null ||
        amount === null
    ) {
        return;
    }

    form.currency = currency;
    form.amount_minor = amount;

    void run(() => form.submit(store({ month: props.month })), {
        fields: ['name', 'direction', 'amount_minor', 'currency', 'note'],
        onSuccess: () => {
            open.value = false;
            emit('saved');
            router.reload();
        },
    });
}
</script>

<template>
    <Dialog v-model:open="open">
        <DialogContent class="max-h-[calc(100dvh-2rem)] overflow-y-auto">
            <form class="space-y-5" @submit.prevent="save">
                <DialogHeader>
                    <DialogTitle>{{ t('Add line') }}</DialogTitle>
                    <DialogDescription>
                        {{
                            t(
                                'Something that is in this month only, such as a present. What comes back is added on My payments.',
                            )
                        }}
                    </DialogDescription>
                </DialogHeader>

                <ApiActionAlert :message="message" reveal />

                <ChoiceField
                    id="one-off-direction"
                    v-model="form.direction"
                    :label="t('In or out')"
                    :choices="[
                        { value: 'out', label: t('Out, something you pay') },
                        { value: 'in', label: t('In, money you get') },
                    ]"
                    :error="form.errors.direction"
                />

                <div class="grid gap-2">
                    <Label for="one-off-name">{{ t('Name') }}</Label>
                    <Input
                        id="one-off-name"
                        v-model="form.name"
                        autocomplete="off"
                        :maxlength="NAME_LENGTH"
                    />
                    <InputError
                        :message="localErrors.name || form.errors.name"
                    />
                </div>

                <AmountFields
                    id="one-off"
                    v-model:amount="amountText"
                    v-model:currency="currencyText"
                    :errors="{
                        amount: localErrors.amount || form.errors.amount_minor,
                        currency: localErrors.currency || form.errors.currency,
                    }"
                />

                <CommentField
                    id="one-off-note"
                    v-model="form.note"
                    :label="t('Comment')"
                    :error="form.errors.note"
                />

                <DialogFooter>
                    <Button
                        type="submit"
                        :disabled="form.processing"
                        data-testid="save-one-off"
                    >
                        {{ t('Add line') }}
                    </Button>
                </DialogFooter>
            </form>
        </DialogContent>
    </Dialog>
</template>
