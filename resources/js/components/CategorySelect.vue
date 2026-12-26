<script setup lang="ts">
import { usePage } from '@inertiajs/vue3';
import { computed, nextTick, ref } from 'vue';
import NewCategoryField from '@/components/categories/NewCategoryField.vue';
import InputError from '@/components/InputError.vue';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectSeparator,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { useTranslate } from '@/composables/useTranslate';
import type { CategoryResource } from '@/typefinder/resources';

/**
 * One of the household's categories, or none. One that is removed is only offered to what has it already. Those who may
 * change the list can add one here, which is then the chosen one. The slot takes the place of the text of the label.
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
const page = usePage();

/** What stands for no category: a choice cannot be empty. */
const NONE = 'none';
/** What stands for one that is not there yet. */
const NEW = 'new';

const mayAdd = computed(() => page.props.auth.user.role === 'manager');
const isAdding = ref(false);
const newField = ref<InstanceType<typeof NewCategoryField> | null>(null);

const offered = computed(() =>
    props.categories.filter(
        ({ id, removed }) => !removed || id === props.current,
    ),
);

const value = computed({
    get: () => (model.value === null ? NONE : String(model.value)),
    set: (chosen) => {
        if (chosen === NEW) {
            isAdding.value = true;

            return;
        }

        model.value = chosen === NONE ? null : Number(chosen);
    },
});

/** The list gives the focus back to the field it was opened from, but the name is what comes next. */
function goToName(event: Event): void {
    if (isAdding.value) {
        event.preventDefault();
        void nextTick(() => newField.value?.focus());
    }
}

/** Back to the choice, unless the person has gone on to something else meanwhile. */
async function stopAdding(): Promise<void> {
    const hadFocus = newField.value?.hasFocus() ?? false;

    isAdding.value = false;
    await nextTick();

    if (hadFocus) {
        document.getElementById(props.id)?.focus();
    }
}

function chooseNew(category: number): void {
    model.value = category;
    void stopAdding();
}
</script>

<template>
    <div class="grid min-w-0 grid-cols-1 gap-2">
        <Label :for="id" class="min-w-0">
            <slot name="label">{{ label ?? t('Category') }}</slot>
        </Label>
        <div class="grid min-w-0 grid-cols-1 gap-3">
            <Select v-model="value" :disabled="isAdding">
                <SelectTrigger
                    :id="id"
                    class="w-full *:data-[slot=select-value]:min-w-0 *:data-[slot=select-value]:overflow-hidden"
                    :aria-invalid="error ? 'true' : undefined"
                    :aria-describedby="error ? `${id}-error` : undefined"
                >
                    <SelectValue />
                </SelectTrigger>
                <SelectContent @close-auto-focus="goToName">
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
                    <template v-if="mayAdd">
                        <SelectSeparator />
                        <SelectItem :value="NEW">
                            {{ t('New category…') }}
                        </SelectItem>
                    </template>
                </SelectContent>
            </Select>
            <NewCategoryField
                v-if="isAdding"
                :id="`${id}-new`"
                ref="newField"
                :categories="categories"
                @chosen="chooseNew"
                @cancel="stopAdding"
            />
        </div>
        <InputError :id="`${id}-error`" :message="error" />
    </div>
</template>
