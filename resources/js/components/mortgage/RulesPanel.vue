<script setup lang="ts">
import { Plus, Trash2 } from '@lucide/vue';
import { computed, ref } from 'vue';
import DeleteDialog from '@/components/costs/DeleteDialog.vue';
import GenerationDialog from '@/components/mortgage/GenerationDialog.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { formatDate, formatDecimal } from '@/composables/useFormat';
import { useTranslate } from '@/composables/useTranslate';
import { generationsOf } from '@/lib/mortgage';
import { destroy } from '@/routes/amortisation-rules';
import type { AmortisationRuleResource } from '@/typefinder/resources';

/**
 * The amortisation rules as the household's own data: bands of loan to value, each from a day on. A generation is
 * every band of a day, and the one in force is the latest that has started. Rules are added and deleted, never
 * edited, so an old rule is never silently rewritten; a change in the law is a new generation from its day.
 */
const props = defineProps<{
    rules: AmortisationRuleResource[];
    today: string;
}>();

const { t } = useTranslate();

const generations = computed(() => generationsOf(props.rules, props.today));

const adding = ref(false);
const deleting = ref<AmortisationRuleResource | null>(null);
const deleteOpen = ref(false);

function askDelete(rule: AmortisationRuleResource): void {
    deleting.value = rule;
    deleteOpen.value = true;
}
</script>

<template>
    <section class="space-y-4 rounded-xl border p-4" data-testid="rules-panel">
        <header class="flex flex-wrap items-start justify-between gap-3">
            <div class="min-w-0 space-y-1">
                <h2 class="text-base font-medium">
                    {{ t('Amortisation rules') }}
                </h2>
                <p class="max-w-prose text-sm text-muted-foreground">
                    {{
                        t(
                            'The bands of loan to value and how much of the highest credit is amortised each year in each. A rule is never edited: a change is a new set of bands from a later day, and a wrong row is deleted. Both are kept in the history.',
                        )
                    }}
                </p>
            </div>
            <Button
                type="button"
                size="sm"
                variant="outline"
                data-testid="add-generation"
                @click="adding = true"
            >
                <Plus />
                {{ t('Add new rules') }}
            </Button>
        </header>

        <p
            v-if="generations.length === 0"
            class="text-sm text-muted-foreground"
            data-testid="no-rules"
        >
            {{
                t(
                    'There are no rules yet. Add the bands the requirement is worked out from.',
                )
            }}
        </p>

        <div class="space-y-3">
            <article
                v-for="generation in generations"
                :key="generation.validFrom"
                class="min-w-0 space-y-2 rounded-lg border p-3"
                :data-generation="generation.validFrom"
            >
                <header class="flex flex-wrap items-center gap-2 text-sm">
                    <h3 class="font-medium">
                        {{
                            t('From :date', {
                                date: formatDate(generation.validFrom),
                            })
                        }}
                    </h3>
                    <span class="break-words text-muted-foreground">{{
                        generation.source
                    }}</span>
                    <Badge
                        v-if="generation.state === 'in_force'"
                        variant="outline"
                        >{{ t('In force') }}</Badge
                    >
                    <Badge
                        v-else-if="generation.state === 'upcoming'"
                        variant="outline"
                        >{{ t('Starts later') }}</Badge
                    >
                    <Badge v-else variant="outline">{{ t('Replaced') }}</Badge>
                    <Badge
                        v-if="!generation.complete"
                        variant="outline"
                        class="border-amber-500 text-amber-700 dark:text-amber-400"
                        data-testid="incomplete-generation"
                    >
                        {{ t('Incomplete: no band from 0 %') }}
                    </Badge>
                </header>

                <ul class="divide-y rounded-lg border text-sm">
                    <li
                        v-for="band in generation.bands"
                        :key="band.id"
                        class="flex items-center justify-between gap-2 px-3 py-1.5"
                        :data-band="band.ltv_over_percent"
                    >
                        <span class="min-w-0 break-words">
                            <template
                                v-if="Number(band.ltv_over_percent) === 0"
                            >
                                {{
                                    t('From 0 %: :percent % a year', {
                                        percent: formatDecimal(
                                            band.required_percent,
                                        ),
                                    })
                                }}
                            </template>
                            <template v-else>
                                {{
                                    t('Above :edge %: :percent % a year', {
                                        edge: formatDecimal(
                                            band.ltv_over_percent,
                                        ),
                                        percent: formatDecimal(
                                            band.required_percent,
                                        ),
                                    })
                                }}
                            </template>
                        </span>
                        <Button
                            type="button"
                            size="icon-sm"
                            variant="ghost"
                            :aria-label="
                                t('Delete the band above :edge %', {
                                    edge: formatDecimal(band.ltv_over_percent),
                                })
                            "
                            @click="askDelete(band)"
                        >
                            <Trash2 />
                        </Button>
                    </li>
                </ul>
            </article>
        </div>

        <GenerationDialog
            v-model:open="adding"
            :generations="generations"
            :today="today"
        />
        <DeleteDialog
            v-model:open="deleteOpen"
            :title="t('Delete this band?')"
            :description="
                t(
                    'Only delete a row entered by mistake. The rules in force are worked out from the rows that are left, so deleting one band can leave the rules incomplete, and the amortisation requirement then flags it. The deletion is kept in the history.',
                )
            "
            :target="deleting ? destroy({ rule: deleting }) : null"
        />
    </section>
</template>
