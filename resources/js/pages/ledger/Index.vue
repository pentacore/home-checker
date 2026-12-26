<script setup lang="ts">
import { Head, router } from '@inertiajs/vue3';
import { ChevronLeft, ChevronRight, Plus, Users } from '@lucide/vue';
import { computed, ref } from 'vue';
import DeleteDialog from '@/components/costs/DeleteDialog.vue';
import BalanceList from '@/components/ledger/BalanceList.vue';
import EntryDialog from '@/components/ledger/EntryDialog.vue';
import type { EntryDraft } from '@/components/ledger/EntryDialog.vue';
import EntryFilters from '@/components/ledger/EntryFilters.vue';
import EntryTable from '@/components/ledger/EntryTable.vue';
import PeopleDialog from '@/components/ledger/PeopleDialog.vue';
import { Button } from '@/components/ui/button';
import { formatMoney } from '@/composables/useFormat';
import { useTranslate } from '@/composables/useTranslate';
import { partyKey } from '@/lib/ledger';
import { destroy } from '@/routes/ledger-entries';
import { index } from '@/routes/ledger-pages';
import type { PageProps } from '@/typefinder/pages';
import type {
    LedgerBalanceResource,
    LedgerEntryResource,
} from '@/typefinder/resources';
import type { RouteDefinition } from '@/wayfinder';

const { t } = useTranslate();

const props = defineProps<PageProps['ledger/Index']>();

defineOptions({
    layout: {
        breadcrumbs: [
            {
                title: 'Ledger',
                href: index(),
            },
        ],
    },
});

const entries = computed(() => props.entries.data);

/** Whether the entries are those between two people, with what each did to their balance. */
const pairFilter = computed(() => {
    const party = props.parties.find(
        (candidate) => partyKey(candidate) === props.filters.party,
    );
    const other = props.parties.find(
        (candidate) => partyKey(candidate) === props.filters.with,
    );

    return party && other ? { party, other } : null;
});

/** The balance of the filtered pair, if they are not settled up. */
const pairBalance = computed(() => {
    if (pairFilter.value === null) {
        return null;
    }

    const { party, other } = pairFilter.value;

    return (
        props.balances.find(
            (balance) =>
                (partyKey(balance.creditor) === partyKey(party) &&
                    partyKey(balance.debtor) === partyKey(other)) ||
                (partyKey(balance.creditor) === partyKey(other) &&
                    partyKey(balance.debtor) === partyKey(party)),
        ) ?? null
    );
});

const entryOpen = ref(false);
const editedEntry = ref<LedgerEntryResource | null>(null);
const draft = ref<EntryDraft | null>(null);
const peopleOpen = ref(false);
const deleteOpen = ref(false);
const deleteTitle = ref('');
const deleteDescription = ref('');
const deleteTarget = ref<RouteDefinition<'delete'> | null>(null);

function add(kind: EntryDraft['kind']): void {
    editedEntry.value = null;
    draft.value = { kind };
    entryOpen.value = true;
}

/** A payment from the one who owes to the one who is owed, for what is owed. */
function settleUp(balance: LedgerBalanceResource): void {
    editedEntry.value = null;
    draft.value = {
        kind: 'payment',
        payer: partyKey(balance.debtor),
        recipient: partyKey(balance.creditor),
        totalMinor: balance.amount.minor,
        currency: balance.amount.currency,
        description: t('Settling up'),
    };
    entryOpen.value = true;
}

function edit(entry: LedgerEntryResource): void {
    editedEntry.value = entry;
    draft.value = null;
    entryOpen.value = true;
}

function askToDelete(entry: LedgerEntryResource): void {
    deleteTitle.value = t('Delete :name?', { name: entry.description });
    deleteDescription.value = t(
        'The entry and its shares are deleted, and the balances change with it. The deletion is recorded in the history.',
    );
    deleteTarget.value = destroy({ entry: entry.id });
    deleteOpen.value = true;
}

/** A click on a balance shows the entries between its pair; a second click shows them all again. */
function selectBalance(balance: LedgerBalanceResource): void {
    const creditor = partyKey(balance.creditor);
    const debtor = partyKey(balance.debtor);
    const selected =
        props.filters.party === creditor && props.filters.with === debtor;

    router.get(
        index({ query: selected ? {} : { party: creditor, with: debtor } }),
        {},
        { preserveState: true, preserveScroll: true, replace: true },
    );
}

/** The filters in force as the query, without the empty ones. */
const queryOf = (): Record<string, string> =>
    Object.fromEntries(
        Object.entries(props.filters).filter(
            (entry): entry is [string, string] => entry[1] !== null,
        ),
    );

const goTo = (cursor: string): void => {
    router.get(
        index({ query: { ...queryOf(), cursor } }),
        {},
        { preserveState: true },
    );
};
</script>

<template>
    <Head :title="t('Ledger')" />

    <div class="space-y-6 p-4">
        <header class="space-y-3">
            <h1 class="text-xl font-semibold tracking-tight">
                {{ t('Ledger') }}
            </h1>
            <p class="max-w-prose text-sm text-muted-foreground">
                {{
                    t(
                        'Who owes whom: shared expenses, short-term debts and the payments that settle them, netted for each pair. It is kept apart from the monthly transfer.',
                    )
                }}
            </p>
            <div class="flex flex-wrap gap-2">
                <Button
                    size="sm"
                    data-testid="add-expense"
                    @click="add('expense')"
                >
                    <Plus />
                    {{ t('Add expense') }}
                </Button>
                <Button
                    size="sm"
                    variant="outline"
                    data-testid="add-iou"
                    @click="add('debt')"
                >
                    <Plus />
                    {{ t('Add IOU') }}
                </Button>
                <Button
                    size="sm"
                    variant="outline"
                    data-testid="record-payment"
                    @click="add('payment')"
                >
                    <Plus />
                    {{ t('Record payment') }}
                </Button>
                <Button
                    size="sm"
                    variant="ghost"
                    data-testid="open-people"
                    @click="peopleOpen = true"
                >
                    <Users />
                    {{ t('People') }}
                </Button>
            </div>
        </header>

        <section class="space-y-3">
            <h2 class="text-base font-medium">{{ t('Balances') }}</h2>
            <BalanceList
                :balances="balances"
                :selected="{ party: filters.party, with: filters.with }"
                @select="selectBalance"
                @settle="settleUp"
            />
        </section>

        <section class="space-y-3">
            <h2 class="text-base font-medium">{{ t('Entries') }}</h2>

            <EntryFilters :filters="filters" :parties="parties" />

            <p
                v-if="pairFilter"
                class="max-w-prose text-sm text-muted-foreground"
                data-testid="pair-note"
            >
                {{
                    t(
                        'The entries between :party and :other. The effect of each is what it added to what :other owes :party, and together they make the balance.',
                        {
                            party: pairFilter.party.name,
                            other: pairFilter.other.name,
                        },
                    )
                }}
                <span class="font-medium text-foreground">
                    {{
                        pairBalance
                            ? t(':debtor owes :creditor :amount', {
                                  debtor: pairBalance.debtor.name,
                                  creditor: pairBalance.creditor.name,
                                  amount: formatMoney(pairBalance.amount),
                              })
                            : t('They are settled up.')
                    }}
                </span>
            </p>

            <p
                v-if="entries.length === 0"
                class="text-sm text-muted-foreground"
                data-testid="no-entries"
            >
                {{ t('No entries match.') }}
            </p>
            <EntryTable
                v-else
                :entries="entries"
                :categories="categories"
                :base-currency="baseCurrency"
                :pair="pairFilter !== null"
                @edit="edit"
                @remove="askToDelete"
            />

            <nav
                v-if="
                    props.entries.meta.prev_cursor ||
                    props.entries.meta.next_cursor
                "
                class="flex items-center justify-between gap-3"
                :aria-label="t('Pages')"
            >
                <Button
                    variant="outline"
                    size="sm"
                    :disabled="!props.entries.meta.prev_cursor"
                    data-testid="previous-page"
                    @click="
                        props.entries.meta.prev_cursor &&
                        goTo(props.entries.meta.prev_cursor)
                    "
                >
                    <ChevronLeft />
                    {{ t('Newer') }}
                </Button>
                <Button
                    variant="outline"
                    size="sm"
                    :disabled="!props.entries.meta.next_cursor"
                    data-testid="next-page"
                    @click="
                        props.entries.meta.next_cursor &&
                        goTo(props.entries.meta.next_cursor)
                    "
                >
                    {{ t('Older') }}
                    <ChevronRight />
                </Button>
            </nav>
        </section>

        <EntryDialog
            v-model:open="entryOpen"
            :parties="parties"
            :categories="categories"
            :base-currency="baseCurrency"
            :today="today"
            :entry="editedEntry"
            :draft="draft"
        />
        <PeopleDialog v-model:open="peopleOpen" :parties="parties" />
        <DeleteDialog
            v-model:open="deleteOpen"
            :title="deleteTitle"
            :description="deleteDescription"
            :target="deleteTarget"
        />
    </div>
</template>
