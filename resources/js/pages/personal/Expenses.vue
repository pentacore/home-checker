<script setup lang="ts">
import { Head, Link, router, setLayoutProps, usePage } from '@inertiajs/vue3';
import { ChevronLeft, ChevronRight } from '@lucide/vue';
import { computed, nextTick, ref } from 'vue';
import ApiActionAlert from '@/components/ApiActionAlert.vue';
import DeleteDialog from '@/components/costs/DeleteDialog.vue';
import AskAboutExpenses from '@/components/personal/AskAboutExpenses.vue';
import CategoryBars from '@/components/personal/expenses/CategoryBars.vue';
import ComingList from '@/components/personal/expenses/ComingList.vue';
import EntryCardDialog from '@/components/personal/expenses/EntryCardDialog.vue';
import EntryList from '@/components/personal/expenses/EntryList.vue';
import ExpenseDialog from '@/components/personal/expenses/ExpenseDialog.vue';
import KvarExplanation from '@/components/personal/expenses/KvarExplanation.vue';
import MonthColumns from '@/components/personal/expenses/MonthColumns.vue';
import SamePurchase from '@/components/personal/expenses/SamePurchase.vue';
import SavedExpense from '@/components/personal/expenses/SavedExpense.vue';
import OwnerHeader from '@/components/personal/OwnerHeader.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { useExpensesAnswer } from '@/composables/useExpensesAnswer';
import {
    formatMoney,
    formatMonth,
    formatMonthName,
} from '@/composables/useFormat';
import { useTranslate } from '@/composables/useTranslate';
import {
    chosenKey,
    comparedWith,
    differenceText,
    inNoRow,
    missingNotes,
    rowKey,
    rowName,
    rowsWith,
    worthTelling,
} from '@/lib/expenses';
import type { MonthOverview, SavedPurchase } from '@/lib/expenses';
import { shiftMonth } from '@/lib/months';
import { UNKNOWN } from '@/lib/personal';
import { destroy } from '@/routes/personal-expenses';
import {
    categories as chooseCategories,
    expenses as ownExpenses,
    month as ownMonth,
    shared,
    sharedExpenses,
} from '@/routes/personal-pages';
import type { PageProps } from '@/typefinder/pages';
import type {
    PersonalExpenseResource,
    PersonalSharedExpenseResource,
} from '@/typefinder/resources';

/**
 * Where the person's money went, by category, in a month and in the twelve that end with it, or that of someone who shares
 * it: then there is nothing on the page that changes anything. The chosen category is in the address, so that a link, the way
 * back and another month keep it.
 */
const props = defineProps<PageProps['personal/Expenses']>();

const { t } = useTranslate();
const page = usePage();

const LONGEST_AHEAD = 12;

const monthRoute = (month?: string, category?: string | null) => {
    const options = { query: category ? { category } : {} };

    return props.owner === null
        ? ownExpenses(month, options)
        : sharedExpenses({ owner: props.owner.id, month }, options);
};

setLayoutProps({
    breadcrumbs:
        props.owner === null
            ? [{ title: 'My expenses', href: ownExpenses() }]
            : [
                  { title: 'Shared with me', href: shared() },
                  { title: props.owner.name, href: monthRoute() },
              ],
});

const months = computed(() => props.overview.data.months);
const current = computed(() => months.value.at(-1) as MonthOverview);
const isAhead = computed(() => props.month > props.currentMonth);
const previous = computed(() => shiftMonth(props.month, -1));
const next = computed(() =>
    props.month < shiftMonth(props.currentMonth, LONGEST_AHEAD)
        ? shiftMonth(props.month, 1)
        : null,
);

const chosen = computed(() => chosenKey(page.url, props.categories));

function choose(key: string | null): void {
    router.replace({
        url: monthRoute(
            /\d{4}-\d{2}(\?|$)/.test(page.url) ? props.month : undefined,
            key,
        ).url,
        preserveState: true,
        preserveScroll: true,
    });
}

const rows = computed(() => rowsWith(current.value, chosen.value));
/** The way to the page for categories stands by what has none, and by itself when everything has one. */
const hasUncategorised = computed(() =>
    rows.value.some(({ kind }) => kind === 'uncategorised'),
);
const chosenRow = computed(
    () => rows.value.find((row) => rowKey(row) === chosen.value) ?? null,
);
const comparison = computed(() =>
    comparedWith(months.value, props.currentMonth),
);
const notes = computed(() => missingNotes(t, current.value));
const monthName = computed(() => formatMonthName(props.month));

/** Whether there is something to list although nothing of it counts. A reader is only told what is the owner's. */
const hasUncounted = computed(
    () =>
        !props.readOnly && inNoRow(props.expenses.data.shared, null).length > 0,
);

/** Why the shared expenses are in no figure, in a month opened before the ledger counted. */
const uncountedText = computed(() => {
    const at = { month: monthName.value };

    if (props.expenses.data.counts_ledger !== false) {
        return null;
    }

    if (props.readOnly) {
        return t(
            'The ledger does not count in :month: shared expenses, loans and repayments are not in the figures.',
            at,
        );
    }

    return props.month < props.currentMonth
        ? t(
              'The ledger does not count in :month. Shared expenses are shown here, but are not in the figures.',
              at,
          )
        : t(
              'The ledger counts from the next month you open. Shared expenses are shown here but do not count in :month.',
              at,
          );
});

/** The heading of the list, which also says what a choice did. */
const listTitle = computed(() =>
    chosenRow.value === null
        ? t('Everything in :month', { month: monthName.value })
        : t(':name in :month: :amount', {
              name: rowName(t, chosenRow.value, props.categories),
              month: monthName.value,
              amount: chosenRow.value.amount
                  ? formatMoney(chosenRow.value.amount)
                  : UNKNOWN,
          }),
);

const comingCount = computed(() =>
    props.coming === null
        ? 0
        : props.coming.data.expenses.length + props.coming.data.shared.length,
);

const answers = useExpensesAnswer();
/** What was refused about someone who is not asked about any longer. */
const answerMessage = computed(() =>
    props.unanswered.some(({ member_id }) => member_id === answers.about.value)
        ? null
        : answers.message.value,
);

const heading = ref<HTMLElement | null>(null);
const saved = ref<SavedPurchase[]>([]);

function focusHeading(): void {
    void nextTick(() => heading.value?.focus());
}

const dialogOpen = ref(false);
const editing = ref<PersonalExpenseResource | null>(null);

function edit(expense: PersonalExpenseResource | null): void {
    saved.value = [];
    editing.value = expense;
    dialogOpen.value = true;
}

const markOpen = ref(false);
const marking = ref<PersonalSharedExpenseResource | null>(null);

function mark(entry: PersonalSharedExpenseResource): void {
    marking.value = entry;
    markOpen.value = true;
}

const removeOpen = ref(false);
const removing = ref<PersonalExpenseResource | null>(null);

function remove(expense: PersonalExpenseResource): void {
    dialogOpen.value = false;
    removing.value = expense;
    removeOpen.value = true;
}
</script>

<template>
    <Head :title="owner?.name ?? t('My expenses')" />

    <div class="max-w-6xl space-y-6 p-4">
        <OwnerHeader v-if="owner" :owner="owner" current="expenses" />

        <header
            class="flex flex-wrap items-center justify-between gap-x-4 gap-y-3"
        >
            <component
                :is="owner ? 'h2' : 'h1'"
                ref="heading"
                tabindex="-1"
                class="text-xl font-semibold tracking-tight outline-none"
                :class="{ 'sr-only': owner }"
            >
                {{ owner ? t('Expenses') : t('My expenses') }}
            </component>
            <nav class="flex items-center gap-2" :aria-label="t('Months')">
                <Button variant="outline" size="icon-sm" as-child>
                    <Link
                        :href="monthRoute(previous, chosen)"
                        :aria-label="
                            t('Show :month', { month: formatMonth(previous) })
                        "
                        data-testid="previous-month"
                    >
                        <ChevronLeft />
                    </Link>
                </Button>
                <span class="font-medium" data-testid="month-name">
                    {{ formatMonth(month) }}
                </span>
                <Button v-if="next" variant="outline" size="icon-sm" as-child>
                    <Link
                        :href="monthRoute(next, chosen)"
                        :aria-label="
                            t('Show :month', { month: formatMonth(next) })
                        "
                        data-testid="next-month"
                    >
                        <ChevronRight />
                    </Link>
                </Button>
            </nav>
            <Button
                v-if="!readOnly"
                class="max-sm:w-full"
                data-testid="add-expense"
                @click="edit(null)"
            >
                {{ t('Add expense') }}
            </Button>
        </header>

        <SavedExpense
            v-if="!readOnly"
            :purchases="worthTelling(saved, month)"
            :month="month"
        />

        <template v-if="!readOnly">
            <AskAboutExpenses
                v-if="unanswered.length > 0"
                :people="unanswered"
                :answers="answers"
                @answered="focusHeading"
            />
            <ApiActionAlert :message="answerMessage" />
            <SamePurchase
                v-if="samePurchases.length > 0"
                :pairs="samePurchases"
                :expenses="expenses.data"
                @answered="focusHeading"
            />
        </template>

        <section
            v-if="canStart"
            class="max-w-prose space-y-3 rounded-xl border p-4 text-sm"
            data-testid="start"
        >
            <p>
                {{
                    t(
                        'Here are only the expenses you enter. Get started with My month to see your payments, your debts and your part of the household here too, and what you have left.',
                    )
                }}
            </p>
            <Button size="sm" variant="outline" as-child>
                <Link :href="ownMonth()">{{ t('Get started') }}</Link>
            </Button>
        </section>

        <section
            class="space-y-3 rounded-xl border p-4 sm:p-6"
            :aria-label="t('Total')"
            data-testid="total"
        >
            <div class="space-y-1">
                <p class="text-sm font-medium text-muted-foreground">
                    {{ t('Total in :month', { month: monthName }) }}
                    <template v-if="current.running">
                        {{ t('so far') }}
                    </template>
                    <Badge v-else-if="isAhead" variant="secondary">{{
                        t('upcoming')
                    }}</Badge>
                </p>
                <p
                    class="text-3xl font-semibold tracking-tight break-words tabular-nums sm:text-4xl"
                    data-testid="total-amount"
                >
                    {{ current.total ? formatMoney(current.total) : UNKNOWN }}
                </p>
                <p
                    v-if="comparison"
                    class="text-sm text-muted-foreground"
                    data-testid="difference"
                >
                    {{ differenceText(t, comparison) }}
                </p>
                <p
                    v-for="note in notes"
                    :key="note"
                    class="text-sm break-words text-amber-700 dark:text-amber-300"
                    data-testid="missing"
                >
                    {{ note }}
                </p>
                <p
                    v-if="uncountedText"
                    class="text-sm break-words text-muted-foreground"
                    data-testid="ledger-not-counted"
                >
                    {{ uncountedText }}
                </p>
            </div>
            <KvarExplanation :month="current" />
        </section>

        <div class="grid grid-cols-1 gap-6 lg:grid-cols-2 lg:gap-10">
            <section class="min-w-0 space-y-3" data-testid="split">
                <div class="flex min-h-8 items-center justify-between gap-3">
                    <h2 class="text-base font-medium">{{ t('Breakdown') }}</h2>
                    <Button
                        v-if="chosen !== null"
                        variant="ghost"
                        size="sm"
                        data-testid="choose-none"
                        @click="choose(null)"
                    >
                        {{ t('Show all') }}
                    </Button>
                </div>
                <CategoryBars
                    v-if="rows.length > 0"
                    :model-value="chosen"
                    :rows="rows"
                    :categories="categories"
                    :total="current.total"
                    @update:model-value="choose"
                >
                    <template v-if="!readOnly" #uncategorised>
                        <Link
                            :href="chooseCategories()"
                            class="text-sm underline underline-offset-4"
                            data-testid="choose-categories"
                        >
                            {{ t('Choose categories') }}
                        </Link>
                    </template>
                </CategoryBars>
                <p v-else class="text-sm text-muted-foreground">
                    {{
                        hasUncounted
                            ? t('Nothing in :month counts as yours.', {
                                  month: monthName,
                              })
                            : t('Nothing is entered in :month.', {
                                  month: monthName,
                              })
                    }}
                </p>
                <p v-if="!readOnly && !hasUncategorised" class="text-sm">
                    <Link
                        :href="chooseCategories()"
                        class="underline underline-offset-4"
                        data-testid="choose-categories"
                    >
                        {{ t('Choose categories') }}
                    </Link>
                </p>
            </section>

            <section class="min-w-0 space-y-3">
                <h2 class="flex min-h-8 items-center text-base font-medium">
                    {{ t('Month by month') }}
                </h2>
                <MonthColumns
                    :months="months"
                    :chosen="chosen"
                    :categories="categories"
                    :currency="baseCurrency"
                    :current-month="currentMonth"
                />
            </section>
        </div>

        <section
            v-if="rows.length > 0 || hasUncounted"
            class="max-w-4xl space-y-3"
        >
            <h2 class="text-base font-medium break-words">
                <span role="status" data-testid="list-title">{{
                    listTitle
                }}</span>
            </h2>
            <EntryList
                :month="current"
                :chosen="chosen"
                :categories="categories"
                :expenses="expenses.data"
                :read-only="readOnly"
                :can-mark="!closed && cards.length > 0"
                @edit="edit"
                @mark="mark"
            />
        </section>

        <section v-if="coming && comingCount > 0" class="max-w-4xl space-y-3">
            <div class="space-y-1">
                <h2 class="text-base font-medium">
                    {{ t('Upcoming expenses') }}
                </h2>
                <p class="text-sm text-muted-foreground">
                    {{ t('Each counts in the month of its day already now.') }}
                </p>
            </div>
            <ComingList
                :coming="coming.data"
                :categories="categories"
                @edit="edit"
            />
        </section>

        <template v-if="!readOnly">
            <ExpenseDialog
                v-model:open="dialogOpen"
                :expense="editing"
                :categories="categories"
                :cards="cards"
                :parties="parties"
                :ledger-readers="ledgerReaders"
                :uncounted-months="uncountedMonths"
                :suggestions="suggestions"
                :base-currency="baseCurrency"
                :today="today"
                :closed="closed && editing?.spent_on.startsWith(month)"
                @saved="saved = $event"
                @remove="remove"
            />
            <EntryCardDialog
                v-model:open="markOpen"
                :entry="marking"
                :cards="cards"
            />
            <DeleteDialog
                v-model:open="removeOpen"
                :title="
                    t('Remove :name?', { name: removing?.description ?? '' })
                "
                :description="
                    t('The expense goes away for good, from every total.')
                "
                :target="removing ? destroy({ expense: removing.id }) : null"
                :confirm-label="t('Remove')"
                @deleted="focusHeading"
            />
        </template>
    </div>
</template>
