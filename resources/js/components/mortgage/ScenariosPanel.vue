<script setup lang="ts">
import { Pencil, Plus, Trash2 } from '@lucide/vue';
import { ref } from 'vue';
import DeleteDialog from '@/components/costs/DeleteDialog.vue';
import ScenarioCompare from '@/components/mortgage/ScenarioCompare.vue';
import ScenarioEditor from '@/components/mortgage/ScenarioEditor.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    formatDecimal,
    formatMoney,
    formatMonth,
} from '@/composables/useFormat';
import { useTranslate } from '@/composables/useTranslate';
import { destroy } from '@/routes/mortgage-scenarios';
import type {
    MortgagePartResource,
    MortgageScenarioResource,
} from '@/typefinder/resources';

/**
 * The scenarios of the mortgage: the baseline, which the forecast follows, and named what-ifs next to it. Each can be
 * edited (its what-ifs are rows by type); all but the baseline can be deleted. Two to six can be compared.
 */
const props = defineProps<{
    scenarios: MortgageScenarioResource[];
    /** A fingerprint of what a comparison is worked out from; the comparison starts over when it changes. */
    figures: string;
    parts: MortgagePartResource[];
    currency: string;
    currentMonth: string;
}>();

const { t } = useTranslate();

const editing = ref<MortgageScenarioResource | null>(null);
const editorOpen = ref(false);
const deleting = ref<MortgageScenarioResource | null>(null);
const deleteOpen = ref(false);

function create(): void {
    editing.value = null;
    editorOpen.value = true;
}

function edit(scenario: MortgageScenarioResource): void {
    editing.value = scenario;
    editorOpen.value = true;
}

function askDelete(scenario: MortgageScenarioResource): void {
    deleting.value = scenario;
    deleteOpen.value = true;
}

type Entry = Record<string, number | string | null>;

const partName = (entry: Entry): string => {
    const id = entry.part_id;

    return id === null || id === undefined
        ? t('all of the parts')
        : (props.parts.find((part) => part.id === Number(id))?.name ??
              t('a part that is gone'));
};

const money = (minor: unknown): string =>
    formatMoney({ minor: Number(minor), currency: props.currency });

/** A percent string written in the language of the page with its sign, a plus too when asked; never worked on. */
function signedPercent(value: string, plus: boolean): string {
    const negative = value.startsWith('-');
    const digits = formatDecimal(negative ? value.slice(1) : value);

    return negative ? `-${digits}` : plus ? `+${digits}` : digits;
}

/** One what-if as a sentence. The percents are shown as the API holds them, never worked on. */
function describe(entry: Entry): string {
    switch (entry.type) {
        case 'rate_change':
            return entry.rate === null
                ? t('Rate changes by :delta % points from :month, :part', {
                      delta: signedPercent(String(entry.delta), true),
                      month: formatMonth(String(entry.from_month)),
                      part: partName(entry),
                  })
                : t('Rate is :rate % from :month, :part', {
                      rate: formatDecimal(String(entry.rate)),
                      month: formatMonth(String(entry.from_month)),
                      part: partName(entry),
                  });
        case 'amortisation_change':
            return t('Amortisation is :amount a month from :month, :part', {
                amount: money(entry.monthly_amortisation_minor),
                month: formatMonth(String(entry.from_month)),
                part: partName(entry),
            });
        case 'lump_sum':
            return t('Lump sum of :amount in :month, :part', {
                amount: money(entry.amount_minor),
                month: formatMonth(String(entry.month)),
                part: partName(entry),
            });
        default:
            return entry.amount_minor === null
                ? t('The home grows :percent % a year from :month', {
                      percent: signedPercent(
                          String(entry.annual_growth_percent),
                          false,
                      ),
                      month: formatMonth(String(entry.from_month)),
                  })
                : t('The home is worth :amount from :month', {
                      amount: money(entry.amount_minor),
                      month: formatMonth(String(entry.from_month)),
                  });
    }
}
</script>

<template>
    <section
        class="space-y-4 rounded-xl border p-4"
        data-testid="scenarios-panel"
    >
        <header class="flex flex-wrap items-start justify-between gap-3">
            <div class="min-w-0 space-y-1">
                <h2 class="text-base font-medium">{{ t('Scenarios') }}</h2>
                <p class="max-w-prose text-sm text-muted-foreground">
                    {{
                        t(
                            'The baseline is the mortgage as it is and drives the forecast. A scenario is a what-if next to it: nothing about the future is stored, and a scenario never changes a month.',
                        )
                    }}
                </p>
            </div>
            <Button
                type="button"
                size="sm"
                data-testid="new-scenario"
                @click="create"
            >
                <Plus />
                {{ t('New scenario') }}
            </Button>
        </header>

        <ul class="space-y-3">
            <li
                v-for="scenario in scenarios"
                :key="scenario.id"
                class="min-w-0 space-y-2 rounded-lg border p-3"
                :data-scenario="scenario.name"
            >
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <div class="flex min-w-0 flex-wrap items-center gap-2">
                        <h3 class="font-medium break-words">
                            {{ scenario.name }}
                        </h3>
                        <Badge
                            v-if="scenario.is_baseline"
                            data-testid="baseline-badge"
                            >{{ t('Baseline') }}</Badge
                        >
                    </div>
                    <div class="flex gap-1">
                        <Button
                            type="button"
                            size="icon-sm"
                            variant="ghost"
                            :aria-label="
                                t('Edit :name', { name: scenario.name })
                            "
                            @click="edit(scenario)"
                        >
                            <Pencil />
                        </Button>
                        <Button
                            v-if="!scenario.is_baseline"
                            type="button"
                            size="icon-sm"
                            variant="ghost"
                            :aria-label="
                                t('Delete :name', { name: scenario.name })
                            "
                            @click="askDelete(scenario)"
                        >
                            <Trash2 />
                        </Button>
                    </div>
                </div>
                <p
                    v-if="scenario.note"
                    class="text-sm break-words text-muted-foreground"
                >
                    {{ scenario.note }}
                </p>
                <p
                    v-if="scenario.assumptions.length === 0"
                    class="text-sm text-muted-foreground"
                >
                    {{ t('No what-ifs.') }}
                </p>
                <ul
                    v-else
                    class="list-inside list-disc space-y-0.5 text-sm break-words"
                >
                    <li
                        v-for="(entry, index) in scenario.assumptions"
                        :key="index"
                    >
                        {{ describe(entry) }}
                    </li>
                </ul>
            </li>
        </ul>

        <ScenarioCompare
            :key="figures"
            :scenarios="scenarios"
            :currency="currency"
        />

        <ScenarioEditor
            v-model:open="editorOpen"
            :scenario="editing"
            :parts="parts"
            :currency="currency"
            :current-month="currentMonth"
        />
        <DeleteDialog
            v-model:open="deleteOpen"
            :title="deleting ? t('Delete :name?', { name: deleting.name }) : ''"
            :description="
                t(
                    'The scenario and its what-ifs are removed. The loan parts and the baseline are not affected. The deletion is kept in the history.',
                )
            "
            :target="deleting ? destroy({ scenario: deleting }) : null"
        />
    </section>
</template>
