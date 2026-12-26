<script setup lang="ts">
import { useMediaQuery } from '@vueuse/core';
import { computed } from 'vue';
import LoanActions from '@/components/personal/debts/LoanActions.vue';
import { Button } from '@/components/ui/button';
import {
    formatDecimal,
    formatMoney,
    formatMonth,
} from '@/composables/useFormat';
import { useTranslate } from '@/composables/useTranslate';
import type { Debt } from '@/lib/debts';
import { MAX_LOANS, sharesText } from '@/lib/loans';
import type { Loan } from '@/lib/loans';

/**
 * The loans of a collected debt: what is left on each, its part of the next payment and when it is done. A table on a wide
 * screen and cards on a phone; those that are paid off are behind a line of their own.
 */
const props = defineProps<{
    debt: Debt;
    canChange: boolean;
}>();

const emit = defineEmits<{
    add: [];
    terms: [loan: Loan];
    rename: [loan: Loan];
    remove: [loan: Loan];
}>();

const { t } = useTranslate();
const isWide = useMediaQuery('(min-width: 40rem)');

const active = computed(() =>
    props.debt.loans.filter(({ is_cleared }) => !is_cleared),
);
const cleared = computed(() =>
    props.debt.loans.filter(({ is_cleared }) => is_cleared),
);
const canRemove = computed(() => props.debt.loans.length > 1);
/** One that is not known to end has nothing to say about it unless it gets a payment. */
const isNever = (loan: Loan): boolean => loan.payoff_month === null;
</script>

<template>
    <section class="space-y-3" data-testid="debt-loans">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <h2
                id="debt-loans"
                tabindex="-1"
                class="text-base font-medium outline-none"
            >
                {{ t('Loans') }}
            </h2>
            <Button
                v-if="canChange && debt.loans.length < MAX_LOANS"
                type="button"
                variant="outline"
                size="sm"
                data-testid="add-loan"
                @click="emit('add')"
            >
                {{ t('Add a loan') }}
            </Button>
        </div>

        <template v-if="active.length > 0">
            <div
                v-if="isWide"
                class="overflow-x-auto rounded-lg border"
                tabindex="0"
                role="region"
                :aria-label="t('Loans')"
                data-testid="loans-box"
            >
                <table class="sticky-first-column w-full text-sm">
                    <thead class="text-right text-muted-foreground">
                        <tr>
                            <th
                                scope="col"
                                class="px-3 py-2 text-left font-medium"
                            >
                                {{ t('Loan') }}
                            </th>
                            <th scope="col" class="px-3 py-2 font-medium">
                                {{ t('Interest') }}
                            </th>
                            <th scope="col" class="px-3 py-2 font-medium">
                                {{ t('Left') }}
                            </th>
                            <th scope="col" class="px-3 py-2 font-medium">
                                {{ t('At least') }}
                            </th>
                            <th scope="col" class="px-3 py-2 font-medium">
                                {{ t('Gets now') }}
                            </th>
                            <th scope="col" class="px-3 py-2 font-medium">
                                {{ t('Done in') }}
                            </th>
                            <th v-if="canChange" scope="col" class="px-1 py-2">
                                <span class="sr-only">{{ t('Actions') }}</span>
                            </th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr
                            v-for="loan in active"
                            :key="loan.id"
                            class="border-t text-right whitespace-nowrap tabular-nums"
                            :data-loan="loan.name"
                        >
                            <th
                                scope="row"
                                class="min-w-24 px-3 py-2 text-left font-medium break-words whitespace-normal"
                            >
                                {{ loan.name }}
                            </th>
                            <td class="px-3 py-2">
                                {{ formatDecimal(loan.percent) }} %
                            </td>
                            <td class="px-3 py-2">
                                {{ formatMoney(loan.left) }}
                            </td>
                            <td class="px-3 py-2">
                                {{
                                    loan.minimum.minor > 0
                                        ? formatMoney(loan.minimum)
                                        : '–'
                                }}
                            </td>
                            <td class="px-3 py-2">
                                {{
                                    loan.gets
                                        ? formatMoney(loan.gets)
                                        : sharesText(t, loan)
                                }}
                            </td>
                            <td
                                class="px-3 py-2"
                                :class="{
                                    'text-amber-700 dark:text-amber-300':
                                        isNever(loan),
                                }"
                            >
                                {{
                                    loan.payoff_month
                                        ? formatMonth(loan.payoff_month)
                                        : t('never')
                                }}
                            </td>
                            <td v-if="canChange" class="px-1 py-1">
                                <LoanActions
                                    :name="loan.name"
                                    :can-remove="canRemove"
                                    @terms="emit('terms', loan)"
                                    @rename="emit('rename', loan)"
                                    @remove="emit('remove', loan)"
                                />
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <ul v-else class="space-y-2">
                <li
                    v-for="loan in active"
                    :key="loan.id"
                    class="flex items-start gap-1 rounded-lg border py-2 pr-1 pl-3 text-sm"
                    :class="{ 'pr-3': !canChange }"
                    :data-loan="loan.name"
                >
                    <div class="min-w-0 flex-1 space-y-0.5 py-1">
                        <div
                            class="flex flex-wrap items-baseline justify-between gap-x-3"
                        >
                            <h3 class="min-w-0 font-medium break-words">
                                {{ loan.name }}
                            </h3>
                            <p class="font-medium tabular-nums">
                                {{ formatMoney(loan.left) }}
                            </p>
                        </div>
                        <p class="break-words tabular-nums">
                            {{ sharesText(t, loan) }}
                        </p>
                        <p class="break-words text-muted-foreground">
                            {{
                                t(':percent % interest', {
                                    percent: formatDecimal(loan.percent),
                                })
                            }}
                            ·
                            <span
                                :class="{
                                    'text-amber-700 dark:text-amber-300':
                                        isNever(loan),
                                }"
                            >
                                {{
                                    loan.payoff_month
                                        ? t('paid off in :month', {
                                              month: formatMonth(
                                                  loan.payoff_month,
                                              ),
                                          })
                                        : t('never paid off')
                                }}
                            </span>
                        </p>
                    </div>
                    <LoanActions
                        v-if="canChange"
                        :name="loan.name"
                        :can-remove="canRemove"
                        @terms="emit('terms', loan)"
                        @rename="emit('rename', loan)"
                        @remove="emit('remove', loan)"
                    />
                </li>
            </ul>
            <p class="text-sm text-muted-foreground">
                {{
                    t(
                        'The division is calculated. The lender may divide the payment in another way.',
                    )
                }}
            </p>
        </template>

        <details v-if="cleared.length > 0" data-testid="cleared-loans">
            <summary
                class="w-fit cursor-pointer rounded-sm text-sm font-medium outline-none focus-visible:ring-[3px] focus-visible:ring-ring/50"
            >
                {{ t('Paid off (:count)', { count: cleared.length }) }}
            </summary>
            <ul class="mt-2 divide-y rounded-lg border">
                <li
                    v-for="loan in cleared"
                    :key="loan.id"
                    class="flex min-h-11 items-center gap-2 py-1.5 pr-1 pl-3 text-sm"
                    :data-loan="loan.name"
                >
                    <p class="min-w-0 flex-1 break-words">
                        <span class="font-medium">{{ loan.name }}</span>
                        <span
                            v-if="loan.cleared_in"
                            class="text-muted-foreground"
                        >
                            ·
                            {{
                                t('paid off in :month', {
                                    month: formatMonth(loan.cleared_in),
                                })
                            }}
                        </span>
                    </p>
                    <LoanActions
                        v-if="canChange"
                        :name="loan.name"
                        :can-remove="canRemove"
                        @terms="emit('terms', loan)"
                        @rename="emit('rename', loan)"
                        @remove="emit('remove', loan)"
                    />
                </li>
            </ul>
        </details>
    </section>
</template>
