<script setup lang="ts">
import { router, useHttp } from '@inertiajs/vue3';
import { ref, watch } from 'vue';
import ApiActionAlert from '@/components/ApiActionAlert.vue';
import MonthField from '@/components/costs/MonthField.vue';
import TextField from '@/components/mortgage/TextField.vue';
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
import { formatDecimal } from '@/composables/useFormat';
import { useTranslate } from '@/composables/useTranslate';
import { isMonthKey } from '@/lib/costs';
import { RATE_LIMITS, amountError, rateError } from '@/lib/debts';
import type { Debt } from '@/lib/debts';
import { parseDecimalInput } from '@/lib/decimalInput';
import { moneyInputValue, parseMoneyInput } from '@/lib/parseMoneyInput';
import { showFieldError } from '@/lib/showFieldError';
import { store } from '@/routes/personal-debt-rates';

/** A new rate and fee of a debt from a month on. The payment stays as it is. */
const props = defineProps<{ debt: Debt; currentMonth: string }>();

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

const percent = ref('');
const fee = ref('');
const from = ref('');

watch(open, (isOpen) => {
    if (!isOpen) {
        return;
    }

    const latest = props.debt.rates.at(-1);

    percent.value = formatDecimal(latest?.percent ?? '');
    fee.value = moneyInputValue(latest?.fee.minor ?? 0, props.debt.currency);
    from.value = props.debt.counted_from ?? props.currentMonth;
    localErrors.value = {};
    form.clearErrors();
    clear();
});

async function save(): Promise<void> {
    if (form.processing) {
        return;
    }

    const rate = parseDecimalInput(percent.value, RATE_LIMITS);
    const feeMinor =
        fee.value.trim() === ''
            ? 0
            : parseMoneyInput(fee.value, props.debt.currency);
    const errors: Record<string, string> = {
        ...(rate === null ? { percent: rateError(t) } : {}),
        ...(feeMinor === null ? { fee_minor: amountError(t) } : {}),
        ...(isMonthKey(from.value) ? {} : { from: t('Choose a month.') }),
    };

    localErrors.value = errors;

    if (Object.keys(errors).length > 0) {
        await showFieldError(formElement.value);

        return;
    }

    body = { from: from.value, percent: rate, fee_minor: feeMinor };

    const saved = await run(() => form.submit(store({ debt: props.debt.id })), {
        fields: ['percent', 'fee_minor', 'from'],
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
                v-if="open"
                ref="formElement"
                class="space-y-5"
                @submit.prevent="save"
            >
                <DialogHeader>
                    <DialogTitle class="px-4 break-words sm:px-0">
                        {{ t('New interest of :name', { name: debt.name }) }}
                    </DialogTitle>
                    <DialogDescription>
                        {{
                            t(
                                'The payment stays as it is. Change that by itself if the lender does.',
                            )
                        }}
                    </DialogDescription>
                </DialogHeader>

                <ApiActionAlert :message="message" reveal />

                <TextField
                    id="rate-percent"
                    v-model="percent"
                    :label="t('Interest a year (%)')"
                    inputmode="decimal"
                    :error="errorOf('percent')"
                />
                <TextField
                    id="rate-fee"
                    v-model="fee"
                    :label="
                        t('Fee each payment (:currency)', {
                            currency: debt.currency,
                        })
                    "
                    inputmode="decimal"
                    :error="errorOf('fee_minor')"
                />
                <MonthField
                    id="rate-from"
                    v-model="from"
                    :label="t('Counts from')"
                    :error="errorOf('from')"
                />

                <DialogFooter>
                    <Button
                        type="submit"
                        :disabled="form.processing"
                        data-testid="save-rate"
                    >
                        {{ t('Save') }}
                    </Button>
                </DialogFooter>
            </form>
        </DialogContent>
    </Dialog>
</template>
