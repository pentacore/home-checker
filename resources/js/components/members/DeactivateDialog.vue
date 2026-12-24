<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import { ref, watch } from 'vue';
import MonthField from '@/components/costs/MonthField.vue';
import RefusalAlert from '@/components/members/RefusalAlert.vue';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { useTranslate } from '@/composables/useTranslate';
import { isMonthKey } from '@/lib/costs';
import type { MemberRow } from '@/lib/members';
import { deactivate } from '@/routes/member-settings';

/**
 * Ends a member's sign-in at once, and their contribution after the month that is chosen.
 */
const props = defineProps<{
    member: MemberRow | null;
    currentMonth: string;
    latestClosedMonth: string | null;
    latestLastMonth: string;
}>();

const open = defineModel<boolean>('open', { required: true });

const { t } = useTranslate();

const form = useForm({ last_month: props.currentMonth });
const monthError = ref('');

const refusal = (): string | null =>
    (form.errors as Record<string, string | undefined>).member ?? null;

watch(open, (isOpen) => {
    if (!isOpen) {
        return;
    }

    form.last_month =
        props.latestClosedMonth !== null &&
        props.latestClosedMonth > props.currentMonth
            ? props.latestClosedMonth
            : props.currentMonth;
    monthError.value = '';
    form.clearErrors();
});

function save(): void {
    if (props.member === null) {
        return;
    }

    monthError.value = isMonthKey(form.last_month) ? '' : t('Choose a month.');

    if (monthError.value !== '') {
        return;
    }

    form.clearErrors();
    form.submit(deactivate(props.member), {
        preserveScroll: true,
        onSuccess: () => {
            open.value = false;
        },
    });
}
</script>

<template>
    <Dialog v-model:open="open">
        <DialogContent class="max-h-[calc(100dvh-2rem)] overflow-y-auto">
            <form v-if="member" class="space-y-5" @submit.prevent="save">
                <DialogHeader>
                    <DialogTitle class="px-4 break-words sm:px-0">
                        {{ t('Deactivate :name?', { name: member.name }) }}
                    </DialogTitle>
                    <DialogDescription>
                        {{
                            t(
                                'They are logged out at once and cannot log in again, and their API tokens stop working. The name stays in old months, the ledger and the history.',
                            )
                        }}
                    </DialogDescription>
                </DialogHeader>

                <RefusalAlert :message="refusal()" />

                <MonthField
                    id="last-month"
                    v-model="form.last_month"
                    :label="t('Last month they contribute')"
                    :min="latestClosedMonth ?? undefined"
                    :max="latestLastMonth"
                    :error="monthError || form.errors.last_month"
                />

                <DialogFooter class="gap-2">
                    <Button
                        type="button"
                        variant="outline"
                        @click="open = false"
                    >
                        {{ t('Cancel') }}
                    </Button>
                    <Button
                        type="submit"
                        variant="destructive"
                        :disabled="form.processing"
                        data-testid="confirm-deactivate"
                    >
                        {{ t('Deactivate') }}
                    </Button>
                </DialogFooter>
            </form>
        </DialogContent>
    </Dialog>
</template>
