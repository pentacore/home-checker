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
import { firstOfMonth, isMonthKey, monthOf } from '@/lib/costs';
import type { CostItemRow } from '@/lib/costs';
import { update } from '@/routes/cost-items';

/**
 * Ends a cost after a month: it makes no line in the months after it. The months it already made lines in keep them.
 */
const props = defineProps<{
    item: CostItemRow | null;
    currentMonth: string;
}>();

const open = defineModel<boolean>('open', { required: true });

const { t } = useTranslate();
const { message, run, clear } = useApiAction();

const monthKey = ref(props.currentMonth);
const monthError = ref('');

const form = useHttp({ last_month: '' });

watch(open, (isOpen) => {
    if (!isOpen) {
        return;
    }

    monthKey.value = props.item?.last_month
        ? monthOf(props.item.last_month)
        : props.currentMonth;
    monthError.value = '';
    form.clearErrors();
    clear();
});

function save(): void {
    if (props.item === null) {
        return;
    }

    monthError.value = isMonthKey(monthKey.value) ? '' : t('Choose a month.');

    if (monthError.value !== '') {
        return;
    }

    form.last_month = firstOfMonth(monthKey.value);

    void run(() => form.submit(update({ item: props.item as CostItemRow })), {
        fields: ['last_month'],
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
                        {{ t('End :name', { name: item.name }) }}
                    </DialogTitle>
                    <DialogDescription>
                        {{
                            t(
                                'The cost makes its last line in the month you choose. The months it already has lines in keep them.',
                            )
                        }}
                    </DialogDescription>
                </DialogHeader>

                <ApiActionAlert :message="message" />

                <MonthField
                    id="end-month"
                    v-model="monthKey"
                    :label="t('Last month')"
                    :error="monthError || form.errors.last_month"
                />

                <DialogFooter>
                    <Button
                        type="submit"
                        :disabled="form.processing"
                        data-testid="save-end"
                    >
                        {{ t('End the cost') }}
                    </Button>
                </DialogFooter>
            </form>
        </DialogContent>
    </Dialog>
</template>
