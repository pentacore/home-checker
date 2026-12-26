<script setup lang="ts">
import { computed } from 'vue';
import InputError from '@/components/InputError.vue';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { useTranslate } from '@/composables/useTranslate';
import type { CategoryResource } from '@/typefinder/resources';

/**
 * One of the household's categories, or none. One that is removed is only offered to what has it already. The slot takes the
 * place of the text of the label.
 */
const props = defineProps<{
    id: string;
    categories: CategoryResource[];
    /** The category it has now. */
    current?: number | null;
    /** What the field is called; "Category" when left out. */
    label?: string;
    error?: string;
}>();

const model = defineModel<number | null>({ required: true });

const { t } = useTranslate();

/** What stands for no category: a choice cannot be empty. */
const NONE = 'none';

const offered = computed(() =>
    props.categories.filter(
        ({ id, removed }) => !removed || id === props.current,
    ),
);

const value = computed({
    get: () => (model.value === null ? NONE : String(model.value)),
    set: (chosen) => {
        model.value = chosen === NONE ? null : Number(chosen);
    },
});
</script>

<template>
    <div class="grid min-w-0 grid-cols-1 gap-2">
        <Label :for="id" class="min-w-0">
            <slot name="label">{{ label ?? t('Category') }}</slot>
        </Label>
        <Select v-model="value">
            <SelectTrigger
                :id="id"
                class="w-full *:data-[slot=select-value]:min-w-0 *:data-[slot=select-value]:overflow-hidden"
                :aria-invalid="error ? 'true' : undefined"
                :aria-describedby="error ? `${id}-error` : undefined"
            >
                <SelectValue />
            </SelectTrigger>
            <SelectContent>
                <SelectItem :value="NONE">
                    {{ t('Without a category') }}
                </SelectItem>
                <SelectItem
                    v-for="category in offered"
                    :key="category.id"
                    :value="String(category.id)"
                >
                    {{ category.name }}
                </SelectItem>
            </SelectContent>
        </Select>
        <InputError :id="`${id}-error`" :message="error" />
    </div>
</template>
