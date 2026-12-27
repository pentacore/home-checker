<script setup lang="ts">
import { router, useHttp } from '@inertiajs/vue3';
import { ref, watch } from 'vue';
import ApiActionAlert from '@/components/ApiActionAlert.vue';
import TextField from '@/components/mortgage/TextField.vue';
import NewDebtField from '@/components/personal/debts/NewDebtField.vue';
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
import type { Loan } from '@/lib/loans';
import { showFieldError } from '@/lib/showFieldError';
import { update } from '@/routes/personal-debt-loans';

/** Another name for a loan of a collected debt, and whether it was new. One that came with a move was not. */
const props = defineProps<{
    debtId: string;
    loan: Pick<Loan, 'id' | 'name' | 'is_new' | 'came_with_move'> | null;
}>();

const open = defineModel<boolean>('open', { required: true });

const { t } = useTranslate();
const { message, run, clear } = useApiAction();

const name = ref('');
const isNew = ref(false);
const localError = ref<string | undefined>();
const formElement = ref<HTMLFormElement | null>(null);

let body: Record<string, unknown> = {};
const form = useHttp({}).transform(() => body);

watch(open, (isOpen) => {
    if (!isOpen) {
        return;
    }

    name.value = props.loan?.name ?? '';
    isNew.value = props.loan?.is_new ?? false;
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

    body = {
        name: typed,
        ...(isNew.value === loan.is_new ? {} : { is_new: isNew.value }),
    };

    const target = update({ debt: debtId, debtLoan: loan.id });
    const saved = await run(() => form.submit(target), {
        fields: ['name', ...(loan.came_with_move ? [] : ['is_new'])],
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
                        {{ t('Edit :name', { name: loan.name }) }}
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

                <NewDebtField
                    v-if="!loan.came_with_move"
                    id="loan-is-new"
                    v-model="isNew"
                    :error="
                        (form.errors as Record<string, string | undefined>)
                            .is_new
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
