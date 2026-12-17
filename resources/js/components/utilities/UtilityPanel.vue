<script setup lang="ts">
import { ref } from 'vue';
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
 * readings so far.
 */
const props = defineProps<{
    item: CostItemResource;
    readings: UtilityReadingResource[];
    estimate: { month: string; amount: MoneyResource | null } | null;
    closedMonths: string[];
    currentMonth: string;
}>();

const { t } = useTranslate();

const month = ref(props.currentMonth);

function show(reading: UtilityReadingResource): void {
    month.value = monthOf(reading.month);
}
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
                v-if="estimate"
                class="text-sm break-words text-muted-foreground"
                data-testid="utility-estimate"
            >
                <template v-if="estimate.amount">
                    {{
                        t(
                            ':month has no reading yet, so it is planned at :amount, the average of the last three readings before it.',
                            {
                                month: formatMonth(estimate.month),
                                amount: formatMoney(estimate.amount),
                            },
                        )
                    }}
                </template>
                <template v-else>
                    {{
                        t(
                            ':month has no reading yet and there is nothing to estimate it from, so it is planned at nothing.',
                            { month: formatMonth(estimate.month) },
                        )
                    }}
                </template>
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
