<script setup lang="ts">
import { Trash2 } from '@lucide/vue';
import { computed } from 'vue';
import { Button } from '@/components/ui/button';
import {
    formatDecimal,
    formatMoney,
    formatMonth,
} from '@/composables/useFormat';
import { useTranslate } from '@/composables/useTranslate';
import { capitalised, planText } from '@/lib/debts';
import type { Debt, Removal } from '@/lib/debts';
import { destroy as destroyBalance } from '@/routes/personal-debt-balances';
import { destroy as destroyLoanBalance } from '@/routes/personal-debt-loan-balances';
import { destroy as destroyLoanTerms } from '@/routes/personal-debt-loan-terms';
import { destroy as destroyMove } from '@/routes/personal-debt-moves';
import { destroy as destroyPlan } from '@/routes/personal-debt-plans';
import { destroy as destroyRate } from '@/routes/personal-debt-rates';

/**
 * All that is entered about a debt, the latest first: its balances, its interest and its payments, each with a way to take it
 * away. Those of a collected debt are the loans' own, and it has the debts that moved into it too.
 */
const props = defineProps<{
    debt: Debt;
    canChange: boolean;
    /** Whether new interest and payments can be entered. */
    canAdd: boolean;
}>();

const emit = defineEmits<{
    add: [what: 'rates' | 'plans'];
    remove: [removal: Removal];
}>();

const { t } = useTranslate();

type Entry = {
    id: string;
    text: string;
    month: string;
    /** Null for the first one, or the only one, which has to stay. */
    removal: Removal | null;
    removeLabel: string;
};

type List = {
    key: 'balances' | 'rates' | 'plans' | 'moves';
    title: string;
    /** The text of the button for a new one. */
    add: string | null;
    entries: Entry[];
};

const isCollected = computed(() => props.debt.kind === 'collected');

/** The first of each has to stay, as the debt or the loan starts with it. */
const entries = <T extends { id: string }>(
    all: T[],
    write: (one: T) => Omit<Entry, 'id' | 'removal'>,
    canRemove: (index: number) => boolean,
    removal: (one: T) => Removal,
): Entry[] =>
    all
        .map((one, index) => ({
            id: one.id,
            ...write(one),
            removal: canRemove(index) ? removal(one) : null,
        }))
        .reverse();

const balances = (): Entry[] =>
    entries(
        props.debt.balances,
        ({ month, amount }) => ({
            text: formatMoney(amount),
            month: t('owed in :month', { month: formatMonth(month) }),
            removeLabel: t('Remove the balance of :month', {
                month: formatMonth(month),
            }),
        }),
        () => props.debt.balances.length > 1,
        (one) => ({
            title: t('Remove the balance of :month?', {
                month: formatMonth(one.month),
            }),
            description: t(
                'The debt is then counted without it. Closed months do not change.',
            ),
            target: destroyBalance({
                debt: props.debt.id,
                debtBalance: one.id,
            }),
            focus: 'debt-balances',
        }),
    );

const rates = (): Entry[] =>
    entries(
        props.debt.rates,
        ({ from, percent, fee }) => ({
            text:
                fee.minor === 0
                    ? `${formatDecimal(percent)} %`
                    : t(':percent %, fee :amount', {
                          percent: formatDecimal(percent),
                          amount: formatMoney(fee),
                      }),
            month: t('counts from :month', { month: formatMonth(from) }),
            removeLabel: t('Remove the interest from :month', {
                month: formatMonth(from),
            }),
        }),
        (index) => index > 0,
        (one) => ({
            title: t('Remove the interest from :month?', {
                month: formatMonth(one.from),
            }),
            description: t(
                'The interest before it counts instead. Closed months do not change.',
            ),
            target: destroyRate({ debt: props.debt.id, debtRate: one.id }),
            focus: 'debt-rates',
        }),
    );

/** Those of all loans by month, and within a month in the order of the loans. */
const ofLoans = (
    write: (loan: Debt['loans'][number]) => { month: string; entry: Entry }[],
): Entry[] =>
    props.debt.loans
        .flatMap(write)
        .sort((one, other) => other.month.localeCompare(one.month))
        .map(({ entry }) => entry);

const loanBalances = (): Entry[] =>
    ofLoans((loan) =>
        loan.balances.map(({ id, month, amount }, index) => {
            const about = { name: loan.name, month: formatMonth(month) };

            return {
                month,
                entry: {
                    id,
                    text: `${loan.name}: ${formatMoney(amount)}`,
                    month: t('owed in :month', about),
                    removeLabel: t(
                        'Remove the balance of :name for :month',
                        about,
                    ),
                    removal:
                        index === 0
                            ? null
                            : {
                                  title: t(
                                      'Remove the balance of :name for :month?',
                                      about,
                                  ),
                                  description: t(
                                      'The loan is then counted from the balance before it. Closed months do not change.',
                                  ),
                                  target: destroyLoanBalance({
                                      debt: props.debt.id,
                                      debtLoan: loan.id,
                                      loanBalance: id,
                                  }),
                                  focus: 'debt-balances',
                              },
                },
            };
        }),
    );

const loanTerms = (): Entry[] =>
    ofLoans((loan) =>
        loan.terms.map(({ id, from, percent, minimum }, index) => {
            const about = { name: loan.name, month: formatMonth(from) };
            const rate = `${formatDecimal(percent)} %`;

            return {
                month: from,
                entry: {
                    id,
                    text: `${loan.name}: ${
                        minimum.minor === 0
                            ? rate
                            : t(':rate, at least :amount', {
                                  rate,
                                  amount: formatMoney(minimum),
                              })
                    }`,
                    month: t('counts from :month', about),
                    removeLabel: t(
                        'Remove the interest of :name from :month',
                        about,
                    ),
                    removal:
                        index === 0
                            ? null
                            : {
                                  title: t(
                                      'Remove the interest of :name from :month?',
                                      about,
                                  ),
                                  description: t(
                                      'The interest and the lowest amount before it count instead. Closed months do not change.',
                                  ),
                                  target: destroyLoanTerms({
                                      debt: props.debt.id,
                                      debtLoan: loan.id,
                                      loanTerms: id,
                                  }),
                                  focus: 'debt-rates',
                              },
                },
            };
        }),
    );

const plans = (): Entry[] =>
    entries(
        props.debt.plans,
        (one) => ({
            text: capitalised(planText(t, one, props.debt.kind)),
            month: t('counts from :month', { month: formatMonth(one.from) }),
            removeLabel: t('Remove the payment from :month', {
                month: formatMonth(one.from),
            }),
        }),
        (index) => index > 0,
        (one) => ({
            title: t('Remove the payment from :month?', {
                month: formatMonth(one.from),
            }),
            description: t(
                'The payment before it counts instead. Closed months do not change.',
            ),
            target: destroyPlan({ debt: props.debt.id, debtPlan: one.id }),
            focus: 'debt-plans',
        }),
    );

/** Undoing a move brings back the debts, and takes away the loans that came with them: both are named before it is done. */
const moves = (): Entry[] =>
    (props.debt.moves ?? [])
        .map(({ month, debts, loan_ids: ids }) => {
            const from = formatMonth(month);
            const names = debts.map(({ name }) => name).join(', ');
            const isAll = props.debt.loans.every(({ id }) => ids.includes(id));

            return {
                id: month,
                text: names,
                month: t('moved here from :month', { month: from }),
                removeLabel: t('Undo the move from :month', { month: from }),
                removal: {
                    title: t('Undo the move from :month?', { month: from }),
                    description: [
                        t('This comes back as it was: :names.', { names }),
                        t(
                            'This is deleted, with all that is entered about it: :names.',
                            {
                                names: props.debt.loans
                                    .filter(({ id }) => ids.includes(id))
                                    .map(({ name }) => name)
                                    .join(', '),
                            },
                        ),
                        ...(isAll
                            ? [
                                  t(
                                      'No other loan is left then, so :name is deleted too.',
                                      { name: props.debt.name },
                                  ),
                                  t(
                                      'A payment it took the place of does not come back.',
                                  ),
                              ]
                            : []),
                    ].join(' '),
                    target: destroyMove({
                        debt: props.debt.id,
                        moveMonth: month,
                    }),
                    confirm: t('Undo the move'),
                    focus: isAll ? null : 'debt-loans',
                },
            };
        })
        .reverse();

const lists = computed<List[]>(() => [
    {
        key: 'balances',
        title: t('Balances'),
        add: null,
        entries: isCollected.value ? loanBalances() : balances(),
    },
    {
        key: 'rates',
        title: isCollected.value
            ? t('Interest and lowest amounts')
            : t('Rates'),
        add: t('New interest'),
        entries: isCollected.value ? loanTerms() : rates(),
    },
    {
        key: 'plans',
        title: t('Payments'),
        add: t('New payment'),
        entries: plans(),
    },
    ...((props.debt.moves ?? []).length > 0
        ? [
              {
                  key: 'moves' as const,
                  title: t('Moved here'),
                  add: null,
                  entries: moves(),
              },
          ]
        : []),
]);

function add(key: List['key']): void {
    if (key === 'rates' || key === 'plans') {
        emit('add', key);
    }
}

/** With several loans the lists get long. */
const isLong = (list: List): boolean => list.entries.length > 8;
</script>

<template>
    <section
        v-for="list in lists"
        :key="list.key"
        class="space-y-3"
        :data-testid="`debt-${list.key}`"
    >
        <div class="flex flex-wrap items-center justify-between gap-3">
            <h2
                :id="`debt-${list.key}`"
                tabindex="-1"
                class="text-base font-medium outline-none"
            >
                {{ list.title }}
            </h2>
            <Button
                v-if="list.add && canChange && canAdd"
                variant="outline"
                size="sm"
                :data-testid="`new-${list.key}`"
                @click="add(list.key)"
            >
                {{ list.add }}
            </Button>
        </div>
        <ul
            class="divide-y rounded-lg border"
            :class="{ 'max-h-96 overflow-y-auto': isCollected && isLong(list) }"
            :tabindex="isCollected && isLong(list) ? 0 : undefined"
            :aria-labelledby="`debt-${list.key}`"
        >
            <li
                v-for="entry in list.entries"
                :key="entry.id"
                class="flex min-h-11 items-center gap-2 py-1.5 pr-1 pl-3 text-sm"
                :data-entry="entry.month"
            >
                <p class="min-w-0 flex-1 break-words">
                    <span class="font-medium">{{ entry.text }}</span>
                    <span class="text-muted-foreground">
                        · {{ entry.month }}
                    </span>
                </p>
                <template v-if="canChange && entry.removal">
                    <Button
                        v-if="entry.removal.confirm"
                        variant="outline"
                        size="sm"
                        class="mr-1"
                        :aria-label="entry.removeLabel"
                        data-testid="undo-move"
                        @click="emit('remove', entry.removal)"
                    >
                        {{ entry.removal.confirm }}
                    </Button>
                    <Button
                        v-else
                        variant="ghost"
                        size="icon-sm"
                        :aria-label="entry.removeLabel"
                        @click="emit('remove', entry.removal)"
                    >
                        <Trash2 />
                    </Button>
                </template>
            </li>
        </ul>
    </section>
</template>
