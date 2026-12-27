<script setup lang="ts">
import { useHttp } from '@inertiajs/vue3';
import { useLocalStorage } from '@vueuse/core';
import { computed, ref, shallowRef, watch } from 'vue';
import ApiActionAlert from '@/components/ApiActionAlert.vue';
import ChoiceField from '@/components/personal/ChoiceField.vue';
import HistoryBars from '@/components/personal/debts/HistoryBars.vue';
import HistoryLine from '@/components/personal/debts/HistoryLine.vue';
import HistoryTable from '@/components/personal/debts/HistoryTable.vue';
import { Button } from '@/components/ui/button';
import { Skeleton } from '@/components/ui/skeleton';
import { useApiAction } from '@/composables/useApiAction';
import { useDeferredProp } from '@/composables/useDeferredProp';
import { formatList, formatMoney } from '@/composables/useFormat';
import { useTranslate } from '@/composables/useTranslate';
import {
    beginsText,
    belowPlanSum,
    differenceNote,
    headline,
    inPeriod,
    joinMarks,
    missingNow,
    unknownReason,
} from '@/lib/debtHistory';
import type {
    DebtHistory,
    HistoryDebt,
    HistoryPeriod,
    OlderBalance,
} from '@/lib/debtHistory';
import { UNKNOWN } from '@/lib/personal';
import { show } from '@/routes/personal-debt-history';
import { debtHistory as sharedHistory } from '@/routes/personal-shared';
import type { WrappedResource } from '@/typefinder/helpers';

/**
 * How the debts, or one of them, have changed: what is owed after this month and the difference, a line, what was paid and what
 * is new, each month, and what it comes to. A collected debt has the same for each of its loans. It is read after the page.
 */
const props = defineProps<{
    /** The deferred prop `history` of the page: not there until it is read. */
    history?: { data: DebtHistory };
    /** The debts it is about: all of them, or the one of the page. */
    debts: HistoryDebt[];
    /** Whether it is all debts and not one of them. */
    isAll: boolean;
    /** Those of a collected debt; none for any other. */
    loans?: { id: string; name: string }[];
    currentMonth: string;
    /** The first month of them all; null when nothing is left to pay, so that none is still to begin. */
    firstMonth: string | null;
    owner: { id: number; name: string } | null;
    /** Whether older balances can be removed. */
    canChange?: boolean;
    /** What to say under the table when older balances are in it. */
    olderNote?: string | null;
}>();

defineEmits<{ remove: [balance: OlderBalance] }>();

const { t } = useTranslate();
const { shown, failed, isLoading, retry } = useDeferredProp(
    'history',
    () => props.history,
);

const stored = useLocalStorage('debts:history-period', '12', {
    writeDefaults: false,
});
const period = computed<HistoryPeriod>({
    get: () => (stored.value === 'all' ? 'all' : '12'),
    set: (chosen) => {
        stored.value = chosen;
    },
});
const periods = computed<{ value: HistoryPeriod; label: string }[]>(() => [
    { value: '12', label: t('12 months') },
    { value: 'all', label: t('All of it') },
]);

/** The months with an older balance, by the latest answer there is; null before the first. */
const olderMonths = computed(
    () => shown.value?.data.older?.map(({ month }) => month) ?? null,
);

defineExpose({
    olderMonths,
    /** For when something from long ago has been entered. */
    showAll: (): void => {
        period.value = 'all';
    },
});

/** Stands for the whole debt among the loans to choose. */
const WHOLE = 'whole';
const loanId = ref(WHOLE);
const ofLoan = shallowRef<DebtHistory | null>(null);
const { message, run, clear } = useApiAction();
const form = useHttp({});

/** The history of the loan that is chosen. An answer that comes after another choice is dropped. */
async function readLoan(): Promise<void> {
    const id = loanId.value;
    const about = shown.value;
    const debt = props.debts[0]?.id ?? '';

    clear();

    if (id === WHOLE) {
        ofLoan.value = null;

        return;
    }

    await run(
        async () => {
            const options = { query: { loan: id } };
            const body = (await form.submit(
                props.owner === null
                    ? show({ debt }, options)
                    : sharedHistory(
                          { owner: props.owner.id, sharedDebt: debt },
                          options,
                      ),
            )) as WrappedResource<DebtHistory> | undefined;

            if (
                body !== undefined &&
                id === loanId.value &&
                about === shown.value
            ) {
                ofLoan.value = body.data;
            }

            return body;
        },
        { isReading: true },
    );
}

watch(loanId, () => {
    ofLoan.value = null;
    void readLoan();
});
// What is entered on the debt may change its loans; one that is gone cannot be shown.
watch(shown, () => {
    if (!props.loans?.some(({ id }) => id === loanId.value)) {
        loanId.value = WHOLE;
    }

    void readLoan();
});

const chosen = computed(() =>
    loanId.value === WHOLE ? (shown.value?.data ?? null) : ofLoan.value,
);

/** Everything that is drawn; null while there is nothing to draw it from. */
const view = computed(() => {
    const history = chosen.value;

    if (history === null) {
        return null;
    }

    const { months, older, line } = inPeriod(
        history,
        period.value,
        props.currentMonth,
    );
    const compared = history.periods[period.value];
    const last = months.at(-1)?.month;
    const isLoan = loanId.value !== WHOLE;

    return {
        history,
        months,
        older,
        line,
        headline: headline(
            t,
            history,
            period.value,
            props.currentMonth,
            props.owner?.name ?? null,
        ),
        missing: missingNow(history, props.currentMonth, props.debts),
        reason: unknownReason(t, history, props.debts, props.isAll),
        begins:
            history.months?.length === 0
                ? beginsText(
                      t,
                      // The line of a loan starts with the loan.
                      isLoan
                          ? (history.line?.[0]?.month ?? null)
                          : props.firstMonth,
                      props.currentMonth,
                  )
                : null,
        hasPeriod: [history.months, history.line, history.older].some(
            (all) => (all?.length ?? 0) > 0,
        ),
        note:
            compared === null
                ? null
                : differenceNote(
                      t,
                      months.filter(({ month }) => month > compared.from),
                      compared.from,
                      props.currentMonth,
                  ),
        marks: joinMarks(
            t,
            history,
            props.currentMonth,
            props.debts,
            props.isAll,
        ),
        // All debts can be paid off, and then the months go on with nothing in them.
        barsUntil:
            props.isAll && history.periods.all !== null
                ? props.currentMonth
                : last,
        sums: [
            {
                key: 'costs',
                label: t('Interest and fees so far this year'),
                text: history.costs_this_year,
            },
            // A loan has no plan of its own.
            ...(isLoan
                ? []
                : [
                      {
                          key: 'above',
                          label: t('Paid beyond the plan since the start'),
                          text: history.above_plan,
                      },
                  ]),
        ].map((sum) => ({
            ...sum,
            text: sum.text === null ? UNKNOWN : formatMoney(sum.text),
        })),
        belowPlan: isLoan ? [] : history.below_plan,
        below: isLoan
            ? null
            : belowPlanSum(t, history.below_plan, props.currentMonth),
    };
});
</script>

<template>
    <section
        class="space-y-5"
        :aria-busy="isLoading"
        aria-labelledby="debt-history"
        data-testid="debt-history"
    >
        <div class="flex flex-wrap items-center justify-between gap-3">
            <h2
                id="debt-history"
                tabindex="-1"
                class="text-base font-medium outline-none"
            >
                {{ t('History') }}
            </h2>
            <div class="flex flex-wrap items-center gap-2">
                <slot name="actions" />
                <fieldset
                    v-if="view?.hasPeriod && !failed"
                    class="flex rounded-lg border p-0.5"
                    data-testid="history-period"
                >
                    <legend class="sr-only">{{ t('Period') }}</legend>
                    <label
                        v-for="choice in periods"
                        :key="choice.value"
                        class="cursor-pointer rounded-md px-3 py-1 text-sm text-muted-foreground has-checked:bg-muted has-checked:font-medium has-checked:text-foreground has-focus-visible:ring-[3px] has-focus-visible:ring-ring/50"
                    >
                        <input
                            v-model="period"
                            type="radio"
                            name="history-period"
                            class="sr-only"
                            :value="choice.value"
                        />
                        {{ choice.label }}
                    </label>
                </fieldset>
            </div>
        </div>

        <slot name="about" />

        <div
            v-if="failed"
            role="alert"
            class="space-y-3 rounded-lg border p-4 text-sm"
            data-testid="history-failed"
        >
            <p>{{ t('The history could not be read.') }}</p>
            <Button
                type="button"
                variant="outline"
                size="sm"
                data-testid="history-retry"
                @click="retry"
            >
                {{ t('Try again') }}
            </Button>
        </div>
        <template v-else>
            <ChoiceField
                v-if="shown && (loans?.length ?? 0) > 1"
                id="history-loan"
                v-model="loanId"
                class="max-w-xs"
                :label="t('Show the history of')"
                :choices="[
                    { value: WHOLE, label: t('The whole debt') },
                    ...(loans ?? []).map(({ id, name }) => ({
                        value: id,
                        label: name,
                    })),
                ]"
            />

            <div v-if="message" class="space-y-3">
                <ApiActionAlert :message="message" />
                <Button
                    type="button"
                    variant="outline"
                    size="sm"
                    @click="readLoan"
                >
                    {{ t('Try again') }}
                </Button>
            </div>
            <div
                v-else-if="view === null"
                role="status"
                class="space-y-4"
                data-testid="history-skeleton"
            >
                <span class="sr-only">{{ t('Loading the history') }}</span>
                <Skeleton class="h-6 w-2/3" />
                <Skeleton class="h-56 w-full" />
                <Skeleton class="h-40 w-full" />
            </div>

            <template v-else>
                <p
                    v-if="view.begins"
                    class="text-sm text-muted-foreground"
                    data-testid="history-begins"
                >
                    {{ view.begins }}
                </p>
                <div v-else class="space-y-1">
                    <p
                        class="text-lg leading-snug font-medium break-words"
                        data-testid="history-headline"
                    >
                        {{ view.headline ?? UNKNOWN }}
                        <template
                            v-if="view.headline && view.missing.length > 0"
                        >
                            {{
                                t('Without :names', {
                                    names: formatList(view.missing),
                                })
                            }}.
                        </template>
                    </p>
                    <p
                        v-if="view.reason"
                        class="text-sm break-words text-amber-700 dark:text-amber-300"
                        data-testid="history-reason"
                    >
                        {{ view.reason }}
                    </p>
                    <p
                        v-if="view.headline && view.note"
                        class="text-sm text-muted-foreground"
                        data-testid="history-started"
                    >
                        {{ view.note }}
                    </p>
                </div>

                <HistoryLine
                    v-if="view.line && view.line.length > 0"
                    :points="view.line"
                    :marks="view.marks"
                    :currency="view.history.currency"
                    :is-all="isAll"
                />
                <HistoryBars
                    v-if="view.months.length > 0"
                    :months="view.months"
                    :until="view.barsUntil ?? currentMonth"
                    :currency="view.history.currency"
                />
                <HistoryTable
                    v-if="view.months.length + view.older.length > 0"
                    :months="view.months"
                    :older="view.older"
                    :below-plan="view.belowPlan"
                    :current-month="currentMonth"
                    :can-change="canChange === true"
                    @remove="$emit('remove', $event)"
                />
                <p
                    v-if="olderNote && view.older.length > 0"
                    class="text-sm text-muted-foreground"
                    data-testid="older-note"
                >
                    {{ olderNote }}
                </p>

                <dl
                    v-if="view.begins === null"
                    class="space-y-1 text-sm"
                    data-testid="history-sums"
                >
                    <div
                        v-for="sum in view.sums"
                        :key="sum.key"
                        class="flex flex-wrap gap-x-2"
                    >
                        <dt class="text-muted-foreground">{{ sum.label }}</dt>
                        <dd class="font-medium tabular-nums">
                            {{ sum.text }}
                        </dd>
                    </div>
                    <div v-if="view.below" class="flex flex-wrap gap-x-2">
                        <dt class="text-muted-foreground">
                            {{ t('Less than planned') }}
                        </dt>
                        <dd class="font-medium break-words">
                            {{ view.below }}
                        </dd>
                    </div>
                </dl>
            </template>
        </template>
    </section>
</template>
