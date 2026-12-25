<script setup lang="ts">
import { router, useHttp } from '@inertiajs/vue3';
import { ref, watch } from 'vue';
import ApiActionAlert from '@/components/ApiActionAlert.vue';
import MonthField from '@/components/costs/MonthField.vue';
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
import { isMonthKey } from '@/lib/costs';
import { endSuggestion } from '@/lib/debts';
import type { Debt } from '@/lib/debts';
import { showFieldError } from '@/lib/showFieldError';
import { update } from '@/routes/personal-debts';

/** Ends a card from a month on, once nothing is owed on it. It can be taken up again. */
const props = defineProps<{ debt: Debt }>();

const open = defineModel<boolean>('open', { required: true });
const emit = defineEmits<{ saved: [] }>();

const { t } = useTranslate();
const { message, run, clear } = useApiAction();

const localErrors = ref<Record<string, string>>({});
const formElement = ref<HTMLFormElement | null>(null);

let body: Record<string, unknown> = {};
const form = useHttp({}).transform(() => body);

const errorOf = (field: string): string | undefined =>
    localErrors.value[field] ??
    (form.errors as Record<string, string | undefined>)[field];

const from = ref('');

watch(open, (isOpen) => {
    if (!isOpen) {
        return;
    }

    from.value = endSuggestion(props.debt);
    localErrors.value = {};
    form.clearErrors();
    clear();
});

async function save(): Promise<void> {
    if (form.processing) {
        return;
    }

    const errors: Record<string, string> = isMonthKey(from.value)
        ? {}
        : { ended_from: t('Choose a month.') };

    localErrors.value = errors;

    if (Object.keys(errors).length > 0) {
        await showFieldError(formElement.value);

        return;
    }

    body = { ended_from: from.value };

    const saved = await run(
        () => form.submit(update({ debt: props.debt.id })),
        {
            fields: ['ended_from'],
            onSuccess: () => {
                open.value = false;
                // The button that was used may be gone by then.
                router.reload({ onSuccess: () => emit('saved') });
            },
        },
    );

    if (!saved) {
        await showFieldError(formElement.value);
    }
}
</script>

<template>
    <Dialog v-model:open="open">
        <DialogContent class="max-h-[calc(100dvh-2rem)] overflow-y-auto">
            <form
                v-if="open"
                ref="formElement"
                class="space-y-5"
                @submit.prevent="save"
            >
                <DialogHeader>
                    <DialogTitle class="px-4 break-words sm:px-0">
                        {{ t('End :name?', { name: debt.name }) }}
                    </DialogTitle>
                    <DialogDescription>
                        {{
                            t(
                                'It then makes no more lines in your months. It can be done from a month when nothing is owed, and you can take the card up again.',
                            )
                        }}
                    </DialogDescription>
                </DialogHeader>

                <ApiActionAlert :message="message" reveal />

                <MonthField
                    id="end-from"
                    v-model="from"
                    :label="t('First month without the card')"
                    :error="errorOf('ended_from')"
                />

                <DialogFooter>
                    <Button
                        type="submit"
                        :disabled="form.processing"
                        data-testid="save-end"
                    >
                        {{ t('End the card') }}
                    </Button>
                </DialogFooter>
            </form>
        </DialogContent>
    </Dialog>
</template>
