<script setup lang="ts">
import { computed } from 'vue';
import { formatMoney, formatMonthShort } from '@/composables/useFormat';
import { useTranslate } from '@/composables/useTranslate';
import {
    figure,
    inOtherMonths,
    spendingOf,
    unknownReasons,
} from '@/lib/personal';
import type { PersonalMonth, UnknownReason } from '@/lib/personal';

/**
 * What is left of each month to come, with what does not come back every month named under its month. It scrolls sideways
 * inside its own box, never the page.
 */
const props = defineProps<{ months: PersonalMonth[] }>();

const { t } = useTranslate();

/** What is entered ahead: each has its own amounts, so only the sums are here. */
const spendingLines = (month: PersonalMonth) => {
    const { expenses, onCard, movesIn, movesOut, ledger } = spendingOf(month);

    return [
        { key: 'expenses', name: t('Expenses'), amount: expenses, sign: '' },
        {
            key: 'on-card',
            name: t('Bought by card'),
            amount: onCard,
            sign: '',
            comment: t('not counted in Left'),
        },
        { key: 'moves-in', name: t('Ledger'), amount: movesIn, sign: '+' },
        { key: 'moves-out', name: t('Ledger'), amount: movesOut, sign: '' },
        {
            key: 'ledger',
            name: t('Ledger'),
            amount: ledger && {
                ...ledger,
                minor: Math.abs(ledger.minor),
            },
            sign: ledger && ledger.minor > 0 ? '+' : '',
        },
    ].flatMap(({ key, name, amount, sign, comment }) =>
        amount === null || amount.minor === 0
            ? []
            : [
                  {
                      key,
                      name,
                      amount: `${sign}${formatMoney(amount)}`,
                      comment: comment ?? null,
                  },
              ],
    );
};

const isBefore = computed(() =>
    props.months.some(
        (month) =>
            'left_before_expenses' in month &&
            month.left_before_expenses === true,
    ),
);

const columns = computed(() =>
    props.months.map((month) => ({
        key: month.month,
        title: formatMonthShort(month.month),
        left: figure(month.left),
        reasons: unknownReasons(month),
        incomplete: month.household.incomplete && month.left !== null,
        lines: [
            ...inOtherMonths(month).map((line, index) => ({
                key: line.payment_id ?? line.debt_id ?? String(index),
                name: line.name,
                amount: `${line.direction === 'in' ? '+' : ''}${formatMoney(line.planned)}`,
                comment: line.comment,
            })),
            ...spendingLines(month),
        ],
    })),
);
const hasOthers = computed(() =>
    columns.value.some(({ lines }) => lines.length > 0),
);

/** The cards that are counted as if nothing more was bought with them. */
const cards = computed(() =>
    [
        ...new Set(
            props.months.flatMap((month) => month.cards_without_purchases),
        ),
    ].join(', '),
);

const reasonText = (reason: UnknownReason): string =>
    ({
        pay: t('No pay'),
        household: t('Not ready'),
        rate: t('No rate'),
        'spread-rate': '',
    })[reason];
</script>

<template>
    <section class="space-y-2" data-testid="coming">
        <h2 class="text-base font-medium">{{ t('Coming months') }}</h2>
        <div
            class="overflow-x-auto rounded-lg border"
            tabindex="0"
            role="region"
            :aria-label="t('Coming months')"
            data-testid="coming-box"
        >
            <table class="sticky-first-column w-full text-sm">
                <thead class="bg-muted/50 text-muted-foreground">
                    <tr>
                        <th
                            scope="col"
                            class="min-w-26 px-3 py-2 text-left font-medium"
                        >
                            {{ t('Month') }}
                        </th>
                        <th
                            v-for="column in columns"
                            :key="column.key"
                            scope="col"
                            class="px-3 py-2 text-right font-medium whitespace-nowrap"
                        >
                            {{ column.title }}
                        </th>
                    </tr>
                </thead>
                <tbody>
                    <tr class="border-t align-top">
                        <th scope="row" class="px-3 py-2 text-left font-medium">
                            {{
                                isBefore ? t('Left before expenses') : t('Left')
                            }}
                        </th>
                        <td
                            v-for="column in columns"
                            :key="column.key"
                            class="px-3 py-2 text-right tabular-nums"
                            :data-month="column.key"
                        >
                            <p
                                class="font-medium whitespace-nowrap"
                                :class="{
                                    'text-destructive': column.left.shortfall,
                                }"
                            >
                                {{ column.left.text }}
                            </p>
                            <p
                                v-if="column.left.shortfall"
                                class="text-xs text-destructive"
                            >
                                {{ t('Shortfall') }}
                            </p>
                            <p
                                v-for="reason in column.reasons"
                                :key="reason"
                                class="text-xs whitespace-nowrap text-amber-700 dark:text-amber-300"
                            >
                                {{ reasonText(reason) }}
                            </p>
                            <p
                                v-if="column.incomplete"
                                class="text-xs whitespace-nowrap text-amber-700 dark:text-amber-300"
                            >
                                {{ t('Incomplete') }}
                            </p>
                        </td>
                    </tr>
                    <tr v-if="hasOthers" class="border-t align-top">
                        <th scope="row" class="px-3 py-2 text-left font-medium">
                            {{ t('Not every month') }}
                        </th>
                        <td
                            v-for="column in columns"
                            :key="column.key"
                            class="px-3 py-2 text-right"
                            :data-others="column.key"
                        >
                            <ul class="space-y-2">
                                <li
                                    v-for="line in column.lines"
                                    :key="line.key"
                                    class="ml-auto w-max max-w-44"
                                >
                                    <p class="break-words">{{ line.name }}</p>
                                    <p
                                        class="text-xs whitespace-nowrap text-muted-foreground tabular-nums"
                                    >
                                        {{ line.amount }}
                                    </p>
                                    <p
                                        v-if="line.comment"
                                        class="line-clamp-2 text-xs break-words text-muted-foreground"
                                        :title="line.comment"
                                    >
                                        {{ line.comment }}
                                    </p>
                                </li>
                            </ul>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
        <p
            v-if="cards"
            class="text-sm break-words text-muted-foreground"
            data-testid="without-purchases"
        >
            {{
                t('What is left is counted without new purchases on :names.', {
                    names: cards,
                })
            }}
        </p>
    </section>
</template>
