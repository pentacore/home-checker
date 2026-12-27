<script setup lang="ts">
import { ChevronRight, Trash2 } from '@lucide/vue';
import { computed, ref } from 'vue';
import { Button } from '@/components/ui/button';
import {
    formatMoney,
    formatMonth,
    formatMonthShort,
} from '@/composables/useFormat';
import { useTranslate } from '@/composables/useTranslate';
import {
    belowPlanText,
    expectedWord,
    formatChange,
    historyColumns,
    overpaidText,
    planWord,
} from '@/lib/debtHistory';
import type {
    HistoryColumn,
    HistoryDebtMonth,
    HistoryMonth,
    OlderBalance,
} from '@/lib/debtHistory';
import { UNKNOWN } from '@/lib/personal';

/**
 * The history month by month, the latest first. A month of all debts opens to show those in it. An older balance is a month in
 * which nothing else is known. What a figure goes by is told in words beside it.
 */
const props = defineProps<{
    months: HistoryMonth[];
    older: OlderBalance[];
    belowPlan: string[];
    currentMonth: string;
    canChange: boolean;
}>();

defineEmits<{ remove: [balance: OlderBalance] }>();

const { t } = useTranslate();

const columns = computed(() => historyColumns(t, props.months));
const latest = computed(() => props.months.toReversed());
const olderFirst = computed(() => props.older.toReversed());

/** The months that show their debts. */
const opened = ref<string[]>([]);

function toggle(month: string): void {
    opened.value = opened.value.includes(month)
        ? opened.value.filter((other) => other !== month)
        : [...opened.value, month];
}

const debtsOf = (month: HistoryMonth): HistoryDebtMonth[] => month.debts ?? [];

const write = (month: HistoryMonth, { key, isChange }: HistoryColumn): string =>
    isChange ? formatChange(month[key]) : formatMoney(month[key]);

/** What the figure goes by, when it is not entered. */
const wordOf = (month: HistoryMonth, { key }: HistoryColumn): string | null => {
    if (key === 'paid') {
        return planWord(t, month);
    }

    return key === 'new' ? expectedWord(t, month) : null;
};

/** What there is to say about a month besides its figures. */
const notesOf = (month: HistoryMonth): string[] =>
    [belowPlanText(t, month, props.belowPlan), overpaidText(t, month)].filter(
        (note) => note !== null,
    );

const writeOlder = (
    { amount, change }: OlderBalance,
    { key }: HistoryColumn,
): string => {
    if (key === 'owed_after') {
        return formatMoney(amount);
    }

    return key === 'change' && change !== null ? formatChange(change) : UNKNOWN;
};
</script>

<template>
    <div
        class="max-h-120 overflow-auto rounded-lg border"
        tabindex="0"
        role="region"
        :aria-label="t('History month by month')"
        data-testid="history-table"
    >
        <table class="sticky-first-column w-full text-sm">
            <thead
                class="sticky top-0 z-10 bg-background text-right text-muted-foreground"
            >
                <tr>
                    <th scope="col" class="px-3 py-2 text-left font-medium">
                        {{ t('Month') }}
                    </th>
                    <th
                        v-for="column in columns"
                        :key="column.key"
                        scope="col"
                        class="px-3 py-2 font-medium whitespace-nowrap"
                    >
                        {{ column.label }}
                    </th>
                </tr>
            </thead>
            <tbody>
                <template v-for="month in latest" :key="month.month">
                    <tr
                        class="border-t text-right align-top whitespace-nowrap tabular-nums"
                        :data-history-month="month.month"
                    >
                        <th
                            scope="row"
                            class="px-3 py-1.5 text-left font-normal"
                        >
                            <button
                                v-if="debtsOf(month).length > 0"
                                type="button"
                                class="-ml-1 flex cursor-pointer items-center gap-1 rounded-sm pr-1 outline-none hover:underline focus-visible:ring-[3px] focus-visible:ring-ring/50"
                                :aria-expanded="opened.includes(month.month)"
                                data-history-open
                                @click="toggle(month.month)"
                            >
                                <ChevronRight
                                    class="size-4 text-muted-foreground transition-transform"
                                    :class="{
                                        'rotate-90': opened.includes(
                                            month.month,
                                        ),
                                    }"
                                    aria-hidden="true"
                                />
                                {{ formatMonthShort(month.month) }}
                            </button>
                            <template v-else>
                                {{ formatMonthShort(month.month) }}
                            </template>
                            <span
                                v-if="month.month === currentMonth"
                                class="block text-xs text-muted-foreground"
                                :class="{ 'pl-4': debtsOf(month).length > 0 }"
                            >
                                {{ t('so far') }}
                            </span>
                        </th>
                        <td
                            v-for="column in columns"
                            :key="column.key"
                            class="px-3 py-1.5"
                            :data-column="column.key"
                        >
                            {{ write(month, column) }}
                            <span
                                v-if="wordOf(month, column)"
                                class="block text-xs text-muted-foreground"
                            >
                                {{ wordOf(month, column) }}
                            </span>
                        </td>
                    </tr>
                    <tr v-if="notesOf(month).length > 0" class="text-left">
                        <td
                            :colspan="columns.length + 1"
                            class="px-3 pb-1.5"
                            data-testid="history-notes"
                        >
                            <p
                                v-for="note in notesOf(month)"
                                :key="note"
                                class="max-w-72 break-words sm:max-w-none"
                            >
                                {{ note }}
                            </p>
                        </td>
                    </tr>
                    <template v-if="opened.includes(month.month)">
                        <tr
                            v-for="debt in debtsOf(month)"
                            :key="debt.id"
                            class="text-right align-top whitespace-nowrap text-muted-foreground tabular-nums"
                            :data-history-debt="debt.name"
                        >
                            <th
                                scope="row"
                                class="max-w-40 min-w-24 py-1 pr-3 pl-7 text-left font-normal break-words whitespace-normal"
                            >
                                {{ debt.name }}
                            </th>
                            <td
                                v-for="column in columns"
                                :key="column.key"
                                class="px-3 py-1"
                            >
                                {{ write(debt, column) }}
                                <span
                                    v-if="wordOf(debt, column)"
                                    class="block text-xs"
                                >
                                    {{ wordOf(debt, column) }}
                                </span>
                            </td>
                        </tr>
                    </template>
                </template>
                <template v-for="balance in olderFirst" :key="balance.id">
                    <tr
                        class="border-t text-right whitespace-nowrap tabular-nums"
                        :data-history-older="balance.month"
                    >
                        <th
                            scope="row"
                            class="px-3 pt-1.5 text-left font-normal"
                        >
                            {{ formatMonthShort(balance.month) }}
                        </th>
                        <td
                            v-for="column in columns"
                            :key="column.key"
                            class="px-3 pt-1.5"
                        >
                            {{ writeOlder(balance, column) }}
                        </td>
                    </tr>
                    <tr class="text-left text-muted-foreground">
                        <td
                            :colspan="columns.length + 1"
                            class="px-3 pb-1.5 text-xs"
                        >
                            <div class="flex min-h-8 items-center gap-2">
                                {{
                                    t(
                                        "Only the balance is known: the one before that month's payment",
                                    )
                                }}
                                <Button
                                    v-if="canChange"
                                    variant="ghost"
                                    size="icon-sm"
                                    :aria-label="
                                        t(
                                            'Remove the older balance of :month',
                                            {
                                                month: formatMonth(
                                                    balance.month,
                                                ),
                                            },
                                        )
                                    "
                                    @click="$emit('remove', balance)"
                                >
                                    <Trash2 />
                                </Button>
                            </div>
                        </td>
                    </tr>
                </template>
            </tbody>
        </table>
    </div>
</template>
