<script setup lang="ts">
import { router, useHttp } from '@inertiajs/vue3';
import { watch } from 'vue';
import ApiActionAlert from '@/components/ApiActionAlert.vue';
import PaidMonthAfterField from '@/components/costs/PaidMonthAfterField.vue';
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
import type { CostItemRow } from '@/lib/costs';
import { update } from '@/routes/cost-items';

/**
 * What can be said about a utility after it was added: whether it is paid the month after it is used.
 */
const props = defineProps<{
    item: CostItemRow | null;
}>();

const open = defineModel<boolean>('open', { required: true });

const { t } = useTranslate();
const { message, run, clear } = useApiAction();

const form = useHttp({ paid_month_after: false });

watch(open, (isOpen) => {
    if (!isOpen) {
        return;
    }

    form.paid_month_after = props.item?.paid_month_after ?? false;
    form.clearErrors();
    clear();
});

function save(): void {
    if (props.item === null) {
        return;
    }

    const item = props.item;

    void run(() => form.submit(update({ item })), {
        fields: ['paid_month_after'],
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
            <form v-if="item" class="space-y-5" @submit.prevent="save">
                <DialogHeader>
                    <DialogTitle class="break-words">
                        {{ t('Settings for :name', { name: item.name }) }}
                    </DialogTitle>
                    <DialogDescription>
                        {{ t('This can be changed at any time.') }}
                    </DialogDescription>
                </DialogHeader>

                <ApiActionAlert :message="message" />

                <PaidMonthAfterField
                    id="utility-paid-month-after"
                    v-model="form.paid_month_after"
                    :error="form.errors.paid_month_after"
                />

                <DialogFooter>
                    <Button
                        type="submit"
                        :disabled="form.processing"
                        data-testid="save-utility-settings"
                    >
                        {{ t('Save') }}
                    </Button>
                </DialogFooter>
            </form>
        </DialogContent>
    </Dialog>
</template>
