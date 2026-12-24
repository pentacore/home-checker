<script setup lang="ts">
import { Head, router } from '@inertiajs/vue3';
import { ChevronLeft, ChevronRight } from '@lucide/vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { formatDate, formatMoney } from '@/composables/useFormat';
import { useTranslate } from '@/composables/useTranslate';
import { index } from '@/routes/ledger-pages';
import type { PageProps } from '@/typefinder/pages';
import type {
    OwnBalanceResource,
    OwnLedgerEntryResource,
} from '@/typefinder/resources';

/**
 * The ledger of a contributor, read only: what they and each other person owe each other, and the entries they are part
 * of with their own share. That others hold a share is not told, nor the total of what someone else paid.
 */
const { t } = useTranslate();

defineProps<PageProps['own/Ledger']>();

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

function sentenceOf(balance: OwnBalanceResource): string {
    const { name, amount } = balance;

    return amount.minor > 0
        ? t(':name owes you :amount', { name, amount: formatMoney(amount) })
        : t('You owe :name :amount', {
              name,
              amount: formatMoney({ ...amount, minor: -amount.minor }),
          });
}

const kindLabel = (kind: OwnLedgerEntryResource['kind']): string =>
    ({
        expense: t('Expense'),
        debt: t('IOU'),
        payment: t('Payment'),
    })[kind];

/** The caller's figures in an entry. The total is given only when they paid; whoever paid for others holds no share. */
const figuresOf = (
    entry: OwnLedgerEntryResource,
): { label: string; amount: string }[] => [
    ...(entry.own_share.minor > 0 || entry.total === null
        ? [
              {
                  label:
                      entry.kind === 'payment'
                          ? t('You received')
                          : t('Your share'),
                  amount: formatMoney(entry.own_share),
              },
          ]
        : []),
    ...(entry.total === null
        ? []
        : [{ label: t('You paid'), amount: formatMoney(entry.total) }]),
];

const goTo = (cursor: string): void => {
    router.get(index({ query: { cursor } }), {}, { preserveState: true });
};
</script>

<template>
    <Head :title="t('Ledger')" />

    <div class="max-w-3xl space-y-6 p-4">
        <header class="space-y-3">
            <h1 class="text-xl font-semibold tracking-tight">
                {{ t('Ledger') }}
            </h1>
            <p class="max-w-prose text-sm text-muted-foreground">
                {{
                    t(
                        'What you and others owe each other, and the entries behind it. It is kept apart from what you pay every month. The managers of the household add and change the entries.',
                    )
                }}
            </p>
        </header>

        <section class="space-y-3">
            <h2 class="text-base font-medium">{{ t('Balances') }}</h2>
            <p
                v-if="balances.length === 0"
                class="text-sm text-muted-foreground"
                data-testid="all-settled"
            >
                {{ t('Everything is settled up.') }}
            </p>
            <ul v-else class="divide-y rounded-lg border">
                <li
                    v-for="(balance, position) in balances"
                    :key="position"
                    class="px-3 py-2 text-sm break-words"
                    data-testid="own-balance"
                >
                    {{ sentenceOf(balance) }}
                </li>
            </ul>
        </section>

        <section class="space-y-3">
            <h2 class="text-base font-medium">{{ t('Entries') }}</h2>
            <p
                v-if="entries.data.length === 0"
                class="text-sm text-muted-foreground"
                data-testid="no-entries"
            >
                {{ t('You are not part of any entry yet.') }}
            </p>
            <ul v-else class="divide-y rounded-lg border">
                <li
                    v-for="entry in entries.data"
                    :key="entry.id"
                    class="flex flex-col gap-2 px-3 py-3 text-sm sm:flex-row sm:items-start sm:justify-between sm:gap-6"
                    :data-entry="entry.description"
                >
                    <div class="min-w-0 space-y-1">
                        <p class="font-medium break-words">
                            {{ entry.description }}
                        </p>
                        <p class="break-words text-muted-foreground">
                            {{ formatDate(entry.occurred_on) }} ·
                            {{
                                entry.total === null
                                    ? t('Paid by :name', {
                                          name: entry.payer_name,
                                      })
                                    : t('Paid by you')
                            }}
                        </p>
                        <Badge variant="outline">
                            {{ kindLabel(entry.kind) }}
                        </Badge>
                    </div>
                    <dl class="shrink-0 space-y-1 sm:text-right">
                        <div
                            v-for="figure in figuresOf(entry)"
                            :key="figure.label"
                            class="flex justify-between gap-3 sm:justify-end"
                        >
                            <dt class="text-muted-foreground">
                                {{ figure.label }}
                            </dt>
                            <dd
                                class="font-medium whitespace-nowrap tabular-nums"
                            >
                                {{ figure.amount }}
                            </dd>
                        </div>
                    </dl>
                </li>
            </ul>

            <nav
                v-if="entries.meta.prev_cursor || entries.meta.next_cursor"
                class="flex items-center justify-between gap-3"
                :aria-label="t('Pages')"
            >
                <Button
                    variant="outline"
                    size="sm"
                    :disabled="!entries.meta.prev_cursor"
                    data-testid="previous-page"
                    @click="
                        entries.meta.prev_cursor &&
                        goTo(entries.meta.prev_cursor)
                    "
                >
                    <ChevronLeft />
                    {{ t('Newer') }}
                </Button>
                <Button
                    variant="outline"
                    size="sm"
                    :disabled="!entries.meta.next_cursor"
                    data-testid="next-page"
                    @click="
                        entries.meta.next_cursor &&
                        goTo(entries.meta.next_cursor)
                    "
                >
                    {{ t('Older') }}
                    <ChevronRight />
                </Button>
            </nav>
        </section>
    </div>
</template>
