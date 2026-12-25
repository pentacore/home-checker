<script setup lang="ts">
import { router, useHttp } from '@inertiajs/vue3';
import { ref, watch } from 'vue';
import ApiActionAlert from '@/components/ApiActionAlert.vue';
import MonthField from '@/components/costs/MonthField.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useApiAction } from '@/composables/useApiAction';
import { formatMonth } from '@/composables/useFormat';
import { useTranslate } from '@/composables/useTranslate';
import { isMonthKey } from '@/lib/costs';
import { parseMoneyInput } from '@/lib/parseMoneyInput';
import { store } from '@/routes/personal-pay';
import type { PersonalPayResource } from '@/typefinder/resources';

/** Sets the person's own pay after tax from a month on. */
const props = defineProps<{
    baseCurrency: string;
    currentMonth: string;
    pays: PersonalPayResource[];
}>();

const open = defineModel<boolean>('open', { required: true });

const { t } = useTranslate();
const { message, run, clear } = useApiAction();

const amountText = ref('');
const localErrors = ref<{ amount?: string; month?: string }>({});
const form = useHttp({ amount_minor: 0, currency: '', from: '' });

watch(open, (isOpen) => {
    if (!isOpen) {
        return;
    }

    amountText.value = '';
    form.from = props.currentMonth;
    localErrors.value = {};
    form.clearErrors();
    clear();
});

function save(): void {
    const amount = parseMoneyInput(amountText.value, props.baseCurrency);

    localErrors.value = {
        ...(amount === null
            ? {
                  amount: t(
                      'Enter an amount like 12 500 or 12500,50, with at most the decimals the currency has.',
                  ),
              }
            : {}),
        ...(isMonthKey(form.from) ? {} : { month: t('Choose a month.') }),
    };

    if (amount === null || Object.keys(localErrors.value).length > 0) {
        return;
    }

    form.amount_minor = amount;
    form.currency = props.baseCurrency;

    void run(() => form.submit(store()), {
        fields: ['amount_minor', 'from'],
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
            <form class="space-y-5" @submit.prevent="save">
                <DialogHeader>
                    <DialogTitle class="px-4 sm:px-0">
                        {{ t('My pay after tax') }}
                    </DialogTitle>
                    <DialogDescription>
                        {{
                            t(
                                "It counts on your own pages only, and never changes how the household's costs are split.",
                            )
                        }}
                    </DialogDescription>
                </DialogHeader>

                <ApiActionAlert :message="message" reveal />

                <div class="grid gap-2">
                    <Label for="pay-amount">
                        {{
                            t('Amount a month (:currency)', {
                                currency: baseCurrency,
                            })
                        }}
                    </Label>
                    <Input
                        id="pay-amount"
                        v-model="amountText"
                        inputmode="decimal"
                        autocomplete="off"
                    />
                    <InputError
                        :message="
                            localErrors.amount || form.errors.amount_minor
                        "
                    />
                </div>

                <MonthField
                    id="pay-from"
                    v-model="form.from"
                    :label="t('From month')"
                    :error="localErrors.month || form.errors.from"
                />
                <p
                    v-if="pays.some(({ from }) => from === form.from)"
                    class="text-sm text-muted-foreground"
                >
                    {{
                        t('Replaces the pay from :month.', {
                            month: formatMonth(form.from),
                        })
                    }}
                </p>

                <DialogFooter>
                    <Button
                        type="submit"
                        :disabled="form.processing"
                        data-testid="save-pay"
                    >
                        {{ t('Save') }}
                    </Button>
                </DialogFooter>
            </form>
        </DialogContent>
    </Dialog>
</template>
