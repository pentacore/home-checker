<script setup lang="ts">
import { router, useHttp } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import ApiActionAlert from '@/components/ApiActionAlert.vue';
import MonthField from '@/components/costs/MonthField.vue';
import TextField from '@/components/mortgage/TextField.vue';
import ChoiceField from '@/components/personal/ChoiceField.vue';
import InstalmentDialog from '@/components/personal/debts/InstalmentDialog.vue';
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
import { formatDecimal, formatMonth } from '@/composables/useFormat';
import { useTranslate } from '@/composables/useTranslate';
import { isMonthKey } from '@/lib/costs';
import { RATE_LIMITS, amountError, inForce, rateError } from '@/lib/debts';
import type { Debt } from '@/lib/debts';
import { parseDecimalInput } from '@/lib/decimalInput';
import { startOf } from '@/lib/loans';
import type { UsedInstalment } from '@/lib/loans';
import { moneyInputValue, parseMoneyInput } from '@/lib/parseMoneyInput';
import { showFieldError } from '@/lib/showFieldError';
import { store } from '@/routes/personal-debt-loan-terms';

/**
 * The interest and the lowest amount of a loan from a month on, starting from those in force then. The payment stays as it is,
 * and so do the terms entered for later months.
 */
const props = defineProps<{
    debt: Debt;
    currentMonth: string;
    /** The loan to start with; null for the first that is not paid off. */
    loanId: string | null;
}>();

const open = defineModel<boolean>('open', { required: true });

const { t } = useTranslate();
const { message, run, clear } = useApiAction();

const localErrors = ref<Record<string, string>>({});
const formElement = ref<HTMLFormElement | null>(null);

let body: Record<string, unknown> = {};
const form = useHttp({}).transform(() => body);

const errorOf = (field: string): string | undefined =>
    localErrors.value[field] ??
    (form.errors as Record<string, string | undefined>)[field];

const chosen = ref('');
const percent = ref('');
const minimum = ref('');
const from = ref('');
/** What was suggested last: anything else is typed by the person, and stays. */
const suggested = ref({ percent: '', minimum: '' });
/** The month that was suggested last. */
const suggestedFrom = ref('');

const choices = computed(() =>
    props.debt.loans.filter(
        ({ id, is_cleared }) => !is_cleared || id === props.loanId,
    ),
);
const loan = computed(
    () => props.debt.loans.find(({ id }) => id === chosen.value) ?? null,
);
const later = computed(() =>
    (loan.value?.terms ?? [])
        .filter((terms) => terms.from > from.value)
        .map((terms) => formatMonth(terms.from))
        .join(', '),
);

function suggestion(): { percent: string; minimum: string } {
    const terms = inForce(loan.value?.terms ?? [], from.value);

    return {
        percent: formatDecimal(terms?.percent ?? ''),
        minimum: moneyInputValue(
            terms?.minimum.minor ?? 0,
            props.debt.currency,
        ),
    };
}

/** The month the debt counts from, or the first of a loan that starts later. */
function suggestMonth(): void {
    const next = props.debt.counted_from ?? props.currentMonth;
    const start = loan.value === null ? next : startOf(loan.value);

    suggestedFrom.value = start > next ? start : next;
    from.value = suggestedFrom.value;
}

function suggest(): void {
    suggested.value = suggestion();
    percent.value = suggested.value.percent;
    minimum.value = suggested.value.minimum;
}

watch(open, (isOpen) => {
    if (!isOpen) {
        return;
    }

    chosen.value = props.loanId ?? choices.value[0]?.id ?? '';
    suggestMonth();
    suggest();
    localErrors.value = {};
    form.clearErrors();
    clear();
});

/** What was typed was about the other loan. */
watch(chosen, () => {
    // A month the person chose stays, unless the loan starts after it.
    if (
        from.value === suggestedFrom.value ||
        (loan.value !== null && from.value < startOf(loan.value))
    ) {
        suggestMonth();
    }

    suggest();
    localErrors.value = {};
    form.clearErrors();
});

watch(from, (month) => {
    if (!isMonthKey(month)) {
        return;
    }

    const before = suggested.value;
    const next = suggestion();

    percent.value =
        percent.value === before.percent ? next.percent : percent.value;
    minimum.value =
        minimum.value === before.minimum ? next.minimum : minimum.value;
    suggested.value = next;
});

/** Fills in what was worked out, as if it was typed. */
function use(figures: UsedInstalment): void {
    percent.value = figures.percent;
    minimum.value = figures.minimum;
}

async function save(): Promise<void> {
    if (loan.value === null || form.processing) {
        return;
    }

    const rate = parseDecimalInput(percent.value, RATE_LIMITS);
    const minor =
        minimum.value.trim() === ''
            ? 0
            : parseMoneyInput(minimum.value, props.debt.currency);

    localErrors.value = {
        ...(rate === null ? { percent: rateError(t) } : {}),
        ...(minor === null ? { minimum_minor: amountError(t) } : {}),
        ...(isMonthKey(from.value) ? {} : { from: t('Choose a month.') }),
    };

    if (Object.keys(localErrors.value).length > 0) {
        await showFieldError(formElement.value);

        return;
    }

    body = { from: from.value, percent: rate, minimum_minor: minor };

    const target = store({ debt: props.debt.id, debtLoan: loan.value.id });
    const saved = await run(() => form.submit(target), {
        fields: ['percent', 'minimum_minor', 'from'],
        onSuccess: () => {
            open.value = false;
            router.reload();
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
                class="min-w-0 space-y-5"
                @submit.prevent="save"
            >
                <DialogHeader>
                    <DialogTitle class="px-4 break-words sm:px-0">
                        {{
                            choices.length > 1 || !loan
                                ? t('New interest or lowest amount')
                                : t('New interest or lowest amount of :name', {
                                      name: loan.name,
                                  })
                        }}
                    </DialogTitle>
                    <DialogDescription>
                        {{
                            t(
                                'It counts from the month you choose. A fixed payment stays as it is.',
                            )
                        }}
                    </DialogDescription>
                </DialogHeader>

                <ApiActionAlert :message="message" reveal />

                <ChoiceField
                    v-if="choices.length > 1"
                    id="terms-loan"
                    v-model="chosen"
                    :label="t('Loan')"
                    :choices="
                        choices.map(({ id, name }) => ({
                            value: id,
                            label: name,
                        }))
                    "
                />
                <TextField
                    id="terms-percent"
                    v-model="percent"
                    :label="t('Interest a year (%)')"
                    inputmode="decimal"
                    :error="errorOf('percent')"
                />
                <div class="grid min-w-0 gap-2">
                    <TextField
                        id="terms-minimum"
                        v-model="minimum"
                        :label="
                            t('Lowest amount each month (:currency)', {
                                currency: debt.currency,
                            })
                        "
                        inputmode="decimal"
                        :hint="t('0 if there is none.')"
                        :error="errorOf('minimum_minor')"
                    />
                    <InstalmentDialog
                        id="terms-instalment"
                        :currency="debt.currency"
                        :percent="percent"
                        @use="use"
                    />
                </div>
                <MonthField
                    id="terms-from"
                    v-model="from"
                    :label="t('Counts from')"
                    :error="errorOf('from')"
                />
                <p
                    v-if="later"
                    class="text-sm break-words text-amber-700 dark:text-amber-300"
                    data-testid="later-terms"
                >
                    {{
                        t(
                            'You have also entered interest from: :months. It stays, and takes over then.',
                            { months: later },
                        )
                    }}
                </p>

                <DialogFooter>
                    <Button
                        type="submit"
                        :disabled="form.processing"
                        data-testid="save-terms"
                    >
                        {{ t('Save') }}
                    </Button>
                </DialogFooter>
            </form>
        </DialogContent>
    </Dialog>
</template>
