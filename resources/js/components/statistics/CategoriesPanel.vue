<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import CategoryBars from '@/components/personal/expenses/CategoryBars.vue';
import MonthColumns from '@/components/personal/expenses/MonthColumns.vue';
import StatisticsEmpty from '@/components/statistics/StatisticsEmpty.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import {
    formatMoney,
    formatMonth,
    formatMonthName,
    formatMonthShort,
} from '@/composables/useFormat';
import { useTranslate } from '@/composables/useTranslate';
import { comparedWith, differenceText, rowsWith } from '@/lib/expenses';
import { householdMonths, monthToShow } from '@/lib/householdCategories';
import { categories as chooseCategories } from '@/routes/personal-pages';
import type {
    CategoriesResource,
    CategoryResource,
} from '@/typefinder/resources';

/**
 * Where the household's money goes, by category: a month of it, and the opened months beside each other. It is what the
 * household shares alone, and says so, since the same person has a page of their own that looks the same.
 */
const props = defineProps<{
    figures: CategoriesResource;
    categories: CategoryResource[];
    currentMonth: string;
}>();

const { t } = useTranslate();

const picked = ref<string | null>(null);
const chosen = ref<string | null>(null);

const month = computed(
    () =>
        monthToShow(props.figures.months, picked.value, props.currentMonth) ??
        '',
);
const figure = computed(() =>
    props.figures.months.find((each) => each.month === month.value),
);
const months = computed(() =>
    householdMonths(props.figures.months, props.currentMonth),
);
const place = computed(() =>
    months.value.findIndex((each) => each.month === month.value),
);
const drawn = computed(() => months.value[place.value]);
const comparison = computed(() =>
    comparedWith(months.value.slice(0, place.value + 1), props.currentMonth),
);
const rows = computed(() =>
    drawn.value ? rowsWith(drawn.value, chosen.value) : [],
);
/** The months between the first and the last that were never opened, which have no column. */
const unopened = computed(() =>
    months.value
        .filter(({ total }) => total === null)
        .map((each) => formatMonthShort(each.month)),
);
const incomplete = computed(() =>
    months.value
        .filter((each) => each.incomplete)
        .map((each) => formatMonthShort(each.month)),
);
</script>

<template>
    <div class="max-w-6xl space-y-6" data-testid="categories-panel">
        <div class="space-y-2">
            <h2 class="text-base font-medium">
                {{ t('Where the money goes') }}
            </h2>
            <p
                class="max-w-prose text-sm text-muted-foreground"
                data-testid="shared-only"
            >
                {{
                    t(
                        "Only what you share: the household's costs in full, and expenses in the ledger that at least two members have a share in. Nobody's own expenses are included.",
                    )
                }}
            </p>
        </div>

        <StatisticsEmpty v-if="!drawn || !figure" reason="opened-months" />

        <template v-else>
            <div class="grid w-full gap-2 sm:w-64">
                <Label for="categories-month">{{ t('Month') }}</Label>
                <Select
                    :model-value="month"
                    @update:model-value="picked = String($event)"
                >
                    <SelectTrigger id="categories-month" class="w-full">
                        <SelectValue />
                    </SelectTrigger>
                    <SelectContent>
                        <SelectItem
                            v-for="each in figures.months.toReversed()"
                            :key="each.month"
                            :value="each.month"
                        >
                            {{ formatMonth(each.month) }}
                        </SelectItem>
                    </SelectContent>
                </Select>
            </div>

            <section
                class="space-y-1 rounded-xl border p-4 sm:p-6"
                :aria-label="t('Total')"
                data-testid="household-total"
            >
                <p class="text-sm font-medium text-muted-foreground">
                    {{
                        t('Total in :month', { month: formatMonthName(month) })
                    }}
                    <template v-if="drawn.running">
                        {{ t('so far') }}
                    </template>
                    <Badge v-else-if="month > currentMonth" variant="secondary">
                        {{ t('upcoming') }}
                    </Badge>
                </p>
                <p
                    class="text-3xl font-semibold tracking-tight break-words tabular-nums sm:text-4xl"
                    data-testid="household-amount"
                >
                    {{ formatMoney(figure.total) }}
                </p>
                <p
                    v-if="figure.from_savings.minor !== 0"
                    class="text-sm text-muted-foreground"
                    data-testid="from-savings"
                >
                    {{
                        t('of which from savings: :amount', {
                            amount: formatMoney(figure.from_savings),
                        })
                    }}
                </p>
                <p
                    v-if="comparison"
                    class="text-sm text-muted-foreground"
                    data-testid="difference"
                >
                    {{ differenceText(t, comparison) }}
                </p>
                <p
                    v-if="figure.incomplete"
                    class="text-sm text-amber-700 dark:text-amber-300"
                    data-testid="incomplete"
                >
                    {{
                        t(
                            "A part of the household's costs has no figure yet and counts as zero, so the month is not compared with another.",
                        )
                    }}
                </p>
                <p
                    v-if="!figure.closed"
                    class="text-sm text-muted-foreground"
                    data-testid="not-closed"
                >
                    {{ t('The month is not closed, so it can still change.') }}
                </p>
            </section>

            <div class="grid grid-cols-1 gap-6 lg:grid-cols-2 lg:gap-10">
                <section class="min-w-0 space-y-3">
                    <div
                        class="flex min-h-8 items-center justify-between gap-3"
                    >
                        <h3 class="text-base font-medium">
                            {{ t('Breakdown') }}
                        </h3>
                        <Button
                            v-if="chosen !== null"
                            variant="ghost"
                            size="sm"
                            data-testid="choose-none"
                            @click="chosen = null"
                        >
                            {{ t('Show all') }}
                        </Button>
                    </div>
                    <CategoryBars
                        v-if="rows.length > 0"
                        v-model="chosen"
                        :rows="rows"
                        :categories="categories"
                        :total="figure.total"
                    >
                        <template #uncategorised>
                            <Link
                                :href="chooseCategories()"
                                class="text-sm underline underline-offset-4"
                            >
                                {{ t('Choose categories') }}
                            </Link>
                        </template>
                    </CategoryBars>
                    <p v-else class="text-sm text-muted-foreground">
                        {{ t('The month has no costs.') }}
                    </p>
                </section>

                <section class="min-w-0 space-y-3">
                    <h3 class="flex min-h-8 items-center text-base font-medium">
                        {{ t('Month by month') }}
                    </h3>
                    <MonthColumns
                        :months="months"
                        :chosen="chosen"
                        :categories="categories"
                        :currency="figures.currency"
                        :current-month="currentMonth"
                    />
                    <ul
                        v-if="unopened.length + incomplete.length > 0"
                        class="space-y-1 text-xs break-words text-muted-foreground"
                        data-testid="month-notes"
                    >
                        <li v-if="unopened.length > 0">
                            {{
                                t('Never opened: :months', {
                                    months: unopened.join(', '),
                                })
                            }}
                        </li>
                        <li v-if="incomplete.length > 0">
                            {{
                                t('Lacks a figure for some cost: :months', {
                                    months: incomplete.join(', '),
                                })
                            }}
                        </li>
                    </ul>
                </section>
            </div>
        </template>
    </div>
</template>
