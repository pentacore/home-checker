<script setup lang="ts">
import { Link, router, useHttp } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import ApiActionAlert from '@/components/ApiActionAlert.vue';
import PaidWithField from '@/components/personal/expenses/PaidWithField.vue';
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
import { usableCards } from '@/lib/expenses';
import type { Card } from '@/lib/expenses';
import { index as ledger } from '@/routes/ledger-pages';
import { update } from '@/routes/personal-card-marks';
import type { PersonalSharedExpenseResource } from '@/typefinder/resources';

/** Which card paid a shared expense, by the one who paid it. The rest of the entry is changed in the ledger. */
const props = defineProps<{
    entry: PersonalSharedExpenseResource | null;
    cards: Card[];
}>();

const open = defineModel<boolean>('open', { required: true });

const emit = defineEmits<{ saved: [] }>();

const { t } = useTranslate();
const { message, run, clear } = useApiAction();

const card = ref<string | null>(null);
const form = useHttp({ debt_id: null as string | null });

const offered = computed(() =>
    usableCards(props.cards, props.entry?.occurred_on ?? ''),
);

watch(open, (isOpen) => {
    if (isOpen) {
        card.value = props.entry?.card?.id ?? null;
        form.clearErrors();
        clear();
    }
});

function save(): void {
    const { entry } = props;

    if (entry === null || form.processing) {
        return;
    }

    form.debt_id = card.value;

    void run(() => form.submit(update({ entry: entry.id })), {
        fields: ['debt_id'],
        onSuccess: () => {
            open.value = false;
            router.reload({ onSuccess: () => emit('saved') });
        },
    });
}
</script>

<template>
    <Dialog v-model:open="open">
        <DialogContent class="max-h-[calc(100dvh-2rem)] overflow-y-auto">
            <form class="space-y-5" @submit.prevent="save">
                <DialogHeader>
                    <DialogTitle class="px-4 break-words sm:px-0">
                        {{ entry?.description }}
                    </DialogTitle>
                    <DialogDescription>
                        {{ t('A shared expense is changed in') }}
                        <Link
                            :href="ledger()"
                            class="underline underline-offset-4"
                            >{{ t('Ledger') }}</Link
                        >. {{ t('Here you say what you paid it with.') }}
                    </DialogDescription>
                </DialogHeader>

                <ApiActionAlert :message="message" reveal />

                <PaidWithField
                    id="entry-card"
                    v-model="card"
                    :cards="offered"
                    :error="form.errors.debt_id"
                />

                <DialogFooter>
                    <Button
                        type="submit"
                        :disabled="form.processing"
                        data-testid="save-card"
                    >
                        {{ t('Save') }}
                    </Button>
                </DialogFooter>
            </form>
        </DialogContent>
    </Dialog>
</template>
