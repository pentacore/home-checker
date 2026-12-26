<script setup lang="ts">
import { Head, setLayoutProps } from '@inertiajs/vue3';
import { Trash2 } from '@lucide/vue';
import { computed, nextTick, ref } from 'vue';
import DeleteDialog from '@/components/costs/DeleteDialog.vue';
import OwnerHeader from '@/components/personal/OwnerHeader.vue';
import PayDialog from '@/components/personal/PayDialog.vue';
import PaymentDialog from '@/components/personal/PaymentDialog.vue';
import PaymentList from '@/components/personal/PaymentList.vue';
import PriceDialog from '@/components/personal/PriceDialog.vue';
import SharingCard from '@/components/personal/SharingCard.vue';
import { Button } from '@/components/ui/button';
import { formatMoney, formatMonth } from '@/composables/useFormat';
import { useTranslate } from '@/composables/useTranslate';
import type { Payment, PaymentPrice } from '@/lib/personal';
import {
    payments as ownPayments,
    shared,
    sharedPayments,
} from '@/routes/personal-pages';
import { destroy as destroyPay } from '@/routes/personal-pay';
import { destroy as destroyPrice } from '@/routes/personal-payment-prices';
import { destroy as destroyPayment } from '@/routes/personal-payments';
import type { PageProps } from '@/typefinder/pages';
import type { RouteDefinition } from '@/wayfinder';

/**
 * The person's payments and extra incomes, their pay and who may see it all; or the payments of someone who shares their
 * whole page, with nothing to change.
 */
const props = defineProps<PageProps['personal/Payments']>();

const { t } = useTranslate();

setLayoutProps({
    breadcrumbs:
        props.owner === null
            ? [{ title: 'My payments', href: ownPayments() }]
            : [
                  { title: 'Shared with me', href: shared() },
                  {
                      title: props.owner.name,
                      href: sharedPayments({ owner: props.owner.id }),
                  },
              ],
});

/** The pay that counts now: the latest that has started. */
const payNow = computed(
    () => props.pays.find(({ from }) => from <= props.currentMonth) ?? null,
);

const hasPicked = computed(
    () =>
        props.sharesDebt ||
        props.payments.some((payment: Payment) => payment.shared),
);

const payOpen = ref(false);
const paymentOpen = ref(false);
const priceOpen = ref(false);
const chosen = ref<Payment | null>(null);

function editPayment(payment: Payment | null): void {
    chosen.value = payment;
    paymentOpen.value = true;
}

function newPrice(payment: Payment): void {
    chosen.value = payment;
    priceOpen.value = true;
}

type Removal = {
    title: string;
    description: string;
    target: RouteDefinition<'delete'>;
    /** The id of the heading that takes the focus once it is gone. */
    focus: string;
};

const removeOpen = ref(false);
const removal = ref<Removal | null>(null);

function focusAfterRemoval(): void {
    void nextTick(() =>
        document.getElementById(removal.value?.focus ?? '')?.focus(),
    );
}

function ask(what: Removal): void {
    removal.value = what;
    removeOpen.value = true;
}

const removePayment = (payment: Payment): void =>
    ask({
        title: t('Delete :name?', { name: payment.name }),
        description: t(
            'For a payment added by mistake: it goes away with its prices and its lines in open months. To end a payment, set its final month instead.',
        ),
        target: destroyPayment({ payment: payment.id }),
        focus: 'personal-payments',
    });

const removePrice = (payment: Payment, price: PaymentPrice): void =>
    ask({
        title: t('Remove the price from :month?', {
            month: formatMonth(price.from),
        }),
        description: t(
            'The price before it counts instead. Closed months do not change.',
        ),
        target: destroyPrice({ payment: payment.id, price: price.id }),
        focus: `payment-${payment.id}`,
    });

const removePay = (pay: { id: string; from: string }): void =>
    ask({
        title: t('Remove the pay from :month?', {
            month: formatMonth(pay.from),
        }),
        // The latest is first in the list, so the last one has none before it.
        description:
            props.pays.at(-1)?.id === pay.id
                ? t(
                      "There is no pay before it. Your income in the household's settings is used instead, if there is one, and otherwise no pay is known. Closed months do not change.",
                  )
                : t(
                      'The pay before it counts instead. Closed months do not change.',
                  ),
        target: destroyPay({ pay: pay.id }),
        focus: 'personal-pay',
    });
</script>

<template>
    <Head :title="owner?.name ?? t('My payments')" />

    <div class="max-w-4xl space-y-8 p-4">
        <OwnerHeader v-if="owner" :owner="owner" current="payments" />
        <header
            v-else
            class="flex flex-wrap items-center justify-between gap-3"
        >
            <h1
                id="personal-payments"
                tabindex="-1"
                class="text-xl font-semibold tracking-tight outline-none"
            >
                {{ t('My payments') }}
            </h1>
            <Button data-testid="add-payment" @click="editPayment(null)">
                {{ t('Add a payment') }}
            </Button>
        </header>

        <div class="space-y-6">
            <PaymentList
                :payments="payments"
                :base-currency="baseCurrency"
                :read-only="readOnly"
                @edit="editPayment"
                @price="newPrice"
                @remove="removePayment"
                @remove-price="removePrice"
            />
        </div>

        <template v-if="!readOnly">
            <section class="space-y-3" data-testid="pay">
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <h2
                        id="personal-pay"
                        tabindex="-1"
                        class="text-base font-medium outline-none"
                    >
                        {{ t('My pay after tax') }}
                    </h2>
                    <Button
                        variant="outline"
                        size="sm"
                        data-testid="set-pay"
                        @click="payOpen = true"
                    >
                        {{ pays.length > 0 ? t('New pay') : t('Enter pay') }}
                    </Button>
                </div>
                <p
                    v-if="payNow === null"
                    class="max-w-prose text-sm text-muted-foreground"
                >
                    {{
                        t(
                            "Until you enter it, your income in the household's settings is used, if there is one.",
                        )
                    }}
                </p>
                <ul v-if="pays.length > 0" class="divide-y rounded-lg border">
                    <li
                        v-for="pay in pays"
                        :key="pay.id"
                        class="flex items-center gap-2 py-1.5 pr-1 pl-3 text-sm"
                        :data-pay="pay.from"
                    >
                        <p class="min-w-0 flex-1 break-words">
                            <span class="font-medium whitespace-nowrap">{{
                                formatMoney(pay.amount)
                            }}</span>
                            <span class="text-muted-foreground">
                                ·
                                {{
                                    t('counts from :month', {
                                        month: formatMonth(pay.from),
                                    })
                                }}<template v-if="pay === payNow">
                                    · {{ t('in use now') }}</template
                                >
                            </span>
                        </p>
                        <Button
                            variant="ghost"
                            size="icon-sm"
                            :aria-label="
                                t('Remove the pay from :month', {
                                    month: formatMonth(pay.from),
                                })
                            "
                            @click="removePay(pay)"
                        >
                            <Trash2 />
                        </Button>
                    </li>
                </ul>
            </section>

            <SharingCard
                :shares="shares"
                :is-payer="isPayer"
                :has-picked="hasPicked"
            />

            <PayDialog
                v-model:open="payOpen"
                :base-currency="baseCurrency"
                :current-month="currentMonth"
                :pays="pays"
            />
            <PaymentDialog
                v-model:open="paymentOpen"
                :payment="chosen"
                :base-currency="baseCurrency"
                :current-month="currentMonth"
                :categories="categories"
            />
            <PriceDialog v-model:open="priceOpen" :payment="chosen" />
            <DeleteDialog
                v-model:open="removeOpen"
                :title="removal?.title ?? ''"
                :description="removal?.description ?? ''"
                :target="removal?.target ?? null"
                :confirm-label="t('Remove')"
                @deleted="focusAfterRemoval"
            />
        </template>
    </div>
</template>
