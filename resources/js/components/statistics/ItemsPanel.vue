<script setup lang="ts">
import { ChevronDown, ChevronRight } from '@lucide/vue';
import { computed, ref } from 'vue';
import LineChart from '@/components/charts/LineChart.vue';
import ChangeFigure from '@/components/statistics/ChangeFigure.vue';
import StatisticsEmpty from '@/components/statistics/StatisticsEmpty.vue';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { formatMoney, formatMonth } from '@/composables/useFormat';
import { useTranslate } from '@/composables/useTranslate';
import { formatMoneyCompact } from '@/lib/mortgage';
import { plural } from '@/lib/plural';
import { formatMonthShort } from '@/lib/statistics';
import type { ItemsResource } from '@/typefinder/resources';

/**
 * Each cost item over the range, by the names its lines froze: the first and the last amount and what changed between them,
 * the largest first, with the monthly amounts of an item one press away, and the biggest few as lines. A group filter keeps
 * one group. At most 500 items are listed, and a table that was cut says so.
 */
const props = defineProps<{
    items: ItemsResource;
    group: string | null;
    groups: string[];
    locale: string;
}>();

const emit = defineEmits<{ filter: [group: string | null] }>();

const { t } = useTranslate();

/** A select item cannot hold an empty value, so "every group" has a value of its own. */
const ANY = '__every-group__';

const picked = computed(() => props.group ?? ANY);
const choices = computed(() =>
    props.group !== null && !props.groups.includes(props.group)
        ? [...props.groups, props.group]
        : props.groups,
);

const open = ref<Set<string>>(new Set());
const keyOf = (item: ItemsResource['items'][number]): string =>
    JSON.stringify([item.group, item.name]);
const toggle = (key: string): void => {
    const next = new Set(open.value);

    if (next.has(key)) {
        next.delete(key);
    } else {
        next.add(key);
    }

    open.value = next;
};

const currency = computed(() => props.items.items[0]?.total.currency ?? '');
const exact = (minor: number): string =>
    formatMoney({ minor, currency: currency.value });
const axis = (minor: number): string =>
    formatMoneyCompact({ minor, currency: currency.value }, props.locale);

/** The name of an item, with its group when another item has the same name in another group. */
const labelOf = (item: ItemsResource['items'][number]): string =>
    props.items.items.filter((other) => other.name === item.name).length > 1
        ? `${item.name} (${item.group})`
        : item.name;

/** The five largest items as lines; the rest are in the table. */
const TOP = 5;
const series = computed(() =>
    props.items.items.slice(0, TOP).map((item) => ({
        name: labelOf(item),
        points: item.series.map((point) => ({
            x: point.month,
            y: point.amount.minor,
        })),
    })),
);
</script>

<template>
    <StatisticsEmpty
        v-if="items.months.length === 0 && group === null"
        reason="range"
    />

    <div v-else class="space-y-6" data-testid="items-panel">
        <div class="grid max-w-xs gap-2">
            <Label for="statistics-group">{{ t('Group') }}</Label>
            <Select
                :model-value="picked"
                @update:model-value="
                    emit('filter', $event === ANY ? null : String($event))
                "
            >
                <SelectTrigger id="statistics-group" class="w-full">
                    <SelectValue />
                </SelectTrigger>
                <SelectContent>
                    <SelectItem :value="ANY">{{ t('Every group') }}</SelectItem>
                    <SelectItem
                        v-for="name in choices"
                        :key="name"
                        :value="name"
                    >
                        {{ name }}
                    </SelectItem>
                </SelectContent>
            </Select>
        </div>

        <p
            class="text-sm text-muted-foreground"
            :data-truncated="items.truncated"
            data-testid="items-count"
        >
            <template v-if="items.truncated">
                {{
                    t(
                        'The :shown largest of :total items are listed; the smallest are left out.',
                        {
                            shown: items.items.length,
                            total: items.total_items,
                        },
                    )
                }}
            </template>
            <template v-else>
                {{
                    plural(t, items.total_items, ':count item', ':count items')
                }}
            </template>
        </p>

        <StatisticsEmpty v-if="items.items.length === 0" reason="range" />

        <template v-else>
            <section class="space-y-3" aria-labelledby="items-largest">
                <h2 id="items-largest" class="text-base font-medium">
                    {{ t('The largest items month by month') }}
                </h2>
                <LineChart
                    :series="series"
                    :label="
                        t(
                            'The amount of the largest items in each closed month',
                        )
                    "
                    :format-value="exact"
                    :format-axis="axis"
                    :format-x="(label) => formatMonthShort(label, locale)"
                    :x-heading="t('Month')"
                />
            </section>

            <section class="space-y-3" aria-labelledby="items-table">
                <h2 id="items-table" class="text-base font-medium">
                    {{ t('Every item') }}
                </h2>
                <div
                    class="overflow-x-auto rounded-lg border"
                    tabindex="0"
                    :aria-label="t('Every item')"
                    data-testid="items-table"
                >
                    <table
                        class="sticky-first-column w-full min-w-[46rem] text-sm"
                    >
                        <thead
                            class="bg-muted/50 text-left text-muted-foreground"
                        >
                            <tr>
                                <th scope="col" class="px-3 py-2 font-medium">
                                    {{ t('Item') }}
                                </th>
                                <th scope="col" class="px-3 py-2 font-medium">
                                    {{ t('Group') }}
                                </th>
                                <th
                                    scope="col"
                                    class="px-3 py-2 text-right font-medium"
                                >
                                    {{ t('First') }}
                                </th>
                                <th
                                    scope="col"
                                    class="px-3 py-2 text-right font-medium"
                                >
                                    {{ t('Last') }}
                                </th>
                                <th
                                    scope="col"
                                    class="px-3 py-2 text-right font-medium"
                                >
                                    {{ t('Change') }}
                                </th>
                                <th
                                    scope="col"
                                    class="px-3 py-2 text-right font-medium"
                                >
                                    {{ t('Total') }}
                                </th>
                            </tr>
                        </thead>
                        <tbody>
                            <template
                                v-for="item in items.items"
                                :key="keyOf(item)"
                            >
                                <tr
                                    class="border-t align-top"
                                    :data-item="item.name"
                                >
                                    <th
                                        scope="row"
                                        class="px-3 py-2 text-left font-medium"
                                    >
                                        <button
                                            type="button"
                                            class="flex items-start gap-1 text-left break-words"
                                            :aria-expanded="
                                                open.has(keyOf(item))
                                            "
                                            :aria-controls="
                                                open.has(keyOf(item))
                                                    ? `series-${items.items.indexOf(item)}`
                                                    : undefined
                                            "
                                            data-testid="toggle-series"
                                            @click="toggle(keyOf(item))"
                                        >
                                            <ChevronDown
                                                v-if="open.has(keyOf(item))"
                                                class="mt-0.5 size-4 shrink-0"
                                                aria-hidden="true"
                                            />
                                            <ChevronRight
                                                v-else
                                                class="mt-0.5 size-4 shrink-0"
                                                aria-hidden="true"
                                            />
                                            <span>{{ item.name }}</span>
                                        </button>
                                    </th>
                                    <td class="px-3 py-2 break-words">
                                        {{ item.group }}
                                    </td>
                                    <td
                                        class="px-3 py-2 text-right whitespace-nowrap tabular-nums"
                                    >
                                        {{ formatMoney(item.first_amount) }}
                                        <span
                                            class="block text-xs text-muted-foreground"
                                        >
                                            {{ formatMonth(item.first_month) }}
                                        </span>
                                    </td>
                                    <td
                                        class="px-3 py-2 text-right whitespace-nowrap tabular-nums"
                                    >
                                        {{ formatMoney(item.last_amount) }}
                                        <span
                                            class="block text-xs text-muted-foreground"
                                        >
                                            {{ formatMonth(item.last_month) }}
                                        </span>
                                    </td>
                                    <td class="px-3 py-2 text-right">
                                        <ChangeFigure
                                            :change="item.change"
                                            :percent="item.change_percent"
                                            :locale="locale"
                                        />
                                    </td>
                                    <td
                                        class="px-3 py-2 text-right whitespace-nowrap tabular-nums"
                                    >
                                        {{ formatMoney(item.total) }}
                                        <span
                                            class="block text-xs text-muted-foreground"
                                        >
                                            {{
                                                plural(
                                                    t,
                                                    item.months.length,
                                                    ':count month',
                                                    ':count months',
                                                )
                                            }}
                                        </span>
                                    </td>
                                </tr>
                                <tr
                                    v-if="open.has(keyOf(item))"
                                    :id="`series-${items.items.indexOf(item)}`"
                                    class="bg-muted/30"
                                    data-testid="item-series"
                                >
                                    <td colspan="6" class="px-3 py-2">
                                        <ul
                                            class="grid gap-x-6 gap-y-1 sm:grid-cols-2 lg:grid-cols-3"
                                        >
                                            <li
                                                v-for="point in item.series"
                                                :key="point.month"
                                                class="flex justify-between gap-3"
                                            >
                                                <span>{{
                                                    formatMonth(point.month)
                                                }}</span>
                                                <span class="tabular-nums">
                                                    {{
                                                        formatMoney(
                                                            point.amount,
                                                        )
                                                    }}
                                                </span>
                                            </li>
                                        </ul>
                                    </td>
                                </tr>
                            </template>
                        </tbody>
                    </table>
                </div>
            </section>
        </template>
    </div>
</template>
