<script setup lang="ts">
import { router, useHttp } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import ApiActionAlert from '@/components/ApiActionAlert.vue';
import MonthField from '@/components/costs/MonthField.vue';
import TextField from '@/components/mortgage/TextField.vue';
import BorrowedField from '@/components/personal/debts/BorrowedField.vue';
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
import type { MoneyAmount } from '@/composables/useFormat';
import { useTranslate } from '@/composables/useTranslate';
import { isMonthKey } from '@/lib/costs';
import { amountError, keepTyped } from '@/lib/debts';
import { parseMoneyInput } from '@/lib/parseMoneyInput';
import { showFieldError } from '@/lib/showFieldError';
import { store } from '@/routes/personal-debt-balances';

/**
 * What is really owed on a debt in a month: the new bill of a card, or what the lender says. The forecast goes on from it.
 */
const props = defineProps<{
    debt: {
        id: string;
        name: string;
        currency: string;
        isCard: boolean;
    } | null;
    /** The month to suggest. */
    suggested: string;
    /** What the forecast has in a month, for a debt on which more can be borrowed. */
    forecastFor?: (month: string) => MoneyAmount | null;
    /** What the balance of a month has as borrowed, as the field holds it. Saved without it, a correction would take it away. */
    borrowedFor?: (month: string) => string;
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

const month = ref('');
const balance = ref('');
const borrowed = ref('');

/** What a balance above the forecast is compared with; null when there is nothing to ask. */
const above = computed(() => {
    const { debt } = props;
    const forecast = props.forecastFor?.(month.value) ?? null;
    const minor =
        debt === null ? null : parseMoneyInput(balance.value, debt.currency);

    return debt?.isCard !== false ||
        forecast === null ||
        minor === null ||
        minor <= forecast.minor
        ? null
        : { forecast, balance: minor };
});

const storedBorrowed = (of: string): string => props.borrowedFor?.(of) ?? '';

watch(month, (now, before) => {
    borrowed.value = keepTyped(
        borrowed.value,
        storedBorrowed(before),
        storedBorrowed(now),
    );
});

watch(open, (isOpen) => {
    if (!isOpen) {
        return;
    }

    month.value = props.suggested;
    balance.value = '';
    borrowed.value = storedBorrowed(props.suggested);
    localErrors.value = {};
    form.clearErrors();
    clear();
});

async function save(): Promise<void> {
    const debt = props.debt;

    if (debt === null || form.processing) {
        return;
    }

    const minor = parseMoneyInput(balance.value, debt.currency);
    const asksBorrowed = above.value !== null;
    const added =
        asksBorrowed && borrowed.value.trim() !== ''
            ? parseMoneyInput(borrowed.value, debt.currency)
            : undefined;
    const errors: Record<string, string> = {
        ...(minor === null ? { balance_minor: amountError(t) } : {}),
        ...(added === null ? { borrowed_minor: amountError(t) } : {}),
        ...(isMonthKey(month.value) ? {} : { month: t('Choose a month.') }),
    };

    localErrors.value = errors;

    if (Object.keys(errors).length > 0) {
        await showFieldError(formElement.value);

        return;
    }

    body = {
        month: month.value,
        balance_minor: minor,
        ...(added === undefined ? {} : { borrowed_minor: added }),
    };

    const saved = await run(() => form.submit(store({ debt: debt.id })), {
        fields: [
            'month',
            'balance_minor',
            ...(asksBorrowed ? ['borrowed_minor'] : []),
        ],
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
                        {{ t('New balance of :name', { name: debt.name }) }}
                    </DialogTitle>
                    <DialogDescription>
                        {{
                            debt.isCard
                                ? t(
                                      'Enter the whole bill, with interest and fees. The forecast goes on from there.',
                                  )
                                : t(
                                      'Enter what the lender shows as the debt, without interest you have not paid yet. The forecast goes on from there.',
                                  )
                        }}
                    </DialogDescription>
                </DialogHeader>

                <ApiActionAlert :message="message" reveal />

                <TextField
                    id="balance-amount"
                    v-model="balance"
                    :label="
                        t('What you owe (:currency)', {
                            currency: debt.currency,
                        })
                    "
                    inputmode="decimal"
                    :error="errorOf('balance_minor')"
                />
                <BorrowedField
                    v-if="above"
                    id="balance-borrowed"
                    v-model="borrowed"
                    :forecast="above.forecast"
                    :balance="above.balance"
                    :error="errorOf('borrowed_minor')"
                />
                <div class="space-y-2">
                    <MonthField
                        id="balance-month"
                        v-model="month"
                        :label="t('Month')"
                        :error="errorOf('month')"
                    />
                    <p class="text-sm text-muted-foreground">
                        {{
                            t(
                                "It is what you owe before that month's payment. If you have paid already, choose the next month.",
                            )
                        }}
                    </p>
                </div>

                <DialogFooter>
                    <Button
                        type="submit"
                        :disabled="form.processing"
                        data-testid="save-balance"
                    >
                        {{ t('Save') }}
                    </Button>
                </DialogFooter>
            </form>
        </DialogContent>
    </Dialog>
</template>
