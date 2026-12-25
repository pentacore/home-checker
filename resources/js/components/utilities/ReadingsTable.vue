<script setup lang="ts">
import { Lock, Pencil } from '@lucide/vue';
import { computed } from 'vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    formatDecimal,
    formatMoney,
    formatMonth,
} from '@/composables/useFormat';
import { useTranslate } from '@/composables/useTranslate';
import { monthOf } from '@/lib/costs';
import type {
    CostItemResource,
    UtilityReadingResource,
} from '@/typefinder/resources';

/**
 * The readings of one utility, a row per month of use (with the month it is paid in, when that is another) with its
 * inputs and the total computed from them, and for electricity what it cost before the grid fee and what a kWh really
 * cost. The table scrolls sideways inside its own box on a narrow screen, never the page.
 */
const props = defineProps<{
    item: CostItemResource;
    readings: UtilityReadingResource[];
    closedMonths: string[];
}>();

const emit = defineEmits<{
    edit: [reading: UtilityReadingResource];
}>();

const { t } = useTranslate();

const electricity = computed(() => props.item.utility_kind === 'electricity');

/** A reading's input as text: a decimal as saved, money in the item's currency. */
const input = (reading: UtilityReadingResource, key: string): string => {
    const value = (reading.inputs as Record<string, string | number>)[key];

    return typeof value === 'number'
        ? formatMoney({ minor: value, currency: props.item.currency })
        : formatDecimal(value ?? '');
};
</script>

<template>
    <div
        class="overflow-x-auto rounded-lg border"
        tabindex="0"
        :aria-label="t('Readings')"
        :data-testid="`readings-${item.id}`"
    >
        <table class="w-full min-w-[40rem] text-sm">
            <thead class="bg-muted/50 text-left text-muted-foreground">
                <tr>
                    <th scope="col" class="px-3 py-2 font-medium">
                        {{
                            item.paid_month_after
                                ? t('Month of use')
                                : t('Month')
                        }}
                    </th>
                    <template v-if="electricity">
                        <th
                            scope="col"
                            class="px-3 py-2 text-right font-medium"
                        >
                            {{ t('Spot, öre/kWh') }}
                        </th>
                        <th
                            scope="col"
                            class="px-3 py-2 text-right font-medium"
                        >
                            {{ t('Variable, öre/kWh') }}
                        </th>
                        <th
                            scope="col"
                            class="px-3 py-2 text-right font-medium"
                        >
                            {{ t('Markup, öre/kWh') }}
                        </th>
                        <th
                            scope="col"
                            class="px-3 py-2 text-right font-medium"
                        >
                            {{ t('kWh') }}
                        </th>
                        <th
                            scope="col"
                            class="px-3 py-2 text-right font-medium"
                        >
                            {{ t('Electricity incl. VAT') }}
                        </th>
                        <th
                            scope="col"
                            class="px-3 py-2 text-right font-medium"
                        >
                            {{ t('Grid fee') }}
                        </th>
                    </template>
                    <template v-else>
                        <th
                            scope="col"
                            class="px-3 py-2 text-right font-medium"
                        >
                            {{
                                t('Price per :unit', {
                                    unit: item.utility_unit ?? '',
                                })
                            }}
                        </th>
                        <th
                            scope="col"
                            class="px-3 py-2 text-right font-medium"
                        >
                            {{ t('Quantity') }}
                        </th>
                    </template>
                    <th scope="col" class="px-3 py-2 text-right font-medium">
                        {{ t('Total') }}
                    </th>
                    <th
                        v-if="electricity"
                        scope="col"
                        class="px-3 py-2 text-right font-medium"
                    >
                        {{ t('Paid, öre/kWh') }}
                    </th>
                    <th scope="col" class="w-12 px-3 py-2">
                        <span class="sr-only">{{ t('Edit') }}</span>
                    </th>
                </tr>
            </thead>
            <tbody>
                <tr
                    v-for="reading in readings"
                    :key="reading.id"
                    class="border-t"
                    :data-reading="monthOf(reading.month)"
                >
                    <th scope="row" class="px-3 py-2 text-left font-medium">
                        <span class="whitespace-nowrap">
                            {{ formatMonth(reading.used_month) }}
                        </span>
                        <span
                            v-if="item.paid_month_after"
                            class="block text-xs font-normal whitespace-nowrap text-muted-foreground"
                        >
                            {{
                                t('Paid in :month', {
                                    month: formatMonth(reading.month),
                                })
                            }}
                        </span>
                        <Badge
                            v-if="closedMonths.includes(monthOf(reading.month))"
                            variant="outline"
                            :class="item.paid_month_after ? 'mt-1' : 'ml-2'"
                        >
                            <Lock />
                            {{ t('Closed') }}
                        </Badge>
                    </th>
                    <template v-if="electricity">
                        <td class="px-3 py-2 text-right whitespace-nowrap">
                            {{ input(reading, 'spot_ore') }}
                        </td>
                        <td class="px-3 py-2 text-right whitespace-nowrap">
                            {{ input(reading, 'variable_ore') }}
                        </td>
                        <td class="px-3 py-2 text-right whitespace-nowrap">
                            {{ input(reading, 'markup_ore') }}
                        </td>
                        <td class="px-3 py-2 text-right whitespace-nowrap">
                            {{ input(reading, 'kwh') }}
                        </td>
                        <td
                            class="px-3 py-2 text-right whitespace-nowrap"
                            data-testid="reading-electricity"
                        >
                            {{
                                reading.electricity_total
                                    ? formatMoney(reading.electricity_total)
                                    : '–'
                            }}
                        </td>
                        <td class="px-3 py-2 text-right whitespace-nowrap">
                            {{ input(reading, 'grid_fee_minor') }}
                        </td>
                    </template>
                    <template v-else>
                        <td class="px-3 py-2 text-right whitespace-nowrap">
                            {{ input(reading, 'unit_price_minor') }}
                        </td>
                        <td class="px-3 py-2 text-right whitespace-nowrap">
                            {{ input(reading, 'quantity') }}
                        </td>
                    </template>
                    <td
                        class="px-3 py-2 text-right font-medium whitespace-nowrap"
                        data-testid="reading-total"
                    >
                        {{ formatMoney(reading.total) }}
                    </td>
                    <td
                        v-if="electricity"
                        class="px-3 py-2 text-right font-medium whitespace-nowrap"
                        data-testid="reading-paid-per-kwh"
                    >
                        {{
                            reading.paid_ore_per_kwh
                                ? formatDecimal(reading.paid_ore_per_kwh)
                                : '–'
                        }}
                    </td>
                    <td class="px-3 py-1 text-right">
                        <Button
                            variant="ghost"
                            size="icon"
                            :aria-label="
                                t('Show the reading for :month', {
                                    month: formatMonth(reading.used_month),
                                })
                            "
                            data-testid="edit-reading"
                            @click="emit('edit', reading)"
                        >
                            <Pencil />
                        </Button>
                    </td>
                </tr>
            </tbody>
        </table>
    </div>
    <p v-if="electricity" class="text-sm text-muted-foreground">
        {{
            t(
                'Paid, öre/kWh is the total divided by the kWh used, with VAT and the grid fee included. The spot, variable and markup prices are before VAT.',
            )
        }}
    </p>
</template>
