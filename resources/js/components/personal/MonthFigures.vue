<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { computed } from 'vue';
import { formatMonthName } from '@/composables/useFormat';
import { useTranslate } from '@/composables/useTranslate';
import {
    figure,
    lacksRate,
    spendingOf,
    unknownReasons,
    unknownSpreadReasons,
} from '@/lib/personal';
import type { PersonalMonth, UnknownReason } from '@/lib/personal';
import { payments } from '@/routes/personal-pages';

/**
 * What is left of a month, and the same with the yearly payments spread out. A figure that is not known is a dash with what
 * is missing, never a zero.
 */
const props = defineProps<{ month: PersonalMonth; readOnly: boolean }>();

const { t } = useTranslate();

const left = computed(() => figure(props.month.left));
const spread = computed(() => figure(props.month.spread));
const reasons = computed(() => unknownReasons(props.month));
const spreadReasons = computed(() => unknownSpreadReasons(props.month));

/** The cards whose bill is not entered yet: until then their amount is a guess, or nothing. */
const withoutBill = computed(() =>
    props.month.status === 'closed'
        ? ''
        : props.month.lines
              .filter((line) => line.asks_for_bill)
              .map(({ name }) => name)
              .join(', '),
);

/** Whoever is not shown the expenses sees what is left before them. */
const isBefore = computed(
    () =>
        'left_before_expenses' in props.month &&
        props.month.left_before_expenses === true,
);
const hasExpenses = computed(() => {
    const { expenses, onCard, ledger } = spendingOf(props.month);

    return [expenses, onCard, ledger].some(
        (amount) => amount !== null && amount.minor !== 0,
    );
});

const reasonText = (reason: UnknownReason): string =>
    ({
        pay: props.readOnly
            ? t('No pay is entered.')
            : t('Enter your pay to see what is left.'),
        household: t("The household's part: the month is not ready yet."),
        rate: t('An exchange rate is missing for :names.', {
            names: props.month.lines
                .filter(lacksRate)
                .map(({ name }) => name)
                .join(', '),
        }),
        'spread-rate': t(
            'An exchange rate is missing for a payment that is not due this month.',
        ),
    })[reason];
</script>

<template>
    <dl
        class="space-y-4 rounded-xl border p-4 sm:p-6"
        data-testid="month-figures"
    >
        <div class="space-y-1">
            <dt class="text-sm font-medium text-muted-foreground">
                {{
                    isBefore
                        ? t('Left before expenses in :month', {
                              month: formatMonthName(month.month),
                          })
                        : t('Left in :month', {
                              month: formatMonthName(month.month),
                          })
                }}
            </dt>
            <dd
                class="text-3xl font-semibold tracking-tight break-words tabular-nums sm:text-4xl"
                :class="{ 'text-destructive': left.shortfall }"
                data-testid="left"
            >
                {{ left.text }}
            </dd>
            <dd
                v-if="left.shortfall"
                class="text-sm font-medium text-destructive"
                data-testid="shortfall"
            >
                {{ t('Shortfall: more goes out than comes in.') }}
            </dd>
            <dd
                v-for="reason in reasons"
                :key="reason"
                class="text-sm break-words text-amber-700 dark:text-amber-300"
                :data-reason="reason"
            >
                {{ reasonText(reason) }}
                <Link
                    v-if="reason === 'pay' && !readOnly"
                    :href="payments()"
                    class="whitespace-nowrap underline underline-offset-4"
                >
                    {{ t('My payments') }}
                </Link>
            </dd>
            <dd
                v-if="withoutBill"
                class="text-sm break-words text-muted-foreground"
                data-testid="without-bill"
            >
                {{
                    t('The bill is not entered yet for :names.', {
                        names: withoutBill,
                    })
                }}
            </dd>
        </div>
        <div class="space-y-1 text-sm">
            <div
                class="flex flex-wrap justify-between gap-x-4 sm:justify-start"
            >
                <dt class="text-muted-foreground">
                    {{ t('With yearly payments spread out') }}
                </dt>
                <dd
                    class="font-medium whitespace-nowrap tabular-nums"
                    :class="{ 'text-destructive': spread.shortfall }"
                    data-testid="spread"
                >
                    {{ spread.text }}
                </dd>
            </div>
            <dd
                v-for="reason in spreadReasons"
                :key="reason"
                class="break-words text-amber-700 dark:text-amber-300"
                :data-reason="reason"
            >
                {{ reasonText(reason) }}
            </dd>
            <dd class="text-muted-foreground" data-testid="before-or-after">
                {{
                    hasExpenses
                        ? t('After the expenses that are entered')
                        : t('Before food and other daily spending')
                }}
            </dd>
        </div>
    </dl>
</template>
