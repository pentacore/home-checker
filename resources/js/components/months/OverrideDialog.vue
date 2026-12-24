<script setup lang="ts">
import { router, useHttp } from '@inertiajs/vue3';
import { ref, watch } from 'vue';
import ApiActionAlert from '@/components/ApiActionAlert.vue';
import InputError from '@/components/InputError.vue';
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
import { formatMoney } from '@/composables/useFormat';
import { useTranslate } from '@/composables/useTranslate';
import { moneyInputValue, parseMoneyInput } from '@/lib/parseMoneyInput';
import { update } from '@/routes/month-transfers';
import type { MemberTransferResource } from '@/typefinder/resources';

/**
 * Sets one person's transfer by hand, with the reason it is required to have, or takes the override away again.
 */
const props = defineProps<{
    monthKey: string;
    transfer: MemberTransferResource;
    /** Who transfers to whom. */
    heading: string;
}>();

const open = defineModel<boolean>('open', { required: true });

const { t } = useTranslate();
const { message, run, clear } = useApiAction();

const currency = (): string => props.transfer.effective.currency;

const target = () =>
    update({ month: props.monthKey, member: props.transfer.member_id });

const amountText = ref('');
const amountError = ref('');
const reasonError = ref('');

const form = useHttp({ amount_minor: 0, reason: '' }).transform((data) => ({
    override: data,
}));
const removeForm = useHttp({ override: null });

const fieldError = (field: string): string | undefined =>
    (form.errors as Record<string, string | undefined>)[`override.${field}`];

// Each time the dialog opens it starts from the person's override, or the calculated transfer when there is none.
watch(open, (isOpen) => {
    if (!isOpen) {
        return;
    }

    const override = props.transfer.override;
    const start = override ?? props.transfer.calculated;

    amountText.value = moneyInputValue(start.minor, start.currency);
    form.reason = props.transfer.override_reason ?? '';
    amountError.value = '';
    reasonError.value = '';
    form.clearErrors();
    clear();
});

const done = (): void => {
    open.value = false;
    router.reload();
};

function save(): void {
    const minor = parseMoneyInput(amountText.value, currency());

    amountError.value =
        minor === null
            ? t(
                  'Enter an amount like 38 000 or 38000,50, with at most the decimals the currency has.',
              )
            : '';
    reasonError.value =
        form.reason.trim() === ''
            ? t('Say why the transfer is set by hand.')
            : '';

    if (minor === null || reasonError.value !== '') {
        return;
    }

    form.amount_minor = minor;

    void run(() => form.submit(target()), {
        fields: ['override.amount_minor', 'override.reason'],
        onSuccess: done,
    });
}

function remove(): void {
    void run(() => removeForm.submit(target()), {
        onSuccess: done,
    });
}
</script>

<template>
    <Dialog v-model:open="open">
        <DialogContent class="max-h-[calc(100dvh-2rem)] overflow-y-auto">
            <form class="space-y-6" @submit.prevent="save">
                <DialogHeader>
                    <DialogTitle>{{
                        t('Set the transfer by hand')
                    }}</DialogTitle>
                    <p class="text-sm font-medium break-words">{{ heading }}</p>
                    <DialogDescription>
                        {{
                            t(
                                'The calculated transfer is :amount. The transfer you set counts instead, and the reason is shown wherever the transfer is.',
                                {
                                    amount: formatMoney(transfer.calculated),
                                },
                            )
                        }}
                    </DialogDescription>
                </DialogHeader>

                <ApiActionAlert :message="message" />

                <div class="grid gap-2">
                    <Label for="override-amount">
                        {{
                            t('Transfer (:currency)', { currency: currency() })
                        }}
                    </Label>
                    <Input
                        id="override-amount"
                        v-model="amountText"
                        inputmode="decimal"
                        autocomplete="off"
                    />
                    <InputError
                        :message="amountError || fieldError('amount_minor')"
                    />
                </div>

                <div class="grid gap-2">
                    <Label for="override-reason">{{ t('Reason') }}</Label>
                    <Input
                        id="override-reason"
                        v-model="form.reason"
                        autocomplete="off"
                        maxlength="1000"
                    />
                    <InputError
                        :message="reasonError || fieldError('reason')"
                    />
                </div>

                <DialogFooter class="gap-2">
                    <Button
                        v-if="transfer.override"
                        type="button"
                        variant="outline"
                        :disabled="form.processing || removeForm.processing"
                        @click="remove"
                    >
                        {{ t('Use the calculated transfer') }}
                    </Button>
                    <Button
                        type="submit"
                        :disabled="form.processing || removeForm.processing"
                    >
                        {{ t('Save') }}
                    </Button>
                </DialogFooter>
            </form>
        </DialogContent>
    </Dialog>
</template>
