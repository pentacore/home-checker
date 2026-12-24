<script setup lang="ts">
import { ArrowDown, ArrowUp, Equal, Minus, Plus } from '@lucide/vue';
import { computed } from 'vue';
import ChangeFigure from '@/components/statistics/ChangeFigure.vue';
import StatisticsEmpty from '@/components/statistics/StatisticsEmpty.vue';
import { Badge } from '@/components/ui/badge';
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
import type { ChangesResource } from '@/typefinder/resources';

/**
 * What changed between a closed month and the latest closed one, item by item: increases, decreases, new items, items
 * that ended and those that did not move, the biggest change first. The month to compare with is picked from the
 * months the household closed. A direction is told by an arrow and a sign as well as by colour, and a change that
 * came only from the exchange rate says so.
 */
const props = defineProps<{
    changes: ChangesResource | null;
    since: string | null;
    closedMonths: string[];
    locale: string;
}>();

const emit = defineEmits<{ pick: [month: string] }>();

const { t } = useTranslate();

type Status = ChangesResource['rows'][number]['status'];

const statusLabel = (status: Status): string =>
    ({
        increased: t('Increased'),
        decreased: t('Decreased'),
        new: t('New'),
        ended: t('Ended'),
        unchanged: t('Unchanged'),
    })[status];

const icons = {
    increased: ArrowUp,
    decreased: ArrowDown,
    new: Plus,
    ended: Minus,
    unchanged: Equal,
} as const;

const counts = computed(() => {
    const found: Record<Status, number> = {
        increased: 0,
        decreased: 0,
        new: 0,
        ended: 0,
        unchanged: 0,
    };

    for (const row of props.changes?.rows ?? []) {
        found[row.status]++;
    }

    return found;
});
</script>

<template>
    <StatisticsEmpty v-if="closedMonths.length === 0" reason="closed-months" />

    <div v-else class="space-y-6" data-testid="changes-panel">
        <div class="grid max-w-xs gap-2">
            <Label for="statistics-since">{{ t('Compare with') }}</Label>
            <Select
                :model-value="since ?? undefined"
                @update:model-value="emit('pick', String($event))"
            >
                <SelectTrigger id="statistics-since" class="w-full">
                    <SelectValue />
                </SelectTrigger>
                <SelectContent>
                    <SelectItem
                        v-for="month in closedMonths"
                        :key="month"
                        :value="month"
                    >
                        {{ formatMonth(month) }}
                    </SelectItem>
                </SelectContent>
            </Select>
        </div>

        <template v-if="changes !== null && changes.latest !== null">
            <p class="max-w-prose text-sm text-muted-foreground">
                {{
                    t(
                        'Each item in :since against the same item in :latest, the latest closed month. The months in between are not looked at.',
                        {
                            since: formatMonth(changes.since),
                            latest: formatMonth(changes.latest),
                        },
                    )
                }}
            </p>

            <dl
                class="grid grid-cols-2 gap-x-6 gap-y-3 text-sm sm:grid-cols-4"
                data-testid="changes-summary"
            >
                <div>
                    <dt class="text-muted-foreground">
                        {{ formatMonth(changes.since) }}
                    </dt>
                    <dd class="text-lg font-medium tabular-nums">
                        {{ formatMoney(changes.total_before) }}
                    </dd>
                </div>
                <div>
                    <dt class="text-muted-foreground">
                        {{ formatMonth(changes.latest) }}
                    </dt>
                    <dd class="text-lg font-medium tabular-nums">
                        {{ formatMoney(changes.total_after) }}
                    </dd>
                </div>
                <div class="col-span-2">
                    <dt class="text-muted-foreground">
                        {{ t('Total change') }}
                    </dt>
                    <dd class="text-lg font-medium" data-testid="total-change">
                        <ChangeFigure
                            :change="changes.total_change"
                            :locale="locale"
                        />
                    </dd>
                </div>
            </dl>

            <ul
                class="flex flex-wrap gap-2 text-xs"
                data-testid="status-counts"
            >
                <li v-for="(count, status) in counts" :key="status">
                    <Badge variant="outline">
                        <component :is="icons[status]" aria-hidden="true" />
                        {{ statusLabel(status) }}: {{ count }}
                    </Badge>
                </li>
            </ul>

            <div
                class="overflow-x-auto rounded-lg border"
                tabindex="0"
                :aria-label="t('Changes by item')"
                data-testid="changes-table"
            >
                <table class="sticky-first-column w-full min-w-[46rem] text-sm">
                    <thead class="bg-muted/50 text-left text-muted-foreground">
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
                                {{ formatMonth(changes.since) }}
                            </th>
                            <th
                                scope="col"
                                class="px-3 py-2 text-right font-medium"
                            >
                                {{ formatMonth(changes.latest) }}
                            </th>
                            <th
                                scope="col"
                                class="px-3 py-2 text-right font-medium"
                            >
                                {{ t('Change') }}
                            </th>
                            <th scope="col" class="px-3 py-2 font-medium">
                                {{ t('Status') }}
                            </th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr
                            v-for="row in changes.rows"
                            :key="row.group + '|' + row.name"
                            class="border-t align-top"
                            :data-item="row.name"
                            :data-status="row.status"
                        >
                            <th
                                scope="row"
                                class="px-3 py-2 text-left font-medium break-words"
                            >
                                {{ row.name }}
                            </th>
                            <td class="px-3 py-2 break-words">
                                {{ row.group }}
                            </td>
                            <td
                                class="px-3 py-2 text-right whitespace-nowrap tabular-nums"
                            >
                                {{ formatMoney(row.before) }}
                            </td>
                            <td
                                class="px-3 py-2 text-right whitespace-nowrap tabular-nums"
                            >
                                {{ formatMoney(row.after) }}
                            </td>
                            <td class="px-3 py-2 text-right">
                                <ChangeFigure
                                    :change="row.change"
                                    :percent="row.change_percent"
                                    :locale="locale"
                                />
                            </td>
                            <td class="px-3 py-2">
                                <div class="flex flex-wrap gap-1">
                                    <Badge
                                        variant="outline"
                                        data-testid="status"
                                    >
                                        <component
                                            :is="icons[row.status]"
                                            aria-hidden="true"
                                        />
                                        {{ statusLabel(row.status) }}
                                    </Badge>
                                    <Badge
                                        v-if="row.rate_only"
                                        variant="secondary"
                                        data-testid="rate-only"
                                    >
                                        {{ t('Exchange rate only') }}
                                    </Badge>
                                </div>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </template>
    </div>
</template>
