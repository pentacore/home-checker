<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { ChevronLeft, ChevronRight, Plus } from '@lucide/vue';
import { computed, ref } from 'vue';
import ApiActionAlert from '@/components/ApiActionAlert.vue';
import LineEditDialog from '@/components/months/LineEditDialog.vue';
import MonthLinesTable from '@/components/months/MonthLinesTable.vue';
import MonthStatusActions from '@/components/months/MonthStatusActions.vue';
import MonthStatusBadge from '@/components/months/MonthStatusBadge.vue';
import MonthTotalsList from '@/components/months/MonthTotalsList.vue';
import OneOffLineDialog from '@/components/months/OneOffLineDialog.vue';
import TransferCard from '@/components/months/TransferCard.vue';
import { Button } from '@/components/ui/button';
import { formatMonth } from '@/composables/useFormat';
import { useTranslate } from '@/composables/useTranslate';
import { memberName, shiftMonth } from '@/lib/months';
import { index, show } from '@/routes/month-pages';
import type { PageProps } from '@/typefinder/pages';
import type { MonthLineResource } from '@/typefinder/resources';

const { t } = useTranslate();

const props = defineProps<PageProps['months/Show']>();

defineOptions({
    layout: {
        breadcrumbs: [
            {
                title: 'Months',
                href: index(),
            },
        ],
    },
});

/** The page goes no further ahead than the forecast does. */
const furthest = computed(() => shiftMonth(props.currentMonth, 240));
const month = computed(() => props.month?.data ?? null);
const previousKey = computed(() => shiftMonth(props.monthKey, -1));
const nextKey = computed(() => shiftMonth(props.monthKey, 1));

/** The payer, then everyone on a share, as the lines list them; nobody when the payer has no one to share with. */
const sharers = computed(() => {
    const others = (month.value?.transfers ?? [])
        .filter((transfer) => transfer.kind === 'share')
        .map((transfer) => transfer.member_id);

    if (month.value === null || others.length === 0) {
        return [];
    }

    return [month.value.payer_id, ...others].map((id) => ({
        id,
        name: memberName(props.members, id),
    }));
});

const editedLine = ref<MonthLineResource | null>(null);
const editOpen = ref(false);
const oneOffOpen = ref(false);

function edit(line: MonthLineResource): void {
    editedLine.value = line;
    editOpen.value = true;
}
</script>

<template>
    <Head :title="formatMonth(monthKey)" />

    <div class="space-y-6 p-4">
        <header class="space-y-3">
            <nav
                class="flex items-center justify-between gap-2"
                :aria-label="t('Months')"
            >
                <Button variant="ghost" size="sm" as-child>
                    <Link
                        :href="show(previousKey)"
                        data-testid="previous-month"
                    >
                        <ChevronLeft />
                        {{ formatMonth(previousKey) }}
                    </Link>
                </Button>
                <Button
                    v-if="nextKey <= furthest"
                    variant="ghost"
                    size="sm"
                    as-child
                >
                    <Link :href="show(nextKey)" data-testid="next-month">
                        {{ formatMonth(nextKey) }}
                        <ChevronRight />
                    </Link>
                </Button>
            </nav>

            <div class="flex flex-wrap items-center gap-2">
                <h1 class="text-xl font-semibold tracking-tight">
                    {{ formatMonth(monthKey) }}
                </h1>
                <MonthStatusBadge v-if="month" :status="month.status" />
            </div>

            <MonthStatusActions
                v-if="month"
                :month-key="monthKey"
                :status="month.status"
                :current-month="currentMonth"
            />
        </header>

        <ApiActionAlert :message="problem" />

        <template v-if="month">
            <div
                class="grid gap-6"
                :class="{ 'lg:grid-cols-2': month.transfers.length > 0 }"
            >
                <TransferCard :month="month" :members="members" />
                <MonthTotalsList :totals="month.totals" />
            </div>

            <section class="space-y-3">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <h2 class="text-base font-medium">{{ t('Lines') }}</h2>
                    <Button
                        v-if="month.status === 'open'"
                        size="sm"
                        data-testid="add-one-off"
                        @click="oneOffOpen = true"
                    >
                        <Plus />
                        {{ t('Add a one-off line') }}
                    </Button>
                </div>

                <p
                    v-if="(month.lines ?? []).length === 0"
                    class="text-sm text-muted-foreground"
                >
                    {{ t('No costs in this month.') }}
                </p>
                <MonthLinesTable
                    v-else
                    :month="month.month"
                    :lines="month.lines ?? []"
                    :base-currency="month.totals.total.currency"
                    :sharers="sharers"
                    :editable="month.status === 'open'"
                    @edit="edit"
                />
            </section>

            <template v-if="month.status === 'open'">
                <LineEditDialog
                    v-model:open="editOpen"
                    :month-key="monthKey"
                    :line="editedLine"
                    :categories="categories"
                />
                <OneOffLineDialog
                    v-model:open="oneOffOpen"
                    :month-key="monthKey"
                    :base-currency="month.totals.total.currency"
                    :groups="groups"
                    :categories="categories"
                />
            </template>
        </template>
    </div>
</template>
