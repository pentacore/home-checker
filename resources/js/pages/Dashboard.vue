<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { House } from '@lucide/vue';
import { computed } from 'vue';
import GroupSubtotals from '@/components/months/GroupSubtotals.vue';
import MonthStatusActions from '@/components/months/MonthStatusActions.vue';
import MonthStatusBadge from '@/components/months/MonthStatusBadge.vue';
import MonthSummaryItem from '@/components/months/MonthSummaryItem.vue';
import MonthTotalsList from '@/components/months/MonthTotalsList.vue';
import TransferCard from '@/components/months/TransferCard.vue';
import { Button } from '@/components/ui/button';
import { formatMonth } from '@/composables/useFormat';
import { useTranslate } from '@/composables/useTranslate';
import { dashboard } from '@/routes';
import { edit as editHousehold } from '@/routes/household-settings';
import { show } from '@/routes/month-pages';
import type { PageProps } from '@/typefinder/pages';

const { t } = useTranslate();

const props = defineProps<PageProps['Dashboard']>();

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

const month = computed(() => props.month?.data ?? null);
const previous = computed(() => props.previous?.data ?? null);
</script>

<template>
    <Head :title="t('Home')" />

    <div v-if="month" class="space-y-6 p-4">
        <header class="flex flex-wrap items-center justify-between gap-3">
            <div class="flex flex-wrap items-center gap-2">
                <h1 class="text-xl font-semibold tracking-tight">
                    {{ formatMonth(month.month) }}
                </h1>
                <MonthStatusBadge :status="month.status" />
            </div>
            <Button variant="outline" size="sm" as-child>
                <Link :href="show(month.month)">
                    {{ t('Show the month') }}
                </Link>
            </Button>
        </header>

        <MonthStatusActions
            v-if="month.status === 'planned'"
            :month-key="month.month"
            :status="month.status"
            :current-month="currentMonth"
        />

        <div
            class="grid gap-6"
            :class="{ 'lg:grid-cols-2': month.transfers.length > 0 }"
        >
            <TransferCard :month="month" :members="members" />

            <div class="space-y-6">
                <MonthTotalsList :totals="month.totals" />
                <GroupSubtotals
                    :lines="month.lines ?? []"
                    :base-currency="month.totals.total.currency"
                />
            </div>
        </div>

        <section v-if="previous" class="space-y-2">
            <h2 class="text-sm font-medium text-muted-foreground">
                {{ t('Last month') }}
            </h2>
            <MonthSummaryItem :month="previous" :members="members" />
        </section>
    </div>

    <div v-else class="flex flex-1 items-center justify-center p-4">
        <div
            class="flex w-full max-w-md flex-col items-center gap-4 rounded-xl border border-dashed p-8 text-center"
        >
            <House class="size-10 text-muted-foreground" aria-hidden="true" />
            <h1 class="text-xl font-semibold tracking-tight">
                {{ t('Nothing to show yet') }}
            </h1>
            <p
                v-if="problem"
                class="text-sm break-words text-muted-foreground"
                data-testid="month-problem"
            >
                {{ problem }}
            </p>
            <p v-else class="text-sm text-muted-foreground">
                {{
                    t(
                        'Your household overview will appear here once there are bills to follow. Start by checking the household settings.',
                    )
                }}
            </p>
            <Button as-child>
                <Link :href="editHousehold()">
                    {{ t('Open household settings') }}
                </Link>
            </Button>
        </div>
    </div>
</template>
