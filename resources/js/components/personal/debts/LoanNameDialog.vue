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
import { showFieldError } from '@/lib/showFieldError';
import { update } from '@/routes/personal-debt-loans';

/** Another name for a loan of a collected debt. */
const props = defineProps<{
    debtId: string;
    loan: { id: string; name: string } | null;
}>();

const open = defineModel<boolean>('open', { required: true });

const { t } = useTranslate();
const { message, run, clear } = useApiAction();

const name = ref('');
const localError = ref<string | undefined>();
const formElement = ref<HTMLFormElement | null>(null);

let body: Record<string, unknown> = {};
const form = useHttp({}).transform(() => body);

watch(open, (isOpen) => {
    if (!isOpen) {
        return;
    }

    name.value = props.loan?.name ?? '';
    localError.value = undefined;
    form.clearErrors();
    clear();
});

async function save(): Promise<void> {
    const { loan, debtId } = props;
    const typed = name.value.trim();

    if (loan === null || form.processing) {
        return;
    }

    localError.value = typed === '' ? t('Enter a name.') : undefined;

    if (typed === '') {
        await showFieldError(formElement.value);

        return;
    }

    body = { name: typed };

    const target = update({ debt: debtId, debtLoan: loan.id });
    const saved = await run(() => form.submit(target), {
        fields: ['name'],
        onSuccess: () => {
            open.value = false;
            router.reload();
        },
    });

    if (!saved) {
        await showFieldError(formElement.value);
    }
}
</script>

<template>
    <Dialog v-model:open="open">
        <DialogContent class="max-h-[calc(100dvh-2rem)] overflow-y-auto">
            <form
                v-if="loan"
                ref="formElement"
                class="min-w-0 space-y-5"
                @submit.prevent="save"
            >
                <DialogHeader>
                    <DialogTitle class="px-4 break-words sm:px-0">
                        {{ t('Rename :name', { name: loan.name }) }}
                    </DialogTitle>
                    <DialogDescription class="sr-only">
                        {{ t('Name of the loan') }}
                    </DialogDescription>
                </DialogHeader>

                <ApiActionAlert :message="message" reveal />

                <TextField
                    id="loan-name"
                    v-model="name"
                    :label="t('Name of the loan')"
                    :error="
                        localError ??
                        (form.errors as Record<string, string | undefined>).name
                    "
                />

                <DialogFooter>
                    <Button
                        type="submit"
                        :disabled="form.processing"
                        data-testid="save-loan-name"
                    >
                        {{ t('Save') }}
                    </Button>
                </DialogFooter>
            </form>
        </DialogContent>
    </Dialog>
</template>
