<script setup lang="ts">
import { Deferred, Head, usePage } from '@inertiajs/vue3';
import { TabsContent, TabsList, TabsRoot, TabsTrigger } from 'reka-ui';
import { computed } from 'vue';
import CategoriesPanel from '@/components/statistics/CategoriesPanel.vue';
import ChangesPanel from '@/components/statistics/ChangesPanel.vue';
import InterestPanel from '@/components/statistics/InterestPanel.vue';
import ItemsPanel from '@/components/statistics/ItemsPanel.vue';
import OverviewPanel from '@/components/statistics/OverviewPanel.vue';
import PanelSkeleton from '@/components/statistics/PanelSkeleton.vue';
import RangeForm from '@/components/statistics/RangeForm.vue';
import StatisticsEmpty from '@/components/statistics/StatisticsEmpty.vue';
import UtilitiesPanel from '@/components/statistics/UtilitiesPanel.vue';
import YearOverYearPanel from '@/components/statistics/YearOverYearPanel.vue';
import { useTranslate } from '@/composables/useTranslate';
import { RANGE_TABS, TABS, visitStatistics } from '@/lib/statistics';
import type { StatisticsTab } from '@/lib/statistics';
import { index } from '@/routes/statistics-pages';
import type { PageProps } from '@/typefinder/pages';

const { t } = useTranslate();
const page = usePage();

const props = defineProps<PageProps['statistics/Index']>();

defineOptions({
    layout: {
        breadcrumbs: [
            {
                title: 'Statistics',
                href: index(),
            },
        ],
    },
});

const locale = computed(() => String(page.props.locale));

const labels: Record<StatisticsTab, string> = {
    overview: 'Overview',
    categories: 'Categories',
    items: 'Items',
    changes: 'Changes',
    'year-over-year': 'Year over year',
    utilities: 'Utilities',
    interest: 'Interest',
};

/** The range the address asks for, as opposed to the one the page fell back to: only that one travels between tabs. */
const asked = computed(() => {
    const query = new URL(page.url, 'http://localhost').searchParams;

    return { from: query.get('from'), to: query.get('to') };
});
const explicit = computed(
    () => asked.value.from !== null || asked.value.to !== null,
);
/** These read other months than the closed ones too. */
const needsClosedMonths = computed(
    () => props.tab !== 'interest' && props.tab !== 'categories',
);
const hasRange = computed(() => RANGE_TABS.includes(props.tab));

const goTab = (tab: string | number): void => {
    const next = TABS.find((candidate) => candidate === tab);

    if (next === undefined || next === props.tab) {
        return;
    }

    visitStatistics({
        tab: next,
        ...(RANGE_TABS.includes(next) ? asked.value : {}),
    });
};

const setRange = (from: string, to: string): void => {
    visitStatistics({ tab: props.tab, from, to, group: props.group });
};

const resetRange = (): void => {
    visitStatistics({ tab: props.tab, group: props.group });
};
</script>

<template>
    <Head :title="t('Statistics')" />

    <div class="space-y-6 p-4">
        <header class="space-y-2">
            <h1 class="text-xl font-semibold tracking-tight">
                {{ t('Statistics') }}
            </h1>
            <p class="max-w-prose text-sm text-muted-foreground">
                {{
                    tab === 'categories'
                        ? t(
                              'What the household spent, by category, read from the months you have opened, in :currency.',
                              { currency: baseCurrency },
                          )
                        : t(
                              'What the household spent, read from the months you have closed. Every figure is the frozen amount of a closed month, in :currency, and can be explained by its lines.',
                              { currency: baseCurrency },
                          )
                }}
            </p>
        </header>

        <TabsRoot
            :model-value="tab"
            activation-mode="manual"
            class="space-y-6"
            @update:model-value="goTab"
        >
            <div
                class="max-w-full overflow-x-auto"
                data-testid="statistics-tabs"
            >
                <TabsList
                    :aria-label="t('Statistics')"
                    class="inline-flex gap-1 rounded-lg bg-muted p-1"
                >
                    <TabsTrigger
                        v-for="name in TABS"
                        :key="name"
                        :value="name"
                        :data-tab="name"
                        class="rounded-md px-3 py-1.5 text-sm font-medium whitespace-nowrap text-muted-foreground transition-colors outline-none hover:text-foreground focus-visible:ring-[3px] focus-visible:ring-ring/50 data-[state=active]:bg-background data-[state=active]:text-foreground data-[state=active]:shadow-xs"
                    >
                        {{ t(labels[name]) }}
                    </TabsTrigger>
                </TabsList>
            </div>

            <RangeForm
                v-if="hasRange && (hasClosedMonths || !needsClosedMonths)"
                :from="from"
                :to="to"
                :explicit="explicit"
                @apply="setRange"
                @reset="resetRange"
            />

            <TabsContent :value="tab" class="outline-none">
                <StatisticsEmpty
                    v-if="!hasClosedMonths && needsClosedMonths"
                    reason="closed-months"
                />

                <Deferred v-else-if="tab === 'overview'" data="overview">
                    <template #fallback><PanelSkeleton /></template>
                    <OverviewPanel
                        v-if="overview"
                        :overview="overview.data"
                        :locale="locale"
                    />
                </Deferred>

                <Deferred v-else-if="tab === 'categories'" data="categories">
                    <template #fallback><PanelSkeleton /></template>
                    <CategoriesPanel
                        v-if="categories"
                        :figures="categories.data"
                        :categories="categoryNames"
                        :current-month="currentMonth"
                    />
                </Deferred>

                <Deferred v-else-if="tab === 'items'" data="items">
                    <template #fallback><PanelSkeleton /></template>
                    <ItemsPanel
                        v-if="items"
                        :items="items.data"
                        :group="group"
                        :groups="groups"
                        :locale="locale"
                        @filter="
                            (name) =>
                                visitStatistics({
                                    tab: 'items',
                                    ...asked,
                                    group: name,
                                })
                        "
                    />
                </Deferred>

                <Deferred v-else-if="tab === 'changes'" data="changes">
                    <template #fallback><PanelSkeleton /></template>
                    <ChangesPanel
                        :changes="changes?.data ?? null"
                        :since="since"
                        :closed-months="closedMonths"
                        :locale="locale"
                        @pick="
                            (month) =>
                                visitStatistics({
                                    tab: 'changes',
                                    since: month,
                                })
                        "
                    />
                </Deferred>

                <Deferred
                    v-else-if="tab === 'year-over-year'"
                    data="yearOverYear"
                >
                    <template #fallback><PanelSkeleton /></template>
                    <YearOverYearPanel
                        v-if="yearOverYear"
                        :comparison="yearOverYear.data"
                        :year="year"
                        :years="years"
                        :locale="locale"
                        @pick="
                            (next) =>
                                visitStatistics({
                                    tab: 'year-over-year',
                                    year: next,
                                })
                        "
                    />
                </Deferred>

                <Deferred v-else-if="tab === 'utilities'" data="utilities">
                    <template #fallback><PanelSkeleton /></template>
                    <UtilitiesPanel
                        v-if="utilities"
                        :utilities="utilities.data"
                        :base-currency="baseCurrency"
                        :locale="locale"
                    />
                </Deferred>

                <Deferred v-else data="interest">
                    <template #fallback><PanelSkeleton /></template>
                    <InterestPanel
                        v-if="interest"
                        :interest="interest.data"
                        :locale="locale"
                    />
                </Deferred>
            </TabsContent>
        </TabsRoot>
    </div>
</template>
