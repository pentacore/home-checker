<script setup lang="ts">
import { router, useHttp } from '@inertiajs/vue3';
import { ref, watch } from 'vue';
import ApiActionAlert from '@/components/ApiActionAlert.vue';
import MonthField from '@/components/costs/MonthField.vue';
import SplitRuleField from '@/components/costs/SplitRuleField.vue';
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
import { firstOfMonth, isMonthKey } from '@/lib/costs';
import type { CostItemRow } from '@/lib/costs';
import { moneyInputValue, parseMoneyInput } from '@/lib/parseMoneyInput';
import { store } from '@/routes/cost-item-versions';
import type { SplitRule } from '@/typefinder/enums';

/**
 * Adds a version to a cost: a new amount or split from a month on. The months before it keep what they had; a
 * version is never edited, and a cost has one version per month.
 */
const props = defineProps<{
    /** The split rules the server knows. */
    splitRules: SplitRule[];
    item: CostItemRow | null;
    /** The month the version starts in when the dialog opens. */
    startMonth: string;
}>();

const open = defineModel<boolean>('open', { required: true });

const { t } = useTranslate();
const { message, run, clear } = useApiAction();

const amountText = ref('');
const monthKey = ref(props.startMonth);
const localErrors = ref<{ amount?: string; month?: string }>({});

const form = useHttp({ split_rule: 'equal' as SplitRule });

/** The API's error for a field, which the form's own data may not have. */
const errorOf = (field: string): string | undefined =>
    (form.errors as Record<string, string | undefined>)[field];

const isUtility = (): boolean => props.item?.utility_kind !== null;

// The form starts from what the cost has now, so a change is a matter of editing one field.
watch(open, (isOpen) => {
    if (!isOpen || props.item === null) {
        return;
    }

    const latest = props.item.current ?? props.item.versions[0];

    form.split_rule = latest?.split_rule ?? 'equal';
    amountText.value = latest?.amount
        ? moneyInputValue(latest.amount.minor, latest.amount.currency)
        : '';
    monthKey.value = props.startMonth;
    localErrors.value = {};
    form.clearErrors();
    clear();
});

function save(): void {
    const item = props.item;

    if (item === null) {
        return;
    }

    const amount = isUtility()
        ? 0
        : parseMoneyInput(amountText.value, item.currency);

    localErrors.value = {
        ...(amount === null
            ? {
                  amount: t(
                      'Enter an amount like 12 500 or 12500,50, with at most the decimals the currency has.',
                  ),
              }
            : {}),
        ...(isMonthKey(monthKey.value) ? {} : { month: t('Choose a month.') }),
    };

    if (Object.keys(localErrors.value).length > 0) {
        return;
    }

    void run(
        () =>
            form
                .transform((data) => ({
                    split_rule: data.split_rule,
                    valid_from: firstOfMonth(monthKey.value),
                    ...(isUtility() ? {} : { amount_minor: amount }),
                }))
                .submit(store({ item })),
        {
            fields: ['amount_minor', 'split_rule', 'valid_from'],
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
            <form v-if="item" class="space-y-5" @submit.prevent="save">
                <DialogHeader>
                    <DialogTitle class="break-words">
                        {{ t('New version of :name', { name: item.name }) }}
                    </DialogTitle>
                    <DialogDescription>
                        {{
                            t(
                                'The new amount and split count from the month you choose. Earlier months keep what they had: history is kept, and a version is never edited.',
                            )
                        }}
                    </DialogDescription>
                </DialogHeader>

                <ApiActionAlert :message="message" />

                <div v-if="!isUtility()" class="grid gap-2">
                    <Label for="version-amount">
                        {{
                            t('Amount (:currency)', { currency: item.currency })
                        }}
                    </Label>
                    <Input
                        id="version-amount"
                        v-model="amountText"
                        inputmode="decimal"
                        autocomplete="off"
                    />
                    <InputError
                        :message="localErrors.amount || errorOf('amount_minor')"
                    />
                </div>

                <SplitRuleField
                    id="version-split"
                    v-model="form.split_rule"
                    :rules="splitRules"
                    :label="t('Split')"
                    :error="form.errors.split_rule"
                />

                <MonthField
                    id="version-from"
                    v-model="monthKey"
                    :label="t('Valid from')"
                    :error="localErrors.month || errorOf('valid_from')"
                />
                <p
                    v-if="isMonthKey(monthKey)"
                    class="text-sm text-muted-foreground"
                >
                    {{
                        t('Starts in :month.', {
                            month: formatMonth(monthKey),
                        })
                    }}
                </p>

                <DialogFooter>
                    <Button
                        type="submit"
                        :disabled="form.processing"
                        data-testid="save-version"
                    >
                        {{ t('Add version') }}
                    </Button>
                </DialogFooter>
            </form>
        </DialogContent>
    </Dialog>
</template>
