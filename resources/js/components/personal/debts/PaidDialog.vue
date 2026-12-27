<script setup lang="ts">
import { router, useHttp } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import ApiActionAlert from '@/components/ApiActionAlert.vue';
import InputError from '@/components/InputError.vue';
import TextField from '@/components/mortgage/TextField.vue';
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
import { useApiAction } from '@/composables/useApiAction';
import { formatMoney, formatMonth } from '@/composables/useFormat';
import { useTranslate } from '@/composables/useTranslate';
import {
    amountError,
    capitalised,
    keepTyped,
    paidChoices,
    startingChoice,
} from '@/lib/debts';
import type { PaidChoice, PaidDebt } from '@/lib/debts';
import { moneyInputValue, parseMoneyInput } from '@/lib/parseMoneyInput';
import { showFieldError } from '@/lib/showFieldError';
import { update } from '@/routes/personal-debt-paid';

/**
 * What was really paid on a debt in an open month: as planned, all of it, nothing or another amount. Nothing is stored until it
 * is saved, and what is left after the payment is told before that.
 */
const props = defineProps<{
    debt: PaidDebt | null;
    /** The month to start with; the first of those of the debt when none is given. */
    startMonth?: string;
    /** The month in which the line of the debt can be taken away, when there is one. */
    removableIn?: string | null;
    /** Whether nothing is chosen from the start while no amount is entered, so that a comment can be saved alone. */
    unchosen?: boolean;
}>();

const open = defineModel<boolean>('open', { required: true });
const emit = defineEmits<{ saved: []; remove: [] }>();

const { t } = useTranslate();
const { message, run, clear } = useApiAction();

const formElement = ref<HTMLFormElement | null>(null);
const localError = ref('');

let body: Record<string, unknown> = {};
const form = useHttp({}).transform(() => body);

const errorOf = (field: string): string | undefined =>
    (form.errors as Record<string, string | undefined>)[field];

const month = ref('');
/** Null while nothing is chosen. */
const choice = ref<PaidChoice | null>(null);
const amount = ref('');
const note = ref('');

const payableIn = (of: string) =>
    props.debt?.payable.find((one) => one.month === of) ?? null;
const payable = computed(() => payableIn(month.value));
const choices = computed(() =>
    payable.value === null ? [] : paidChoices(payable.value),
);
const money = (minor: number) => ({
    minor,
    currency: props.debt?.currency ?? '',
});

/** The amount that is chosen; null while an own one cannot be read. */
const chosen = computed(() =>
    choice.value === 'own'
        ? parseMoneyInput(amount.value, props.debt?.currency ?? '')
        : (choices.value.find((one) => one.choice === choice.value)?.minor ??
          null),
);
const leftText = computed(() =>
    payable.value === null || chosen.value === null
        ? ''
        : capitalised(
              t('left after the payment: :amount', {
                  amount: formatMoney(
                      money(
                          Math.max(0, payable.value.all.minor - chosen.value),
                      ),
                  ),
              }),
          ),
);

const labelOf = (one: PaidChoice): string =>
    ({
        planned: t('As planned'),
        lowest: t('The lowest amounts'),
        all: props.debt?.isCard ? t('The whole bill') : t('The whole debt'),
        nothing: t('No payment'),
        own: t('Another amount'),
    })[one];

function clearErrors(): void {
    localError.value = '';
    form.clearErrors();
    clear();
}

/** Fills in what is entered for the month now. A comment that is typed stays when the month is changed. */
function start(noteBefore: string): void {
    const now = payable.value;

    if (now === null) {
        return;
    }

    choice.value =
        props.unchosen && now.actual === null ? null : startingChoice(now);
    amount.value =
        choice.value === 'own' && now.actual !== null
            ? moneyInputValue(now.actual.minor, now.actual.currency)
            : '';
    note.value = keepTyped(note.value, noteBefore, now.note ?? '');
    clearErrors();
}

watch(open, (isOpen) => {
    if (isOpen) {
        month.value =
            props.startMonth ?? props.debt?.payable.at(0)?.month ?? '';
        note.value = '';
        start('');
    }
});

watch(month, (_now, before) => start(payableIn(before)?.note ?? ''));

// What was wrong with one choice is not wrong with the next.
watch(choice, () => {
    localError.value = '';
});

async function send(minor: number | null): Promise<void> {
    const { debt } = props;
    const now = payable.value;

    if (debt === null || now === null || form.processing) {
        return;
    }

    const newNote = note.value.trim() === '' ? null : note.value;
    const noteChanged = newNote !== now.note;

    localError.value = '';

    if (minor === (now.actual?.minor ?? null) && !noteChanged) {
        open.value = false;

        return;
    }

    body = {
        amount_minor: minor,
        ...(noteChanged ? { note: newNote } : {}),
    };

    const saved = await run(
        () => form.submit(update({ month: now.month, debt: debt.id })),
        {
            // Only an own amount has a field to show its error by.
            fields:
                choice.value === 'own' ? ['amount_minor', 'note'] : ['note'],
            onSuccess: () => {
                open.value = false;
                // The button that was used may be gone by then.
                router.reload({ onSuccess: () => emit('saved') });
            },
        },
    );

    if (!saved) {
        await showFieldError(formElement.value);
    }
}

/** The comment alone, which leaves the amount as it is. */
async function saveNote(): Promise<void> {
    const now = payable.value;

    // Without a line there is nothing to keep it on: it would be lost.
    if (
        now !== null &&
        !now.due &&
        now.note === null &&
        note.value.trim() !== ''
    ) {
        clearErrors();
        localError.value = t('Choose how much you paid.');
        await showFieldError(formElement.value);

        return;
    }

    await send(now?.actual?.minor ?? null);
}

async function save(): Promise<void> {
    if (choice.value === null) {
        await saveNote();

        return;
    }

    // A line can be there for its comment alone, and that can be changed without an amount.
    const isNoteAlone =
        choice.value === 'own' &&
        amount.value.trim() === '' &&
        payable.value?.actual === null &&
        payable.value.note !== null;

    if (chosen.value === null && !isNoteAlone) {
        clearErrors();
        localError.value = amountError(t);
        await showFieldError(formElement.value);

        return;
    }

    await send(chosen.value);
}
</script>

<template>
    <Dialog v-model:open="open">
        <DialogContent class="max-h-[calc(100dvh-2rem)] overflow-y-auto">
            <form
                v-if="debt && payable"
                ref="formElement"
                class="min-w-0 space-y-5"
                @submit.prevent="save"
            >
                <DialogHeader>
                    <DialogTitle class="px-4 break-words sm:px-0">
                        {{ debt.name }}
                    </DialogTitle>
                    <DialogDescription>
                        {{
                            payable.due
                                ? t(
                                      'What was really paid on the debt in :month.',
                                      { month: formatMonth(payable.month) },
                                  )
                                : t(
                                      'No payment is due in :month, so what you paid is an extra payment.',
                                      { month: formatMonth(payable.month) },
                                  )
                        }}
                    </DialogDescription>
                </DialogHeader>

                <ApiActionAlert :message="message" reveal />

                <ChoiceField
                    v-if="debt.payable.length > 1"
                    id="paid-month"
                    v-model="month"
                    :label="t('Month')"
                    :choices="
                        debt.payable.map((one) => ({
                            value: one.month,
                            label: formatMonth(one.month),
                        }))
                    "
                />

                <fieldset class="min-w-0 space-y-2" data-testid="paid-choices">
                    <legend class="text-sm font-medium">
                        {{ t('How much did you pay?') }}
                    </legend>
                    <label
                        v-for="one in choices"
                        :key="one.choice"
                        class="flex cursor-pointer items-center gap-3 rounded-lg border px-3 py-2.5 text-sm has-checked:border-primary has-checked:bg-muted/50 has-focus-visible:ring-[3px] has-focus-visible:ring-ring/50"
                    >
                        <input
                            v-model="choice"
                            type="radio"
                            name="paid-choice"
                            class="shrink-0 accent-primary outline-none"
                            :value="one.choice"
                            :data-testid="`paid-${one.choice}`"
                        />
                        <span class="min-w-0 flex-1">
                            <span
                                class="flex flex-wrap items-baseline justify-between gap-x-4"
                            >
                                <span>{{ labelOf(one.choice) }}</span>
                                <span class="whitespace-nowrap tabular-nums">
                                    {{ formatMoney(money(one.minor)) }}
                                </span>
                            </span>
                            <span
                                v-if="
                                    one.choice === 'all' &&
                                    payable.interest_waits
                                "
                                class="block text-xs text-muted-foreground"
                            >
                                {{
                                    t(
                                        'The interest so far is paid with the next payment',
                                    )
                                }}
                            </span>
                        </span>
                    </label>
                    <label
                        class="flex cursor-pointer items-center gap-3 rounded-lg border px-3 py-2.5 text-sm has-checked:border-primary has-checked:bg-muted/50 has-focus-visible:ring-[3px] has-focus-visible:ring-ring/50"
                    >
                        <input
                            v-model="choice"
                            type="radio"
                            name="paid-choice"
                            class="shrink-0 accent-primary outline-none"
                            value="own"
                            data-testid="paid-own"
                        />
                        {{ labelOf('own') }}
                    </label>
                    <InputError
                        v-if="choice === null"
                        role="alert"
                        :message="localError"
                    />
                </fieldset>

                <TextField
                    v-if="choice === 'own'"
                    id="paid-amount"
                    v-model="amount"
                    :label="t('Paid (:currency)', { currency: debt.currency })"
                    inputmode="decimal"
                    :error="localError || errorOf('amount_minor')"
                />

                <div class="space-y-1">
                    <p
                        class="min-h-5 text-sm font-medium tabular-nums"
                        aria-live="polite"
                        data-testid="paid-left"
                    >
                        {{ leftText }}
                    </p>
                    <Button
                        v-if="payable.actual"
                        type="button"
                        variant="link"
                        class="h-auto px-0 whitespace-normal underline"
                        :disabled="form.processing"
                        data-testid="clear-paid"
                        @click="send(null)"
                    >
                        {{ t('Take away the amount entered') }}
                    </Button>
                </div>

                <CommentField
                    id="paid-note"
                    v-model="note"
                    :label="t('Comment for this month')"
                    :error="errorOf('note')"
                />

                <DialogFooter class="gap-2 sm:justify-between">
                    <Button
                        v-if="removableIn === payable.month"
                        type="button"
                        variant="outline"
                        data-testid="delete-line"
                        @click="emit('remove')"
                    >
                        {{ t('Delete line') }}
                    </Button>
                    <Button
                        type="submit"
                        class="sm:ml-auto"
                        :disabled="form.processing"
                        data-testid="save-paid"
                    >
                        {{ t('Save') }}
                    </Button>
                </DialogFooter>
            </form>
        </DialogContent>
    </Dialog>
</template>
