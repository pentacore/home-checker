<script setup lang="ts">
import { CreditCard, Pencil } from '@lucide/vue';
import { computed, ref, watch } from 'vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    formatDayShort,
    formatMoney,
    formatMonthName,
} from '@/composables/useFormat';
import { useTranslate } from '@/composables/useTranslate';
import { allEntries, rowKey, rowName } from '@/lib/expenses';
import type { Category, ListedEntry, MonthOverview } from '@/lib/expenses';
import type {
    PersonalExpenseResource,
    PersonalExpensesResource,
    PersonalSharedExpenseResource,
} from '@/typefinder/resources';

/**
 * What a month is made of, or one category of it. The amount is what counts there: of a shared expense one's own share, and of
 * a card's bill what is not purchases that are entered already. What was paid wholly for others is there too, as zero, and
 * so are the shared expenses of a month where the ledger does not count, marked and with the share that is not counted: their
 * card is set here.
 */
const props = defineProps<{
    month: MonthOverview;
    chosen: string | null;
    categories: Category[];
    /** The expenses of the month, which know what the overview does not: the card, and whether it is still to come. */
    expenses: PersonalExpensesResource;
    readOnly: boolean;
    /** Whether a card can be set on a shared expense: not in a closed month, nor without any card. */
    canMark: boolean;
}>();

const emit = defineEmits<{
    edit: [expense: PersonalExpenseResource];
    mark: [entry: PersonalSharedExpenseResource];
}>();

const { t } = useTranslate();

/** So many are drawn at first: a month can have a thousand. */
const FIRST = 40;
const showsAll = ref(false);

watch(
    () => [props.chosen, props.month.month],
    () => {
        showsAll.value = false;
    },
);

const own = computed(
    () => new Map(props.expenses.expenses.map((each) => [each.id, each])),
);
const shared = computed(
    () => new Map(props.expenses.shared.map((each) => [each.id, each])),
);

function facts({ row, entry }: ListedEntry): string[] {
    const expense =
        entry.source === 'expense' ? own.value.get(String(entry.id)) : null;
    const part =
        entry.source === 'ledger' ? shared.value.get(Number(entry.id)) : null;
    const card = expense?.card ?? part?.card;

    return [
        ...(part?.counts === false
            ? [
                  t('does not count in :month', {
                      month: formatMonthName(props.month.month),
                  }),
              ]
            : []),
        ...(props.chosen === null && row.kind !== 'household'
            ? [rowName(t, row, props.categories)]
            : []),
        ...(entry.source === 'ledger'
            ? [
                  props.readOnly
                      ? t('own share, the ledger')
                      : t('your share, the ledger'),
              ]
            : []),
        ...(part?.paid && part.share.minor === 0 && part.total
            ? [
                  t(':amount in all, paid for others', {
                      amount: formatMoney(part.total),
                  }),
              ]
            : []),
        ...(expense && expense.total.currency !== expense.base.currency
            ? [formatMoney(expense.total)]
            : []),
        ...(card ? [t('paid with :card', { card: card.name })] : []),
        ...(entry.source === 'payment' ? [t('recurring payment')] : []),
        ...(entry.source === 'debt' ? [t('Debt')] : []),
        ...(entry.source === 'household' && row.kind !== 'household'
            ? [t('The household')]
            : []),
        ...(entry.calculated ? [t('calculated')] : []),
    ].filter((text) => text !== '');
}

const entries = computed(() =>
    allEntries(
        props.month,
        props.chosen,
        // A reader is only told what counts as the owner's.
        props.readOnly ? [] : props.expenses.shared,
    ).map((listed, index) => {
        const { entry } = listed;

        return {
            key: `${entry.source}-${entry.id ?? index}-${index}`,
            entry,
            facts: facts(listed).join(' · '),
            // The whole bill, of which the amount leaves out what is entered already.
            bill:
                entry.covered && entry.covered.minor !== 0
                    ? t(
                          'Card payment :whole, of which :covered is purchases already entered',
                          {
                              whole: formatMoney({
                                  minor:
                                      entry.amount.minor + entry.covered.minor,
                                  currency: entry.amount.currency,
                              }),
                              covered: formatMoney(entry.covered),
                          },
                      )
                    : null,
            expense:
                entry.source === 'expense'
                    ? (own.value.get(String(entry.id)) ?? null)
                    : null,
            part:
                entry.source === 'ledger'
                    ? (shared.value.get(Number(entry.id)) ?? null)
                    : null,
        };
    }),
);
/** What the reader is only shown the sum of, so that the list still comes to the total. */
const sums = computed(() =>
    props.month.rows.filter(
        (row) =>
            (props.chosen === null || rowKey(row) === props.chosen) &&
            (row.entries ?? []).length === 0 &&
            row.amount.minor !== 0,
    ),
);

const drawn = computed(() =>
    showsAll.value ? entries.value : entries.value.slice(0, FIRST),
);
</script>

<template>
    <div class="space-y-3">
        <ul
            v-if="entries.length + sums.length > 0"
            class="divide-y rounded-lg border"
            data-testid="entries"
        >
            <li
                v-for="{
                    key,
                    entry,
                    facts: about,
                    bill,
                    expense,
                    part,
                } in drawn"
                :key="key"
                class="flex items-start gap-2 py-2 pr-1 pl-3 text-sm"
                :data-entry="entry.name"
            >
                <span
                    class="w-13 shrink-0 py-1 whitespace-nowrap text-muted-foreground tabular-nums"
                >
                    {{ entry.day ? formatDayShort(entry.day) : '' }}
                </span>
                <div class="min-w-0 flex-1 space-y-0.5 py-1">
                    <p class="font-medium break-words">
                        {{ entry.name }}
                        <Badge
                            v-if="expense?.upcoming || part?.upcoming"
                            variant="secondary"
                            class="ml-1 align-text-bottom"
                            >{{ t('upcoming') }}</Badge
                        >
                    </p>
                    <p
                        v-if="about"
                        class="text-xs break-words text-muted-foreground"
                    >
                        {{ about }}
                    </p>
                    <p
                        v-if="bill"
                        class="text-xs break-words text-muted-foreground"
                        data-testid="covered"
                    >
                        {{ bill }}
                    </p>
                </div>
                <span
                    class="shrink-0 py-1 whitespace-nowrap tabular-nums"
                    :class="
                        part?.counts === false
                            ? 'text-muted-foreground'
                            : 'font-medium'
                    "
                >
                    {{ formatMoney(entry.amount) }}
                </span>
                <template v-if="!readOnly">
                    <Button
                        v-if="expense"
                        variant="ghost"
                        size="icon"
                        class="size-8 shrink-0"
                        :aria-label="t('Edit :name', { name: entry.name })"
                        data-testid="edit-expense"
                        @click="emit('edit', expense)"
                    >
                        <Pencil />
                    </Button>
                    <Button
                        v-else-if="part?.paid && canMark"
                        variant="ghost"
                        size="icon"
                        class="size-8 shrink-0"
                        :aria-label="
                            t('What :name was paid with', { name: entry.name })
                        "
                        data-testid="mark-entry"
                        @click="emit('mark', part)"
                    >
                        <CreditCard />
                    </Button>
                    <!-- Keeps the amounts in one column. -->
                    <span v-else class="w-8 shrink-0" />
                </template>
                <span v-else class="w-1 shrink-0" />
            </li>
            <li
                v-for="row in drawn.length < entries.length ? [] : sums"
                :key="rowKey(row)"
                class="flex items-start gap-2 py-2 pr-1 pl-3 text-sm"
                :data-sum="rowKey(row)"
            >
                <span class="w-13 shrink-0" />
                <div class="min-w-0 flex-1 space-y-0.5 py-1">
                    <p class="font-medium break-words">
                        {{ rowName(t, row, categories) }}
                    </p>
                    <p
                        v-if="row.kind === 'ledger'"
                        class="text-xs text-muted-foreground"
                    >
                        {{ t('all of it together') }}
                    </p>
                </div>
                <span
                    class="shrink-0 py-1 font-medium whitespace-nowrap tabular-nums"
                >
                    {{ formatMoney(row.amount) }}
                </span>
                <span class="shrink-0" :class="readOnly ? 'w-1' : 'w-8'" />
            </li>
        </ul>
        <Button
            v-if="drawn.length < entries.length"
            variant="outline"
            size="sm"
            data-testid="show-all-entries"
            @click="showsAll = true"
        >
            {{ t('Show all :count', { count: entries.length }) }}
        </Button>
    </div>
</template>
