<script setup lang="ts">
import { Pencil, Trash2 } from '@lucide/vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { formatDate, formatMoney, formatRate } from '@/composables/useFormat';
import { useTranslate } from '@/composables/useTranslate';
import { categoryName } from '@/lib/expenses';
import type {
    CategoryResource,
    LedgerEntryResource,
} from '@/typefinder/resources';

/**
 * The entries of the ledger, newest first, with who paid, what it was in its own currency (and in the base currency
 * when that differs) and who holds the shares. With a pair of parties chosen each entry also shows what it did to
 * the balance of the pair. The table scrolls sideways inside its own box on a narrow screen, never the page.
 */
const props = defineProps<{
    entries: LedgerEntryResource[];
    categories: CategoryResource[];
    baseCurrency: string;
    /** Whether the entries are those between two parties, and carry a `pair_effect`. */
    pair: boolean;
}>();

const emit = defineEmits<{
    edit: [entry: LedgerEntryResource];
    remove: [entry: LedgerEntryResource];
}>();

const { t } = useTranslate();

const kindLabel = (kind: LedgerEntryResource['kind']): string =>
    ({
        expense: t('Expense'),
        debt: t('IOU'),
        payment: t('Payment'),
    })[kind];

const isForeign = (entry: LedgerEntryResource): boolean =>
    entry.total.currency !== props.baseCurrency;
</script>

<template>
    <div
        class="overflow-x-auto rounded-lg border"
        data-testid="entries"
        role="region"
        tabindex="0"
        :aria-label="t('Entries')"
    >
        <table class="w-full min-w-[52rem] text-sm">
            <thead class="bg-muted/50 text-left text-muted-foreground">
                <tr>
                    <th scope="col" class="px-3 py-2 font-medium">
                        {{ t('Day') }}
                    </th>
                    <th scope="col" class="px-3 py-2 font-medium">
                        {{ t('Description') }}
                    </th>
                    <th scope="col" class="px-3 py-2 font-medium">
                        {{ t('Paid by') }}
                    </th>
                    <th scope="col" class="px-3 py-2 text-right font-medium">
                        {{ t('Total') }}
                    </th>
                    <th
                        v-if="pair"
                        scope="col"
                        class="px-3 py-2 text-right font-medium"
                    >
                        {{ t('Effect') }}
                    </th>
                    <th scope="col" class="px-3 py-2 font-medium">
                        {{ t('Kind') }}
                    </th>
                    <th scope="col" class="w-24 px-3 py-2">
                        <span class="sr-only">{{ t('Actions') }}</span>
                    </th>
                </tr>
            </thead>
            <tbody>
                <tr
                    v-for="entry in entries"
                    :key="entry.id"
                    class="border-t align-top"
                    :data-entry="entry.description"
                >
                    <td class="px-3 py-2 whitespace-nowrap">
                        {{ formatDate(entry.occurred_on) }}
                    </td>
                    <td class="max-w-80 min-w-56 px-3 py-2">
                        <div class="font-medium break-words">
                            {{ entry.description }}
                        </div>
                        <p
                            class="mt-1 text-xs break-words text-muted-foreground"
                            data-testid="entry-shares"
                        >
                            {{
                                t('For :shares', {
                                    shares: entry.shares
                                        .map(
                                            (share) =>
                                                `${share.party.name} ${formatMoney(share.amount)}`,
                                        )
                                        .join(', '),
                                })
                            }}
                        </p>
                        <p
                            v-if="
                                entry.kind === 'expense' &&
                                entry.category_id !== null
                            "
                            class="text-xs break-words text-muted-foreground"
                            data-testid="entry-category"
                        >
                            {{
                                t('Category: :name', {
                                    name: categoryName(
                                        categories,
                                        entry.category_id,
                                    ),
                                })
                            }}
                        </p>
                    </td>
                    <td class="max-w-40 min-w-28 px-3 py-2 break-words">
                        {{ entry.payer.name }}
                    </td>
                    <td class="px-3 py-2 text-right whitespace-nowrap">
                        <div data-testid="entry-total">
                            {{ formatMoney(entry.total) }}
                        </div>
                        <div
                            v-if="isForeign(entry)"
                            class="text-xs text-muted-foreground"
                            data-testid="entry-conversion"
                        >
                            {{
                                t('= :amount at :rate', {
                                    amount: formatMoney(entry.base_total),
                                    rate: entry.rate
                                        ? formatRate(entry.rate)
                                        : '',
                                })
                            }}
                            <span v-if="entry.rate_overridden">
                                {{ t('(by hand)') }}
                            </span>
                        </div>
                    </td>
                    <td
                        v-if="pair"
                        class="px-3 py-2 text-right whitespace-nowrap"
                        data-testid="entry-effect"
                    >
                        {{
                            entry.pair_effect
                                ? formatMoney(entry.pair_effect)
                                : ''
                        }}
                    </td>
                    <td class="px-3 py-2">
                        <Badge
                            :variant="
                                entry.kind === 'payment'
                                    ? 'secondary'
                                    : 'outline'
                            "
                            data-testid="entry-kind"
                        >
                            {{ kindLabel(entry.kind) }}
                        </Badge>
                    </td>
                    <td class="px-3 py-1 text-right whitespace-nowrap">
                        <Button
                            variant="ghost"
                            size="icon"
                            :aria-label="
                                t('Edit :name', { name: entry.description })
                            "
                            data-testid="edit-entry"
                            @click="emit('edit', entry)"
                        >
                            <Pencil />
                        </Button>
                        <Button
                            variant="ghost"
                            size="icon"
                            :aria-label="
                                t('Delete :name', { name: entry.description })
                            "
                            data-testid="delete-entry"
                            @click="emit('remove', entry)"
                        >
                            <Trash2 />
                        </Button>
                    </td>
                </tr>
            </tbody>
        </table>
    </div>
</template>
