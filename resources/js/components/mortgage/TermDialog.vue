<script setup lang="ts">
import { router, useHttp } from '@inertiajs/vue3';
import { ref, watch } from 'vue';
import ApiActionAlert from '@/components/ApiActionAlert.vue';
import TextField from '@/components/mortgage/TextField.vue';
import { Alert, AlertDescription } from '@/components/ui/alert';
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
import { firstOfMonth, isMonthKey, monthOf } from '@/lib/costs';
import { parseDecimalInput } from '@/lib/decimalInput';
import { isPercentInRange, trimDecimal } from '@/lib/mortgage';
import { moneyInputValue, parseMoneyInput } from '@/lib/parseMoneyInput';
import { store } from '@/routes/mortgage-part-terms';
import type { MortgagePartResource } from '@/typefinder/resources';

/**
 * Adds a term to a loan part: a new rate and a new amortisation from a month on. A term is never edited, so the
 * months before it keep the rate they had; the history of the part stays what it was.
 */
const props = defineProps<{
    part: MortgagePartResource | null;
    currency: string;
    currentMonth: string;
}>();

const open = defineModel<boolean>('open', { required: true });

const { t } = useTranslate();
const { message, run, clear } = useApiAction();

const month = ref('');
const rateText = ref('');
const amortisationText = ref('');
const errors = ref<Record<string, string>>({});

const form = useHttp({});

// The form starts from the term in force, so a change is a matter of editing one field.
watch(open, (isOpen) => {
    const part = props.part;

    if (!isOpen || part === null) {
        return;
    }

    month.value = props.currentMonth;
    rateText.value = part.current_term
        ? trimDecimal(part.current_term.rate)
        : '';
    amortisationText.value = part.current_term
        ? moneyInputValue(
              part.current_term.monthly_amortisation.minor,
              props.currency,
          )
        : '';
    errors.value = {};
    form.clearErrors();
    clear();
});

const errorOf = (field: string): string | undefined =>
    errors.value[field] ||
    (form.errors as Record<string, string | undefined>)[field];

function save(): void {
    const part = props.part;

    if (part === null) {
        return;
    }

    const found: Record<string, string> = {};
    const rate = parseDecimalInput(rateText.value, { whole: 3, decimals: 4 });
    const amortisation = parseMoneyInput(
        amortisationText.value,
        props.currency,
    );

    if (!isMonthKey(month.value)) {
        found.valid_from = t('Choose a month.');
    } else if (month.value < monthOf(part.opening_month)) {
        found.valid_from = t(
            'A term cannot start before the part opens, :month.',
            {
                month: formatMonth(part.opening_month),
            },
        );
    }

    if (rate === null || !isPercentInRange(rate)) {
        found.rate = t(
            'Enter a rate like 2,95, from 0 to 100 with at most 4 decimals.',
        );
    }

    if (amortisation === null) {
        found.monthly_amortisation_minor = t(
            'Enter an amount like 12 500 or 12500,50, with at most the decimals the currency has.',
        );
    }

    errors.value = found;

    if (Object.keys(found).length > 0) {
        return;
    }

    void run(
        () =>
            form
                .transform(() => ({
                    valid_from: firstOfMonth(month.value),
                    rate,
                    monthly_amortisation_minor: amortisation,
                }))
                .submit(store({ part })),
        {
            fields: ['valid_from', 'rate', 'monthly_amortisation_minor'],
            onSuccess: () => {
                open.value = false;
                router.reload();
            },
        },
    );
}
</script>

<template>
    <Dialog v-model:open="open">
        <DialogContent class="max-h-[calc(100dvh-2rem)] overflow-y-auto">
            <form v-if="part" class="space-y-5" @submit.prevent="save">
                <DialogHeader>
                    <DialogTitle class="break-words">
                        {{ t('New term for :name', { name: part.name }) }}
                    </DialogTitle>
                    <DialogDescription>
                        {{
                            t(
                                'The new rate and amortisation count from the month you choose. Earlier months keep what they had: history is kept, and a term is never edited. A part has one term a month.',
                            )
                        }}
                    </DialogDescription>
                </DialogHeader>

                <ApiActionAlert :message="message" />

                <TextField
                    id="term-month"
                    v-model="month"
                    type="month"
                    placeholder="2026-12"
                    :label="t('Valid from')"
                    :error="errorOf('valid_from')"
                />
                <div class="grid gap-4 sm:grid-cols-2">
                    <TextField
                        id="term-rate"
                        v-model="rateText"
                        inputmode="decimal"
                        :label="t('Interest rate (% a year)')"
                        :error="errorOf('rate')"
                    />
                    <TextField
                        id="term-amortisation"
                        v-model="amortisationText"
                        inputmode="decimal"
                        :label="
                            t('Amortisation each month (:currency)', {
                                currency,
                            })
                        "
                        :error="errorOf('monthly_amortisation_minor')"
                    />
                </div>

                <Alert>
                    <AlertDescription>
                        {{
                            t(
                                'This changes the forecast from that month on. A month you have closed keeps the cost line it closed with.',
                            )
                        }}
                    </AlertDescription>
                </Alert>

                <DialogFooter>
                    <Button
                        type="submit"
                        :disabled="form.processing"
                        data-testid="save-term"
                    >
                        {{ t('Add the term') }}
                    </Button>
                </DialogFooter>
            </form>
        </DialogContent>
    </Dialog>
</template>
