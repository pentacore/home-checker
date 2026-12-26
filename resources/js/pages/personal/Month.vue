<script setup lang="ts">
import { Head, Link, router, setLayoutProps, useHttp } from '@inertiajs/vue3';
import { ChevronLeft, ChevronRight } from '@lucide/vue';
import { computed, nextTick, ref } from 'vue';
import ApiActionAlert from '@/components/ApiActionAlert.vue';
import DeleteDialog from '@/components/costs/DeleteDialog.vue';
import MonthStatusBadge from '@/components/months/MonthStatusBadge.vue';
import CloseDialog from '@/components/personal/CloseDialog.vue';
import ComingMonths from '@/components/personal/ComingMonths.vue';
import BalanceDialog from '@/components/personal/debts/BalanceDialog.vue';
import ExtraPaymentDialog from '@/components/personal/debts/ExtraPaymentDialog.vue';
import PaidDialog from '@/components/personal/debts/PaidDialog.vue';
import ExpenseDialog from '@/components/personal/expenses/ExpenseDialog.vue';
import SavedExpense from '@/components/personal/expenses/SavedExpense.vue';
import LineDialog from '@/components/personal/LineDialog.vue';
import MonthFigures from '@/components/personal/MonthFigures.vue';
import MonthLines from '@/components/personal/MonthLines.vue';
import OneOffDialog from '@/components/personal/OneOffDialog.vue';
import OwnerHeader from '@/components/personal/OwnerHeader.vue';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { useApiAction } from '@/composables/useApiAction';
import { useFocusIfLost } from '@/composables/useFocusIfLost';
import {
    formatMoney,
    formatMonth,
    formatMonthName,
} from '@/composables/useFormat';
import { useTranslate } from '@/composables/useTranslate';
import type { PaidDebt } from '@/lib/debts';
import { worthTelling } from '@/lib/expenses';
import type { SavedPurchase } from '@/lib/expenses';
import { householdCanChange, monthsBeside, spendingOf } from '@/lib/personal';
import type { PersonalLine } from '@/lib/personal';
import { rememberSignIn } from '@/lib/signedOutPages';
import { destroy } from '@/routes/personal-month-lines';
import { close, reopen, store } from '@/routes/personal-months';
import {
    month as ownMonth,
    payments,
    shared,
    sharedMonth,
} from '@/routes/personal-pages';
import type { PageProps } from '@/typefinder/pages';

/**
 * A month of the person's own, or of someone who shares their whole page: then there is nothing on it that changes anything.
 */
const props = defineProps<PageProps['personal/Month']>();

const { t } = useTranslate();

const monthRoute = (key?: string) =>
    props.owner === null
        ? ownMonth(key)
        : sharedMonth({ owner: props.owner.id, month: key });

setLayoutProps({
    breadcrumbs:
        props.owner === null
            ? [{ title: 'My month', href: ownMonth() }]
            : [
                  { title: 'Shared with me', href: shared() },
                  { title: props.owner.name, href: monthRoute() },
              ],
});

const current = computed(() => props.month?.data ?? null);
const beside = computed(() =>
    monthsBeside(props.months, current.value?.month ?? ''),
);
const isOpen = computed(
    () => !props.readOnly && current.value?.status === 'open',
);

const heading = ref<HTMLElement | null>(null);
const { message, run, clear } = useApiAction();

const openForm = useHttp({ month: '' });
const closeForm = useHttp({ confirmed: false });
const reopenForm = useHttp({});

/** After a change that took away the button that was used. What was refused before it is not true any more. */
function focusHeading(): void {
    clear();
    void nextTick(() => heading.value?.focus());
}

const focusIfLost = useFocusIfLost(heading);

/** An extra payment whose amount was taken away has no line any more, and no button. */
function showPaid(): void {
    clear();
    focusIfLost();
}

/** Shows the page as it is after a change that turned it into another one. */
function showResult(): void {
    clear();
    router.reload({ onSuccess: focusHeading });
}

function openMonth(key: string): void {
    openForm.month = key;

    void run(() => openForm.submit(store()), { onSuccess: showResult });
}

const closeOpen = ref(false);

/** Whether something in the month is not settled yet, so that the API wants the closing confirmed. */
const asksBeforeClosing = (): boolean =>
    current.value !== null &&
    (householdCanChange(current.value) ||
        (spendingOf(current.value).upcoming?.minor ?? 0) > 0);

/** What the ledger does to a closed month since it was closed: only its owner is told. */
const ledgerChange = computed(() =>
    current.value !== null && 'ledger_change' in current.value
        ? current.value.ledger_change
        : null,
);

function askToClose(): void {
    clear();
    closeOpen.value = true;
}

async function closeMonth(): Promise<void> {
    if (current.value === null) {
        return;
    }

    if (asksBeforeClosing()) {
        askToClose();

        return;
    }

    const month = current.value.month;
    const signIn = rememberSignIn();
    const closed = await run(() => closeForm.submit(close({ month })), {
        onSuccess: showResult,
    });

    if (!closed && signIn.isSame()) {
        // The household may have changed since the page was read, and then the question is due after all.
        router.reload({
            onSuccess: () => {
                if (current.value?.status === 'open' && asksBeforeClosing()) {
                    askToClose();
                }
            },
        });
    }
}

function reopenMonth(): void {
    if (current.value === null) {
        return;
    }

    const month = current.value.month;

    void run(() => reopenForm.submit(reopen({ month })), {
        onSuccess: showResult,
    });
}

const lineOpen = ref(false);
const line = ref<PersonalLine | null>(null);
const oneOffOpen = ref(false);
const removeOpen = ref(false);
const removing = ref<PersonalLine | null>(null);

function editLine(chosen: PersonalLine | null): void {
    line.value = chosen;

    // A line that is left for its comment alone, once the debt has moved or is paid off before the month, has nothing to choose.
    if (paid.value === null) {
        lineOpen.value = true;
    } else {
        paidOpen.value = true;
    }
}

const paidOpen = ref(false);
/** The debt whose line is chosen, when something can be entered as paid on it this month. */
const paid = computed((): PaidDebt | null => {
    const { debt_id: id, debt_payable: payable } = line.value ?? {};

    return line.value !== null &&
        id &&
        payable?.some(({ month }) => month === current.value?.month)
        ? {
              id,
              name: line.value.name,
              currency: line.value.planned.currency,
              isCard: props.cards.some((card) => card.id === id),
              payable,
          }
        : null;
});

const expenseOpen = ref(false);
const saved = ref<SavedPurchase[]>([]);

function addExpense(): void {
    clear();
    saved.value = [];
    expenseOpen.value = true;
}

const extraOpen = ref(false);
const billOpen = ref(false);
const bill = ref<PersonalLine | null>(null);

function enterBill(chosen: PersonalLine): void {
    bill.value = chosen;
    billOpen.value = true;
}

function removeLine(chosen: PersonalLine): void {
    lineOpen.value = false;
    paidOpen.value = false;
    removing.value = chosen;
    removeOpen.value = true;
}
</script>

<template>
    <Head :title="owner?.name ?? t('My month')" />

    <div class="max-w-4xl space-y-6 p-4">
        <OwnerHeader v-if="owner" :owner="owner" current="months" />

        <template v-if="current === null">
            <h1
                v-if="!owner"
                ref="heading"
                tabindex="-1"
                class="text-xl font-semibold tracking-tight outline-none"
            >
                {{ t('My month') }}
            </h1>
            <p
                v-if="readOnly"
                class="text-sm text-muted-foreground"
                data-testid="not-started"
            >
                {{ t('There are no months yet.') }}
            </p>
            <section
                v-else
                class="max-w-prose space-y-4 rounded-xl border p-4 sm:p-6"
                data-testid="start"
            >
                <div class="space-y-2 text-sm">
                    <p class="text-base font-medium">
                        {{ t('See what you have left each month') }}
                    </p>
                    <p>
                        {{
                            t(
                                "Your pay, less your part of the household's costs and what you pay yourself, such as a phone or a gym.",
                            )
                        }}
                    </p>
                    <p>
                        {{
                            t(
                                'Only you see it. You can share it later, with whom you choose.',
                            )
                        }}
                    </p>
                    <p class="text-muted-foreground">
                        {{
                            t(
                                'Your first month is :month. After that, a new month opens by itself.',
                                { month: formatMonth(currentMonth) },
                            )
                        }}
                    </p>
                </div>
                <ApiActionAlert :message="message" />
                <Button
                    :disabled="openForm.processing"
                    data-testid="get-started"
                    @click="openMonth(currentMonth)"
                >
                    {{ t('Get started') }}
                </Button>
            </section>
        </template>

        <template v-else>
            <header
                class="flex flex-wrap items-center justify-between gap-x-4 gap-y-2"
            >
                <component
                    :is="owner ? 'h2' : 'h1'"
                    ref="heading"
                    tabindex="-1"
                    class="text-xl font-semibold tracking-tight outline-none"
                    :class="{ 'sr-only': owner }"
                >
                    {{ owner ? formatMonth(current.month) : t('My month') }}
                </component>
                <nav
                    class="flex flex-wrap items-center gap-2"
                    :aria-label="t('Months')"
                >
                    <Button
                        v-if="beside.previous"
                        variant="outline"
                        size="icon-sm"
                        as-child
                    >
                        <Link
                            :href="monthRoute(beside.previous)"
                            :aria-label="
                                t('Show :month', {
                                    month: formatMonth(beside.previous),
                                })
                            "
                            data-testid="previous-month"
                        >
                            <ChevronLeft />
                        </Link>
                    </Button>
                    <span class="font-medium" data-testid="month-name">
                        {{ formatMonth(current.month) }}
                    </span>
                    <Button
                        v-if="beside.next"
                        variant="outline"
                        size="icon-sm"
                        as-child
                    >
                        <Link
                            :href="monthRoute(beside.next)"
                            :aria-label="
                                t('Show :month', {
                                    month: formatMonth(beside.next),
                                })
                            "
                            data-testid="next-month"
                        >
                            <ChevronRight />
                        </Link>
                    </Button>
                    <MonthStatusBadge :status="current.status" />
                </nav>
            </header>

            <Alert v-if="current.household_changed" data-testid="changed">
                <AlertTitle class="line-clamp-none">
                    {{ t("The household's part is not the same any more") }}
                </AlertTitle>
                <AlertDescription>
                    <p>
                        {{
                            t(
                                'Worked out today, it differs from when the month was closed. The closed month keeps its figures.',
                            )
                        }}
                        <template v-if="!readOnly">
                            {{
                                t(
                                    'Reopen the month and close it again to take in the new part.',
                                )
                            }}
                        </template>
                    </p>
                </AlertDescription>
            </Alert>

            <Alert
                v-if="!readOnly && ledgerChange"
                data-testid="ledger-changed"
            >
                <AlertTitle class="line-clamp-none">
                    {{ t('The ledger has changed since the month was closed') }}
                </AlertTitle>
                <AlertDescription class="space-y-2">
                    <p>
                        {{
                            ledgerChange.minor > 0
                                ? t(
                                      'Worked out today, the ledger adds :amount more. The closed month keeps its figures. Reopen the month and close it again to take in the change.',
                                      { amount: formatMoney(ledgerChange) },
                                  )
                                : t(
                                      'Worked out today, the ledger takes :amount more. The closed month keeps its figures. Reopen the month and close it again to take in the change.',
                                      {
                                          amount: formatMoney({
                                              ...ledgerChange,
                                              minor: -ledgerChange.minor,
                                          }),
                                      },
                                  )
                        }}
                    </p>
                    <Button
                        variant="outline"
                        size="sm"
                        class="text-foreground"
                        :disabled="reopenForm.processing"
                        data-testid="reopen-for-ledger"
                        @click="reopenMonth"
                    >
                        {{ t('Reopen the month') }}
                    </Button>
                </AlertDescription>
            </Alert>

            <div class="space-y-3">
                <MonthFigures :month="current" :read-only="readOnly" />
                <p
                    v-if="
                        'counts_ledger' in current &&
                        current.counts_ledger === false
                    "
                    class="text-sm break-words text-muted-foreground"
                    data-testid="ledger-not-counted"
                >
                    {{
                        readOnly || current.month < currentMonth
                            ? t(
                                  'The ledger does not count in :month: shared expenses, loans and repayments are not in the figures.',
                                  { month: formatMonthName(current.month) },
                              )
                            : t(
                                  'The ledger counts from the next month you open. Shared expenses, loans and repayments do not count in :month.',
                                  { month: formatMonthName(current.month) },
                              )
                    }}
                </p>
            </div>

            <p
                v-if="!readOnly && current.status === 'planned'"
                class="text-sm text-muted-foreground"
                data-testid="planned-hint"
            >
                {{
                    t(
                        'This month is not opened, so it shows what is planned. Open it to enter what was really paid.',
                    )
                }}
            </p>

            <MonthLines
                :month="current"
                :editable="isOpen"
                :read-only="readOnly"
                :owner-id="owner?.id ?? null"
                @edit="editLine"
                @remove="removeLine"
                @bill="enterBill"
            />

            <p
                v-if="!readOnly && current.lines.length === 0"
                class="text-sm text-muted-foreground"
            >
                {{ t('Memberships and other payments are added on') }}
                <Link :href="payments()" class="underline underline-offset-4">{{
                    t('My payments')
                }}</Link
                >.
            </p>

            <ComingMonths v-if="coming.length > 0" :months="coming" />

            <div v-if="!readOnly" class="space-y-3">
                <ApiActionAlert :message="message" />
                <SavedExpense
                    :purchases="worthTelling(saved, current.month)"
                    :month="current.month"
                />
                <div class="flex flex-wrap justify-between gap-2">
                    <template v-if="current.status === 'open'">
                        <div class="flex flex-wrap gap-2">
                            <Button
                                variant="outline"
                                data-testid="add-expense"
                                @click="addExpense"
                            >
                                {{ t('Add expense') }}
                            </Button>
                            <Button
                                variant="outline"
                                data-testid="add-line"
                                @click="oneOffOpen = true"
                            >
                                {{ t('Add money in') }}
                            </Button>
                            <Button
                                v-if="extraDebts.length > 0"
                                variant="outline"
                                data-testid="add-extra"
                                @click="extraOpen = true"
                            >
                                {{ t('Extra payment') }}
                            </Button>
                        </div>
                        <Button
                            :disabled="closeForm.processing"
                            data-testid="close-month"
                            @click="closeMonth"
                        >
                            {{ t('Close the month') }}
                        </Button>
                    </template>
                    <Button
                        v-else-if="current.status === 'planned'"
                        :disabled="openForm.processing"
                        data-testid="open-month"
                        @click="openMonth(current.month)"
                    >
                        {{ t('Open this month') }}
                    </Button>
                    <Button
                        v-else
                        variant="outline"
                        :disabled="reopenForm.processing"
                        data-testid="reopen-month"
                        @click="reopenMonth"
                    >
                        {{ t('Reopen the month') }}
                    </Button>
                </div>
            </div>

            <template v-if="!readOnly">
                <LineDialog
                    v-model:open="lineOpen"
                    :month="current"
                    :line="line"
                    :categories="categories"
                    @saved="clear"
                    @remove="removeLine"
                />
                <PaidDialog
                    v-model:open="paidOpen"
                    :debt="paid"
                    :start-month="current.month"
                    unchosen
                    :removable-in="line?.due === false ? current.month : null"
                    @saved="showPaid"
                    @remove="line && removeLine(line)"
                />
                <OneOffDialog
                    v-model:open="oneOffOpen"
                    :month="current.month"
                    :base-currency="current.base_currency"
                    @saved="clear"
                />
                <ExpenseDialog
                    v-model:open="expenseOpen"
                    :expense="null"
                    :categories="categories"
                    :cards="cards"
                    :parties="parties"
                    :ledger-readers="ledgerReaders"
                    :uncounted-months="uncountedMonths"
                    :suggestions="suggestions"
                    :base-currency="baseCurrency"
                    :today="today"
                    @saved="saved = $event"
                />
                <ExtraPaymentDialog
                    v-model:open="extraOpen"
                    :month="current.month"
                    :debts="extraDebts"
                    @saved="focusHeading"
                />
                <BalanceDialog
                    v-model:open="billOpen"
                    :debt="
                        bill?.debt_id
                            ? {
                                  id: bill.debt_id,
                                  name: bill.name,
                                  currency: bill.planned.currency,
                                  isCard: true,
                              }
                            : null
                    "
                    :suggested="current.month"
                    @saved="focusHeading"
                />
                <CloseDialog
                    v-model:open="closeOpen"
                    :month="current"
                    @closed="showResult"
                />
                <DeleteDialog
                    v-model:open="removeOpen"
                    :title="
                        t('Remove :name from the month?', {
                            name: removing?.name ?? '',
                        })
                    "
                    :description="
                        removing?.debt_id && removing.counts
                            ? t(
                                  'The extra payment goes away, and the debt is counted without it.',
                              )
                            : removing?.payment_id
                              ? t(
                                    'Only the line in this month goes away. The payment stays on My payments.',
                                )
                              : t('The line goes away for good.')
                    "
                    :target="
                        removing?.id
                            ? destroy({
                                  month: current.month,
                                  personalLine: removing.id,
                              })
                            : null
                    "
                    :confirm-label="t('Remove')"
                    @deleted="focusHeading"
                />
            </template>
        </template>
    </div>
</template>
