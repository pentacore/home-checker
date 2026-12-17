<script setup lang="ts">
import { Pencil, Plus, Trash2 } from '@lucide/vue';
import { ref } from 'vue';
import DeleteDialog from '@/components/costs/DeleteDialog.vue';
import PropertyDialog from '@/components/mortgage/PropertyDialog.vue';
import ValuationDialog from '@/components/mortgage/ValuationDialog.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { formatDate, formatMoney } from '@/composables/useFormat';
import { useTranslate } from '@/composables/useTranslate';
import { destroy } from '@/routes/property-valuations';
import type {
    PropertyResource,
    PropertyValuationResource,
} from '@/typefinder/resources';

/**
 * The home and what it has been worth. Only a purchase and a revaluation count for the amortisation requirement; an
 * estimate is shown as not counting. Adding and deleting are calls to the API.
 */
defineProps<{
    property: PropertyResource | null;
    valuations: PropertyValuationResource[];
    currency: string;
    today: string;
}>();

const { t } = useTranslate();

const renaming = ref(false);
const adding = ref(false);
const deleting = ref<PropertyValuationResource | null>(null);
const deleteOpen = ref(false);

function askDelete(valuation: PropertyValuationResource): void {
    deleting.value = valuation;
    deleteOpen.value = true;
}

const kindLabel = (kind: PropertyValuationResource['kind']): string =>
    kind === 'purchase'
        ? t('Purchase')
        : kind === 'revaluation'
          ? t('Revaluation')
          : t('Estimate');
</script>

<template>
    <section
        class="space-y-4 rounded-xl border p-4"
        data-testid="valuations-panel"
    >
        <header class="flex flex-wrap items-start justify-between gap-3">
            <div class="min-w-0 space-y-1">
                <h2 class="text-base font-medium">
                    {{ t('Home and valuations') }}
                </h2>
                <p
                    v-if="property"
                    class="flex items-center gap-1 text-sm break-words"
                >
                    <span data-testid="property-name">{{ property.name }}</span>
                    <Button
                        type="button"
                        size="icon-sm"
                        variant="ghost"
                        :aria-label="t('Rename the home')"
                        @click="renaming = true"
                    >
                        <Pencil />
                    </Button>
                </p>
            </div>
            <Button
                v-if="property"
                type="button"
                variant="outline"
                size="sm"
                data-testid="add-valuation"
                @click="adding = true"
            >
                <Plus />
                {{ t('Add a valuation') }}
            </Button>
        </header>

        <div v-if="!property" class="space-y-3">
            <p class="max-w-prose text-sm text-muted-foreground">
                {{
                    t(
                        'Add your home to record what it is worth. The amortisation requirement is measured against its latest purchase price or revaluation.',
                    )
                }}
            </p>
            <Button
                type="button"
                variant="outline"
                size="sm"
                data-testid="add-property"
                @click="renaming = true"
            >
                {{ t('Add your home') }}
            </Button>
        </div>

        <template v-else>
            <p
                v-if="valuations.length === 0"
                class="text-sm text-muted-foreground"
                data-testid="no-valuations"
            >
                {{
                    t(
                        'No valuations yet. Add the price you paid or a bank valuation.',
                    )
                }}
            </p>

            <div
                v-else
                class="overflow-x-auto rounded-lg border"
                tabindex="0"
                :aria-label="t('Home and valuations')"
                data-testid="valuations-table"
            >
                <table class="w-full min-w-[34rem] text-sm">
                    <thead class="text-left">
                        <tr>
                            <th class="px-3 py-2 font-medium">
                                {{ t('Valued on') }}
                            </th>
                            <th class="px-3 py-2 text-right font-medium">
                                {{ t('Value') }}
                            </th>
                            <th class="px-3 py-2 font-medium">
                                {{ t('Kind') }}
                            </th>
                            <th class="px-3 py-2">
                                <span class="sr-only">{{ t('Actions') }}</span>
                            </th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr
                            v-for="valuation in valuations"
                            :key="valuation.id"
                            class="border-t align-top"
                            :data-valuation="valuation.kind"
                        >
                            <td class="px-3 py-2 whitespace-nowrap">
                                {{ formatDate(valuation.valued_on) }}
                            </td>
                            <td
                                class="px-3 py-2 text-right whitespace-nowrap tabular-nums"
                            >
                                {{ formatMoney(valuation.amount) }}
                            </td>
                            <td class="px-3 py-2">
                                <div class="flex flex-wrap items-center gap-2">
                                    <Badge variant="outline">{{
                                        kindLabel(valuation.kind)
                                    }}</Badge>
                                    <span
                                        v-if="
                                            !valuation.counts_for_amortisation
                                        "
                                        class="text-xs text-muted-foreground"
                                        data-testid="does-not-count"
                                    >
                                        {{
                                            t(
                                                'Does not count for the requirement',
                                            )
                                        }}
                                    </span>
                                </div>
                                <p
                                    v-if="valuation.note"
                                    class="mt-1 text-xs break-words text-muted-foreground"
                                >
                                    {{ valuation.note }}
                                </p>
                            </td>
                            <td class="px-3 py-1.5 text-right">
                                <Button
                                    type="button"
                                    size="icon"
                                    variant="ghost"
                                    :aria-label="
                                        t('Delete the valuation of :date', {
                                            date: formatDate(
                                                valuation.valued_on,
                                            ),
                                        })
                                    "
                                    @click="askDelete(valuation)"
                                >
                                    <Trash2 />
                                </Button>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </template>

        <PropertyDialog
            v-model:open="renaming"
            :name="property?.name ?? null"
        />
        <ValuationDialog
            v-model:open="adding"
            :currency="currency"
            :today="today"
        />
        <DeleteDialog
            v-model:open="deleteOpen"
            :title="t('Delete this valuation?')"
            :description="
                t(
                    'The valuation is removed from the home. It stays in the history of changes, and the amortisation requirement is worked out again from what is left.',
                )
            "
            :target="deleting ? destroy({ valuation: deleting }) : null"
        />
    </section>
</template>
