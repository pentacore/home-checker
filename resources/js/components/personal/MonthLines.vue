<script setup lang="ts">
import { Link, usePage } from '@inertiajs/vue3';
import { Pencil } from '@lucide/vue';
import { computed } from 'vue';
import SortControl from '@/components/personal/SortControl.vue';
import { Button } from '@/components/ui/button';
import { formatMoney, formatMonth, formatRate } from '@/composables/useFormat';
import { useSorting } from '@/composables/useSorting';
import { useTranslate } from '@/composables/useTranslate';
import { UNKNOWN, figure, lacksRate } from '@/lib/personal';
import type { PersonalLine, PersonalMonth } from '@/lib/personal';
import { sortLines } from '@/lib/sorting';
import { show as householdMonth } from '@/routes/month-pages';
import { debt, sharedDebt } from '@/routes/personal-pages';

/**
 * What comes in and what goes out of a month, a row each. The amount to the right is what the row counts in the household's
 * currency, so that the rows add up to what is left; what was planned and really paid stands under it.
 */
const props = defineProps<{
    month: PersonalMonth;
    /** Whether there is anything to change: never on the page of someone else. */
    editable: boolean;
    readOnly: boolean;
    /** Whose page it is, when it is someone else's. */
    ownerId: number | null;
}>();

const emit = defineEmits<{
    /** Null for the pay. */
    edit: [line: PersonalLine | null];
    remove: [line: PersonalLine];
    /** The new bill of a card is to be entered. */
    bill: [line: PersonalLine];
}>();

const { t } = useTranslate();
const page = usePage();

const sorting = useSorting('month-lines', ['added', 'amount', 'name']);
const choices = computed(() => [
    { value: 'added' as const, label: t('Order added') },
    { value: 'amount' as const, label: t('Amount') },
    { value: 'name' as const, label: t('Name') },
]);

type Row = {
    key: string;
    name: string;
    amount: string;
    /** Under the amount. */
    amounts: string[];
    /** Under the name. */
    about: string[];
    note: string | null;
    /** What the reader should know before trusting the amount. */
    warnings: string[];
    muted: boolean;
    line: PersonalLine | null;
    kind: 'pay' | 'household' | 'line';
};

const isStored = computed(() => props.month.status !== 'planned');

const nothingPaid = (): string[] =>
    isStored.value ? [t('actual: :amount', { amount: UNKNOWN })] : [];

const payRow = computed<Row>(() => {
    const { planned, actual, source } = props.month.pay;
    const warnings =
        source === 'none' && actual === null ? [t('No pay is entered.')] : [];

    return {
        key: 'pay',
        name: t('Pay'),
        amount: figure(actual ?? planned).text,
        amounts:
            actual === null
                ? nothingPaid()
                : [
                      ...(planned
                          ? [
                                t('planned: :amount', {
                                    amount: formatMoney(planned),
                                }),
                            ]
                          : []),
                      t('actual: :amount', { amount: formatMoney(actual) }),
                  ],
        about:
            source === 'household' && actual === null
                ? [t("from the household's income")]
                : [],
        note: null,
        warnings,
        muted: false,
        line: null,
        kind: 'pay',
    };
});

const householdRow = computed<Row | null>(() => {
    const { state, amount, incomplete, stored } = props.month.household;

    if (state === 'no_part') {
        return null;
    }

    const known = state === 'amount';

    return {
        key: 'household',
        name: t('The household'),
        amount: figure(amount).text,
        amounts: [],
        about:
            known && !stored
                ? [t('calculated, as the household has not opened the month')]
                : [],
        note: null,
        warnings: [
            ...(known ? [] : [t('The month is not ready yet')]),
            ...(incomplete
                ? [
                      t(
                          "Incomplete: a part of the household's costs is not known yet and counts as zero.",
                      ),
                  ]
                : []),
        ],
        muted: false,
        line: null,
        kind: 'household',
    };
});

/** What is behind the amount a line counts: what was planned and paid, and the rate when it was converted. */
function amountsOf(line: PersonalLine): string[] {
    const { planned, actual, rate } = line;
    const foreign = planned.currency !== props.month.base_currency;
    // An extra payment on a debt has nothing planned.
    const isExtra = line.debt_id !== null && !line.due && line.counts;
    const paid =
        actual === null
            ? nothingPaid()
            : [t('actual: :amount', { amount: formatMoney(actual) })];

    return [
        ...(!isExtra && (foreign || actual !== null || !line.counts)
            ? [t('planned: :amount', { amount: formatMoney(planned) })]
            : []),
        ...paid,
        ...(rate === null
            ? []
            : [t('rate: :rate', { rate: formatRate(rate) })]),
    ];
}

function rowOf(line: PersonalLine, index: number): Row {
    const warnings: string[] = [];

    if (lacksRate(line)) {
        warnings.push(t('An exchange rate is missing right now.'));
    } else if (!line.counts) {
        warnings.push(t('Not due this month, so it is not counted.'));
    } else if (!line.due && line.debt_id === null) {
        warnings.push(
            t('Not due this month, but the actual amount is counted.'),
        );
    }

    return {
        key: line.id ?? `${line.payment_id ?? line.debt_id}-${index}`,
        name: line.name,
        amount: figure(line.base).text,
        amounts: amountsOf(line),
        about: [
            line.debt_id === null
                ? ''
                : line.due || !line.counts
                  ? t('Debt')
                  : t('Extra payment'),
            line.comment ?? '',
            line.last_payment === null || line.interval === 'once'
                ? ''
                : t('last payment :month', {
                      month: formatMonth(line.last_payment),
                  }),
        ].filter((text) => text !== ''),
        note: line.note,
        warnings,
        muted: !line.counts,
        line,
        kind: 'line',
    };
}

/** A debt has its own page, on the page of someone else too. */
const debtOf = (id: string) =>
    props.ownerId === null
        ? debt({ debt: id })
        : sharedDebt({ owner: props.ownerId, sharedDebt: id });

/** The pay and the household are not among them: they stay on top. */
const linesOf = (direction: PersonalLine['direction']): Row[] =>
    sortLines(
        props.month.lines.filter((line) => line.direction === direction),
        sorting.value,
        page.props.locale,
        props.month.status === 'closed',
    ).map(rowOf);

const sections = computed(() => [
    { key: 'in', title: t('In'), rows: [payRow.value, ...linesOf('in')] },
    {
        key: 'out',
        title: t('Out'),
        rows: [
            ...(householdRow.value ? [householdRow.value] : []),
            ...linesOf('out'),
        ],
    },
]);

/** The month of the household says what it lacks, to those who may open it. */
const mayOpenHousehold = computed(
    () => !props.readOnly && page.props.auth.user.role === 'manager',
);
</script>

<template>
    <div class="space-y-6">
        <SortControl
            v-if="month.lines.length > 1"
            v-model="sorting"
            :choices="choices"
        />
        <section
            v-for="section in sections"
            :key="section.key"
            class="space-y-2"
            :data-testid="`lines-${section.key}`"
        >
            <h2 class="text-base font-medium">{{ section.title }}</h2>
            <p
                v-if="section.rows.length === 0"
                class="text-sm text-muted-foreground"
            >
                {{ t('Nothing goes out this month.') }}
            </p>
            <ul v-else class="divide-y rounded-lg border">
                <li
                    v-for="row in section.rows"
                    :key="row.key"
                    class="flex items-start gap-2 py-2 pr-1 pl-3 text-sm"
                    :class="{ 'pr-3': !editable }"
                    :data-line="row.name"
                    :data-kind="row.kind"
                >
                    <div class="min-w-0 flex-1 space-y-0.5 py-1">
                        <p
                            class="font-medium break-words"
                            :class="{ 'text-muted-foreground': row.muted }"
                        >
                            <Link
                                v-if="row.line?.debt_id"
                                :href="debtOf(row.line.debt_id)"
                                class="underline underline-offset-4"
                                data-testid="debt-link"
                            >
                                {{ row.name }}
                            </Link>
                            <template v-else>{{ row.name }}</template>
                        </p>
                        <p
                            v-if="row.about.length > 0"
                            class="text-xs break-words whitespace-pre-line text-muted-foreground"
                            data-testid="line-about"
                        >
                            {{ row.about.join(' · ') }}
                        </p>
                        <p
                            v-if="
                                row.line?.debt_left && !row.line.asks_for_bill
                            "
                            class="text-xs break-words text-muted-foreground"
                            data-testid="debt-left"
                        >
                            {{
                                t('left after the payment: :amount', {
                                    amount: formatMoney(row.line.debt_left),
                                })
                            }}
                        </p>
                        <p
                            v-if="row.note"
                            class="text-xs break-words whitespace-pre-line text-muted-foreground"
                            data-testid="line-note"
                        >
                            {{ t('This month: :note', { note: row.note }) }}
                        </p>
                        <p
                            v-for="warning in row.warnings"
                            :key="warning"
                            class="text-xs break-words text-amber-700 dark:text-amber-300"
                            data-testid="line-warning"
                        >
                            {{ warning }}
                            <Link
                                v-if="
                                    row.kind === 'household' &&
                                    month.household.state === 'not_ready' &&
                                    mayOpenHousehold
                                "
                                :href="householdMonth(month.month)"
                                class="whitespace-nowrap underline underline-offset-4"
                            >
                                {{ t('Show the month') }}
                            </Link>
                        </p>
                        <Button
                            v-if="
                                row.line?.asks_for_bill &&
                                !readOnly &&
                                month.status !== 'closed'
                            "
                            variant="outline"
                            size="sm"
                            class="mt-1 h-auto min-h-8 py-1.5 text-left whitespace-normal"
                            data-testid="new-bill"
                            @click="emit('bill', row.line)"
                        >
                            {{ t('New bill? Enter what you owe') }}
                        </Button>
                        <Button
                            v-if="editable && row.line && !row.line.counts"
                            variant="outline"
                            size="sm"
                            class="mt-1"
                            :aria-label="t('Remove :name', { name: row.name })"
                            data-testid="remove-line"
                            @click="emit('remove', row.line)"
                        >
                            {{ t('Remove') }}
                        </Button>
                    </div>
                    <div class="shrink-0 py-1 text-right tabular-nums">
                        <p
                            class="font-medium whitespace-nowrap"
                            data-testid="line-amount"
                        >
                            {{ row.amount }}
                        </p>
                        <p
                            v-for="amount in row.amounts"
                            :key="amount"
                            class="text-xs whitespace-nowrap text-muted-foreground"
                            data-testid="line-detail"
                        >
                            {{ amount }}
                        </p>
                    </div>
                    <template v-if="editable">
                        <Button
                            v-if="row.kind !== 'household'"
                            variant="ghost"
                            size="icon"
                            class="size-8 shrink-0"
                            :aria-label="t('Edit :name', { name: row.name })"
                            data-testid="edit-line"
                            @click="emit('edit', row.line)"
                        >
                            <Pencil />
                        </Button>
                        <!-- Keeps the amounts in one column. -->
                        <span v-else class="w-8 shrink-0" />
                    </template>
                </li>
            </ul>
        </section>
    </div>
</template>
