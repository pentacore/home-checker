<script setup lang="ts">
import { router, useHttp } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import ApiActionAlert from '@/components/ApiActionAlert.vue';
import CategorySelect from '@/components/CategorySelect.vue';
import MonthField from '@/components/costs/MonthField.vue';
import InputError from '@/components/InputError.vue';
import AmountFields from '@/components/personal/AmountFields.vue';
import ChoiceField from '@/components/personal/ChoiceField.vue';
import CommentField from '@/components/personal/CommentField.vue';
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
import { formatMonth } from '@/composables/useFormat';
import { useTranslate } from '@/composables/useTranslate';
import { isMonthKey } from '@/lib/costs';
import { parseMoneyInput } from '@/lib/parseMoneyInput';
import {
    INTERVALS,
    NAME_LENGTH,
    currencyCode,
    intervalLabel,
    isOneOff,
} from '@/lib/personal';
import type { Payment } from '@/lib/personal';
import { showFieldError } from '@/lib/showFieldError';
import { store, update } from '@/routes/personal-payments';
import type { PaymentDirection, PaymentInterval } from '@/typefinder/enums';
import type { CategoryResource } from '@/typefinder/resources';

/**
 * Adds a payment or an extra income, or changes one: then only what changed is sent, so that a page that has been open for
 * long never puts back what was changed elsewhere, least of all who may see it. The amount is changed as a new price.
 */
const props = defineProps<{
    /** Null to add one. */
    payment: Payment | null;
    baseCurrency: string;
    currentMonth: string;
    categories: CategoryResource[];
}>();

const open = defineModel<boolean>('open', { required: true });

const { t } = useTranslate();
const { message, run, clear } = useApiAction();

const name = ref('');
const direction = ref<PaymentDirection>('out');
const amountText = ref('');
const currencyText = ref('');
const interval = ref<PaymentInterval>('month');
const firstMonth = ref('');
const lastMonth = ref('');
const comment = ref('');
/** Only of money out: what comes in is in no category. */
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

const isNew = computed(() => props.payment === null);
/** Made once, so it has no final month: as it is chosen for a new one, and as it is for one there is. */
const isOnce = computed(() =>
    props.payment === null
        ? interval.value === 'once'
        : isOneOff(props.payment),
);

watch(open, (isOpen) => {
    if (!isOpen) {
        return;
    }

    const payment = props.payment;

    name.value = payment?.name ?? '';
    direction.value = payment?.direction ?? 'out';
    amountText.value = '';
    currencyText.value = props.baseCurrency;
    interval.value = payment?.interval ?? 'month';
    firstMonth.value = props.currentMonth;
    lastMonth.value = payment?.last_month ?? '';
    comment.value = payment?.comment ?? '';
    category.value = payment?.category_id ?? null;
    shared.value = payment?.shared ?? false;
    sharedChanged.value = false;
    localErrors.value = {};
    form.clearErrors();
    clear();
});

function setShared(value: boolean | 'indeterminate'): void {
    shared.value = value === true;
    sharedChanged.value = true;
}

/** What to send, or null with the reasons in localErrors. */
function bodyOf(payment: Payment | null): Record<string, unknown> | null {
    const errors: Record<string, string> = {};
    const typedName = name.value.trim();
    const typedComment = comment.value.trim() === '' ? null : comment.value;
    const typedLast =
        lastMonth.value === '' || isOnce.value ? null : lastMonth.value;

    if (typedName === '') {
        errors.name = t('Enter a name.');
    }

    if (typedLast !== null && !isMonthKey(typedLast)) {
        errors.last_month = t('Choose a month.');
    }

    const first =
        payment === null ? firstMonth.value : (payment.prices[0]?.from ?? '');

    if (typedLast !== null && isMonthKey(first) && typedLast < first) {
        errors.last_month ??= t(
            'The final month cannot be before the first month, :month.',
            { month: formatMonth(first) },
        );
    }

    const sharing =
        sharedChanged.value && direction.value === 'out'
            ? { shared: shared.value }
            : {};

    const chosen =
        direction.value === 'out' &&
        category.value !== (payment?.category_id ?? null)
            ? { category_id: category.value }
            : {};

    if (payment !== null) {
        localErrors.value = errors;

        return Object.keys(errors).length > 0
            ? null
            : {
                  ...(typedName === payment.name ? {} : { name: typedName }),
                  ...(typedComment === payment.comment
                      ? {}
                      : { comment: typedComment }),
                  ...(typedLast === payment.last_month
                      ? {}
                      : { last_month: typedLast }),
                  ...chosen,
                  ...('shared' in sharing && sharing.shared !== payment.shared
                      ? sharing
                      : {}),
              };
    }

    const currency = currencyCode(currencyText.value);
    const amount =
        currency === null ? null : parseMoneyInput(amountText.value, currency);

    if (currency === null) {
        errors.currency = t('Enter a currency code like SEK.');
    } else if (amount === null) {
        errors.amount_minor = t(
            'Enter an amount like 12 500 or 12500,50, with at most the decimals the currency has.',
        );
    }

    if (!isMonthKey(firstMonth.value)) {
        errors.first_month = t('Choose a month.');
    }

    localErrors.value = errors;

    return Object.keys(errors).length > 0
        ? null
        : {
              name: typedName,
              direction: direction.value,
              amount_minor: amount,
              currency,
              interval: interval.value,
              first_month: firstMonth.value,
              last_month: typedLast,
              comment: typedComment,
              ...chosen,
              ...sharing,
          };
}

async function save(): Promise<void> {
    const payment = props.payment;
    const read = bodyOf(payment);

    if (read === null) {
        await showFieldError(formElement.value);

        return;
    }

    if (Object.keys(read).length === 0) {
        open.value = false;

        return;
    }

    body = read;

    const saved = await run(
        () =>
            form.submit(
                payment === null ? store() : update({ payment: payment.id }),
            ),
        {
            // Only those there is a field for: an error on another goes to the alert.
            fields: [
                'name',
                'comment',
                ...(isOnce.value ? [] : ['last_month']),
                ...(direction.value === 'out' ? ['shared', 'category_id'] : []),
                ...(payment === null
                    ? [
                          'direction',
                          'amount_minor',
                          'currency',
                          'interval',
                          'first_month',
                      ]
                    : []),
            ],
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
                            payment
                                ? t('Edit :name', { name: payment.name })
                                : t('Add a payment')
                        }}
                    </DialogTitle>
                    <DialogDescription>
                        {{
                            payment
                                ? isOnce
                                    ? t(
                                          'The amount is changed with the button Change the amount.',
                                      )
                                    : t(
                                          'The amount and how often it is paid are changed with a new price.',
                                      )
                                : t(
                                      'A membership, another payment or an extra income of your own.',
                                  )
                        }}
                    </DialogDescription>
                </DialogHeader>

                <ApiActionAlert :message="message" reveal />

                <ChoiceField
                    v-if="isNew"
                    id="payment-direction"
                    v-model="direction"
                    :label="t('In or out')"
                    :choices="[
                        { value: 'out', label: t('Out, something you pay') },
                        { value: 'in', label: t('In, money you get') },
                    ]"
                    :error="errorOf('direction')"
                />

                <div class="grid gap-2">
                    <Label for="payment-name">{{ t('Name') }}</Label>
                    <Input
                        id="payment-name"
                        v-model="name"
                        autocomplete="off"
                        :maxlength="NAME_LENGTH"
                    />
                    <InputError :message="errorOf('name')" />
                </div>

                <template v-if="isNew">
                    <AmountFields
                        id="payment"
                        v-model:amount="amountText"
                        v-model:currency="currencyText"
                        :errors="{
                            amount: errorOf('amount_minor'),
                            currency: errorOf('currency'),
                        }"
                    />
                    <ChoiceField
                        id="payment-interval"
                        v-model="interval"
                        :label="t('How often')"
                        :choices="
                            INTERVALS.map((value) => ({
                                value,
                                label: intervalLabel(t, value),
                            }))
                        "
                        :error="errorOf('interval')"
                    />
                    <div class="space-y-2">
                        <MonthField
                            id="payment-first"
                            v-model="firstMonth"
                            :label="isOnce ? t('Month') : t('First month')"
                            :error="errorOf('first_month')"
                        />
                        <p v-if="!isOnce" class="text-sm text-muted-foreground">
                            {{
                                t(
                                    'It may have passed. The later payments are counted from it.',
                                )
                            }}
                        </p>
                    </div>
                </template>

                <MonthField
                    v-if="!isOnce"
                    id="payment-last"
                    v-model="lastMonth"
                    :label="t('Final month (optional)')"
                    :error="errorOf('last_month')"
                />

                <CategorySelect
                    v-if="direction === 'out'"
                    id="payment-category"
                    v-model="category"
                    :categories="categories"
                    :current="payment?.category_id"
                    :error="errorOf('category_id')"
                />

                <p
                    v-if="direction === 'out'"
                    class="text-sm text-muted-foreground"
                    data-testid="card-bill"
                >
                    {{
                        t(
                            'What is on the bill of a card among My debts must not be here too, or it counts twice.',
                        )
                    }}
                </p>

                <CommentField
                    id="payment-comment"
                    v-model="comment"
                    :label="t('Comment')"
                    :error="errorOf('comment')"
                />

                <div v-if="direction === 'out'" class="grid gap-2">
                    <div class="flex items-start gap-3">
                        <Checkbox
                            id="payment-shared"
                            :model-value="shared"
                            class="mt-0.5"
                            aria-describedby="payment-shared-help"
                            @update:model-value="setShared"
                        />
                        <div class="grid gap-1">
                            <Label for="payment-shared" class="leading-snug">
                                {{ t('Show to others') }}
                            </Label>
                            <p
                                id="payment-shared-help"
                                class="text-xs text-muted-foreground"
                            >
                                {{
                                    t(
                                        'Those you share picked payments with see it, with its comment.',
                                    )
                                }}
                            </p>
                        </div>
                    </div>
                    <InputError :message="errorOf('shared')" />
                </div>

                <DialogFooter>
                    <Button
                        type="submit"
                        :disabled="form.processing"
                        data-testid="save-payment"
                    >
                        {{ payment ? t('Save') : t('Add') }}
                    </Button>
                </DialogFooter>
            </form>
        </DialogContent>
    </Dialog>
</template>
