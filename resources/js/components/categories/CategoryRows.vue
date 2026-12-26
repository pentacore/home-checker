<script setup lang="ts">
import { Check, CircleAlert, LoaderCircle } from '@lucide/vue';
import { computed, nextTick, ref } from 'vue';
import CategorySelect from '@/components/CategorySelect.vue';
import { Button } from '@/components/ui/button';
import type { useCategoryChoices } from '@/composables/useCategoryChoices';
import { useTranslate } from '@/composables/useTranslate';
import type { ChoiceRow } from '@/lib/categorise';
import type { CategoryResource } from '@/typefinder/resources';

/**
 * Things of one sort, each with a choice of category that is saved as it is made. Under each it says in words what became of
 * it. A long list shows its first ones, where those without a category are.
 */
const props = defineProps<{
    title: string;
    rows: ChoiceRow[];
    categories: CategoryResource[];
    choices: ReturnType<typeof useCategoryChoices>;
}>();

const { t } = useTranslate();

const SHOWN = 20;
const showsAll = ref(false);

const ICONS = { saving: LoaderCircle, saved: Check, failed: CircleAlert };

const shownRows = computed(() =>
    (showsAll.value ? props.rows : props.rows.slice(0, SHOWN)).map((row) => ({
        ...row,
        id: `category-${row.key.replace(':', '-')}`,
        state: props.choices.stateOf(row.key),
    })),
);

/** The button is gone once it is used, so the focus goes on to the first of the rows that came. */
function showAll(): void {
    showsAll.value = true;
    void nextTick(() =>
        document.getElementById(shownRows.value[SHOWN]?.id ?? '')?.focus(),
    );
}

const left = computed(
    () =>
        props.rows.filter((row) => props.choices.savedOf(row) === null).length,
);
</script>

<template>
    <section v-if="rows.length > 0" class="space-y-1">
        <div class="flex flex-wrap items-baseline justify-between gap-x-3">
            <h3 class="text-sm font-medium">{{ title }}</h3>
            <p class="text-sm text-muted-foreground" data-testid="left">
                {{
                    left === 0
                        ? t('All have a category')
                        : t(':count without a category', { count: left })
                }}
            </p>
        </div>
        <ul class="divide-y">
            <li
                v-for="row in shownRows"
                :key="row.key"
                class="space-y-1.5 py-3"
                :data-row="row.name"
            >
                <CategorySelect
                    :id="row.id"
                    class="sm:grid-cols-[minmax(0,1fr)_16rem] sm:items-center sm:gap-4"
                    :model-value="choices.shown(row)"
                    :categories="categories"
                    :current="choices.savedOf(row)"
                    @update:model-value="choices.choose(row, $event)"
                >
                    <template #label>
                        <span class="block min-w-0 leading-snug break-words">
                            {{ row.name }}
                            <span
                                v-if="row.detail"
                                class="block font-normal text-muted-foreground"
                                >{{ row.detail }}</span
                            >
                        </span>
                    </template>
                </CategorySelect>
                <p
                    v-if="row.state"
                    class="flex items-start gap-1.5 text-sm sm:ml-auto sm:w-64"
                    :class="
                        row.state.status === 'failed'
                            ? 'text-destructive'
                            : 'text-muted-foreground'
                    "
                    :data-status="row.state.status"
                >
                    <component
                        :is="ICONS[row.state.status]"
                        class="mt-0.5 size-4 shrink-0"
                        :class="{
                            'motion-safe:animate-spin':
                                row.state.status === 'saving',
                        }"
                        aria-hidden="true"
                    />
                    <span class="min-w-0 break-words">{{
                        row.state.text
                    }}</span>
                </p>
            </li>
        </ul>
        <Button
            v-if="rows.length > shownRows.length"
            variant="outline"
            size="sm"
            data-testid="show-all"
            @click="showAll"
        >
            {{ t('Show all :count', { count: rows.length }) }}
        </Button>
    </section>
</template>
