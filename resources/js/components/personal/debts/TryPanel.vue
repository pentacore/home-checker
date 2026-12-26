<script setup lang="ts">
import { router, useHttp } from '@inertiajs/vue3';
import { computed, nextTick, ref, watch } from 'vue';
import ApiActionAlert from '@/components/ApiActionAlert.vue';
import MonthField from '@/components/costs/MonthField.vue';
import TextField from '@/components/mortgage/TextField.vue';
import ChoiceField from '@/components/personal/ChoiceField.vue';
import BelowMinimums from '@/components/personal/debts/BelowMinimums.vue';
import { Button } from '@/components/ui/button';
import { useApiAction } from '@/composables/useApiAction';
import { formatMoney, formatMonth } from '@/composables/useFormat';
import { useLatestAnswer } from '@/composables/useLatestAnswer';
import { useTranslate } from '@/composables/useTranslate';
import { isMonthKey } from '@/lib/costs';
import {
    amountText,
    capitalised,
    dueSuggestion,
    hasAmount,
    interestText,
    outcomeOf,
    paidText,
    planInForce,
    planText,
    readPlan,
    trialDifferences,
    wayLabel,
    waysFor,
} from '@/lib/debts';
import type { Debt, DebtInterval, DebtTrial, PlanBody } from '@/lib/debts';
import { loanDifferences } from '@/lib/loans';
import { moneyInputValue, parseMoneyInput } from '@/lib/parseMoneyInput';
import { store } from '@/routes/personal-debt-plans';
import { tryMethod } from '@/routes/personal-debts';
import type { PaymentWay } from '@/typefinder/enums';
import type { WrappedResource } from '@/typefinder/helpers';

/**
 * How the debt is paid and where that leads, and beside it another payment to try. Trying changes nothing: the server is
 * asked as the person types, and "Use" sends just what the answer on the page is about. Between the two is a place for what
 * the payment is divided among.
 */
const props = defineProps<{
    debt: Debt;
    currentMonth: string;
    /** Whether there is another payment to try: not for someone else, nor when nothing is left to pay. */
    canTry: boolean;
    readOnly: boolean;
}>();

/** What is tried right now, for the curve. */
const trial = defineModel<DebtTrial | null>('trial', { required: true });

const { t } = useTranslate();

/** The present payment unless it is made already, then the next: where the server counts from too. */
const firstMonth = computed(
    () => props.debt.counted_from ?? props.currentMonth,
);
const plan = computed(() => planInForce(props.debt.plans, firstMonth.value));
const laterPlans = computed(() =>
    props.debt.plans.filter(({ from }) => from > firstMonth.value),
);
const outcome = computed(() =>
    outcomeOf(t, props.debt.forecast, props.debt.in_use),
);
const interest = computed(() =>
    interestText(t, props.debt.forecast, props.debt.in_use),
);

const isCollected = computed(() => props.debt.kind === 'collected');
/** The other kinds have one thing to try: another amount. */
const asksWay = computed(() => props.debt.kind === 'card' || isCollected.value);

const amount = ref('');
const percent = ref('');
const way = ref<PaymentWay>('same');
const from = ref('');
const errors = ref<Record<string, string>>({});

function reset(): void {
    amount.value = '';
    percent.value = '';
    way.value = plan.value?.way ?? 'same';
    from.value = firstMonth.value;
    errors.value = {};
}

reset();

type Question = PlanBody & { from: string };
type Answer = { trial: DebtTrial; question: Question };

let question: Question | null = null;
const tryForm = useHttp({}).transform(() => question ?? {});
const { message: tryMessage, run: runTry, clear: clearTry } = useApiAction();

const { answer, isAsking, request, clear } = useLatestAnswer<Question, Answer>(
    async (asked, isLatest) => {
        let given: Answer | null = null;

        await runTry(
            async () => {
                // It may have waited for another call, and something else been typed since.
                if (!isLatest()) {
                    return null;
                }

                question = asked;
                const body = (await tryForm.submit(
                    tryMethod({ debt: props.debt.id }),
                )) as WrappedResource<DebtTrial> | undefined;

                if (body !== undefined) {
                    given = { trial: body.data, question: asked };
                }

                return body;
            },
            { isReading: true },
        );

        if (!isLatest()) {
            clearTry();
        }

        return given;
    },
);

watch(answer, (given) => {
    trial.value = given?.trial ?? null;
});

/** Whether anything is typed or chosen that differs from the present payment. */
const isTrying = computed(
    () =>
        amount.value.trim() !== '' ||
        percent.value.trim() !== '' ||
        way.value !== plan.value?.way,
);

watch([amount, percent, way, from], () => {
    const current = plan.value;

    errors.value = {};
    clearTry();
    useMessage.value = null;

    if (!isTrying.value || current === undefined) {
        clear();

        return;
    }

    // What is in force in the chosen month, where another payment may have taken over.
    const inForce = planInForce(props.debt.plans, from.value) ?? current;
    const interval = inForce.interval as DebtInterval;
    const read = readPlan(t, props.debt.kind, props.debt.currency, {
        way: way.value,
        amount: amount.value,
        percent: percent.value,
        interval,
        dueFrom: dueSuggestion(props.debt, from.value, interval),
        // The purchases go on as they are.
        purchases: moneyInputValue(
            inForce.purchases.minor,
            props.debt.currency,
        ),
    });

    if (read.body === null || !isMonthKey(from.value)) {
        const { due_from: _due, ...shown } = read.errors;

        // A field that is still empty is not wrong yet.
        errors.value = {
            ...(amount.value.trim() === '' ? {} : pick(shown, 'amount_minor')),
            ...(percent.value.trim() === ''
                ? {}
                : pick(shown, 'lowest_percent')),
            ...(isMonthKey(from.value) ? {} : { from: t('Choose a month.') }),
        };
        clear();

        return;
    }

    request({ from: from.value, ...read.body });
});

const pick = (
    all: Record<string, string>,
    field: string,
): Record<string, string> =>
    all[field] === undefined ? {} : { [field]: all[field] };

const tried = computed(() => answer.value?.trial.tried ?? null);
const triedOutcome = computed(() =>
    tried.value === null
        ? null
        : outcomeOf(t, tried.value, tried.value.in_use ?? false),
);
const triedInterest = computed(() =>
    tried.value === null
        ? null
        : interestText(t, tried.value, tried.value.in_use ?? false),
);
const differences = computed(() =>
    answer.value === null
        ? []
        : trialDifferences(t, answer.value.trial, props.debt.kind === 'card'),
);
/** When each loan is done with it, beside when it is now. */
const loans = computed(() =>
    answer.value === null ? [] : loanDifferences(t, answer.value.trial.loans),
);
const amountMinor = computed(() =>
    parseMoneyInput(amount.value, props.debt.currency),
);
/** What goes away with it; null when nothing does. */
const replaced = computed(() => {
    const months = (answer.value?.trial.replaces ?? [])
        .map((month) => formatMonth(month))
        .join(', ');

    return months === ''
        ? null
        : t(
              'If you use it, it takes the place of the payments you have entered from: :months.',
              { months },
          );
});

/** What is tried, for the button and the announcement; null for a way that has no one amount. */
const triedAmount = computed(() => {
    const body = answer.value?.question;

    return body?.amount_minor === undefined || body.way === 'lowest'
        ? null
        : paidText(
              t,
              body.way,
              { minor: body.amount_minor, currency: props.debt.currency },
              body.interval ?? 'month',
          );
});

const announcement = ref('');

watch([answer, isAsking], () => {
    if (isAsking.value || triedOutcome.value === null) {
        return;
    }

    const result = [
        triedAmount.value ?? wayLabel(t, way.value),
        triedOutcome.value.text,
        triedInterest.value,
        ...differences.value,
        ...loans.value.map(({ name, text }) => `${name}: ${text}`),
    ]
        .filter((text) => text !== null)
        .join(', ');

    announcement.value =
        replaced.value === null ? result : `${result}. ${replaced.value}`;
});

let used: Record<string, unknown> = {};
const applyForm = useHttp({}).transform(() => used);
const { message: useMessage, run: runUse } = useApiAction();
const paying = ref<HTMLElement | null>(null);

function use(): void {
    if (answer.value === null || isAsking.value || applyForm.processing) {
        return;
    }

    used = { ...answer.value.question, replace_later: true };

    void runUse(() => applyForm.submit(store({ debt: props.debt.id })), {
        onSuccess: () => {
            router.reload({
                onSuccess: () => {
                    announcement.value = t('The payment is changed.');
                    void nextTick(() => paying.value?.focus());
                },
            });
        },
    });
}

function tryLowest(): void {
    const lowest = props.debt.lowest_payment;

    if (lowest === null) {
        return;
    }

    way.value = 'same';
    percent.value = '';
    amount.value = moneyInputValue(lowest.minor, lowest.currency);
    void nextTick(() => document.getElementById('try-amount')?.focus());
}

/** The debt was changed elsewhere on the page: what was tried is no longer beside what is. */
watch(
    () => props.debt,
    () => {
        clear();
        reset();
    },
);
</script>

<template>
    <section
        class="space-y-5 rounded-xl border p-4 sm:p-6"
        data-testid="try-panel"
    >
        <p class="sr-only" role="status" data-testid="announcement">
            {{ announcement }}
        </p>
        <div class="space-y-1">
            <h2 class="text-sm font-medium text-muted-foreground">
                {{ readOnly ? t('The payment') : t('I pay') }}
            </h2>
            <p
                ref="paying"
                tabindex="-1"
                class="text-lg font-semibold break-words outline-none"
                data-testid="paying"
            >
                {{ plan ? capitalised(planText(t, plan)) : '–' }}
            </p>
            <p
                v-if="plan?.way === 'minimum' && debt.next_payment"
                class="text-sm break-words"
                data-testid="paying-now"
            >
                {{
                    t('Right now :amount', {
                        amount: amountText(
                            t,
                            debt.next_payment.amount,
                            'month',
                        ),
                    })
                }}
            </p>
            <BelowMinimums
                v-if="isCollected && plan?.way === 'same'"
                :amount="plan.amount.minor"
                :minimums="debt.minimums"
            />
            <p
                class="text-sm break-words"
                :class="{
                    'font-medium text-amber-700 dark:text-amber-300':
                        outcome.warning,
                }"
                data-testid="outcome"
            >
                {{ capitalised(outcome.text) }}
                <template v-if="interest"> · {{ interest }}</template>
            </p>
            <p
                v-for="later in laterPlans"
                :key="later.id"
                class="text-sm break-words text-muted-foreground"
            >
                {{ t('From :month', { month: formatMonth(later.from) }) }}:
                {{ planText(t, later) }}
            </p>
            <div
                v-if="debt.lowest_payment"
                class="flex flex-wrap items-center gap-x-3 gap-y-2 pt-1 text-sm"
                data-testid="lowest"
            >
                <p class="min-w-0 break-words">
                    {{
                        t('The lowest payment that pays it off is :amount.', {
                            amount: amountText(
                                t,
                                debt.lowest_payment,
                                plan?.interval ?? 'month',
                            ),
                        })
                    }}
                </p>
                <Button
                    v-if="canTry"
                    type="button"
                    size="sm"
                    variant="outline"
                    data-testid="try-lowest"
                    @click="tryLowest"
                >
                    {{
                        t('Try :amount', {
                            amount: formatMoney(debt.lowest_payment),
                        })
                    }}
                </Button>
            </div>
        </div>

        <slot />

        <form
            v-if="canTry"
            class="space-y-4 border-t pt-5"
            data-testid="try"
            @submit.prevent="use"
        >
            <div class="space-y-1">
                <h2 class="text-base font-medium">{{ t('Try it') }}</h2>
                <p class="text-sm text-muted-foreground">
                    {{
                        t(
                            'See what another payment does. Nothing changes until you choose to use it.',
                        )
                    }}
                </p>
            </div>

            <div class="grid gap-4 sm:grid-cols-2">
                <ChoiceField
                    v-if="asksWay"
                    id="try-way"
                    v-model="way"
                    class="content-start"
                    :label="t('How it is paid')"
                    :choices="
                        waysFor(debt.kind).map((value) => ({
                            value,
                            label: wayLabel(t, value),
                        }))
                    "
                />
                <TextField
                    v-if="way === 'lowest'"
                    id="try-percent"
                    v-model="percent"
                    class="content-start"
                    :label="t('Percent of the bill')"
                    inputmode="decimal"
                    :error="errors.lowest_percent"
                />
                <div v-if="hasAmount(way)" class="min-w-0 space-y-2">
                    <TextField
                        id="try-amount"
                        v-model="amount"
                        :label="
                            way === 'lowest'
                                ? t('At least (:currency)', {
                                      currency: debt.currency,
                                  })
                                : way === 'straight'
                                  ? t('Amortisation each time (:currency)', {
                                        currency: debt.currency,
                                    })
                                  : t('Payment each time (:currency)', {
                                        currency: debt.currency,
                                    })
                        "
                        inputmode="decimal"
                        :error="errors.amount_minor"
                    />
                    <BelowMinimums
                        v-if="isCollected"
                        :amount="amountMinor"
                        :minimums="debt.minimums"
                    />
                </div>
                <MonthField
                    id="try-from"
                    v-model="from"
                    class="content-start"
                    :label="t('From')"
                    :min="firstMonth"
                    :error="errors.from"
                />
            </div>

            <ApiActionAlert :message="tryMessage" />

            <p
                v-if="isAsking && answer === null"
                class="text-sm text-muted-foreground"
                data-testid="asking"
            >
                {{ t('Working it out…') }}
            </p>
            <div
                v-if="answer && triedOutcome"
                class="space-y-3 transition-opacity"
                :class="{ 'opacity-50': isAsking }"
                :aria-busy="isAsking"
                data-testid="tried"
            >
                <div class="space-y-1">
                    <p
                        class="font-medium break-words"
                        :class="{
                            'text-amber-700 dark:text-amber-300':
                                triedOutcome.warning,
                        }"
                        data-testid="tried-outcome"
                    >
                        {{ capitalised(triedOutcome.text) }}
                        <template v-if="triedInterest">
                            · {{ triedInterest }}</template
                        >
                    </p>
                    <p
                        v-if="differences.length > 0"
                        class="text-sm break-words"
                        data-testid="difference"
                    >
                        {{ differences.join(', ') }}
                    </p>
                    <ul
                        v-if="loans.length > 0"
                        class="space-y-0.5 pt-1 text-sm break-words"
                        data-testid="loan-differences"
                    >
                        <li v-for="loan in loans" :key="loan.id">
                            <span class="font-medium">{{ loan.name }}</span>:
                            {{ loan.text }}
                        </li>
                    </ul>
                </div>
                <p
                    v-if="replaced"
                    class="text-sm break-words text-amber-700 dark:text-amber-300"
                    data-testid="replaces"
                >
                    {{ replaced }}
                </p>
                <ApiActionAlert :message="useMessage" />
                <Button
                    type="submit"
                    class="h-auto min-h-9 max-w-full whitespace-normal"
                    :disabled="isAsking || applyForm.processing"
                    data-testid="use"
                >
                    {{
                        triedAmount
                            ? t('Use :amount', { amount: triedAmount })
                            : t('Use this payment')
                    }}
                </Button>
            </div>
        </form>

        <p class="text-sm text-muted-foreground" data-testid="forecast-note">
            {{
                isCollected
                    ? t("Forecast: counted with today's interest")
                    : t("Forecast: counted with today's interest and fee")
            }}<template v-if="debt.without_purchases"
                >, {{ t('counted without new purchases') }}</template
            >.
        </p>
    </section>
</template>
