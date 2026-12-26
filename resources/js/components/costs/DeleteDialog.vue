<script setup lang="ts">
import { router, useHttp } from '@inertiajs/vue3';
import { nextTick, watch } from 'vue';
import ApiActionAlert from '@/components/ApiActionAlert.vue';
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
import type { RouteDefinition } from '@/wayfinder';

/**
 * Asks before a delete and sends it through the API. When the API refuses (a cost that months have lines of, a
 * version a stored month rests on) its own message stays in the dialog.
 */
const props = defineProps<{
    title: string;
    description: string;
    target: RouteDefinition<'delete'> | null;
    /** The word on the button; "Delete" when none is given. */
    confirmLabel?: string;
    /** The page to go to afterwards, when it was the one being shown that was deleted. */
    backTo?: RouteDefinition<'get'>;
    /** How the page reads itself again, when it has a way of its own. */
    readAgain?: () => Promise<void>;
}>();

const open = defineModel<boolean>('open', { required: true });

/** The page has been read again without it, so the button that asked is gone: a place for the focus is up to the page. */
const emit = defineEmits<{ deleted: [] }>();

const { t } = useTranslate();
const { message, run, clear } = useApiAction();

const form = useHttp({});

function remove(): void {
    const target = props.target;

    if (target === null) {
        return;
    }

    void run(() => form.submit(target), {
        onSuccess: () => {
            open.value = false;

            if (props.backTo !== undefined) {
                router.visit(props.backTo, {
                    replace: true,
                    onSuccess: () =>
                        void nextTick(() =>
                            document.querySelector<HTMLElement>('h1')?.focus(),
                        ),
                });

                return;
            }

            if (props.readAgain !== undefined) {
                void props.readAgain().then(() => emit('deleted'));

                return;
            }

            router.reload({ onSuccess: () => emit('deleted') });
        },
    });
}

watch(open, (isOpen) => {
    if (isOpen) {
        clear();
    }
});
</script>

<template>
    <Dialog v-model:open="open">
        <DialogContent class="max-h-[calc(100dvh-2rem)] overflow-y-auto">
            <DialogHeader>
                <DialogTitle class="break-words">{{ title }}</DialogTitle>
                <DialogDescription class="break-words">
                    {{ description }}
                </DialogDescription>
            </DialogHeader>

            <ApiActionAlert :message="message" reveal />

            <DialogFooter class="gap-2">
                <Button type="button" variant="outline" @click="open = false">
                    {{ t('Cancel') }}
                </Button>
                <Button
                    type="button"
                    variant="destructive"
                    :disabled="form.processing || target === null"
                    data-testid="confirm-delete"
                    @click="remove"
                >
                    {{ confirmLabel ?? t('Delete') }}
                </Button>
            </DialogFooter>
        </DialogContent>
    </Dialog>
</template>
