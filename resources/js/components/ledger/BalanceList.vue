<script setup lang="ts">
import { HandCoins } from '@lucide/vue';
import { Button } from '@/components/ui/button';
import { formatMoney } from '@/composables/useFormat';
import { useTranslate } from '@/composables/useTranslate';
import { partyKey } from '@/lib/ledger';
import type { LedgerBalanceResource } from '@/typefinder/resources';

/**
 * What each pair owes after the two directions are netted, as sentences. A sentence filters the entries to its pair,
 * so the balance can be explained line by line; "Settle up" opens a payment from the one who owes.
 */
const props = defineProps<{
    balances: LedgerBalanceResource[];
    /** The pair the entries are filtered to, as party keys, or null for neither. */
    selected: { party: string | null; with: string | null };
}>();

const emit = defineEmits<{
    select: [balance: LedgerBalanceResource];
    settle: [balance: LedgerBalanceResource];
}>();

const { t } = useTranslate();

/** Whether the entries are filtered to this pair, whichever way round the filter names them. */
const isSelected = (balance: LedgerBalanceResource): boolean => {
    const creditor = partyKey(balance.creditor);
    const debtor = partyKey(balance.debtor);

    return (
        (props.selected.party === creditor && props.selected.with === debtor) ||
        (props.selected.party === debtor && props.selected.with === creditor)
    );
};
</script>

<template>
    <p
        v-if="balances.length === 0"
        class="text-sm text-muted-foreground"
        data-testid="all-settled"
    >
        {{ t('Everything is settled up.') }}
    </p>

    <ul v-else class="divide-y rounded-lg border" data-testid="balances">
        <li
            v-for="balance in balances"
            :key="`${partyKey(balance.creditor)}-${partyKey(balance.debtor)}`"
            class="flex flex-wrap items-center justify-between gap-x-4 gap-y-2 px-3 py-2"
            data-testid="balance"
        >
            <button
                type="button"
                class="min-w-0 rounded-sm text-left text-sm break-words hover:underline focus-visible:ring-[3px] focus-visible:ring-ring/50 focus-visible:outline-none"
                :class="isSelected(balance) ? 'font-semibold underline' : ''"
                :aria-pressed="isSelected(balance)"
                :title="t('Show the entries behind this balance')"
                data-testid="balance-sentence"
                @click="emit('select', balance)"
            >
                {{
                    t(':debtor owes :creditor :amount', {
                        debtor: balance.debtor.name,
                        creditor: balance.creditor.name,
                        amount: formatMoney(balance.amount),
                    })
                }}
                <span class="ml-1 text-xs text-muted-foreground">
                    {{
                        balance.entries === 1
                            ? t('1 entry')
                            : t(':count entries', { count: balance.entries })
                    }}
                </span>
            </button>
            <Button
                type="button"
                variant="outline"
                size="sm"
                data-testid="settle-up"
                @click="emit('settle', balance)"
            >
                <HandCoins />
                {{ t('Settle up') }}
            </Button>
        </li>
    </ul>
</template>
