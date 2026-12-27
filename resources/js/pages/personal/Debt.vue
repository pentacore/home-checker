<script setup lang="ts">
import { Head, Link, router, setLayoutProps, useHttp } from '@inertiajs/vue3';
import { computed, nextTick, ref, shallowRef, watch, watchEffect } from 'vue';
import ApiActionAlert from '@/components/ApiActionAlert.vue';
import DeleteDialog from '@/components/costs/DeleteDialog.vue';
import BalanceDialog from '@/components/personal/debts/BalanceDialog.vue';
import DebtCurve from '@/components/personal/debts/DebtCurve.vue';
import DebtDialog from '@/components/personal/debts/DebtDialog.vue';
import DebtEntries from '@/components/personal/debts/DebtEntries.vue';
import DebtHistory from '@/components/personal/debts/DebtHistory.vue';
import DebtMonths from '@/components/personal/debts/DebtMonths.vue';
import EndCardDialog from '@/components/personal/debts/EndCardDialog.vue';
import LoanBalancesDialog from '@/components/personal/debts/LoanBalancesDialog.vue';
import LoanNameDialog from '@/components/personal/debts/LoanNameDialog.vue';
import LoansDialog from '@/components/personal/debts/LoansDialog.vue';
import LoanTable from '@/components/personal/debts/LoanTable.vue';
import LoanTermsDialog from '@/components/personal/debts/LoanTermsDialog.vue';
import OlderBalancesDialog from '@/components/personal/debts/OlderBalancesDialog.vue';
import PaidDialog from '@/components/personal/debts/PaidDialog.vue';
import PlanDialog from '@/components/personal/debts/PlanDialog.vue';
import RateDialog from '@/components/personal/debts/RateDialog.vue';
import TryPanel from '@/components/personal/debts/TryPanel.vue';
import OwnerHeader from '@/components/personal/OwnerHeader.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { useApiAction } from '@/composables/useApiAction';
import { useFocusIfLost } from '@/composables/useFocusIfLost';
import {
    formatDecimal,
    formatMoney,
    formatMonth,
} from '@/composables/useFormat';
import { useTranslate } from '@/composables/useTranslate';
import type { OlderBalance } from '@/lib/debtHistory';
import {
    borrowedIn,
    forecastFor,
    kindLabel,
    monthBeside,
    owesAfterEnd,
    paidDebt,
    rateInForce,
} from '@/lib/debts';
import type { DebtTrial, Removal } from '@/lib/debts';
import type { Loan } from '@/lib/loans';
import { shiftMonth } from '@/lib/months';
import { olderRefusal } from '@/lib/olderBalances';
import { destroy as destroyLoan } from '@/routes/personal-debt-loans';
import { destroy as destroyOlder } from '@/routes/personal-debt-older-balances';
import { destroy as destroyDebt, update } from '@/routes/personal-debts';
import {
    debts as ownDebts,
    debt as ownDebt,
    month as ownMonth,
    shared,
    sharedDebt,
    sharedDebts,
} from '@/routes/personal-pages';
import type { PageProps } from '@/typefinder/pages';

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
const isCollected = computed(() => debt.value.kind === 'collected');
/** One that has moved is as it was then: there is nothing to change until the move is undone. */
const canChange = computed(() => !props.readOnly && debt.value.moved === null);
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

/** The open month to start with when saying what was paid, also on a debt that is about to move. */
const payMonth = computed(() =>
    props.readOnly ? undefined : debt.value.payable?.at(0)?.month,
);
/** Whether something is owed this month but nothing can be said to be paid, as no month with the debt in it is open. */
const lacksOpenMonth = computed(
    () =>
        !props.readOnly &&
        payMonth.value === undefined &&
        debt.value.months.some(({ month }) => month === props.currentMonth),
);

const trial = shallowRef<DebtTrial | null>(null);

/** What was tried is about the debt as it was, also when the panel for it is not there to say so. */
watch(debt, () => {
    trial.value = null;
});

const hrefOf = (id: string) =>
    props.owner === null
        ? ownDebt({ debt: id })
        : sharedDebt({ owner: props.owner.id, sharedDebt: id });

const heading = ref<HTMLElement | null>(null);
const paidOpen = ref(false);
const editOpen = ref(false);
const balanceOpen = ref(false);
const rateOpen = ref(false);
const planOpen = ref(false);
const endOpen = ref(false);
const removeOpen = ref(false);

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

const movedHere = computed(() =>
    (debt.value.moves ?? [])
        .flatMap(({ debts }) => debts.map(({ name }) => name))
        .join(', '),
);

const removeDebt = (): void =>
    ask({
        title: t('Delete :name?', { name: debt.value.name }),
        description: [
            t(
                'For a debt added by mistake: it goes away with its lines in open months. A payment it took the place of does not come back.',
            ),
            ...(movedHere.value === ''
                ? []
                : [
                      t('The debts that moved here come back: :names.', {
                          names: movedHere.value,
                      }),
                  ]),
        ].join(' '),
        target: destroyDebt({ debt: debt.value.id }),
        focus: null,
    });

const loansOpen = ref(false);
const loanTermsOpen = ref(false);
const loanNameOpen = ref(false);
/** The loan that is being changed; null for one to choose. */
const loan = ref<Loan | null>(null);

function changeTerms(of: Loan | null): void {
    loan.value = of;
    loanTermsOpen.value = true;
}

function rename(of: Loan): void {
    loan.value = of;
    loanNameOpen.value = true;
}

const removeLoan = (of: Loan): void =>
    ask({
        title: t('Delete :name?', { name: of.name }),
        description: t(
            'For a loan added by mistake: it goes away with all that is entered about it. One that is paid off is entered as 0 with new balances instead.',
        ),
        target: destroyLoan({ debt: debt.value.id, debtLoan: of.id }),
        confirm: t('Delete'),
        focus: 'debt-loans',
    });

/** New interest is of the whole debt, or of one of its loans. */
function add(what: 'rates' | 'plans'): void {
    if (what === 'plans') {
        planOpen.value = true;
    } else if (isCollected.value) {
        changeTerms(null);
    } else {
        rateOpen.value = true;
    }
}

const olderOpen = ref(false);
const historySection = ref<InstanceType<typeof DebtHistory> | null>(null);
/** One that has moved takes older balances still: they are of its own time. */
const refusesOlder = computed(() =>
    olderRefusal(t, debt.value, props.currentMonth),
);
/** Nobody knows of the loans before they were entered here, so what is said is always so. */
const olderNote = computed(() =>
    isCollected.value && !props.readOnly
        ? t(
              'If you add or remove loans, or change whether one was new, look over the older balances: they are the sum of the loans that were owed before.',
          )
        : null,
);

const removeOlder = ({ id, month }: OlderBalance): void =>
    ask({
        title: t('Remove the older balance of :month?', {
            month: formatMonth(month),
        }),
        description: t(
            'Only the history changes: no month and no forecast does.',
        ),
        target: destroyOlder({ debt: debt.value.id, olderBalance: id }),
        focus: 'debt-history',
    });

const resumeForm = useHttp({ ended_from: null });
const { message, run } = useApiAction();

/** The button that was used is gone after it. */
const focusHeading = (): void => void nextTick(() => heading.value?.focus());

/** The button for what was paid is gone when no month with the debt in it is open any more. */
const focusIfLost = useFocusIfLost(heading);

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
                <div v-if="canChange || payMonth" class="flex flex-wrap gap-2">
                    <Button
                        v-if="canChange"
                        variant="outline"
                        data-testid="edit-debt"
                        @click="editOpen = true"
                    >
                        {{ t('Edit') }}
                    </Button>
                    <Button
                        v-if="canChange && !(isCard && debt.is_over)"
                        :variant="payMonth ? 'outline' : 'default'"
                        data-testid="new-balance"
                        @click="balanceOpen = true"
                    >
                        {{ isCollected ? t('New balances') : t('New balance') }}
                    </Button>
                    <Button
                        v-if="payMonth"
                        data-testid="pay-debt"
                        @click="paidOpen = true"
                    >
                        {{
                            t('What was paid in :month', {
                                month: monthBeside(payMonth, currentMonth),
                            })
                        }}
                    </Button>
                </div>
            </header>

            <p
                v-if="lacksOpenMonth"
                class="text-sm text-muted-foreground"
                data-testid="no-open-month"
            >
                {{
                    presentMonth === 'closed'
                        ? t(
                              'The month is closed. Reopen it to change what was paid.',
                          )
                        : t('The month is not opened.')
                }}
                <Link :href="ownMonth()" class="underline underline-offset-4">{{
                    t('Go to :name', { name: t('My month') })
                }}</Link>
            </p>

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
            <p v-if="debt.moved" class="text-base font-medium break-words">
                {{
                    t('Moved to :name from :month', {
                        name: debt.moved.to_name,
                        month: formatMonth(debt.moved.from),
                    })
                }}
            </p>
            <p v-else class="text-base font-medium">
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
            <template v-if="debt.moved">
                <p class="text-muted-foreground">
                    {{ t('What is left counts there from that month.') }}
                    <template v-if="!readOnly">
                        {{ t('To change this debt, undo the move there.') }}
                    </template>
                </p>
                <Link
                    v-if="debt.moved.to_id"
                    :href="hrefOf(debt.moved.to_id)"
                    class="inline-block rounded-sm font-medium underline underline-offset-4 outline-none focus-visible:ring-[3px] focus-visible:ring-ring/50"
                    data-testid="moved-to"
                >
                    {{ t('Go to :name', { name: debt.moved.to_name }) }}
                </Link>
            </template>
            <p v-else-if="!readOnly" class="text-muted-foreground">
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
        >
            <LoanTable
                v-if="isCollected"
                :debt="debt"
                :can-change="canChange"
                @add="loansOpen = true"
                @terms="changeTerms"
                @rename="rename"
                @remove="removeLoan"
            />
        </TryPanel>
        <LoanTable
            v-else-if="isCollected"
            :debt="debt"
            :can-change="canChange"
            @add="loansOpen = true"
            @terms="changeTerms"
            @rename="rename"
            @remove="removeLoan"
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

        <DebtHistory
            ref="historySection"
            :history="history"
            :debts="[debt]"
            :is-all="false"
            :loans="debt.loans"
            :current-month="currentMonth"
            :first-month="
                (isCollected ? debt.plans[0]?.from : debt.balances[0]?.month) ??
                null
            "
            :owner="owner"
            :can-change="!readOnly"
            :older-note="olderNote"
            @remove="removeOlder"
        >
            <template v-if="!readOnly && refusesOlder === null" #actions>
                <Button
                    variant="outline"
                    size="sm"
                    data-testid="add-older"
                    @click="olderOpen = true"
                >
                    {{ t('Add older balances') }}
                </Button>
            </template>
            <template v-if="!readOnly && refusesOlder !== null" #about>
                <p class="text-sm text-muted-foreground" data-testid="no-older">
                    {{ refusesOlder }}
                </p>
            </template>
        </DebtHistory>

        <DebtMonths
            v-if="hasAmounts"
            :debt="debt"
            :owner-id="owner?.id ?? null"
        />

        <DebtEntries
            :debt="debt"
            :can-change="canChange"
            :can-add="isPaidOn"
            @add="add"
            @remove="ask"
        />

        <PaidDialog
            v-if="!readOnly"
            v-model:open="paidOpen"
            :debt="paidDebt(debt)"
            @saved="focusIfLost"
        />

        <template v-if="canChange">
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
            <template v-if="isCollected">
                <LoanBalancesDialog
                    v-model:open="balanceOpen"
                    :debt="debt"
                    :suggested="balanceMonth"
                />
                <LoansDialog
                    v-model:open="loansOpen"
                    :debt="debt"
                    :suggested="balanceMonth"
                    :movable="movable"
                />
                <LoanTermsDialog
                    v-model:open="loanTermsOpen"
                    :debt="debt"
                    :current-month="currentMonth"
                    :loan-id="loan?.id ?? null"
                />
                <LoanNameDialog
                    v-model:open="loanNameOpen"
                    :debt-id="debt.id"
                    :loan="loan"
                />
            </template>
            <BalanceDialog
                v-else
                v-model:open="balanceOpen"
                :debt="{
                    id: debt.id,
                    name: debt.name,
                    currency: debt.currency,
                    isCard,
                }"
                :suggested="balanceMonth"
                :forecast-for="(month) => forecastFor(debt, month)"
                :borrowed-for="(month) => borrowedIn(debt.balances, month)"
            />
            <RateDialog
                v-if="!isCollected"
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
        </template>

        <template v-if="!readOnly">
            <OlderBalancesDialog
                v-if="refusesOlder === null"
                v-model:open="olderOpen"
                :debt="debt"
                :current-month="currentMonth"
                :entered="historySection?.olderMonths ?? null"
                :note="olderNote"
                @saved="historySection?.showAll()"
            />
            <DeleteDialog
                v-model:open="removeOpen"
                :title="removal?.title ?? ''"
                :description="removal?.description ?? ''"
                :target="removal?.target ?? null"
                :confirm-label="
                    removal?.confirm ??
                    (removal?.focus ? t('Remove') : t('Delete'))
                "
                :back-to="removal?.focus ? undefined : ownDebts()"
                @deleted="focusAfterRemoval"
            />
        </template>
    </div>
</template>
