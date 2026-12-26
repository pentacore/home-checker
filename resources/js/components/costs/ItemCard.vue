<script setup lang="ts">
import { Link, router, useHttp } from '@inertiajs/vue3';
import { ChevronDown, Trash2 } from '@lucide/vue';
import { computed, ref } from 'vue';
import ApiActionAlert from '@/components/ApiActionAlert.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Collapsible,
    CollapsibleContent,
    CollapsibleTrigger,
} from '@/components/ui/collapsible';
import { useApiAction } from '@/composables/useApiAction';
import { formatMoney, formatMonth } from '@/composables/useFormat';
import { useTranslate } from '@/composables/useTranslate';
import { hasEnded, monthOf, versionState } from '@/lib/costs';
import type { CostItemRow, CostVersion } from '@/lib/costs';
import { categoryName } from '@/lib/expenses';
import { update } from '@/routes/cost-items';
import { index as utilityPages } from '@/routes/utility-pages';
import type { SplitRule } from '@/typefinder/enums';
import type { CategoryResource } from '@/typefinder/resources';

/**
 * One recurring cost: what it costs now and how it is split, and its versions from the first to the latest, with
 * what a person can do to it. The dialogs for those actions belong to the page, which this asks through its events.
 */
const props = defineProps<{
    item: CostItemRow;
    categories: CategoryResource[];
    currentMonth: string;
}>();

const emit = defineEmits<{
    addVersion: [item: CostItemRow];
    settings: [item: CostItemRow];
    end: [item: CostItemRow];
    deleteItem: [item: CostItemRow];
    deleteVersion: [item: CostItemRow, version: CostVersion];
}>();

const { t } = useTranslate();
const { message, run } = useApiAction();

const timelineOpen = ref(false);
const resumeForm = useHttp({ last_month: null as string | null });

const ended = computed(() => hasEnded(props.item, props.currentMonth));
const hasEnd = computed(() => props.item.last_month !== null);

const splitLabel = (rule: SplitRule): string =>
    rule === 'equal' ? t('Equal shares') : t('By income');

const versionLabel = (state: ReturnType<typeof versionState>): string =>
    ({
        current: t('In force now'),
        upcoming: t('Starts later'),
        past: t('Replaced'),
    })[state];

function resume(): void {
    resumeForm.last_month = null;

    void run(() => resumeForm.submit(update({ item: props.item })), {
        onSuccess: () => router.reload(),
    });
}
</script>

<template>
    <article class="space-y-3 rounded-lg border p-3" :data-item="item.name">
        <div
            class="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between"
        >
            <div class="min-w-0 space-y-1">
                <h3 class="font-medium break-words">{{ item.name }}</h3>
                <div class="flex flex-wrap gap-1">
                    <Badge
                        v-if="item.utility_kind === 'electricity'"
                        variant="outline"
                    >
                        {{ t('Electricity') }}
                    </Badge>
                    <Badge
                        v-if="item.utility_kind === 'metered'"
                        variant="outline"
                    >
                        {{
                            t('Metered, :unit', {
                                unit: item.utility_unit ?? '',
                            })
                        }}
                    </Badge>
                    <Badge v-if="item.paid_month_after" variant="outline">
                        {{ t('Paid the month after it is used') }}
                    </Badge>
                    <Badge v-if="hasEnd" variant="outline">
                        {{
                            ended
                                ? t('Ended after :month', {
                                      month: formatMonth(item.last_month ?? ''),
                                  })
                                : t('Ends after :month', {
                                      month: formatMonth(item.last_month ?? ''),
                                  })
                        }}
                    </Badge>
                </div>
                <p
                    class="text-sm break-words text-muted-foreground"
                    data-testid="item-current"
                >
                    <template v-if="item.current && item.current.amount">
                        {{ formatMoney(item.current.amount) }} ·
                        {{ splitLabel(item.current.split_rule) }}
                    </template>
                    <template v-else-if="item.current">
                        {{ splitLabel(item.current.split_rule) }} ·
                        <Link
                            :href="utilityPages()"
                            class="underline underline-offset-4"
                        >
                            {{ t('The amount follows the readings.') }}
                        </Link>
                    </template>
                    <template v-else-if="ended">
                        {{ t('Makes no line any more.') }}
                    </template>
                    <template v-else>
                        {{ t('Not in force yet.') }}
                    </template>
                </p>
                <p
                    class="text-sm break-words text-muted-foreground"
                    data-testid="item-category"
                >
                    {{
                        item.category_id === null
                            ? t('Without a category')
                            : t('Category: :name', {
                                  name: categoryName(
                                      categories,
                                      item.category_id,
                                  ),
                              })
                    }}
                </p>
            </div>

            <div class="flex flex-wrap gap-2">
                <Button
                    variant="outline"
                    size="sm"
                    data-testid="add-version"
                    @click="emit('addVersion', item)"
                >
                    {{ t('Add a version') }}
                </Button>
                <Button
                    v-if="item.utility_kind !== null"
                    variant="outline"
                    size="sm"
                    :aria-label="t('Settings for :name', { name: item.name })"
                    data-testid="utility-settings"
                    @click="emit('settings', item)"
                >
                    {{ t('Settings') }}
                </Button>
                <Button
                    v-if="hasEnd"
                    variant="outline"
                    size="sm"
                    :disabled="resumeForm.processing"
                    data-testid="resume-item"
                    @click="resume"
                >
                    {{ t('Take the end away') }}
                </Button>
                <Button
                    variant="outline"
                    size="sm"
                    data-testid="end-item"
                    @click="emit('end', item)"
                >
                    {{ hasEnd ? t('Change the end') : t('End') }}
                </Button>
                <Button
                    variant="ghost"
                    size="icon-sm"
                    :aria-label="t('Delete :name', { name: item.name })"
                    data-testid="delete-item"
                    @click="emit('deleteItem', item)"
                >
                    <Trash2 />
                </Button>
            </div>
        </div>

        <ApiActionAlert :message="message" />

        <Collapsible v-model:open="timelineOpen">
            <CollapsibleTrigger as-child>
                <Button
                    variant="ghost"
                    size="sm"
                    class="-ml-2"
                    data-testid="toggle-versions"
                >
                    <ChevronDown
                        class="transition-transform"
                        :class="{ 'rotate-180': timelineOpen }"
                    />
                    {{
                        t('History (:count)', {
                            count: item.versions.length,
                        })
                    }}
                </Button>
            </CollapsibleTrigger>
            <CollapsibleContent class="space-y-2 pt-2">
                <p class="text-sm text-muted-foreground">
                    {{
                        t(
                            'History is kept. A new amount or split from a month on adds a version; the months before it keep what they had.',
                        )
                    }}
                </p>
                <ol class="space-y-1" data-testid="version-timeline">
                    <li
                        v-for="version in item.versions"
                        :key="version.id"
                        class="flex flex-wrap items-center gap-x-3 gap-y-1 rounded-md bg-muted/40 px-3 py-2 text-sm"
                        :data-version="monthOf(version.valid_from)"
                    >
                        <span class="font-medium">
                            {{
                                t('From :month', {
                                    month: formatMonth(version.valid_from),
                                })
                            }}
                        </span>
                        <span class="whitespace-nowrap">
                            {{
                                version.amount
                                    ? formatMoney(version.amount)
                                    : t('From readings')
                            }}
                        </span>
                        <span class="text-muted-foreground">
                            {{ splitLabel(version.split_rule) }}
                        </span>
                        <Badge
                            variant="outline"
                            :class="{
                                'border-green-600/50 text-green-800 dark:text-green-300':
                                    versionState(
                                        version,
                                        item,
                                        currentMonth,
                                    ) === 'current',
                            }"
                        >
                            {{
                                versionLabel(
                                    versionState(version, item, currentMonth),
                                )
                            }}
                        </Badge>
                        <Button
                            variant="ghost"
                            size="icon-sm"
                            class="ml-auto"
                            :aria-label="
                                t('Delete the version from :month', {
                                    month: formatMonth(version.valid_from),
                                })
                            "
                            data-testid="delete-version"
                            @click="emit('deleteVersion', item, version)"
                        >
                            <Trash2 />
                        </Button>
                    </li>
                </ol>
            </CollapsibleContent>
        </Collapsible>
    </article>
</template>
