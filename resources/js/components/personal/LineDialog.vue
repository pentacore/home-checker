<script setup lang="ts">
import { router, useHttp } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import ApiActionAlert from '@/components/ApiActionAlert.vue';
import CategorySelect from '@/components/CategorySelect.vue';
import InputError from '@/components/InputError.vue';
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
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useApiAction } from '@/composables/useApiAction';
import { formatMoney } from '@/composables/useFormat';
import { useTranslate } from '@/composables/useTranslate';
import { moneyInputValue, parseMoneyInput } from '@/lib/parseMoneyInput';
import type { PersonalLine, PersonalMonth } from '@/lib/personal';
import { update as updateLine } from '@/routes/personal-month-lines';
import { update as updateMonth } from '@/routes/personal-months';
import type { CategoryResource } from '@/typefinder/resources';

/**
 * What was really paid on a line of an open month, with a note, or the pay that really came when no line is given. Only what
 * changed is sent. An amount in another currency can be given in the household's too, as the bank statement has it;
 * not on a debt, where it changes what is left as well.
 */
const props = defineProps<{
    month: PersonalMonth;
    /** Null for the pay. */
    line: PersonalLine | null;
    categories: CategoryResource[];
}>();

const open = defineModel<boolean>('open', { required: true });

const emit = defineEmits<{ saved: []; remove: [line: PersonalLine] }>();

const { t } = useTranslate();
const { message, run, clear } = useApiAction();

const amountText = ref('');
const currency = ref('');
const note = ref('');
const category = ref<number | null>(null);
const amountError = ref('');

let changes: Record<string, unknown> = {};
const form = useHttp({}).transform(() => changes);

const errorOf = (...fields: string[]): string | undefined =>
    fields
        .map(
            (field) =>
                (form.errors as Record<string, string | undefined>)[field],
        )
        .find((text) => text);

const planned = computed(() =>
    props.line ? props.line.planned : props.month.pay.planned,
);
const actual = computed(() =>
    props.line ? props.line.actual : props.month.pay.actual,
);
const currencies = computed(() => [
    ...new Set([
        ...(planned.value ? [planned.value.currency] : []),
        ...(props.line?.debt_id ? [] : [props.month.base_currency]),
    ]),
]);

/** Only what stands alone has a category of its own: a payment and a debt have theirs, and money in has none. */
const hasCategory = computed(
    () =>
        props.line !== null &&
        props.line.payment_id === null &&
        props.line.debt_id === null &&
        props.line.direction === 'out',
);

/** The line of a debt that is not due this month: an extra payment, once it has an actual amount. */
const isExtra = computed(() => props.line?.debt_id != null && !props.line.due);
/** The line of a payment that is due comes back by itself, so only the others can go. */
const canDelete = computed(
    () =>
        props.line !== null &&
        (props.line.debt_id === null
            ? props.line.payment_id === null || !props.line.counts
            : isExtra.value),
);

/** What an empty actual amount means: the planned one counts, or nothing when the payment is not due this month. */
const explanation = computed(() => {
    if (planned.value === null) {
        return t(
            'No pay is entered. The actual amount counts in this month only.',
        );
    }

    if (isExtra.value && props.line?.counts) {
        return t(
            'An extra payment on the debt. Without an actual amount and a comment, the line goes away.',
        );
    }

    // Left for its comment: the debt is paid off or has moved, or the card is ended. The API takes no new amount and says why.
    if (isExtra.value) {
        return t(
            'No new amount can be entered on the debt this month. Without a comment, the line goes away.',
        );
    }

    const amount = formatMoney(planned.value);

    return props.line?.due === false
        ? t(
              'Planned :amount, but the payment is not due this month: only an actual amount counts. Without an actual amount and a comment, the line goes away.',
              { amount },
          )
        : t(
              'Planned :amount. Leave the actual amount empty to count the planned one.',
              { amount },
          );
});

watch(open, (isOpen) => {
    if (!isOpen) {
        return;
    }

    currency.value =
        actual.value?.currency ??
        planned.value?.currency ??
        props.month.base_currency;
    amountText.value = actual.value
        ? moneyInputValue(actual.value.minor, actual.value.currency)
        : '';
    note.value = props.line?.note ?? '';
    category.value = props.line?.category_id ?? null;
    amountError.value = '';
    form.clearErrors();
    clear();
});

function save(): void {
    const { line, month } = props;
    const typed = amountText.value.trim() !== '';
    const minor = typed
        ? parseMoneyInput(amountText.value, currency.value)
        : null;

    amountError.value =
        typed && minor === null
            ? t(
                  'Enter an amount like 12 500 or 12500,50, with at most the decimals the currency has.',
              )
            : '';

    if (amountError.value !== '') {
        return;
    }

    const newNote = note.value.trim() === '' ? null : note.value;
    const amountChanged =
        minor !== (actual.value?.minor ?? null) ||
        (minor !== null && currency.value !== actual.value?.currency);

    changes = {};

    if (amountChanged && line === null) {
        changes.pay_actual_minor = minor;
    } else if (amountChanged) {
        changes.actual_minor = minor;

        if (minor !== null) {
            changes.actual_currency = currency.value;
        }
    }

    if (line !== null && newNote !== line.note) {
        changes.note = newNote;
    }

    if (hasCategory.value && category.value !== (line?.category_id ?? null)) {
        changes.category_id = category.value;
    }

    if (Object.keys(changes).length === 0) {
        open.value = false;

        return;
    }

    void run(
        () =>
            form.submit(
                line === null
                    ? updateMonth({ month: month.month })
                    : updateLine({
                          month: month.month,
                          personalLine: line.id ?? '',
                      }),
            ),
        {
            // Only those there is a field for: an error on another goes to the alert.
            fields:
                line === null
                    ? ['pay_actual_minor']
                    : [
                          'actual_minor',
                          'note',
                          ...(hasCategory.value ? ['category_id'] : []),
                          ...(currencies.value.length > 1
                              ? ['actual_currency']
                              : []),
                      ],
            onSuccess: () => {
                open.value = false;
                emit('saved');
                router.reload();
            },
        },
    );
}
</script>

<template>
    <Dialog v-model:open="open">
        <DialogContent class="max-h-[calc(100dvh-2rem)] overflow-y-auto">
            <form class="space-y-5" @submit.prevent="save">
                <DialogHeader>
                    <DialogTitle class="px-4 break-words sm:px-0">
                        {{ line ? line.name : t('Pay') }}
                    </DialogTitle>
                    <DialogDescription>
                        {{ explanation }}
                    </DialogDescription>
                </DialogHeader>

                <ApiActionAlert :message="message" reveal />

                <div
                    class="grid gap-4"
                    :class="{
                        'grid-cols-[1fr_6.5rem]': currencies.length > 1,
                    }"
                >
                    <div class="grid content-start gap-2">
                        <Label for="personal-actual">
                            {{
                                currencies.length > 1
                                    ? t('Actual amount')
                                    : t('Actual amount (:currency)', {
                                          currency,
                                      })
                            }}
                        </Label>
                        <Input
                            id="personal-actual"
                            v-model="amountText"
                            inputmode="decimal"
                            autocomplete="off"
                        />
                        <InputError
                            :message="
                                amountError ||
                                errorOf('actual_minor', 'pay_actual_minor')
                            "
                        />
                    </div>
                    <ChoiceField
                        v-if="currencies.length > 1"
                        id="personal-actual-currency"
                        v-model="currency"
                        class="content-start"
                        :label="t('Currency')"
                        :choices="
                            currencies.map((code) => ({
                                value: code,
                                label: code,
                            }))
                        "
                        :error="errorOf('actual_currency')"
                    />
                </div>
                <p
                    v-if="currencies.length > 1"
                    class="text-sm text-muted-foreground"
                >
                    {{
                        t(
                            'Choose :currency to enter the amount as on the bank statement. It needs no exchange rate.',
                            { currency: month.base_currency },
                        )
                    }}
                </p>

                <CategorySelect
                    v-if="hasCategory"
                    id="personal-line-category"
                    v-model="category"
                    :categories="categories"
                    :current="line?.category_id"
                    :error="errorOf('category_id')"
                />

                <CommentField
                    v-if="line"
                    id="personal-note"
                    v-model="note"
                    :label="t('Comment for this month')"
                    :error="errorOf('note')"
                />

                <DialogFooter class="gap-2 sm:justify-between">
                    <Button
                        v-if="line && canDelete"
                        type="button"
                        variant="outline"
                        data-testid="delete-line"
                        @click="emit('remove', line)"
                    >
                        {{ t('Delete line') }}
                    </Button>
                    <Button
                        type="submit"
                        class="sm:ml-auto"
                        :disabled="form.processing"
                        data-testid="save-line"
                    >
                        {{ t('Save') }}
                    </Button>
                </DialogFooter>
            </form>
        </DialogContent>
    </Dialog>
</template>
