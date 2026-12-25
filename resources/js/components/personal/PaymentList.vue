<script setup lang="ts">
import { usePage } from '@inertiajs/vue3';
import { Trash2 } from '@lucide/vue';
import { computed } from 'vue';
import SortControl from '@/components/personal/SortControl.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { formatMoney, formatMonth } from '@/composables/useFormat';
import { useSorting } from '@/composables/useSorting';
import { useTranslate } from '@/composables/useTranslate';
import {
    intervalLabel,
    isOneOff,
    neverUsed,
    paymentFacts,
} from '@/lib/personal';
import type { Payment, PaymentPrice } from '@/lib/personal';
import { sortPayments } from '@/lib/sorting';

/**
 * Payments and extra incomes, each with when it is due and its prices. A price that starts after the last month is said to
 * be never used, with the way to remove it, or it would be a riddle why the last month or a price is refused.
 */
const props = defineProps<{
    payments: Payment[];
    baseCurrency: string;
    readOnly: boolean;
}>();

const emit = defineEmits<{
    edit: [payment: Payment];
    price: [payment: Payment];
    remove: [payment: Payment];
    removePrice: [payment: Payment, price: PaymentPrice];
}>();

const { t } = useTranslate();
const page = usePage();

const sorting = useSorting('payments', ['added', 'date', 'amount', 'name']);
const choices = computed(() => [
    { value: 'added' as const, label: t('Order added') },
    { value: 'date' as const, label: t('Next payment') },
    { value: 'amount' as const, label: t('Amount per month') },
    { value: 'name' as const, label: t('Name') },
]);

const sorted = computed(() =>
    sortPayments(
        props.payments,
        sorting.value,
        props.baseCurrency,
        page.props.locale,
    ),
);

const sections = computed(() =>
    [
        { key: 'out' as const, title: t('Payments') },
        { key: 'in' as const, title: t('Extra income') },
    ]
        .map((section) => ({
            ...section,
            rows: sorted.value
                .filter(({ direction }) => direction === section.key)
                .map((payment) => ({
                    payment,
                    facts: paymentFacts(t, payment),
                    unused: neverUsed(payment),
                })),
        }))
        .filter(({ rows }) => rows.length > 0),
);

const isUnused = (payment: Payment, price: PaymentPrice): boolean =>
    neverUsed(payment).includes(price);
</script>

<template>
    <p
        v-if="payments.length === 0"
        class="text-sm text-muted-foreground"
        data-testid="no-payments"
    >
        {{ t('There are no payments yet.') }}
    </p>
    <SortControl
        v-if="payments.length > 1"
        v-model="sorting"
        :choices="choices"
    />
    <section
        v-for="section in sections"
        :key="section.key"
        class="space-y-2"
        :data-testid="`payments-${section.key}`"
    >
        <h2 class="text-base font-medium">{{ section.title }}</h2>
        <ul class="space-y-2">
            <li
                v-for="{ payment, facts, unused } in section.rows"
                :key="payment.id"
                class="space-y-2 rounded-lg border p-3"
                :data-payment="payment.name"
            >
                <div
                    class="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between"
                >
                    <div class="min-w-0 space-y-1">
                        <h3
                            :id="`payment-${payment.id}`"
                            tabindex="-1"
                            class="font-medium break-words outline-none"
                        >
                            {{ payment.name }}
                            <Badge
                                v-if="payment.shared && !readOnly"
                                variant="outline"
                                class="ml-1 align-middle"
                            >
                                {{ t('Shown to others') }}
                            </Badge>
                        </h3>
                        <p
                            v-if="payment.comment"
                            class="text-sm break-words whitespace-pre-line text-muted-foreground"
                        >
                            {{ payment.comment }}
                        </p>
                        <p class="text-sm break-words" data-testid="facts">
                            {{ facts.join(' · ') }}
                        </p>
                    </div>
                    <div
                        v-if="!readOnly"
                        class="flex shrink-0 flex-wrap items-center gap-2"
                    >
                        <Button
                            variant="outline"
                            size="sm"
                            :aria-label="
                                t('Edit :name', { name: payment.name })
                            "
                            data-testid="edit-payment"
                            @click="emit('edit', payment)"
                        >
                            {{ t('Edit') }}
                        </Button>
                        <Button
                            variant="outline"
                            size="sm"
                            :aria-label="
                                isOneOff(payment)
                                    ? t('Change the amount of :name', {
                                          name: payment.name,
                                      })
                                    : t('New price of :name', {
                                          name: payment.name,
                                      })
                            "
                            data-testid="new-price"
                            @click="emit('price', payment)"
                        >
                            {{
                                isOneOff(payment)
                                    ? t('Change the amount')
                                    : t('New price')
                            }}
                        </Button>
                        <Button
                            variant="ghost"
                            size="icon-sm"
                            :aria-label="
                                t('Delete :name', { name: payment.name })
                            "
                            data-testid="delete-payment"
                            @click="emit('remove', payment)"
                        >
                            <Trash2 />
                        </Button>
                    </div>
                </div>

                <div
                    v-for="price in unused"
                    :key="price.id"
                    class="flex flex-wrap items-center justify-between gap-2 rounded-md border border-amber-500/50 px-3 py-2 text-sm"
                    data-testid="unused-price"
                >
                    <p class="min-w-0 flex-1 basis-56 break-words">
                        {{
                            t(
                                'The price :amount from :month is never used: it starts after the last month.',
                                {
                                    amount: formatMoney(price.amount),
                                    month: formatMonth(price.from),
                                },
                            )
                        }}
                    </p>
                    <Button
                        v-if="!readOnly"
                        variant="outline"
                        size="sm"
                        :aria-label="
                            t('Remove the price from :month', {
                                month: formatMonth(price.from),
                            })
                        "
                        @click="emit('removePrice', payment, price)"
                    >
                        {{ t('Remove') }}
                    </Button>
                </div>

                <details
                    v-if="payment.prices.length - unused.length > 1"
                    class="text-sm"
                >
                    <summary
                        class="w-fit cursor-pointer rounded-sm text-muted-foreground outline-none focus-visible:ring-[3px] focus-visible:ring-ring/50"
                    >
                        {{
                            t('Prices (:count)', {
                                count: payment.prices.length - unused.length,
                            })
                        }}
                    </summary>
                    <ol class="mt-2 space-y-1">
                        <template
                            v-for="(price, index) in payment.prices"
                            :key="price.id"
                        >
                            <li
                                v-if="!isUnused(payment, price)"
                                class="flex min-h-10 items-center gap-2 rounded-md bg-muted/40 px-3 py-1"
                                :data-price="price.from"
                            >
                                <p class="min-w-0 flex-1 break-words">
                                    {{
                                        t('From :month', {
                                            month: formatMonth(price.from),
                                        })
                                    }}:
                                    <span class="whitespace-nowrap">{{
                                        formatMoney(price.amount)
                                    }}</span
                                    >, {{ intervalLabel(t, price.interval) }}
                                </p>
                                <Button
                                    v-if="!readOnly && index > 0"
                                    variant="ghost"
                                    size="icon-sm"
                                    :aria-label="
                                        t('Remove the price from :month', {
                                            month: formatMonth(price.from),
                                        })
                                    "
                                    @click="emit('removePrice', payment, price)"
                                >
                                    <Trash2 />
                                </Button>
                            </li>
                        </template>
                    </ol>
                </details>
            </li>
        </ul>
    </section>
</template>
