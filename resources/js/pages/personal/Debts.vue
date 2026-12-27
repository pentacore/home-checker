<script setup lang="ts">
import { Head, setLayoutProps } from '@inertiajs/vue3';
import { computed, nextTick, ref } from 'vue';
import CollectedDialog from '@/components/personal/debts/CollectedDialog.vue';
import DebtDialog from '@/components/personal/debts/DebtDialog.vue';
import DebtHistory from '@/components/personal/debts/DebtHistory.vue';
import DebtList from '@/components/personal/debts/DebtList.vue';
import PaidDialog from '@/components/personal/debts/PaidDialog.vue';
import OwnerHeader from '@/components/personal/OwnerHeader.vue';
import { Button } from '@/components/ui/button';
import { useFocusIfLost } from '@/composables/useFocusIfLost';
import { formatMoney, formatMonth } from '@/composables/useFormat';
import { useTranslate } from '@/composables/useTranslate';
import { owesAfterEnd, paidDebt } from '@/lib/debts';
import type { DebtSummary, PaidDebt } from '@/lib/debts';
import { UNKNOWN } from '@/lib/personal';
import {
    debt as ownDebt,
    debts as ownDebts,
    shared,
    sharedDebt,
    sharedDebts,
} from '@/routes/personal-pages';
import type { PageProps } from '@/typefinder/pages';

/** The person's debts and what they come to, or those of someone who shares their whole page, with nothing to change. */
const props = defineProps<PageProps['personal/Debts']>();

const { t } = useTranslate();

setLayoutProps({
    breadcrumbs:
        props.owner === null
            ? [{ title: 'My debts', href: ownDebts() }]
            : [
                  { title: 'Shared with me', href: shared() },
                  {
                      title: props.owner.name,
                      href: sharedDebts({ owner: props.owner.id }),
                  },
              ],
});

const all = computed(() => props.overview.data);

/** Those that are paid off have a history too. */
const everyDebt = computed(() => [...all.value.debts, ...all.value.paid_off]);

/** Where the first of them begins, when none has yet: each is then still to pay from its first month. */
const firstMonth = computed(
    () =>
        everyDebt.value
            .map((debt) => debt.counted_from)
            .filter((month) => month !== null)
            .sort()[0] ?? null,
);

const hrefOf = (debt: DebtSummary) =>
    props.owner === null
        ? ownDebt({ debt: debt.id })
        : sharedDebt({ owner: props.owner.id, sharedDebt: debt.id });

/** Why there is no month when all is paid. An ended card has no payments, so it is named apart from those that never do it. */
const neverReason = computed(() => {
    const ended = all.value.debts.filter(owesAfterEnd).map(({ name }) => name);
    const paidOn = all.value.debts
        .filter(
            (debt) => debt.forecast.outcome === 'never' && !owesAfterEnd(debt),
        )
        .map(({ name }) => name);
    const reasons = [
        paidOn.length > 0
            ? t('Never paid off with the present payment: :names', {
                  names: paidOn.join(', '),
              })
            : null,
        ended.length > 0
            ? t('Ended card with something still owed: :names', {
                  names: ended.join(', '),
              })
            : null,
    ].filter((reason) => reason !== null);

    return reasons.length > 0 ? reasons.join('. ') : null;
});

const figures = computed(() => [
    {
        key: 'left',
        title: t('Left to pay'),
        text: all.value.total_left
            ? formatMoney(all.value.total_left)
            : UNKNOWN,
        reason: all.value.total_left
            ? null
            : t('An exchange rate is missing right now.'),
    },
    {
        key: 'this-month',
        title: t('This month'),
        text: all.value.total_this_month
            ? formatMoney(all.value.total_this_month)
            : UNKNOWN,
        reason: all.value.total_this_month
            ? null
            : t('An exchange rate is missing right now.'),
    },
    {
        key: 'debt-free',
        title: t('Debt-free'),
        text: all.value.debt_free_month
            ? formatMonth(all.value.debt_free_month)
            : UNKNOWN,
        reason: neverReason.value,
    },
]);

const addOpen = ref(false);
const collectedOpen = ref(false);

/** One dialog takes the place of the other. */
function addCollected(): void {
    addOpen.value = false;
    void nextTick(() => {
        collectedOpen.value = true;
    });
}

const heading = ref<HTMLElement | null>(null);
const paidOpen = ref(false);
const paid = ref<PaidDebt | null>(null);

function pay(debt: DebtSummary): void {
    paid.value = paidDebt(debt);
    paidOpen.value = true;
}

/** The debt may have moved to the other list, and the button that was used with it. */
const focusIfLost = useFocusIfLost(heading);
</script>

<template>
    <Head :title="owner?.name ?? t('My debts')" />

    <div class="max-w-4xl space-y-6 p-4">
        <OwnerHeader v-if="owner" :owner="owner" current="debts" />
        <header
            v-else
            class="flex flex-wrap items-center justify-between gap-3"
        >
            <h1
                ref="heading"
                tabindex="-1"
                class="text-xl font-semibold tracking-tight outline-none"
            >
                {{ t('My debts') }}
            </h1>
            <Button data-testid="add-debt" @click="addOpen = true">
                {{ t('Add a debt') }}
            </Button>
        </header>

        <section
            v-if="all.debts.length === 0"
            class="max-w-prose space-y-2 rounded-xl border p-4 text-sm sm:p-6"
            data-testid="no-debts"
        >
            <p class="text-base font-medium">
                {{
                    all.paid_off.length > 0
                        ? t('Everything is paid off')
                        : t('There are no debts here')
                }}
            </p>
            <p v-if="!readOnly && all.paid_off.length === 0">
                {{
                    t(
                        'Add a credit card, a student loan, something paid by instalments or another loan. You then see when it is paid off, and what happens if you pay more.',
                    )
                }}
            </p>
            <p
                v-if="!readOnly && all.paid_off.length === 0"
                class="text-muted-foreground"
            >
                {{
                    seenBy.length > 0
                        ? t(
                              'Sees your whole page, and so your debts too: :names.',
                              {
                                  names: seenBy.join(', '),
                              },
                          )
                        : t(
                              'Only you see it. You can share it later, with whom you choose.',
                          )
                }}
            </p>
        </section>

        <template v-else>
            <dl
                class="grid gap-4 rounded-xl border p-4 sm:grid-cols-3 sm:p-6"
                data-testid="debt-figures"
            >
                <div
                    v-for="figure in figures"
                    :key="figure.key"
                    class="min-w-0 space-y-1"
                    :data-figure="figure.key"
                >
                    <dt class="text-sm font-medium text-muted-foreground">
                        {{ figure.title }}
                    </dt>
                    <dd
                        class="text-2xl font-semibold tracking-tight break-words tabular-nums"
                    >
                        {{ figure.text }}
                    </dd>
                    <dd
                        v-if="figure.reason"
                        class="text-sm break-words text-amber-700 dark:text-amber-300"
                    >
                        {{ figure.reason }}
                    </dd>
                    <dd
                        v-if="
                            figure.key === 'debt-free' && all.in_use.length > 0
                        "
                        class="text-sm break-words text-muted-foreground"
                        data-testid="in-use"
                    >
                        {{
                            t('except :names, used on and on', {
                                names: all.in_use.join(', '),
                            })
                        }}
                    </dd>
                </div>
            </dl>

            <div class="space-y-2">
                <DebtList
                    :debts="all.debts"
                    :read-only="readOnly"
                    :current-month="currentMonth"
                    :href-of="hrefOf"
                    @pay="pay"
                />
                <p class="text-sm text-muted-foreground">
                    {{ t("Forecast: counted with today's interest and fee") }}.
                </p>
            </div>
        </template>

        <details v-if="all.paid_off.length > 0" data-testid="paid-off">
            <summary
                class="w-fit cursor-pointer rounded-sm font-medium outline-none focus-visible:ring-[3px] focus-visible:ring-ring/50"
            >
                {{ t('Paid off (:count)', { count: all.paid_off.length }) }}
            </summary>
            <DebtList
                class="mt-2"
                :debts="all.paid_off"
                over
                :read-only="readOnly"
                :current-month="currentMonth"
                :href-of="hrefOf"
                @pay="pay"
            />
        </details>

        <DebtHistory
            v-if="everyDebt.length > 0"
            class="border-t pt-6"
            :history="history"
            :debts="everyDebt"
            is-all
            :current-month="currentMonth"
            :first-month="firstMonth"
            :owner="owner"
        />

        <PaidDialog
            v-if="!readOnly"
            v-model:open="paidOpen"
            :debt="paid"
            @saved="focusIfLost"
        />
        <DebtDialog
            v-if="!readOnly"
            v-model:open="addOpen"
            :debt="null"
            :base-currency="baseCurrency"
            :current-month="currentMonth"
            :replaceable="replaceable"
            :seen-by="seenBy"
            :categories="categories"
            :start-category="newDebtCategory"
            @collected="addCollected"
        />
        <CollectedDialog
            v-if="!readOnly"
            v-model:open="collectedOpen"
            :base-currency="baseCurrency"
            :current-month="currentMonth"
            :replaceable="replaceable"
            :movable="movable"
            :seen-by="seenBy"
            :categories="categories"
            :start-category="newDebtCategory"
        />
    </div>
</template>
