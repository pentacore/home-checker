<script setup lang="ts">
import { ArrowDown, ArrowUp } from '@lucide/vue';
import { computed } from 'vue';
import { Button } from '@/components/ui/button';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { useTranslate } from '@/composables/useTranslate';
import { firstDirection } from '@/lib/sorting';
import type { SortKey, Sorting } from '@/lib/sorting';

/** What a list is sorted by, and which way round. */
defineProps<{ choices: { value: SortKey; label: string }[] }>();

const model = defineModel<Sorting>({ required: true });

const { t } = useTranslate();

const key = computed({
    get: () => model.value.key,
    set: (chosen: SortKey) => {
        model.value = { key: chosen, direction: firstDirection(chosen) };
    },
});

const ascending = computed(() => model.value.direction === 'asc');

function turnRound(): void {
    model.value = {
        key: model.value.key,
        direction: ascending.value ? 'desc' : 'asc',
    };
}
</script>

<template>
    <div class="flex items-center justify-end gap-2" data-testid="sorting">
        <Select v-model="key">
            <SelectTrigger
                size="sm"
                :aria-label="t('Sort by')"
                data-testid="sort-by"
            >
                <SelectValue />
            </SelectTrigger>
            <SelectContent>
                <SelectItem
                    v-for="choice in choices"
                    :key="choice.value"
                    :value="choice.value"
                >
                    {{ choice.label }}
                </SelectItem>
            </SelectContent>
        </Select>
        <Button
            variant="outline"
            size="icon-sm"
            :aria-label="
                ascending
                    ? t('Ascending. Switch to descending')
                    : t('Descending. Switch to ascending')
            "
            data-testid="sort-direction"
            @click="turnRound"
        >
            <ArrowUp v-if="ascending" />
            <ArrowDown v-else />
        </Button>
    </div>
</template>
