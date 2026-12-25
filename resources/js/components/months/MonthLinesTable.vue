<script setup lang="ts">
import { FileText, Pencil } from '@lucide/vue';
import { computed } from 'vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    formatMoney,
    formatMonthName,
    formatRate,
} from '@/composables/useFormat';
import { useTranslate } from '@/composables/useTranslate';
import { monthOf } from '@/lib/costs';
import { groupLines, isForeign } from '@/lib/months';
import { file } from '@/routes/invoice-imports';
import type { MonthLineResource } from '@/typefinder/resources';

/**
 * The lines of a month under their groups, with each group's subtotal, and what each person carries of them when there
 * are `sharers`. The table scrolls sideways inside its own box on a narrow screen, never the page.
 */
const props = defineProps<{
    /** The month the lines are of, `YYYY-MM`. */
    month: string;
    lines: MonthLineResource[];
    baseCurrency: string;
    /** Everyone the shared costs are divided between, by name; empty when nobody shares them with the payer. */
    sharers: { id: number; name: string }[];
    editable: boolean;
}>();

const emit = defineEmits<{
    edit: [line: MonthLineResource];
}>();

const { t } = useTranslate();

const groups = computed(() => groupLines(props.lines, props.baseCurrency));
const columns = computed(
    () => 4 + props.sharers.length + (props.editable ? 1 : 0),
);
/** Room for the fixed columns and one per person, so names and amounts never crowd: the box scrolls instead. */
const minWidth = computed(() => `${34 + 6 * props.sharers.length}rem`);

/** The name of the month a utility was used in, when that is not the month itself. */
const usedIn = (line: MonthLineResource): string | null =>
    line.used_month !== null && monthOf(line.used_month) !== props.month
        ? formatMonthName(line.used_month)
        : null;

const partOf = (line: MonthLineResource, memberId: number): string => {
    const share = line.shares.find((entry) => entry.member_id === memberId);

    return share ? formatMoney(share.part) : '–';
};
</script>

<template>
    <div
        class="overflow-x-auto rounded-lg border"
        data-testid="month-lines"
        tabindex="0"
        :aria-label="t('Lines')"
    >
        <table class="sticky-first-column w-full text-sm" :style="{ minWidth }">
            <thead class="bg-muted/50 text-left text-muted-foreground">
                <tr>
                    <th scope="col" class="px-3 py-2 font-medium">
                        {{ t('Cost') }}
                    </th>
                    <th scope="col" class="px-3 py-2 text-right font-medium">
                        {{ t('Planned') }}
                    </th>
                    <th scope="col" class="px-3 py-2 text-right font-medium">
                        {{ t('Paid') }}
                    </th>
                    <th scope="col" class="px-3 py-2 text-right font-medium">
                        {{ t('Shared') }}
                    </th>
                    <th
                        v-for="sharer in sharers"
                        :key="sharer.id"
                        scope="col"
                        class="max-w-32 truncate px-3 py-2 text-right font-medium"
                        :title="sharer.name"
                        data-testid="sharer-column"
                    >
                        {{ sharer.name }}
                    </th>
                    <th v-if="editable" scope="col" class="w-12 px-3 py-2">
                        <span class="sr-only">{{ t('Edit') }}</span>
                    </th>
                </tr>
            </thead>
            <tbody v-for="group in groups" :key="group.name">
                <tr class="border-t bg-muted/20">
                    <th
                        scope="colgroup"
                        :colspan="columns"
                        class="px-3 py-2 text-left font-semibold"
                    >
                        <!-- As wide as the table, so it is its text that stays when the box scrolls. -->
                        <div class="sticky left-3 w-fit max-w-72">
                            <span class="break-words">{{ group.name }}</span>
                            <span
                                class="ml-2 font-normal text-muted-foreground"
                            >
                                {{ formatMoney(group.subtotal) }}
                            </span>
                        </div>
                    </th>
                </tr>
                <tr
                    v-for="(line, index) in group.lines"
                    :key="line.id ?? `${group.name}-${index}`"
                    :id="line.id === null ? undefined : `line-${line.id}`"
                    class="border-t align-top"
                    :data-line="line.name"
                >
                    <td class="max-w-64 px-3 py-2">
                        <div class="font-medium break-words">
                            {{ line.name }}
                        </div>
                        <p
                            v-if="usedIn(line)"
                            class="text-xs text-muted-foreground"
                            data-testid="line-used-month"
                        >
                            {{
                                t('Use in :used', { used: usedIn(line) ?? '' })
                            }}
                        </p>
                        <div class="mt-1 flex flex-wrap gap-1">
                            <Badge
                                v-if="line.source === 'manual'"
                                variant="outline"
                            >
                                {{ t('One-off') }}
                            </Badge>
                            <Badge
                                v-if="line.basis === 'estimate'"
                                variant="outline"
                            >
                                {{ t('Estimate') }}
                            </Badge>
                            <Badge
                                v-if="line.basis === 'mortgage'"
                                variant="outline"
                            >
                                {{ t('From the mortgage') }}
                            </Badge>
                            <Badge
                                v-if="line.actual_from_mortgage"
                                variant="outline"
                                :title="
                                    t(
                                        'The actual amount is the sum of the bank figures for the month, and follows them if they are corrected.',
                                    )
                                "
                                data-testid="line-bank-figures"
                            >
                                {{ t('From the bank figures') }}
                            </Badge>
                            <Badge
                                v-if="line.basis === 'no_data'"
                                variant="outline"
                            >
                                {{ t('No reading') }}
                            </Badge>
                        </div>
                        <p
                            v-if="line.note"
                            class="mt-1 text-xs break-words whitespace-pre-line text-muted-foreground"
                        >
                            {{ line.note }}
                        </p>
                        <a
                            v-if="line.invoice"
                            :href="file({ import: line.invoice.id }).url"
                            target="_blank"
                            rel="noopener"
                            class="mt-1 inline-flex max-w-full items-center gap-1 text-xs underline"
                            :title="line.invoice.original_name ?? undefined"
                            data-testid="line-invoice"
                        >
                            <FileText
                                class="size-3.5 shrink-0"
                                aria-hidden="true"
                            />
                            <span class="truncate">{{ t('Invoice PDF') }}</span>
                        </a>
                    </td>
                    <td class="px-3 py-2 text-right whitespace-nowrap">
                        {{ formatMoney(line.planned) }}
                    </td>
                    <td class="px-3 py-2 text-right whitespace-nowrap">
                        <div data-testid="line-actual">
                            {{ line.actual ? formatMoney(line.actual) : '–' }}
                        </div>
                        <div
                            v-if="isForeign(line)"
                            class="text-xs text-muted-foreground"
                            data-testid="line-conversion"
                        >
                            <template v-if="line.base">
                                {{
                                    t('= :amount at :rate', {
                                        amount: formatMoney(line.base),
                                        rate: line.rate
                                            ? formatRate(line.rate)
                                            : '',
                                    })
                                }}
                                <span v-if="line.rate_overridden">
                                    {{ t('(by hand)') }}
                                </span>
                            </template>
                            <span
                                v-else
                                class="text-amber-700 dark:text-amber-300"
                            >
                                {{ t('Waiting for a rate') }}
                            </span>
                        </div>
                    </td>
                    <td class="px-3 py-2 text-right whitespace-nowrap">
                        <div>{{ formatMoney(line.shared) }}</div>
                        <div
                            v-if="line.from_savings.minor > 0"
                            class="text-xs text-muted-foreground"
                        >
                            {{
                                t(':amount from savings', {
                                    amount: formatMoney(line.from_savings),
                                })
                            }}
                        </div>
                    </td>
                    <td
                        v-for="sharer in sharers"
                        :key="sharer.id"
                        class="px-3 py-2 text-right whitespace-nowrap"
                    >
                        {{ partOf(line, sharer.id) }}
                    </td>
                    <td v-if="editable" class="px-3 py-1 text-right">
                        <Button
                            v-if="line.id !== null"
                            variant="ghost"
                            size="icon"
                            :aria-label="t('Edit :name', { name: line.name })"
                            data-testid="edit-line"
                            @click="emit('edit', line)"
                        >
                            <Pencil />
                        </Button>
                    </td>
                </tr>
            </tbody>
        </table>
    </div>
</template>
