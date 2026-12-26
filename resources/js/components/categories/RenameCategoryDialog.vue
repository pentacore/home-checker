<script setup lang="ts">
import { useHttp } from '@inertiajs/vue3';
import { ref, watch } from 'vue';
import ApiActionAlert from '@/components/ApiActionAlert.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useApiAction } from '@/composables/useApiAction';
import { useTranslate } from '@/composables/useTranslate';
import { update } from '@/routes/categories';
import type { CategoryResource } from '@/typefinder/resources';

/** Gives a category another name. Whatever has it follows along. */
const props = defineProps<{
    category: CategoryResource | null;
    nameLength: number;
}>();

const open = defineModel<boolean>('open', { required: true });

/** What it was called, and what it is called now. The page reads itself again. */
const emit = defineEmits<{ renamed: [from: string, to: string] }>();

const { t } = useTranslate();
const { message, run, clear } = useApiAction();

const form = useHttp({ name: '' });
const nameError = ref('');

watch(open, (isOpen) => {
    if (isOpen) {
        form.name = props.category?.name ?? '';
        form.clearErrors();
        nameError.value = '';
        clear();
    }
});

function save(): void {
    const { category } = props;

    form.name = form.name.trim();
    nameError.value = form.name === '' ? t('Give the category a name.') : '';

    if (category === null || nameError.value !== '') {
        return;
    }

    if (form.name === category.name) {
        open.value = false;

        return;
    }

    void run(() => form.submit(update({ category: category.id })), {
        fields: ['name'],
        onSuccess: () => {
            open.value = false;
            emit('renamed', category.name, form.name);
        },
    });
}
</script>

<template>
    <Dialog v-model:open="open">
        <DialogContent class="max-h-[calc(100dvh-2rem)] overflow-y-auto">
            <form class="space-y-5" @submit.prevent="save">
                <DialogHeader>
                    <DialogTitle class="break-words">
                        {{ t('Rename :name', { name: category?.name ?? '' }) }}
                    </DialogTitle>
                    <DialogDescription>
                        {{
                            t(
                                'The new name shows on everything that has the category, in earlier months too.',
                            )
                        }}
                    </DialogDescription>
                </DialogHeader>

                <ApiActionAlert :message="message" />

                <div class="grid gap-2">
                    <Label for="category-new-name">{{ t('Name') }}</Label>
                    <Input
                        id="category-new-name"
                        v-model="form.name"
                        autocomplete="off"
                        :maxlength="nameLength"
                        :aria-invalid="
                            nameError || form.errors.name ? 'true' : undefined
                        "
                        aria-describedby="category-new-name-error"
                    />
                    <InputError
                        id="category-new-name-error"
                        role="alert"
                        :message="nameError || form.errors.name"
                    />
                </div>

                <DialogFooter>
                    <Button
                        type="submit"
                        :disabled="form.processing"
                        data-testid="save-name"
                    >
                        {{ t('Save') }}
                    </Button>
                </DialogFooter>
            </form>
        </DialogContent>
    </Dialog>
</template>
