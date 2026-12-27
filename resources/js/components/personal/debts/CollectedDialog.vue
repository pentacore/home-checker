<script setup lang="ts">
import { router, useHttp } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import ApiActionAlert from '@/components/ApiActionAlert.vue';
import CategorySelect from '@/components/CategorySelect.vue';
import TextField from '@/components/mortgage/TextField.vue';
import CommentField from '@/components/personal/CommentField.vue';
import DebtSharedField from '@/components/personal/debts/DebtSharedField.vue';
import LoanFields from '@/components/personal/debts/LoanFields.vue';
import MoveFields from '@/components/personal/debts/MoveFields.vue';
import PlanFields from '@/components/personal/debts/PlanFields.vue';
import ReplacesField from '@/components/personal/debts/ReplacesField.vue';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Label } from '@/components/ui/label';
import { useApiAction } from '@/composables/useApiAction';
import { useTranslate } from '@/composables/useTranslate';
import { hasAmount, readPlan, replaceProblem } from '@/lib/debts';
import type { PlanInput, ReplaceablePayment } from '@/lib/debts';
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
import { shiftMonth } from '@/lib/months';
import { currencyCode } from '@/lib/personal';
import { showFieldError } from '@/lib/showFieldError';
import { store } from '@/routes/personal-collected-debts';
import type { CategoryResource } from '@/typefinder/resources';

/**
 * Adds loans that are paid together: each with what is owed on it, its interest and its lowest amount, and then one payment for
 * them all. Afterwards the debt is changed as any other, and its loans on its own page.
 */
const props = defineProps<{
    baseCurrency: string;
    currentMonth: string;
    /** The payments a new debt can take the place of. */
    replaceable: ReplaceablePayment[];
    /** The debts that can move into it. */
    movable: MovableDebt[];
    /** Those who see the whole page. */
    seenBy: string[];
    categories: CategoryResource[];
    /** The category a new debt starts with. */
    startCategory: number | null;
}>();

const open = defineModel<boolean>('open', { required: true });

const { t } = useTranslate();
const { message, run, clear } = useApiAction();

const emptyPlan = (): PlanInput => ({
    way: 'same',
    amount: '',
    percent: '',
    interval: 'month',
    dueFrom: '',
    purchases: '',
});

const name = ref('');
const currencyText = ref('');
const loans = ref<LoanInput[]>([emptyLoan(1)]);
const isPaid = ref(false);
const plan = ref<PlanInput>(emptyPlan());
const moves = ref<string[]>([]);
const replaces = ref<string | null>(null);
const category = ref<number | null>(null);
const comment = ref('');
const shared = ref(false);

const localErrors = ref<Record<string, string>>({});
const formElement = ref<HTMLFormElement | null>(null);

let body: Record<string, unknown> = {};
const form = useHttp({}).transform(() => body);

const errors = computed<Record<string, string | undefined>>(() => ({
    ...form.errors,
    ...localErrors.value,
}));

const currency = computed(
    () => currencyCode(currencyText.value) ?? props.baseCurrency,
);
/** The month the debt counts from: the next one when this month's payment is made. */
const month = computed(() =>
    isPaid.value ? shiftMonth(props.currentMonth, 1) : props.currentMonth,
);
/** Why the payment that is picked cannot be replaced; null when it can, and while the currency is not a code, which its own field says. */
const replacesError = computed(() =>
    currencyCode(currencyText.value) === null
        ? null
        : replaceProblem(t, props.replaceable, replaces.value, currency.value),
);
const minimums = computed(() => {
    const minor = minimumsOf(loans.value, currency.value);

    return minor === null ? null : { minor, currency: currency.value };
});

watch(open, (isOpen) => {
    if (!isOpen) {
        return;
    }

    name.value = '';
    currencyText.value = props.baseCurrency;
    loans.value = [emptyLoan(1)];
    isPaid.value = false;
    plan.value = emptyPlan();
    moves.value = [];
    replaces.value = null;
    category.value = props.startCategory;
    comment.value = '';
    shared.value = false;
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

/** What to send, or null with the reasons in localErrors. */
function read(): Record<string, unknown> | null {
    const typedName = name.value.trim();
    const code = currencyCode(currencyText.value);
    const rows = markMoved(loans.value, moves.value);
    const readRows = readLoans(
        t,
        rows,
        currency.value,
        plan.value.way === 'minimum',
    );
    const payment = readPlan(t, 'collected', currency.value, plan.value);

    localErrors.value = {
        ...(typedName === '' ? { name: t('Enter a name.') } : {}),
        ...(code === null
            ? { currency: t('Enter a currency code like SEK.') }
            : {}),
        ...readRows.errors,
        ...payment.errors,
        ...readMoves(
            t,
            props.movable,
            moves.value,
            month.value,
            currency.value,
        ),
        ...(moves.value.length > 0 &&
        !rows.some(({ cameWithMove }) => cameWithMove)
            ? { moves: t('Choose at least one loan.') }
            : {}),
        // Said at the choice as long as it is so.
        ...(replacesError.value === null
            ? {}
            : { replaces: replacesError.value }),
    };

    if (Object.keys(localErrors.value).length > 0) {
        return null;
    }

    return {
        name: typedName,
        currency: code,
        month: month.value,
        loans: readRows.loans,
        ...payment.body,
        comment: comment.value.trim() === '' ? null : comment.value,
        ...(category.value === props.startCategory
            ? {}
            : { category_id: category.value }),
        ...(shared.value ? { shared: true } : {}),
        ...(replaces.value === null
            ? {}
            : { replaces_payment_id: replaces.value }),
        ...(moves.value.length > 0 ? { move_debt_ids: moves.value } : {}),
    };
}

async function save(): Promise<void> {
    if (form.processing) {
        return;
    }

    const typed = read();

    if (typed === null) {
        await showFieldError(formElement.value);

        return;
    }

    body = typed;

    const saved = await run(() => form.submit(store()), {
        fields: [
            'name',
            'currency',
            ...loanFields(loans.value.length),
            'way',
            ...(hasAmount(plan.value.way) ? ['amount_minor'] : []),
            ...(replaces.value === null ? [] : ['replaces_payment_id']),
            'category_id',
            'comment',
            'shared',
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
        <DialogContent class="max-h-[calc(100dvh-2rem)] overflow-y-auto">
            <form
                ref="formElement"
                class="min-w-0 space-y-5"
                @submit.prevent="save"
            >
                <DialogHeader>
                    <DialogTitle class="px-4 break-words sm:px-0">
                        {{ t('Add collected loans') }}
                    </DialogTitle>
                    <DialogDescription>
                        {{ t('Several loans with one payment together') }}.
                    </DialogDescription>
                </DialogHeader>

                <ApiActionAlert :message="message" reveal />

                <div class="grid grid-cols-[1fr_6rem] gap-4">
                    <TextField
                        id="collected-name"
                        v-model="name"
                        class="content-start"
                        :label="t('Name')"
                        :error="errors.name"
                    />
                    <TextField
                        id="collected-currency"
                        v-model="currencyText"
                        class="content-start"
                        :label="t('Currency')"
                        :error="errors.currency"
                    />
                </div>

                <section class="space-y-3">
                    <div class="space-y-1">
                        <h3 class="text-sm font-medium">{{ t('Loans') }}</h3>
                        <p class="text-sm text-muted-foreground">
                            {{
                                t(
                                    'Enter what the lender shows for each loan, without interest you have not paid yet. The lowest amount is what must be paid on it each month. Leave it empty if there is none.',
                                )
                            }}
                        </p>
                    </div>
                    <LoanFields
                        id="collected-loan"
                        v-model="loans"
                        :errors="errors"
                        :has-moves="moves.length > 0"
                        :max="MAX_LOANS"
                        :currency="currency"
                    />
                </section>

                <div class="flex items-start gap-3">
                    <Checkbox
                        id="collected-paid"
                        v-model="isPaid"
                        class="mt-0.5"
                    />
                    <Label for="collected-paid" class="leading-snug">
                        {{ t("I have made this month's payment") }}
                    </Label>
                </div>

                <PlanFields
                    id="collected-plan"
                    v-model="plan"
                    kind="collected"
                    :currency="currency"
                    :due-label="t('Next payment')"
                    :asks-interval="false"
                    :minimums="minimums"
                    :errors="errors"
                />

                <MoveFields
                    id="collected-move"
                    v-model:moves="moves"
                    v-model:loans="loans"
                    :movable="movable"
                    :currency="currency"
                    :month="month"
                    :error="errors.moves"
                />

                <ReplacesField
                    id="collected-replaces"
                    v-model="replaces"
                    :payments="replaceable"
                    :currency="currency"
                    :error="replacesError ?? errors.replaces_payment_id"
                />

                <CategorySelect
                    id="collected-category"
                    v-model="category"
                    :categories="categories"
                    :error="errors.category_id"
                />

                <CommentField
                    id="collected-comment"
                    v-model="comment"
                    :label="t('Comment')"
                    :error="errors.comment"
                />

                <DebtSharedField
                    id="collected-shared"
                    v-model="shared"
                    :error="errors.shared"
                />

                <p
                    v-if="seenBy.length > 0"
                    class="rounded-lg bg-muted/50 p-3 text-sm break-words"
                    data-testid="seen-by"
                >
                    {{
                        t(
                            'Sees your whole page, and so this debt too: :names.',
                            { names: seenBy.join(', ') },
                        )
                    }}
                </p>

                <DialogFooter>
                    <Button
                        type="submit"
                        :disabled="form.processing"
                        data-testid="save-collected"
                    >
                        {{ t('Add') }}
                    </Button>
                </DialogFooter>
            </form>
        </DialogContent>
    </Dialog>
</template>
