<script setup lang="ts">
import { router, useHttp } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import ApiActionAlert from '@/components/ApiActionAlert.vue';
import CategorySelect from '@/components/CategorySelect.vue';
import InputError from '@/components/InputError.vue';
import TextField from '@/components/mortgage/TextField.vue';
import AmountFields from '@/components/personal/AmountFields.vue';
import ChoiceField from '@/components/personal/ChoiceField.vue';
import CommentField from '@/components/personal/CommentField.vue';
import DebtSharedField from '@/components/personal/debts/DebtSharedField.vue';
import NewDebtField from '@/components/personal/debts/NewDebtField.vue';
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
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useApiAction } from '@/composables/useApiAction';
import { formatMoney } from '@/composables/useFormat';
import { useTranslate } from '@/composables/useTranslate';
import {
    KINDS,
    RATE_LIMITS,
    amountError,
    balanceFromPayments,
    kindLabel,
    rateError,
    readPlan,
    replaceProblem,
    waysFor,
} from '@/lib/debts';
import type { Debt, PlanInput, ReplaceablePayment } from '@/lib/debts';
import { parseDecimalInput } from '@/lib/decimalInput';
import { shiftMonth } from '@/lib/months';
import { parseMoneyInput } from '@/lib/parseMoneyInput';
import { NAME_LENGTH, currencyCode } from '@/lib/personal';
import { showFieldError } from '@/lib/showFieldError';
import { store, update } from '@/routes/personal-debts';
import type { DebtKind } from '@/typefinder/enums';
import type { CategoryResource } from '@/typefinder/resources';

/**
 * Adds a debt: first what it is, then only the questions that kind has. Of one there is, only the name, the comment, whether
 * it was new and who sees it are changed here, and only what changed is sent; the rest has a month it counts from, and its own dialogs.
 * Collected loans are added in a dialog of their own, which this one leads to.
 */
const props = defineProps<{
    /** Null to add one. */
    debt: Debt | null;
    baseCurrency: string;
    currentMonth: string;
    /** The payments a new debt can take the place of. */
    replaceable: ReplaceablePayment[];
    /** Those who see the whole page. */
    seenBy: string[];
    categories: CategoryResource[];
    /** The category a new debt starts with. */
    startCategory: number | null;
}>();

const open = defineModel<boolean>('open', { required: true });

/** Collected loans were chosen. */
const emit = defineEmits<{ collected: [] }>();

const { t } = useTranslate();
const { message, run, clear } = useApiAction();

const kind = ref<DebtKind | null>(null);
const name = ref('');
const currencyText = ref('');
/** Whether the balance is typed, or worked out from the number of payments left. */
const knows = ref<'balance' | 'payments'>('balance');
const balance = ref('');
const paymentsLeft = ref('');
const isPaid = ref(false);
const percent = ref('');
/** Whether the interest is the 0 that was suggested for an instalment, and nobody has touched it. */
const percentIsSuggested = ref(false);
const fee = ref('');
const plan = ref<PlanInput>(emptyPlan());
const asksInterval = ref(false);
const replaces = ref<string | null>(null);
const comment = ref('');
/** Whether the money was borrowed in the first month. Null for a collected debt, where each loan tells it. */
const wasNew = ref<boolean | null>(false);
const category = ref<number | null>(null);
const shared = ref(false);
/** Whether the switch was touched while the dialog was open: else it is not sent. */
const sharedChanged = ref(false);

const localErrors = ref<Record<string, string>>({});
const formElement = ref<HTMLFormElement | null>(null);

let body: Record<string, unknown> = {};
const form = useHttp({}).transform(() => body);

const errorOf = (field: string): string | undefined =>
    localErrors.value[field] ??
    (form.errors as Record<string, string | undefined>)[field];

function emptyPlan(): PlanInput {
    return {
        way: 'same',
        amount: '',
        percent: '',
        interval: 'month',
        dueFrom: '',
        purchases: '',
    };
}

const isNew = computed(() => props.debt === null);
const shownKind = computed(() => props.debt?.kind ?? kind.value);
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

const rate = computed(() => parseDecimalInput(percent.value, RATE_LIMITS));
const feeMinor = computed(() =>
    fee.value.trim() === '' ? 0 : parseMoneyInput(fee.value, currency.value),
);
/** Without interest the payments left say what is owed. */
const canCount = computed(
    () =>
        kind.value === 'instalment' &&
        rate.value !== null &&
        Number(rate.value) === 0,
);
const counts = computed(() => canCount.value && knows.value === 'payments');
const counted = computed(() =>
    balanceFromPayments(
        paymentsLeft.value,
        parseMoneyInput(plan.value.amount, currency.value),
        // A fee on top of the amortisation takes nothing from it.
        plan.value.way === 'straight' ? 0 : feeMinor.value,
    ),
);

/** Whether the payment tells about the interest, and so about what is owed. */
const isStraight = computed(() =>
    props.debt === null
        ? plan.value.way === 'straight'
        : props.debt.plans.some(({ way }) => way === 'straight'),
);

watch(open, (isOpen) => {
    if (!isOpen) {
        return;
    }

    kind.value = null;
    name.value = props.debt?.name ?? '';
    currencyText.value = props.baseCurrency;
    knows.value = 'balance';
    balance.value = '';
    paymentsLeft.value = '';
    isPaid.value = false;
    percent.value = '';
    percentIsSuggested.value = false;
    fee.value = '';
    plan.value = emptyPlan();
    replaces.value = null;
    comment.value = props.debt?.comment ?? '';
    wasNew.value = props.debt === null ? false : props.debt.is_new;
    category.value = categoryBefore();
    shared.value = props.debt?.shared ?? false;
    sharedChanged.value = false;
    localErrors.value = {};
    form.clearErrors();
    clear();
});

/** What the kind suggests. What is typed already stays where it still fits. */
function choose(chosen: DebtKind): void {
    const isQuarterly = chosen === 'student';

    kind.value = chosen;
    asksInterval.value = chosen !== 'instalment';
    plan.value = {
        ...plan.value,
        way: waysFor(chosen)[0] ?? 'same',
        interval: isQuarterly ? 'quarter' : 'month',
        dueFrom: month.value,
    };

    // Another kind has interest: without this a loan would be counted without any.
    if (percentIsSuggested.value) {
        percent.value = '';
        percentIsSuggested.value = false;
    }

    if (chosen === 'instalment' && percent.value.trim() === '') {
        percent.value = '0';
        percentIsSuggested.value = true;
    }

    localErrors.value = {};
    form.clearErrors();
    clear();
}

watch(month, (first, before) => {
    // A later month was chosen, and stays.
    if (plan.value.dueFrom === before || plan.value.dueFrom < first) {
        plan.value = { ...plan.value, dueFrom: first };
    }
});

watch(knows, () => {
    // What was said of the amount is not about the number of payments, nor the other way round.
    delete localErrors.value.balance_minor;
    form.clearErrors();
});

function setShared(value: boolean): void {
    shared.value = value;
    sharedChanged.value = true;
}

/** The category as it is without a choice: that of the debt, or what a new one starts with. */
const categoryBefore = (): number | null =>
    props.debt === null
        ? props.startCategory
        : (props.debt.category_id ?? null);

/** What to send, or null with the reasons in localErrors. */
function read(): Record<string, unknown> | null {
    const { debt } = props;
    const typedName = name.value.trim();
    const typedComment = comment.value.trim() === '' ? null : comment.value;
    const nameError: Record<string, string> =
        typedName === '' ? { name: t('Enter a name.') } : {};

    const chosen =
        category.value === categoryBefore()
            ? {}
            : { category_id: category.value };

    if (debt !== null) {
        localErrors.value = nameError;

        return typedName === ''
            ? null
            : {
                  ...(typedName === debt.name ? {} : { name: typedName }),
                  ...(typedComment === debt.comment
                      ? {}
                      : { comment: typedComment }),
                  ...(wasNew.value === debt.is_new
                      ? {}
                      : { is_new: wasNew.value }),
                  ...chosen,
                  ...(sharedChanged.value && shared.value !== debt.shared
                      ? { shared: shared.value }
                      : {}),
              };
    }

    if (kind.value === null) {
        localErrors.value = { kind: t('Choose what the debt is.') };

        return null;
    }

    const code = currencyCode(currencyText.value);
    const readPayment = readPlan(t, kind.value, currency.value, {
        ...plan.value,
        // Every month from the first one, unless a month is asked for.
        dueFrom:
            plan.value.interval === 'quarter'
                ? plan.value.dueFrom
                : month.value,
    });
    const minor = counts.value
        ? counted.value
        : parseMoneyInput(balance.value, currency.value);
    const errors: Record<string, string> = {
        ...nameError,
        ...(code === null
            ? { currency: t('Enter a currency code like SEK.') }
            : {}),
        ...(rate.value === null ? { percent: rateError(t) } : {}),
        ...(feeMinor.value === null ? { fee_minor: amountError(t) } : {}),
        ...readPayment.errors,
        // Said at the choice as long as it is so.
        ...(replacesError.value === null
            ? {}
            : { replaces: replacesError.value }),
    };

    if (minor === null && !counts.value) {
        errors.balance_minor = amountError(t);
    } else if (
        minor === null &&
        !/^0*[1-9]\d*$/.test(paymentsLeft.value.trim())
    ) {
        errors.balance_minor = t('Enter how many payments are left, like 6.');
    } else if (minor === null) {
        errors.amount_minor ??= t('The payment must be more than the fee.');
    }

    localErrors.value = errors;

    if (readPayment.body === null || Object.keys(errors).length > 0) {
        return null;
    }

    return {
        name: typedName,
        kind: kind.value,
        currency: code,
        month: month.value,
        balance_minor: minor,
        percent: rate.value,
        fee_minor: feeMinor.value,
        ...readPayment.body,
        comment: typedComment,
        ...(wasNew.value === true ? { is_new: true } : {}),
        ...chosen,
        ...(sharedChanged.value && kind.value !== 'card'
            ? { shared: shared.value }
            : {}),
        ...(replaces.value === null
            ? {}
            : { replaces_payment_id: replaces.value }),
    };
}

/** Only those there is a field for right now: an error on another goes to the alert. */
const fields = computed(() => [
    'name',
    'comment',
    'category_id',
    ...(wasNew.value === null ? [] : ['is_new']),
    ...(shownKind.value === 'card' ? ['purchases_minor'] : ['shared']),
    ...(isNew.value
        ? [
              'kind',
              'currency',
              'balance_minor',
              'percent',
              'fee_minor',
              'way',
              ...(plan.value.way === 'full' ? [] : ['amount_minor']),
              ...(plan.value.way === 'lowest' ? ['lowest_percent'] : []),
              ...(shownKind.value !== 'card' && asksInterval.value
                  ? ['interval']
                  : []),
              ...(plan.value.interval === 'quarter' ? ['due_from'] : []),
              ...(replaces.value === null ? [] : ['replaces_payment_id']),
          ]
        : []),
]);

async function save(): Promise<void> {
    if (form.processing) {
        return;
    }

    const { debt } = props;
    const typed = read();

    if (typed === null) {
        await showFieldError(formElement.value);

        return;
    }

    if (Object.keys(typed).length === 0) {
        open.value = false;

        return;
    }

    body = typed;

    const saved = await run(
        () => form.submit(debt === null ? store() : update({ debt: debt.id })),
        {
            fields: fields.value,
            onSuccess: () => {
                open.value = false;
                router.reload();
            },
        },
    );

    if (!saved) {
        await showFieldError(formElement.value);
    }
}
</script>

<template>
    <Dialog v-model:open="open">
        <DialogContent class="max-h-[calc(100dvh-2rem)] overflow-y-auto">
            <form ref="formElement" class="space-y-5" @submit.prevent="save">
                <DialogHeader>
                    <DialogTitle class="px-4 break-words sm:px-0">
                        {{
                            debt
                                ? t('Edit :name', { name: debt.name })
                                : t('Add a debt')
                        }}
                    </DialogTitle>
                    <DialogDescription>
                        {{
                            debt
                                ? t(
                                      'What you owe, the interest and the payment are changed with their own buttons.',
                                  )
                                : t(
                                      'See when it is paid off and what the interest comes to.',
                                  )
                        }}
                    </DialogDescription>
                </DialogHeader>

                <ApiActionAlert :message="message" reveal />

                <fieldset v-if="isNew" class="space-y-2">
                    <legend class="text-sm font-medium">
                        {{ t('What is it?') }}
                    </legend>
                    <div class="grid gap-2 sm:grid-cols-2">
                        <label
                            v-for="choice in KINDS"
                            :key="choice"
                            class="flex cursor-pointer items-center gap-3 rounded-lg border px-3 py-2.5 text-sm has-checked:border-primary has-checked:bg-muted/50 has-focus-visible:ring-[3px] has-focus-visible:ring-ring/50"
                        >
                            <input
                                type="radio"
                                name="debt-kind"
                                class="accent-primary outline-none"
                                :value="choice"
                                :checked="kind === choice"
                                :data-testid="`kind-${choice}`"
                                @change="choose(choice)"
                            />
                            {{ kindLabel(t, choice) }}
                        </label>
                    </div>
                    <!-- Not among the choices above, as it goes on in another dialog. -->
                    <button
                        type="button"
                        class="w-full cursor-pointer rounded-lg border px-3 py-2.5 text-left text-sm outline-none hover:bg-muted/50 focus-visible:ring-[3px] focus-visible:ring-ring/50"
                        data-testid="kind-collected"
                        @click="emit('collected')"
                    >
                        {{ kindLabel(t, 'collected') }}
                        <span class="block text-muted-foreground">
                            {{ t('Several loans with one payment together') }}
                        </span>
                    </button>
                    <InputError :message="errorOf('kind')" />
                </fieldset>

                <template v-if="shownKind">
                    <div class="grid gap-2">
                        <Label for="debt-name">{{ t('Name') }}</Label>
                        <Input
                            id="debt-name"
                            v-model="name"
                            autocomplete="off"
                            :maxlength="NAME_LENGTH"
                        />
                        <InputError :message="errorOf('name')" />
                    </div>

                    <template v-if="isNew">
                        <ChoiceField
                            v-if="canCount"
                            id="debt-knows"
                            v-model="knows"
                            :label="t('What do you know?')"
                            :choices="[
                                {
                                    value: 'balance',
                                    label: t('How much is left to pay'),
                                },
                                {
                                    value: 'payments',
                                    label: t('How many payments are left'),
                                },
                            ]"
                        />
                        <div class="space-y-2">
                            <div
                                v-if="counts"
                                class="grid grid-cols-[1fr_6rem] gap-4"
                            >
                                <TextField
                                    id="debt-payments-left"
                                    v-model="paymentsLeft"
                                    class="content-start"
                                    :label="t('Payments left')"
                                    inputmode="numeric"
                                    :error="errorOf('balance_minor')"
                                />
                                <TextField
                                    id="debt-count-currency"
                                    v-model="currencyText"
                                    class="content-start"
                                    :label="t('Currency')"
                                    :error="errorOf('currency')"
                                />
                            </div>
                            <AmountFields
                                v-else
                                id="debt"
                                v-model:amount="balance"
                                v-model:currency="currencyText"
                                :label="
                                    kind === 'card'
                                        ? t('What you owe now')
                                        : t('Left to pay')
                                "
                                :errors="{
                                    amount: errorOf('balance_minor'),
                                    currency: errorOf('currency'),
                                }"
                            />
                            <p
                                v-if="counts || !canCount"
                                class="text-sm text-muted-foreground"
                            >
                                {{
                                    counts
                                        ? counted === null
                                            ? t(
                                                  'What is left is worked out from the payment below.',
                                              )
                                            : t('That is :amount left.', {
                                                  amount: formatMoney({
                                                      minor: counted,
                                                      currency,
                                                  }),
                                              })
                                        : kind === 'card'
                                          ? t(
                                                'The whole bill, with interest and fees.',
                                            )
                                          : t(
                                                'What the lender shows as the debt, without interest you have not paid yet.',
                                            )
                                }}
                            </p>
                        </div>
                        <div class="flex items-start gap-3">
                            <Checkbox
                                id="debt-paid"
                                v-model="isPaid"
                                class="mt-0.5"
                            />
                            <Label for="debt-paid" class="leading-snug">
                                {{ t("I have made this month's payment") }}
                            </Label>
                        </div>

                        <div class="grid gap-4 sm:grid-cols-2">
                            <TextField
                                id="debt-percent"
                                v-model="percent"
                                class="content-start"
                                :label="t('Interest a year (%)')"
                                inputmode="decimal"
                                :hint="t('0 if there is none.')"
                                :error="errorOf('percent')"
                                @update:model-value="percentIsSuggested = false"
                            />
                            <TextField
                                id="debt-fee"
                                v-model="fee"
                                class="content-start"
                                :label="
                                    t('Fee each payment (:currency)', {
                                        currency,
                                    })
                                "
                                inputmode="decimal"
                                :hint="t('Leave it empty if there is none.')"
                                :error="errorOf('fee_minor')"
                            />
                        </div>

                        <PlanFields
                            id="debt-plan"
                            v-model="plan"
                            :kind="shownKind"
                            :currency="currency"
                            :due-label="t('Next payment')"
                            :asks-interval="asksInterval"
                            :errors="{
                                way: errorOf('way'),
                                amount_minor: errorOf('amount_minor'),
                                lowest_percent: errorOf('lowest_percent'),
                                interval: errorOf('interval'),
                                due_from: errorOf('due_from'),
                                purchases_minor: errorOf('purchases_minor'),
                            }"
                        />
                        <p
                            v-if="kind === 'instalment' && !asksInterval"
                            class="flex flex-wrap items-center gap-x-3 gap-y-1 text-sm text-muted-foreground"
                        >
                            {{ t('It is paid every month.') }}
                            <Button
                                type="button"
                                variant="link"
                                size="sm"
                                class="h-auto p-0"
                                data-testid="ask-interval"
                                @click="asksInterval = true"
                            >
                                {{ t('Change how often') }}
                            </Button>
                        </p>

                        <ReplacesField
                            id="debt-replaces"
                            v-model="replaces"
                            :payments="replaceable"
                            :currency="currency"
                            :error="
                                replacesError ?? errorOf('replaces_payment_id')
                            "
                        />
                    </template>

                    <NewDebtField
                        v-if="wasNew !== null"
                        id="debt-is-new"
                        v-model="wasNew"
                        :error="errorOf('is_new')"
                    />

                    <CategorySelect
                        id="debt-category"
                        v-model="category"
                        :categories="categories"
                        :current="debt?.category_id"
                        :error="errorOf('category_id')"
                    />

                    <p
                        v-if="(debt?.kind ?? kind) === 'card'"
                        class="text-sm text-muted-foreground"
                        data-testid="card-bill"
                    >
                        {{
                            t(
                                "What is on the card's bill must not be among My payments too, or it counts twice.",
                            )
                        }}
                    </p>

                    <CommentField
                        id="debt-comment"
                        v-model="comment"
                        :label="t('Comment')"
                        :error="errorOf('comment')"
                    />

                    <DebtSharedField
                        v-if="shownKind !== 'card'"
                        id="debt-shared"
                        :model-value="shared"
                        :is-straight="isStraight"
                        :error="errorOf('shared')"
                        @update:model-value="setShared"
                    />

                    <p
                        v-if="isNew && seenBy.length > 0"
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
                            data-testid="save-debt"
                        >
                            {{ debt ? t('Save') : t('Add') }}
                        </Button>
                    </DialogFooter>
                </template>
            </form>
        </DialogContent>
    </Dialog>
</template>
