<script setup lang="ts">
import { Head, router, setLayoutProps, useHttp } from '@inertiajs/vue3';
import { Trash2 } from '@lucide/vue';
import { computed, nextTick, ref, shallowRef, watch, watchEffect } from 'vue';
import ApiActionAlert from '@/components/ApiActionAlert.vue';
import DeleteDialog from '@/components/costs/DeleteDialog.vue';
import BalanceDialog from '@/components/personal/debts/BalanceDialog.vue';
import DebtCurve from '@/components/personal/debts/DebtCurve.vue';
import DebtDialog from '@/components/personal/debts/DebtDialog.vue';
import DebtMonths from '@/components/personal/debts/DebtMonths.vue';
import EndCardDialog from '@/components/personal/debts/EndCardDialog.vue';
import PlanDialog from '@/components/personal/debts/PlanDialog.vue';
import RateDialog from '@/components/personal/debts/RateDialog.vue';
import TryPanel from '@/components/personal/debts/TryPanel.vue';
import OwnerHeader from '@/components/personal/OwnerHeader.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { useApiAction } from '@/composables/useApiAction';
import {
    formatDecimal,
    formatMoney,
    formatMonth,
} from '@/composables/useFormat';
import { useTranslate } from '@/composables/useTranslate';
import {
    capitalised,
    kindLabel,
    owesAfterEnd,
    planText,
    rateInForce,
} from '@/lib/debts';
import type { DebtTrial } from '@/lib/debts';
import { shiftMonth } from '@/lib/months';
import { destroy as destroyBalance } from '@/routes/personal-debt-balances';
import { destroy as destroyPlan } from '@/routes/personal-debt-plans';
import { destroy as destroyRate } from '@/routes/personal-debt-rates';
import { destroy as destroyDebt, update } from '@/routes/personal-debts';
import {
    debts as ownDebts,
    debt as ownDebt,
    shared,
    sharedDebt,
    sharedDebts,
} from '@/routes/personal-pages';
import type { PageProps } from '@/typefinder/pages';
import type { RouteDefinition } from '@/wayfinder';

/**
 * One debt: what is left, how it is paid and where that leads, another payment to try, and everything entered about it. Of
 * someone who shares their whole page the same, but for the try and all that changes something.
 */
const props = defineProps<PageProps['personal/Debt']>();

const { t } = useTranslate();

const debt = computed(() => props.debt.data);

// The name can be changed here.
watchEffect(() =>
    setLayoutProps({
        breadcrumbs:
            props.owner === null
                ? [
                      { title: 'My debts', href: ownDebts() },
                      {
                          title: debt.value.name,
                          href: ownDebt({ debt: debt.value.id }),
                      },
                  ]
                : [
                      { title: 'Shared with me', href: shared() },
                      {
                          title: props.owner.name,
                          href: sharedDebts({ owner: props.owner.id }),
                      },
                      {
                          title: debt.value.name,
                          href: sharedDebt({
                              owner: props.owner.id,
                              sharedDebt: debt.value.id,
                          }),
                      },
                  ],
    }),
);

const isCard = computed(() => debt.value.kind === 'card');
const endedOwing = computed(() => owesAfterEnd(debt.value));
/** Whether anything is owed or paid from here on: a card that is not used right now has nothing to count. */
const hasAmounts = computed(() =>
    debt.value.months.some(
        ({ owed, left }) => owed.minor > 0 || left.minor > 0,
    ),
);
/**
 * Whether to say how it is paid and where that leads: not once the last payment is made, nor when an ended card owes with no
 * payment left. A debt too large to go on with has no month to count from either, but is still being paid.
 */
const isPaidOn = computed(
    () =>
        !debt.value.is_over &&
        (debt.value.counted_from !== null ||
            (!endedOwing.value && debt.value.forecast.outcome !== 'paid_off')),
);
/** Whether the last payment is made, in a month that is not over yet, or before the month the card ends. */
const isLastPaid = computed(
    () =>
        !debt.value.is_over &&
        debt.value.counted_from === null &&
        debt.value.forecast.outcome === 'paid_off' &&
        hasAmounts.value,
);
/**
 * The month to suggest for a new balance. An ended card takes one up to the month before its end, and once the last payment
 * is made a balance is what is owed the month after it.
 */
const balanceMonth = computed(() => {
    const { counted_from: next, ended_from: end, forecast } = debt.value;

    if (next !== null) {
        return next;
    }

    if (end !== null) {
        return shiftMonth(end, -1);
    }

    return isLastPaid.value && forecast.payoff_month !== null
        ? shiftMonth(forecast.payoff_month, 1)
        : props.currentMonth;
});
const rateNow = computed(() =>
    rateInForce(
        debt.value.rates,
        debt.value.counted_from ?? props.currentMonth,
    ),
);

const trial = shallowRef<DebtTrial | null>(null);

/** What was tried is about the debt as it was, also when the panel for it is not there to say so. */
watch(debt, () => {
    trial.value = null;
});

const heading = ref<HTMLElement | null>(null);
const editOpen = ref(false);
const balanceOpen = ref(false);
const rateOpen = ref(false);
const planOpen = ref(false);
const endOpen = ref(false);
const removeOpen = ref(false);

type Removal = {
    title: string;
    description: string;
    target: RouteDefinition<'delete'>;
    /** The id of the heading that takes the focus once it is gone; none when the debt itself goes. */
    focus: string | null;
};

const removal = ref<Removal | null>(null);

function ask(what: Removal): void {
    removal.value = what;
    removeOpen.value = true;
}

function focusAfterRemoval(): void {
    void nextTick(() =>
        document.getElementById(removal.value?.focus ?? '')?.focus(),
    );
}

const removeDebt = (): void =>
    ask({
        title: t('Delete :name?', { name: debt.value.name }),
        description: t(
            'For a debt added by mistake: it goes away with its lines in open months. A payment it took the place of does not come back.',
        ),
        target: destroyDebt({ debt: debt.value.id }),
        focus: null,
    });

type Entry = {
    id: string;
    text: string;
    month: string;
    /** Null for the first one, or the only one, which has to stay. */
    remove: (() => void) | null;
    removeLabel: string;
};

/** What was entered, the latest first. The first of each has to stay, as the debt starts with it. */
const lists = computed(() => {
    const { balances, rates, plans, id } = debt.value;
    const args = { debt: id };

    const entries = <T extends { id: string }>(
        all: T[],
        write: (one: T) => Omit<Entry, 'id' | 'remove'>,
        canRemove: (index: number) => boolean,
        remove: (one: T) => Removal,
    ): Entry[] =>
        all
            .map((one, index) => ({
                id: one.id,
                ...write(one),
                remove:
                    props.readOnly || !canRemove(index)
                        ? null
                        : () => ask(remove(one)),
            }))
            .reverse();

    return [
        {
            key: 'balances',
            title: t('Balances'),
            button: null,
            entries: entries(
                balances,
                ({ month, amount }) => ({
                    text: formatMoney(amount),
                    month: t('owed in :month', { month: formatMonth(month) }),
                    removeLabel: t('Remove the balance of :month', {
                        month: formatMonth(month),
                    }),
                }),
                () => balances.length > 1,
                (one) => ({
                    title: t('Remove the balance of :month?', {
                        month: formatMonth(one.month),
                    }),
                    description: t(
                        'The debt is then counted without it. Closed months do not change.',
                    ),
                    target: destroyBalance({ ...args, debtBalance: one.id }),
                    focus: 'debt-balances',
                }),
            ),
        },
        {
            key: 'rates',
            title: t('Rates'),
            button: { text: t('New interest'), open: rateOpen },
            entries: entries(
                rates,
                ({ from, percent, fee }) => ({
                    text:
                        fee.minor === 0
                            ? `${formatDecimal(percent)} %`
                            : t(':percent %, fee :amount', {
                                  percent: formatDecimal(percent),
                                  amount: formatMoney(fee),
                              }),
                    month: t('counts from :month', {
                        month: formatMonth(from),
                    }),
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
                    target: destroyRate({ ...args, debtRate: one.id }),
                    focus: 'debt-rates',
                }),
            ),
        },
        {
            key: 'plans',
            title: t('Payments'),
            button: { text: t('New payment'), open: planOpen },
            entries: entries(
                plans,
                (one) => ({
                    text: capitalised(planText(t, one)),
                    month: t('counts from :month', {
                        month: formatMonth(one.from),
                    }),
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
                    target: destroyPlan({ ...args, debtPlan: one.id }),
                    focus: 'debt-plans',
                }),
            ),
        },
    ];
});

const resumeForm = useHttp({ ended_from: null });
const { message, run } = useApiAction();

/** The button that was used is gone after it. */
const focusHeading = (): void => void nextTick(() => heading.value?.focus());

function resume(): void {
    if (resumeForm.processing) {
        return;
    }

    void run(() => resumeForm.submit(update({ debt: debt.value.id })), {
        onSuccess: () => {
            router.reload({ onSuccess: focusHeading });
        },
    });
}
</script>

<template>
    <Head :title="debt.name" />

    <div class="max-w-4xl space-y-8 p-4">
        <OwnerHeader v-if="owner" :owner="owner" current="debts" />

        <div class="space-y-4">
            <header
                class="flex flex-wrap items-start justify-between gap-x-4 gap-y-3"
            >
                <div class="min-w-0 space-y-1">
                    <component
                        :is="owner ? 'h2' : 'h1'"
                        ref="heading"
                        tabindex="-1"
                        class="text-xl font-semibold tracking-tight break-words outline-none"
                    >
                        {{ debt.name }}
                    </component>
                    <p class="text-sm text-muted-foreground">
                        {{ kindLabel(t, debt.kind) }}
                        <Badge
                            v-if="debt.shared"
                            variant="outline"
                            class="ml-1"
                        >
                            {{ t('Shown to others') }}
                        </Badge>
                    </p>
                    <p
                        v-if="debt.comment"
                        class="text-sm break-words whitespace-pre-line"
                    >
                        {{ debt.comment }}
                    </p>
                </div>
                <div v-if="!readOnly" class="flex flex-wrap gap-2">
                    <Button
                        variant="outline"
                        data-testid="edit-debt"
                        @click="editOpen = true"
                    >
                        {{ t('Edit') }}
                    </Button>
                    <Button
                        v-if="!(isCard && debt.is_over)"
                        data-testid="new-balance"
                        @click="balanceOpen = true"
                    >
                        {{ t('New balance') }}
                    </Button>
                </div>
            </header>

            <dl
                class="grid grid-cols-2 gap-4 sm:grid-cols-3"
                data-testid="debt-figures"
            >
                <div class="col-span-2 space-y-1 sm:col-span-1">
                    <dt class="text-sm font-medium text-muted-foreground">
                        {{ t('Left to pay') }}
                    </dt>
                    <dd
                        class="text-2xl font-semibold tracking-tight break-words tabular-nums"
                        data-testid="left"
                    >
                        {{ formatMoney(debt.left) }}
                    </dd>
                </div>
                <div v-if="rateNow" class="space-y-1">
                    <dt class="text-sm font-medium text-muted-foreground">
                        {{ t('Interest a year') }}
                    </dt>
                    <dd class="text-2xl font-semibold tracking-tight">
                        {{ formatDecimal(rateNow.percent) }} %
                    </dd>
                </div>
                <div v-if="rateNow" class="space-y-1">
                    <dt class="text-sm font-medium text-muted-foreground">
                        {{ t('Fee each payment') }}
                    </dt>
                    <dd
                        class="text-2xl font-semibold tracking-tight tabular-nums"
                    >
                        {{ formatMoney(rateNow.fee) }}
                    </dd>
                </div>
            </dl>
        </div>

        <section
            v-if="debt.is_over"
            class="space-y-1 rounded-xl border p-4 text-sm sm:p-6"
            data-testid="over"
        >
            <p class="text-base font-medium">
                {{
                    debt.ended_from
                        ? t('The card is ended from :month', {
                              month: formatMonth(debt.ended_from),
                          })
                        : debt.forecast.payoff_month
                          ? t('The debt was paid off in :month', {
                                month: formatMonth(debt.forecast.payoff_month),
                            })
                          : t('Paid off')
                }}
            </p>
            <p v-if="!readOnly" class="text-muted-foreground">
                {{
                    debt.ended_from
                        ? t('Take it up again if you use it once more.')
                        : t(
                              'If something is owed after all, enter it as a new balance.',
                          )
                }}
            </p>
        </section>
        <section
            v-else-if="endedOwing && debt.ended_from"
            class="space-y-1 rounded-xl border border-amber-500/50 p-4 text-sm sm:p-6"
            data-testid="owes"
        >
            <p class="text-base font-medium text-amber-700 dark:text-amber-300">
                {{
                    t(
                        'The card is ended from :month, but something is still owed.',
                        { month: formatMonth(debt.ended_from) },
                    )
                }}
            </p>
            <p v-if="!readOnly" class="text-muted-foreground">
                {{
                    t(
                        'Enter a new balance if that is wrong, or take the card up again to count the rest.',
                    )
                }}
            </p>
        </section>
        <p v-else-if="debt.ended_from" class="text-sm" data-testid="ends">
            {{
                t(
                    'The card is ended from :month. Until then it counts as usual.',
                    { month: formatMonth(debt.ended_from) },
                )
            }}
        </p>

        <section
            v-if="isLastPaid"
            class="space-y-1 rounded-xl border p-4 text-sm sm:p-6"
            data-testid="last-paid"
        >
            <p class="text-base font-medium">
                {{ t('The last payment is made') }}
            </p>
            <p v-if="!readOnly && !isCard" class="text-muted-foreground">
                {{
                    t(
                        'If something is owed after all, enter it as a new balance.',
                    )
                }}
            </p>
        </section>

        <TryPanel
            v-if="isPaidOn"
            v-model:trial="trial"
            :debt="debt"
            :current-month="currentMonth"
            :can-try="!readOnly && debt.counted_from !== null && hasAmounts"
            :read-only="readOnly"
        />

        <p
            v-if="isCard && isPaidOn && !hasAmounts"
            class="text-sm text-muted-foreground"
            data-testid="nothing-owed"
        >
            {{
                readOnly
                    ? t('Nothing is owed on the card right now.')
                    : t(
                          'Nothing is owed on the card right now. Enter the next bill as a new balance.',
                      )
            }}
        </p>

        <DebtCurve v-if="isPaidOn && hasAmounts" :debt="debt" :trial="trial" />

        <DebtMonths
            v-if="hasAmounts"
            :debt="debt"
            :owner-id="owner?.id ?? null"
        />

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
                    v-if="list.button && !readOnly && isPaidOn"
                    variant="outline"
                    size="sm"
                    :data-testid="`new-${list.key}`"
                    @click="list.button.open.value = true"
                >
                    {{ list.button.text }}
                </Button>
            </div>
            <ul class="divide-y rounded-lg border">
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
                    <Button
                        v-if="entry.remove"
                        variant="ghost"
                        size="icon-sm"
                        :aria-label="entry.removeLabel"
                        @click="entry.remove"
                    >
                        <Trash2 />
                    </Button>
                </li>
            </ul>
        </section>

        <template v-if="!readOnly">
            <div class="space-y-3 border-t pt-6">
                <ApiActionAlert :message="message" />
                <div class="flex flex-wrap gap-2">
                    <template v-if="isCard">
                        <Button
                            v-if="debt.ended_from === null"
                            variant="outline"
                            data-testid="end-card"
                            @click="endOpen = true"
                        >
                            {{ t('End the card') }}
                        </Button>
                        <Button
                            v-else
                            variant="outline"
                            :disabled="resumeForm.processing"
                            data-testid="resume-card"
                            @click="resume"
                        >
                            {{ t('Take the card up again') }}
                        </Button>
                    </template>
                    <Button
                        variant="outline"
                        data-testid="delete-debt"
                        @click="removeDebt"
                    >
                        {{ t('Delete the debt') }}
                    </Button>
                </div>
            </div>

            <DebtDialog
                v-model:open="editOpen"
                :debt="debt"
                :base-currency="debt.currency"
                :current-month="currentMonth"
                :replaceable="[]"
                :seen-by="[]"
                :categories="categories"
                :start-category="null"
            />
            <BalanceDialog
                v-model:open="balanceOpen"
                :debt="{
                    id: debt.id,
                    name: debt.name,
                    currency: debt.currency,
                    isCard,
                }"
                :suggested="balanceMonth"
            />
            <RateDialog
                v-model:open="rateOpen"
                :debt="debt"
                :current-month="currentMonth"
            />
            <PlanDialog
                v-model:open="planOpen"
                :debt="debt"
                :current-month="currentMonth"
            />
            <EndCardDialog
                v-if="isCard"
                v-model:open="endOpen"
                :debt="debt"
                @saved="focusHeading"
            />
            <DeleteDialog
                v-model:open="removeOpen"
                :title="removal?.title ?? ''"
                :description="removal?.description ?? ''"
                :target="removal?.target ?? null"
                :confirm-label="removal?.focus ? t('Remove') : t('Delete')"
                :back-to="removal?.focus ? undefined : ownDebts()"
                @deleted="focusAfterRemoval"
            />
        </template>
    </div>
</template>
