<script setup lang="ts">
import { router, useHttp } from '@inertiajs/vue3';
import { computed } from 'vue';
import ApiActionAlert from '@/components/ApiActionAlert.vue';
import { Button } from '@/components/ui/button';
import { useApiAction } from '@/composables/useApiAction';
import { useTranslate } from '@/composables/useTranslate';
import { close, reopen, store } from '@/routes/months';
import type { MonthResource } from '@/typefinder/resources';

/**
 * Opens a planned month that has begun, closes an open month and reopens a closed one, through the API.
 */
const props = defineProps<{
    monthKey: string;
    status: MonthResource['status'];
    currentMonth: string;
}>();

const { t } = useTranslate();
const { message, lines, run } = useApiAction();

const openForm = useHttp({ month: props.monthKey });
const closeForm = useHttp({});
const reopenForm = useHttp({});

// Keys compare as text: YYYY-MM sorts in time order.
const canOpen = computed(
    () => props.status === 'planned' && props.monthKey <= props.currentMonth,
);
const processing = computed(
    () => openForm.processing || closeForm.processing || reopenForm.processing,
);

const reload = (): void => router.reload();

function openMonth(): void {
    openForm.month = props.monthKey;
    void run(() => openForm.submit(store()), { onSuccess: reload });
}

function closeMonth(): void {
    void run(() => closeForm.submit(close({ month: props.monthKey })), {
        onSuccess: reload,
    });
}

function reopenMonth(): void {
    void run(() => reopenForm.submit(reopen({ month: props.monthKey })), {
        onSuccess: reload,
    });
}
</script>

<template>
    <div class="space-y-3">
        <div class="flex flex-wrap gap-2">
            <Button
                v-if="canOpen"
                :disabled="processing"
                data-testid="open-month"
                @click="openMonth"
            >
                {{ t('Open this month') }}
            </Button>
            <Button
                v-if="status === 'open'"
                variant="outline"
                :disabled="processing"
                data-testid="close-month"
                @click="closeMonth"
            >
                {{ t('Close the month') }}
            </Button>
            <Button
                v-if="status === 'closed'"
                variant="outline"
                :disabled="processing"
                data-testid="reopen-month"
                @click="reopenMonth"
            >
                {{ t('Reopen the month') }}
            </Button>
        </div>

        <ApiActionAlert :message="message" :lines="lines" />
    </div>
</template>
