<script setup lang="ts">
import { computed, ref } from 'vue';
import { Badge } from '@/components/ui/badge';
import ReadingForm from '@/components/utilities/ReadingForm.vue';
import ReadingsTable from '@/components/utilities/ReadingsTable.vue';
import { formatMoney, formatMonth } from '@/composables/useFormat';
import { useTranslate } from '@/composables/useTranslate';
import { monthOf } from '@/lib/costs';
import type {
    CostItemResource,
    MoneyResource,
    UtilityReadingResource,
} from '@/typefinder/resources';

/**
 * One utility: what the next month without a reading is planned at, a form to save a month's reading and the
 * readings so far. For a utility that is paid the month after it is used, the month in the form is the month of use.
 */
const props = defineProps<{
    item: CostItemResource;
    readings: UtilityReadingResource[];
    estimate: {
        month: string;
        used_month: string;
        amount: MoneyResource | null;
    } | null;
    closedMonths: string[];
    currentMonth: string;
}>();

const { t } = useTranslate();

/**
 * The month the form starts at: the current one, and for a utility that is paid the month after it is used the first use
 * with no reading yet, which is this month's at the latest.
 */
function startMonth(): string {
    const next = props.item.paid_month_after
        ? props.estimate?.used_month
        : undefined;

    return next !== undefined && next < props.currentMonth
        ? next
        : props.currentMonth;
}

const month = ref(startMonth());

function show(reading: UtilityReadingResource): void {
    month.value = monthOf(reading.used_month);
}

/** What the first month without a reading is planned at, in words. */
const estimateText = computed(() => {
    if (props.estimate === null) {
        return null;
    }

    const { month: paid, used_month: used, amount } = props.estimate;

    if (props.item.paid_month_after) {
        const months = { used: formatMonth(used), month: formatMonth(paid) };

        return amount
            ? t(
                  'The use in :used, paid in :month, has no reading yet, so it is planned at :amount, the average of the last three readings before it.',
                  { ...months, amount: formatMoney(amount) },
              )
            : t(
                  'The use in :used, paid in :month, has no reading yet and there is nothing to estimate it from, so it is planned at nothing.',
                  months,
              );
    }

    return amount
        ? t(
              ':month has no reading yet, so it is planned at :amount, the average of the last three readings before it.',
              { month: formatMonth(paid), amount: formatMoney(amount) },
          )
        : t(
              ':month has no reading yet and there is nothing to estimate it from, so it is planned at nothing.',
              { month: formatMonth(paid) },
          );
});
</script>

<template>
    <section class="space-y-4 rounded-xl border p-4" :data-utility="item.name">
        <header class="space-y-1">
            <div class="flex flex-wrap items-center gap-2">
                <h2 class="text-base font-medium break-words">
                    {{ item.name }}
                </h2>
                <Badge variant="outline">
                    {{
                        item.utility_kind === 'electricity'
                            ? t('Electricity')
                            : t('Metered, :unit', {
                                  unit: item.utility_unit ?? '',
                              })
                    }}
                </Badge>
            </div>
            <p
                v-if="estimateText"
                class="text-sm break-words text-muted-foreground"
                data-testid="utility-estimate"
            >
                {{ estimateText }}
            </p>
        </header>

        <ReadingForm
            v-model:month="month"
            :item="item"
            :readings="readings"
            :closed-months="closedMonths"
            :current-month="currentMonth"
        />

        <p v-if="readings.length === 0" class="text-sm text-muted-foreground">
            {{ t('No readings yet.') }}
        </p>
        <ReadingsTable
            v-else
            :item="item"
            :readings="readings"
            :closed-months="closedMonths"
            @edit="show"
        />
    </section>
</template>
