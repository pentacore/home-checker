<script setup lang="ts">
import { router, useHttp } from '@inertiajs/vue3';
import { computed, nextTick, ref, watch } from 'vue';
import ApiActionAlert from '@/components/ApiActionAlert.vue';
import MonthField from '@/components/costs/MonthField.vue';
import InputError from '@/components/InputError.vue';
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
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useApiAction } from '@/composables/useApiAction';
import { formatMoney, formatMonth } from '@/composables/useFormat';
import { useTranslate } from '@/composables/useTranslate';
import { isMonthKey } from '@/lib/costs';
import { borrowedIn, keepTyped } from '@/lib/debts';
import type { Debt } from '@/lib/debts';
import {
    forecastIn,
    loanForecastFor,
    readBalances,
    startOf,
} from '@/lib/loans';
import type { LoanBalanceBody } from '@/lib/loans';
import { parseMoneyInput } from '@/lib/parseMoneyInput';
import { showFieldError } from '@/lib/showFieldError';
import { store } from '@/routes/personal-debt-loan-balances';

/**
 * What is really owed on the loans of a debt in a month, all in one go: each beside what the forecast has, so that one sees
 * whether they differ. All that is typed is saved, or nothing. A loan that starts after the month has no balance in it.
 */
const props = defineProps<{
    debt: Debt;
    /** The month to suggest. */
    suggested: string;
}>();

const open = defineModel<boolean>('open', { required: true });

const { t } = useTranslate();
const { message, run, clear } = useApiAction();

const month = ref('');
/** What is typed, by the id of the loan. */
const typed = ref<Record<string, string>>({});
/** What is typed as newly borrowed, by the id of the loan. */
const borrowed = ref<Record<string, string>>({});
const showsCleared = ref(false);

const localErrors = ref<Record<string, string>>({});
const formElement = ref<HTMLFormElement | null>(null);

let body: { month: string; balances: LoanBalanceBody[] } = {
    month: '',
    balances: [],
};
const form = useHttp({}).transform(() => body);

const cleared = computed(() =>
    props.debt.loans.filter((loan) => loan.is_cleared),
);
const shown = computed(() => [
    ...props.debt.loans.filter((loan) => !loan.is_cleared),
    ...(showsCleared.value ? cleared.value : []),
]);
const rows = computed(() =>
    shown.value.map((loan) => {
        const startsIn =
            isMonthKey(month.value) && startOf(loan) > month.value
                ? formatMonth(startOf(loan))
                : null;
        const isTyped = (typed.value[loan.id] ?? '').trim() !== '';
        const balance = parseMoneyInput(
            typed.value[loan.id] ?? '',
            props.debt.currency,
        );
        const compared = loanForecastFor(props.debt, loan, month.value);

        return {
            id: loan.id,
            name: loan.name,
            forecast: forecastIn(props.debt, loan, month.value),
            /** What a balance above the forecast is compared with; null when there is nothing to ask. */
            above:
                balance !== null &&
                compared !== null &&
                balance > compared.minor
                    ? { forecast: compared, balance }
                    : null,
            /** Null once it has started. */
            startsIn,
            /** What is typed for a loan that has not started is not dropped without a word, and can be cleared. */
            tooEarly:
                startsIn !== null && isTyped
                    ? t('The loan has not started. Choose :month or later.', {
                          month: startsIn,
                      })
                    : null,
        };
    }),
);

/** By the id of the loan: the API goes by the place among those that were sent. */
const errors = computed<Record<string, string | undefined>>(() => {
    const given = form.errors as Record<string, string | undefined>;

    return {
        month: given.month,
        balances: given.balances,
        ...Object.fromEntries(
            body.balances.flatMap(({ loan_id }, index) => [
                [loan_id, given[`balances.${index}.balance_minor`]],
                [
                    `borrowed.${loan_id}`,
                    given[`balances.${index}.borrowed_minor`],
                ],
            ]),
        ),
        ...localErrors.value,
        ...Object.fromEntries(
            rows.value
                .filter(({ tooEarly }) => tooEarly !== null)
                .map(({ id, tooEarly }) => [id, tooEarly ?? undefined]),
        ),
    };
});

const fieldId = (id: string): string => `loan-balance-${id}`;

const focusOn = (loan: { id: string } | undefined): void =>
    document.getElementById(fieldId(loan?.id ?? ''))?.focus();

/** Saved without it, a correction would take away what the balances of a month have as borrowed. */
const storedBorrowed = (of: string): Record<string, string> =>
    Object.fromEntries(
        props.debt.loans.map(({ id, balances }) => [
            id,
            borrowedIn(balances, of),
        ]),
    );

watch(month, (now, before) => {
    const storedBefore = storedBorrowed(before);

    borrowed.value = Object.fromEntries(
        Object.entries(storedBorrowed(now)).map(([id, stored]) => [
            id,
            keepTyped(borrowed.value[id] ?? '', storedBefore[id] ?? '', stored),
        ]),
    );
});

watch(open, (isOpen) => {
    if (!isOpen) {
        return;
    }

    month.value = props.suggested;
    typed.value = {};
    borrowed.value = storedBorrowed(props.suggested);
    // With nothing left on any of them, they are what there is to correct.
    showsCleared.value = cleared.value.length === props.debt.loans.length;
    localErrors.value = {};
    form.clearErrors();
    clear();
});

/** The first amount rather than the month, which is seldom changed. */
function focusFirst(event: Event): void {
    event.preventDefault();
    focusOn(rows.value.find(({ startsIn }) => startsIn === null));
}

function showCleared(): void {
    showsCleared.value = true;
    void nextTick(() => focusOn(cleared.value[0]));
}

async function save(): Promise<void> {
    if (form.processing) {
        return;
    }

    const read = readBalances(
        t,
        rows.value.map(({ id, above }) => ({
            id,
            balance: typed.value[id] ?? '',
            borrowed: above === null ? '' : (borrowed.value[id] ?? ''),
        })),
        props.debt.currency,
    );

    localErrors.value = {
        ...read.errors,
        ...(isMonthKey(month.value) ? {} : { month: t('Choose a month.') }),
    };

    if (
        Object.keys(localErrors.value).length > 0 ||
        rows.value.some(({ tooEarly }) => tooEarly !== null)
    ) {
        await showFieldError(formElement.value);

        return;
    }

    body = { month: month.value, balances: read.balances };

    const saved = await run(() => form.submit(store({ debt: props.debt.id })), {
        fields: [
            'month',
            'balances',
            ...read.balances.flatMap((_balance, index) => [
                `balances.${index}.balance_minor`,
                `balances.${index}.borrowed_minor`,
            ]),
        ],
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
        <DialogContent
            class="max-h-[calc(100dvh-2rem)] overflow-y-auto"
            @open-auto-focus="focusFirst"
        >
            <form
                ref="formElement"
                class="min-w-0 space-y-5"
                @submit.prevent="save"
            >
                <DialogHeader>
                    <DialogTitle class="px-4 break-words sm:px-0">
                        {{ t('New balances of :name', { name: debt.name }) }}
                    </DialogTitle>
                    <DialogDescription>
                        {{
                            t(
                                'Enter what the lender shows, without interest you have not paid yet. A loan you leave empty goes on as it was, and 0 means that it is paid off.',
                            )
                        }}
                    </DialogDescription>
                </DialogHeader>

                <ApiActionAlert :message="message" reveal />

                <div class="space-y-2">
                    <MonthField
                        id="loan-balances-month"
                        v-model="month"
                        :label="t('Month')"
                        :error="errors.month"
                    />
                    <p class="text-sm text-muted-foreground">
                        {{
                            t(
                                "It is what you owe before that month's payment. If you have paid already, choose the next month.",
                            )
                        }}
                    </p>
                </div>

                <div class="space-y-4">
                    <div
                        v-for="row in rows"
                        :key="row.id"
                        class="grid gap-x-4 gap-y-2 sm:grid-cols-[1fr_12rem] sm:items-start"
                        :data-balance="row.name"
                    >
                        <div
                            class="flex min-w-0 flex-wrap items-baseline justify-between gap-x-3 gap-y-1 sm:flex-col"
                        >
                            <Label
                                :for="fieldId(row.id)"
                                class="min-w-0 leading-snug break-words"
                            >
                                {{ row.name }}
                            </Label>
                            <p
                                v-if="row.startsIn || row.forecast"
                                :id="`${fieldId(row.id)}-forecast`"
                                class="text-xs text-muted-foreground tabular-nums"
                            >
                                {{
                                    row.startsIn
                                        ? t('starts in :month', {
                                              month: row.startsIn,
                                          })
                                        : row.forecast &&
                                          t('forecast :amount', {
                                              amount: formatMoney(row.forecast),
                                          })
                                }}
                            </p>
                        </div>
                        <div class="grid min-w-0 gap-2">
                            <Input
                                :id="fieldId(row.id)"
                                :model-value="typed[row.id] ?? ''"
                                inputmode="decimal"
                                autocomplete="off"
                                :disabled="
                                    row.startsIn !== null &&
                                    row.tooEarly === null
                                "
                                :aria-invalid="
                                    errors[row.id] ? 'true' : undefined
                                "
                                :aria-describedby="
                                    [
                                        row.startsIn || row.forecast
                                            ? `${fieldId(row.id)}-forecast`
                                            : null,
                                        errors[row.id]
                                            ? `${fieldId(row.id)}-error`
                                            : null,
                                    ]
                                        .filter((id) => id !== null)
                                        .join(' ') || undefined
                                "
                                @update:model-value="
                                    typed[row.id] = String($event)
                                "
                            />
                            <InputError
                                :id="`${fieldId(row.id)}-error`"
                                :message="errors[row.id]"
                            />
                        </div>
                        <BorrowedField
                            v-if="row.above"
                            :id="`${fieldId(row.id)}-borrowed`"
                            class="sm:col-span-2"
                            :model-value="borrowed[row.id] ?? ''"
                            :forecast="row.above.forecast"
                            :balance="row.above.balance"
                            :error="errors[`borrowed.${row.id}`]"
                            @update:model-value="borrowed[row.id] = $event"
                        />
                    </div>
                    <InputError :message="errors.balances" role="alert" />
                    <Button
                        v-if="!showsCleared && cleared.length > 0"
                        type="button"
                        variant="link"
                        size="sm"
                        class="h-auto p-0"
                        data-testid="show-cleared"
                        @click="showCleared"
                    >
                        {{
                            t('Show those that are paid off (:count)', {
                                count: cleared.length,
                            })
                        }}
                    </Button>
                </div>

                <DialogFooter>
                    <Button
                        type="submit"
                        :disabled="form.processing"
                        data-testid="save-balances"
                    >
                        {{ t('Save') }}
                    </Button>
                </DialogFooter>
            </form>
        </DialogContent>
    </Dialog>
</template>
