<script setup lang="ts">
import { router, useHttp } from '@inertiajs/vue3';
import { ref, watch } from 'vue';
import ApiActionAlert from '@/components/ApiActionAlert.vue';
import TextField from '@/components/mortgage/TextField.vue';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { useApiAction } from '@/composables/useApiAction';
import { useTranslate } from '@/composables/useTranslate';
import { update } from '@/routes/property';

/**
 * Names the household's home, or renames it. A household has one home, so this makes it the first time.
 */
const props = defineProps<{
    /** The name of the home now; null before it exists. */
    name: string | null;
}>();

const open = defineModel<boolean>('open', { required: true });

const { t } = useTranslate();
const { message, run, clear } = useApiAction();

const text = ref('');
const localError = ref('');

const form = useHttp({});

const serverError = (field: string): string | undefined =>
    (form.errors as Record<string, string | undefined>)[field];

watch(open, (isOpen) => {
    if (!isOpen) {
        return;
    }

    text.value = props.name ?? '';
    localError.value = '';
    form.clearErrors();
    clear();
});

function save(): void {
    const name = text.value.trim();

    localError.value = name === '' ? t('Give the home a name.') : '';

    if (localError.value !== '') {
        return;
    }

    void run(() => form.transform(() => ({ name })).submit(update()), {
        fields: ['name'],
        onSuccess: () => {
            open.value = false;
            router.reload();
        },
    });
}
</script>

<template>
    <Dialog v-model:open="open">
        <DialogContent class="max-h-[calc(100dvh-2rem)] overflow-y-auto">
            <form class="space-y-5" @submit.prevent="save">
                <DialogHeader>
                    <DialogTitle>
                        {{
                            name === null
                                ? t('Add your home')
                                : t('Rename the home')
                        }}
                    </DialogTitle>
                    <DialogDescription>
                        {{
                            t(
                                'The home is what the mortgage is on. Its valuations decide the amortisation requirement.',
                            )
                        }}
                    </DialogDescription>
                </DialogHeader>

                <ApiActionAlert :message="message" />

                <TextField
                    id="property-name"
                    v-model="text"
                    :label="t('Name')"
                    :error="localError || serverError('name')"
                />

                <DialogFooter>
                    <Button
                        type="submit"
                        :disabled="form.processing"
                        data-testid="save-property"
                    >
                        {{ t('Save') }}
                    </Button>
                </DialogFooter>
            </form>
        </DialogContent>
    </Dialog>
</template>
