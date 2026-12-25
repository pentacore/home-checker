<script setup lang="ts">
import { router, useHttp } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import ApiActionAlert from '@/components/ApiActionAlert.vue';
import MonthField from '@/components/costs/MonthField.vue';
import AmountFields from '@/components/personal/AmountFields.vue';
import ChoiceField from '@/components/personal/ChoiceField.vue';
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
import { isMonthKey } from '@/lib/costs';
import { moneyInputValue, parseMoneyInput } from '@/lib/parseMoneyInput';
import {
    INTERVALS,
    currencyCode,
    intervalLabel,
    isOneOff,
    priceEffect,
    suggestedPriceMonth,
} from '@/lib/personal';
import type { Payment } from '@/lib/personal';
import { store } from '@/routes/personal-payment-prices';
import type { PaymentInterval } from '@/typefinder/enums';

/**
 * A new price of a payment from a month on, which may also change how often it is paid. It is suggested from the next month
 * the payment is due, and says so when another month moves the coming payments or when it becomes the last one. A payment made once has one price, so only
 * its amount is asked for.
 */
const props = defineProps<{ payment: Payment | null }>();

const open = defineModel<boolean>('open', { required: true });

const { t } = useTranslate();
const { message, run, clear } = useApiAction();

const amountText = ref('');
const currencyText = ref('');
const localErrors = ref<{
    amount?: string;
    currency?: string;
    month?: string;
}>({});

const form = useHttp({
    amount_minor: 0,
    currency: '',
    interval: 'month' as PaymentInterval,
    from: '',
});

const isOnce = computed(
    () => props.payment !== null && isOneOff(props.payment),
);
const replaces = computed(
    () => props.payment?.prices.some(({ from }) => from === form.from) ?? false,
);
const effect = computed(() =>
    props.payment === null
        ? null
        : priceEffect(props.payment, form.from, form.interval),
);

watch(open, (isOpen) => {
    if (!isOpen || props.payment === null) {
        return;
    }

    const { amount, interval } = props.payment;

    amountText.value = moneyInputValue(amount.minor, amount.currency);
    currencyText.value = amount.currency;
    form.interval = interval;
    form.from = suggestedPriceMonth(props.payment);
    localErrors.value = {};
    form.clearErrors();
    clear();
});

function save(): void {
    const payment = props.payment;
    const currency = currencyCode(currencyText.value);
    const amount =
        currency === null ? null : parseMoneyInput(amountText.value, currency);

    localErrors.value = {
        ...(currency === null
            ? { currency: t('Enter a currency code like SEK.') }
            : amount === null
              ? {
                    amount: t(
                        'Enter an amount like 12 500 or 12500,50, with at most the decimals the currency has.',
                    ),
                }
              : {}),
        ...(isMonthKey(form.from) ? {} : { month: t('Choose a month.') }),
    };

    if (
        payment === null ||
        currency === null ||
        amount === null ||
        Object.keys(localErrors.value).length > 0
    ) {
        return;
    }

    form.amount_minor = amount;
    form.currency = currency;

    void run(() => form.submit(store({ payment: payment.id })), {
        // Only those there is a field for: an error on another goes to the alert.
        fields: [
            'amount_minor',
            'currency',
            ...(isOnce.value ? [] : ['interval', 'from']),
        ],
        onSuccess: () => {
            open.value = false;
            router.reload();
        },
    });
}
</script>

<template>
    <Dialog v-model:open="open">
        <DialogContent class="max-h-[calc(100dvh-2rem)] overflow-y-auto">
            <form v-if="payment" class="space-y-5" @submit.prevent="save">
                <DialogHeader>
                    <DialogTitle class="px-4 break-words sm:px-0">
                        {{
                            isOnce
                                ? t('Change the amount of :name', {
                                      name: payment.name,
                                  })
                                : t('New price of :name', {
                                      name: payment.name,
                                  })
                        }}
                    </DialogTitle>
                    <DialogDescription>
                        {{
                            isOnce
                                ? t(
                                      'The amount can be changed until the month is closed.',
                                  )
                                : t(
                                      'It counts from the month you choose. Earlier prices stay.',
                                  )
                        }}
                    </DialogDescription>
                </DialogHeader>

                <ApiActionAlert :message="message" reveal />

                <AmountFields
                    id="price"
                    v-model:amount="amountText"
                    v-model:currency="currencyText"
                    :errors="{
                        amount: localErrors.amount || form.errors.amount_minor,
                        currency: localErrors.currency || form.errors.currency,
                    }"
                />

                <template v-if="!isOnce">
                    <ChoiceField
                        id="price-interval"
                        v-model="form.interval"
                        :label="t('How often')"
                        :choices="
                            INTERVALS.map((value) => ({
                                value,
                                label: intervalLabel(t, value),
                            }))
                        "
                        :error="form.errors.interval"
                    />
                    <div class="space-y-2">
                        <MonthField
                            id="price-from"
                            v-model="form.from"
                            :label="t('First month at this price')"
                            :min="payment.prices[0]?.from"
                            :max="payment.last_month ?? undefined"
                            :error="localErrors.month || form.errors.from"
                        />
                        <div aria-live="polite" class="space-y-1 text-sm">
                            <p
                                v-if="replaces"
                                class="text-muted-foreground"
                                data-testid="price-replaces"
                            >
                                {{
                                    t('Replaces the price from :month.', {
                                        month: formatMonth(form.from),
                                    })
                                }}
                            </p>
                            <p
                                v-if="effect"
                                class="text-amber-700 dark:text-amber-300"
                                :data-testid="`price-${effect}`"
                            >
                                {{
                                    effect === 'last'
                                        ? t(
                                              'This becomes the last payment, in :month.',
                                              { month: formatMonth(form.from) },
                                          )
                                        : t(
                                              'This moves the coming payments: the first is due in :month, and the later ones are counted from it.',
                                              { month: formatMonth(form.from) },
                                          )
                                }}
                            </p>
                        </div>
                    </div>
                </template>

                <DialogFooter>
                    <Button
                        type="submit"
                        :disabled="form.processing"
                        data-testid="save-price"
                    >
                        {{ t('Save') }}
                    </Button>
                </DialogFooter>
            </form>
        </DialogContent>
    </Dialog>
</template>
