<script setup lang="ts">
import { router, useHttp } from '@inertiajs/vue3';
import { ref, watch } from 'vue';
import ApiActionAlert from '@/components/ApiActionAlert.vue';
import InputError from '@/components/InputError.vue';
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
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { useApiAction } from '@/composables/useApiAction';
import { useTranslate } from '@/composables/useTranslate';
import { parseMoneyInput } from '@/lib/parseMoneyInput';
import { store } from '@/routes/property-valuations';
import type { ValuationKind } from '@/typefinder/enums';

/**
 * Adds a valuation of the home: what it was worth on a day. A purchase and a revaluation (by a bank or a valuer)
 * count for the amortisation requirement; an estimate is only a guess and never does. A valuation is a data point:
 * it is added or deleted, not edited.
 */
const props = defineProps<{
    currency: string;
    today: string;
}>();

const open = defineModel<boolean>('open', { required: true });

const { t } = useTranslate();
const { message, run, clear } = useApiAction();

const day = ref('');
const amountText = ref('');
const kind = ref<ValuationKind>('revaluation');
const note = ref('');
const errors = ref<Record<string, string>>({});

const form = useHttp({});

watch(open, (isOpen) => {
    if (!isOpen) {
        return;
    }

    day.value = props.today;
    amountText.value = '';
    kind.value = 'revaluation';
    note.value = '';
    errors.value = {};
    form.clearErrors();
    clear();
});

const errorOf = (field: string): string | undefined =>
    errors.value[field] ||
    (form.errors as Record<string, string | undefined>)[field];

function save(): void {
    const found: Record<string, string> = {};
    const amount = parseMoneyInput(amountText.value, props.currency);

    if (!/^\d{4}-\d{2}-\d{2}$/.test(day.value)) {
        found.valued_on = t('Choose a date.');
    }

    if (amount === null || amount === 0) {
        found.amount_minor = t(
            'Enter an amount like 12 500 or 12500,50, with at most the decimals the currency has.',
        );
    }

    errors.value = found;

    if (Object.keys(found).length > 0) {
        return;
    }

    void run(
        () =>
            form
                .transform(() => ({
                    valued_on: day.value,
                    amount_minor: amount,
                    kind: kind.value,
                    note: note.value.trim() === '' ? null : note.value.trim(),
                }))
                .submit(store()),
        {
            fields: ['valued_on', 'amount_minor', 'kind', 'note'],
            onSuccess: () => {
                open.value = false;
                router.reload();
            },
        },
    );
}
</script>

<template>
    <Dialog v-model:open="open">
        <DialogContent class="max-h-[calc(100dvh-2rem)] overflow-y-auto">
            <form class="space-y-5" @submit.prevent="save">
                <DialogHeader>
                    <DialogTitle>{{ t('Add a valuation') }}</DialogTitle>
                    <DialogDescription>
                        {{
                            t(
                                'What the home was worth on a day. A purchase price and a revaluation count for the amortisation requirement. An estimate is only your own guess and never counts. The home has one valuation of each kind a day.',
                            )
                        }}
                    </DialogDescription>
                </DialogHeader>

                <ApiActionAlert :message="message" />

                <div class="grid gap-2">
                    <Label for="valuation-kind">{{ t('Kind') }}</Label>
                    <Select v-model="kind">
                        <SelectTrigger id="valuation-kind" class="w-full">
                            <SelectValue />
                        </SelectTrigger>
                        <SelectContent>
                            <SelectItem value="purchase">
                                {{ t('Purchase: the price paid') }}
                            </SelectItem>
                            <SelectItem value="revaluation">
                                {{ t('Revaluation: by a bank or a valuer') }}
                            </SelectItem>
                            <SelectItem value="estimate">
                                {{ t('Estimate: does not count') }}
                            </SelectItem>
                        </SelectContent>
                    </Select>
                    <InputError :message="errorOf('kind')" />
                </div>

                <div class="grid gap-4 sm:grid-cols-2">
                    <TextField
                        id="valuation-day"
                        v-model="day"
                        type="date"
                        :label="t('Valued on')"
                        :error="errorOf('valued_on')"
                    />
                    <TextField
                        id="valuation-amount"
                        v-model="amountText"
                        inputmode="decimal"
                        :label="t('Value (:currency)', { currency })"
                        :error="errorOf('amount_minor')"
                    />
                </div>

                <TextField
                    id="valuation-note"
                    v-model="note"
                    :label="t('Note')"
                    :error="errorOf('note')"
                />

                <DialogFooter>
                    <Button
                        type="submit"
                        :disabled="form.processing"
                        data-testid="save-valuation"
                    >
                        {{ t('Add the valuation') }}
                    </Button>
                </DialogFooter>
            </form>
        </DialogContent>
    </Dialog>
</template>
