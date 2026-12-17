<script setup lang="ts">
import { useHttp, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import ApiActionAlert from '@/components/ApiActionAlert.vue';
import LineChart from '@/components/charts/LineChart.vue';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Label } from '@/components/ui/label';
import { useApiAction } from '@/composables/useApiAction';
import { formatMoney, formatMonth } from '@/composables/useFormat';
import { useTranslate } from '@/composables/useTranslate';
import {
    formatMoneyCompact,
    lastOfEachYear,
    scenarioColor,
} from '@/lib/mortgage';
import { compare } from '@/routes/mortgage-projection';
import type { WrappedResource } from '@/typefinder/helpers';
import type {
    MortgageComparisonResource,
    MortgageScenarioResource,
} from '@/typefinder/resources';

/**
 * Compares two to six scenarios: when each is paid off, what it costs in interest, and how that differs from the
 * first one chosen (the baseline when it is among them), with the balance of each over the years. The calculation is
 * the API's, asked for when Compare is pressed; the table and the chart both come from its answer.
 */
const props = defineProps<{
    scenarios: MortgageScenarioResource[];
    currency: string;
}>();

const MIN = 2;
const MAX = 6;

const { t } = useTranslate();
const { message, run } = useApiAction();
const page = usePage();
const form = useHttp({});

const selected = ref<number[]>(
    props.scenarios.slice(0, 2).map((scenario) => scenario.id),
);
const result = ref<MortgageComparisonResource | null>(null);

const canCompare = computed(
    () => selected.value.length >= MIN && selected.value.length <= MAX,
);

function toggle(id: number, on: boolean | 'indeterminate'): void {
    selected.value =
        on === true
            ? [...selected.value, id]
            : selected.value.filter((other) => other !== id);
}

/** The ids in the order of the list, so the baseline is the one the others are compared against when chosen. */
const ordered = (): number[] =>
    props.scenarios
        .map((scenario) => scenario.id)
        .filter((id) => selected.value.includes(id));

function submit(): void {
    if (!canCompare.value) {
        return;
    }

    const ids = ordered();

    void run(async () => {
        const body = (await form.submit(
            compare({ query: { scenarios: ids } }),
        )) as WrappedResource<MortgageComparisonResource> | undefined;

        if (body !== undefined) {
            result.value = body.data;
        }

        return body;
    });
}

const signed = (money: { minor: number; currency: string }): string =>
    money.minor > 0 ? `+${formatMoney(money)}` : formatMoney(money);

const sooner = (months: number): string =>
    months === 1
        ? t('1 month sooner')
        : t(':count months sooner', { count: months });

const later = (months: number): string =>
    months === 1
        ? t('1 month later')
        : t(':count months later', { count: months });

function timeDifference(months: number | null, first: boolean): string {
    if (first) {
        return t('Reference');
    }

    if (months === null) {
        return '–';
    }

    return months === 0
        ? t('The same month')
        : months > 0
          ? later(months)
          : sooner(-months);
}

const series = computed(() =>
    (result.value?.scenarios ?? []).map((entry, index) => ({
        name: entry.scenario.name,
        color: scenarioColor(index),
        points: lastOfEachYear(entry.months).map((month) => ({
            x: month.month.slice(0, 4),
            y: month.balance.minor,
        })),
    })),
);

const locale = computed(() => String(page.props.locale));
const writeAxis = (minor: number): string =>
    formatMoneyCompact({ minor, currency: props.currency }, locale.value);
const writeExact = (minor: number): string =>
    formatMoney({ minor, currency: props.currency });
</script>

<template>
    <section class="space-y-4" data-testid="scenario-compare">
        <h3 class="text-sm font-medium">{{ t('Compare scenarios') }}</h3>

        <p v-if="scenarios.length < MIN" class="text-sm text-muted-foreground">
            {{ t('Add a scenario to compare it with the baseline.') }}
        </p>

        <template v-else>
            <fieldset class="space-y-2">
                <legend class="text-sm text-muted-foreground">
                    {{
                        t(
                            'Choose two to six scenarios. The first of them is the one the others are compared against.',
                        )
                    }}
                </legend>
                <div class="grid gap-2 sm:grid-cols-2 lg:grid-cols-3">
                    <div
                        v-for="scenario in scenarios"
                        :key="scenario.id"
                        class="flex items-center gap-2"
                    >
                        <Checkbox
                            :id="`compare-${scenario.id}`"
                            :model-value="selected.includes(scenario.id)"
                            :disabled="
                                !selected.includes(scenario.id) &&
                                selected.length >= MAX
                            "
                            @update:model-value="
                                (on) => toggle(scenario.id, on)
                            "
                        />
                        <Label
                            :for="`compare-${scenario.id}`"
                            class="break-words"
                        >
                            {{ scenario.name }}
                        </Label>
                    </div>
                </div>
            </fieldset>

            <ApiActionAlert :message="message" />

            <Button
                type="button"
                size="sm"
                :disabled="!canCompare || form.processing"
                data-testid="compare"
                @click="submit"
            >
                {{ t('Compare') }}
            </Button>
        </template>

        <template v-if="result">
            <div
                class="overflow-x-auto rounded-lg border"
                tabindex="0"
                :aria-label="t('Compare scenarios')"
                data-testid="compare-table"
            >
                <table class="w-full min-w-[36rem] text-sm">
                    <thead class="text-left">
                        <tr>
                            <th class="px-3 py-2 font-medium">
                                {{ t('Scenario') }}
                            </th>
                            <th class="px-3 py-2 font-medium">
                                {{ t('Paid off') }}
                            </th>
                            <th class="px-3 py-2 text-right font-medium">
                                {{ t('Total interest') }}
                            </th>
                            <th class="px-3 py-2 text-right font-medium">
                                {{ t('Interest compared with the first') }}
                            </th>
                            <th class="px-3 py-2 font-medium">
                                {{ t('Time compared with the first') }}
                            </th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr
                            v-for="(entry, index) in result.scenarios"
                            :key="entry.scenario.id ?? index"
                            class="border-t"
                            :data-compared="entry.scenario.name"
                        >
                            <th
                                scope="row"
                                class="px-3 py-2 text-left font-medium break-words"
                            >
                                {{ entry.scenario.name }}
                            </th>
                            <td class="px-3 py-2 whitespace-nowrap">
                                {{
                                    entry.payoff_month
                                        ? formatMonth(entry.payoff_month)
                                        : t('Not within the projection')
                                }}
                            </td>
                            <td
                                class="px-3 py-2 text-right whitespace-nowrap tabular-nums"
                            >
                                {{ formatMoney(entry.total_interest) }}
                            </td>
                            <td
                                class="px-3 py-2 text-right whitespace-nowrap tabular-nums"
                                data-testid="interest-difference"
                            >
                                {{
                                    index === 0
                                        ? t('Reference')
                                        : signed(entry.interest_difference)
                                }}
                            </td>
                            <td
                                class="px-3 py-2 whitespace-nowrap"
                                data-testid="time-difference"
                            >
                                {{
                                    timeDifference(
                                        entry.payoff_difference_months,
                                        index === 0,
                                    )
                                }}
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <Alert v-if="result.next_from">
                <AlertDescription>
                    {{
                        t(
                            'The chart shows the first years of the projection. The payoff month and the interest cover all of it.',
                        )
                    }}
                </AlertDescription>
            </Alert>

            <LineChart
                :series="series"
                :label="
                    t(
                        'The balance of each compared scenario at the end of each year',
                    )
                "
                :x-heading="t('Year')"
                :format-value="writeExact"
                :format-axis="writeAxis"
            />
        </template>
    </section>
</template>
