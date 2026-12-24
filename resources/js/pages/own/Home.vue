<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import { HandCoins } from '@lucide/vue';
import { computed } from 'vue';
import { formatDate, formatMoney, formatMonth } from '@/composables/useFormat';
import { useTranslate } from '@/composables/useTranslate';
import { dashboard } from '@/routes';
import type { PageProps } from '@/typefinder/pages';
import type { OwnTransferResource } from '@/typefinder/resources';

/**
 * The home page of a contributor: what they transfer this month, to whom and whether it was received, and the months
 * before. Only their own amounts, and never what an amount is made of.
 */
const { t } = useTranslate();

const props = defineProps<PageProps['own/Home']>();

defineOptions({
    layout: {
        breadcrumbs: [
            {
                title: 'Home',
                href: dashboard(),
            },
        ],
    },
});

const current = computed(
    () =>
        props.transfers.find(
            (transfer) => transfer.month === props.currentMonth,
        ) ?? null,
);
const earlier = computed(() =>
    props.transfers.filter((transfer) => transfer.month !== props.currentMonth),
);

/** Whether the money has come; null when there is nothing to wait for. */
function statusOf(transfer: OwnTransferResource): string | null {
    if (transfer.received_at !== null) {
        return t('Received :date', { date: formatDate(transfer.received_at) });
    }

    return transfer.amount === null || transfer.amount.minor === 0
        ? null
        : t('Not received');
}

const statusClass = (transfer: OwnTransferResource): string =>
    transfer.received_at === null ? 'text-amber-700 dark:text-amber-300' : '';
</script>

<template>
    <Head :title="t('Home')" />

    <div class="max-w-2xl space-y-6 p-4">
        <h1 class="text-xl font-semibold tracking-tight">
            {{ formatMonth(currentMonth) }}
        </h1>

        <dl
            v-if="current"
            class="space-y-4 rounded-xl border p-4 sm:p-6"
            data-testid="own-transfer"
        >
            <div class="space-y-1">
                <dt class="text-sm font-medium text-muted-foreground">
                    {{ t('You pay') }}
                </dt>
                <dd
                    v-if="current.amount"
                    class="text-3xl font-semibold tracking-tight break-words sm:text-4xl"
                    data-testid="own-amount"
                >
                    {{ formatMoney(current.amount) }}
                </dd>
                <dd v-else data-testid="own-not-ready">
                    {{ t('The month is not ready yet.') }}
                </dd>
            </div>
            <div class="grid grid-cols-[5rem_minmax(0,1fr)] gap-y-2 text-sm">
                <dt class="text-muted-foreground">
                    {{ t('To') }}
                </dt>
                <dd class="font-medium break-words">
                    {{ current.payer_name }}
                </dd>
                <template v-if="statusOf(current)">
                    <dt class="text-muted-foreground">{{ t('Status') }}</dt>
                    <dd
                        class="font-medium"
                        :class="statusClass(current)"
                        data-testid="own-status"
                    >
                        {{ statusOf(current) }}
                    </dd>
                </template>
            </div>
        </dl>

        <div
            v-else
            class="flex flex-col items-center gap-3 rounded-xl border border-dashed p-8 text-center"
            data-testid="no-contribution"
        >
            <HandCoins
                class="size-10 text-muted-foreground"
                aria-hidden="true"
            />
            <p class="text-sm text-muted-foreground">
                {{ t('You do not contribute to any month right now.') }}
            </p>
        </div>

        <section v-if="earlier.length > 0" class="space-y-2">
            <h2 class="text-sm font-medium text-muted-foreground">
                {{ t('Earlier months') }}
            </h2>
            <ul class="divide-y rounded-lg border">
                <li
                    v-for="transfer in earlier"
                    :key="transfer.month"
                    class="space-y-0.5 px-3 py-2 text-sm"
                    :data-month="transfer.month"
                >
                    <div class="flex justify-between gap-4 font-medium">
                        <p>{{ formatMonth(transfer.month) }}</p>
                        <p
                            v-if="transfer.amount"
                            class="whitespace-nowrap tabular-nums"
                        >
                            {{ formatMoney(transfer.amount) }}
                        </p>
                        <p v-else class="font-normal text-muted-foreground">
                            {{ t('Not ready') }}
                        </p>
                    </div>
                    <div
                        class="flex justify-between gap-4 text-muted-foreground"
                    >
                        <p class="min-w-0 break-words">
                            {{ t('To :name', { name: transfer.payer_name }) }}
                        </p>
                        <p
                            v-if="statusOf(transfer)"
                            class="text-right"
                            :class="statusClass(transfer)"
                        >
                            {{ statusOf(transfer) }}
                        </p>
                    </div>
                </li>
            </ul>
        </section>
    </div>
</template>
