<script setup lang="ts">
import { router, useHttp } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import ApiActionAlert from '@/components/ApiActionAlert.vue';
import MonthField from '@/components/costs/MonthField.vue';
import BelowMinimums from '@/components/personal/debts/BelowMinimums.vue';
import LoanFields from '@/components/personal/debts/LoanFields.vue';
import MoveFields from '@/components/personal/debts/MoveFields.vue';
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
import { formatMoney } from '@/composables/useFormat';
import { useTranslate } from '@/composables/useTranslate';
import { isMonthKey } from '@/lib/costs';
import { amountText, planInForce } from '@/lib/debts';
import type { Debt } from '@/lib/debts';
import {
    MAX_LOANS,
    emptyLoan,
    loanFields,
    markMoved,
    minimumsOf,
    readLoans,
    readMoves,
} from '@/lib/loans';
import type { LoanInput, MovableDebt } from '@/lib/loans';
import { showFieldError } from '@/lib/showFieldError';
import { store } from '@/routes/personal-debt-loans';

/** More loans in a collected debt from a month on. A fixed payment stays as it is, so it is shown beside the new lowest amounts. */
const props = defineProps<{
    debt: Debt;
    /** The month to suggest. */
    suggested: string;
    /** The debts that can move into it, in any currency. */
    movable: MovableDebt[];
}>();

const open = defineModel<boolean>('open', { required: true });

const { t } = useTranslate();
const { message, run, clear } = useApiAction();

const month = ref('');
const loans = ref<LoanInput[]>([emptyLoan(1)]);
const moves = ref<string[]>([]);

const localErrors = ref<Record<string, string>>({});
const formElement = ref<HTMLFormElement | null>(null);

let body: Record<string, unknown> = {};
const form = useHttp({}).transform(() => body);

const errors = computed<Record<string, string | undefined>>(() => ({
    ...form.errors,
    ...localErrors.value,
}));

const plan = computed(() => planInForce(props.debt.plans, month.value));
/** The lowest amounts there are, as the server counts them, with those of the new loans. */
const minimums = computed(() => {
    const added = minimumsOf(loans.value, props.debt.currency);

    return added === null
        ? null
        : {
              minor: (props.debt.minimums?.minor ?? 0) + added,
              currency: props.debt.currency,
          };
});

watch(open, (isOpen) => {
    if (!isOpen) {
        return;
    }

    month.value = props.suggested;
    loans.value = [emptyLoan(1)];
    moves.value = [];
    localErrors.value = {};
    form.clearErrors();
    clear();
});

/** An error is about the loan in its place, so it goes when they change places. */
watch(
    () => loans.value.length,
    () => {
        localErrors.value = {};
        form.clearErrors();
    },
);

async function save(): Promise<void> {
    if (form.processing) {
        return;
    }

    const rows = markMoved(loans.value, moves.value);
    const read = readLoans(
        t,
        rows,
        props.debt.currency,
        plan.value?.way === 'minimum',
    );

    localErrors.value = {
        ...read.errors,
        ...readMoves(
            t,
            props.movable,
            moves.value,
            month.value,
            props.debt.currency,
        ),
        ...(isMonthKey(month.value) ? {} : { month: t('Choose a month.') }),
        ...(moves.value.length > 0 &&
        !rows.some(({ cameWithMove }) => cameWithMove)
            ? { moves: t('Choose at least one loan.') }
            : {}),
    };

    if (Object.keys(localErrors.value).length > 0) {
        await showFieldError(formElement.value);

        return;
    }

    body = {
        month: month.value,
        loans: read.loans,
        ...(moves.value.length > 0 ? { move_debt_ids: moves.value } : {}),
    };

    const saved = await run(() => form.submit(store({ debt: props.debt.id })), {
        fields: ['month', ...loanFields(loans.value.length)],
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
                        {{ t('Add a loan to :name', { name: debt.name }) }}
                    </DialogTitle>
                    <DialogDescription>
                        {{
                            t(
                                'Amounts are in :currency. Enter what the lender shows, without interest you have not paid yet.',
                                { currency: debt.currency },
                            )
                        }}
                    </DialogDescription>
                </DialogHeader>

                <ApiActionAlert :message="message" reveal />

                <LoanFields
                    id="new-loan"
                    v-model="loans"
                    :errors="errors"
                    :has-moves="moves.length > 0"
                    :max="MAX_LOANS - debt.loans.length"
                    :currency="debt.currency"
                />

                <div class="space-y-2">
                    <MonthField
                        id="new-loan-month"
                        v-model="month"
                        :label="t('Counts from')"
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

                <MoveFields
                    id="new-loan-move"
                    v-model:moves="moves"
                    v-model:loans="loans"
                    :movable="movable"
                    :currency="debt.currency"
                    :month="month"
                    :error="errors.moves"
                />

                <div
                    v-if="plan?.way === 'same'"
                    class="space-y-1 rounded-lg bg-muted/50 p-3 text-sm break-words"
                    data-testid="payment-stays"
                >
                    <p>
                        {{
                            t('The payment stays at :amount.', {
                                amount: amountText(t, plan.amount, 'month'),
                            })
                        }}
                        <template
                            v-if="
                                minimums &&
                                minimums.minor > 0 &&
                                minimums.minor <= plan.amount.minor
                            "
                        >
                            {{
                                t(
                                    'The lowest amounts of the loans come to :amount.',
                                    { amount: formatMoney(minimums) },
                                )
                            }}
                        </template>
                    </p>
                    <BelowMinimums
                        :amount="plan.amount.minor"
                        :minimums="minimums"
                    />
                </div>

                <DialogFooter>
                    <Button
                        type="submit"
                        :disabled="form.processing"
                        data-testid="save-loans"
                    >
                        {{ t('Add') }}
                    </Button>
                </DialogFooter>
            </form>
        </DialogContent>
    </Dialog>
</template>
