<script setup lang="ts">
import { useHttp } from '@inertiajs/vue3';
import { computed, watch } from 'vue';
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
import { formatMoney, formatMonth } from '@/composables/useFormat';
import { useTranslate } from '@/composables/useTranslate';
import { householdCanChange, spendingOf } from '@/lib/personal';
import type { PersonalMonth } from '@/lib/personal';
import { close } from '@/routes/personal-months';

/** Asks once more before a month is closed, for all that is not settled in it: an expense to come, and the household's part. */
const props = defineProps<{ month: PersonalMonth }>();

const open = defineModel<boolean>('open', { required: true });

const emit = defineEmits<{ closed: [] }>();

const { t } = useTranslate();
const { message, run, clear } = useApiAction();

const form = useHttp({ confirmed: true });

watch(open, (isOpen) => {
    if (isOpen) {
        clear();
    }
});

const reasons = computed(() => {
    const { upcoming } = spendingOf(props.month);

    return [
        ...(upcoming !== null && upcoming.minor > 0
            ? [
                  t('An upcoming expense counts as paid: :amount.', {
                      amount: formatMoney(upcoming),
                  }),
              ]
            : []),
        ...(householdCanChange(props.month)
            ? [
                  props.month.household.stored
                      ? t(
                            "The household's month is still open, so your part of it can change. A closed month keeps the part it has now.",
                        )
                      : t(
                            'The household has not opened the month, so your part of it is only calculated and can change. A closed month keeps the part it has now.',
                        ),
              ]
            : []),
    ];
});

function confirm(): void {
    void run(() => form.submit(close({ month: props.month.month })), {
        onSuccess: () => {
            open.value = false;
            emit('closed');
        },
    });
}
</script>

<template>
    <Dialog v-model:open="open">
        <DialogContent class="max-h-[calc(100dvh-2rem)] overflow-y-auto">
            <DialogHeader>
                <DialogTitle class="px-4 sm:px-0">
                    {{
                        t('Close :month?', { month: formatMonth(month.month) })
                    }}
                </DialogTitle>
                <DialogDescription>
                    <span
                        v-for="reason in reasons"
                        :key="reason"
                        class="block not-first:mt-2"
                        >{{ reason }}</span
                    >
                </DialogDescription>
            </DialogHeader>

            <ApiActionAlert :message="message" reveal />

            <DialogFooter class="gap-2">
                <Button type="button" variant="outline" @click="open = false">
                    {{ t('Cancel') }}
                </Button>
                <Button
                    type="button"
                    :disabled="form.processing"
                    data-testid="confirm-close"
                    @click="confirm"
                >
                    {{ t('Close anyway') }}
                </Button>
            </DialogFooter>
        </DialogContent>
    </Dialog>
</template>
