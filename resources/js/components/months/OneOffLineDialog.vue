<script setup lang="ts">
import { router, useHttp } from '@inertiajs/vue3';
import { ref, watch } from 'vue';
import ApiActionAlert from '@/components/ApiActionAlert.vue';
import CategorySelect from '@/components/CategorySelect.vue';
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
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { useApiAction } from '@/composables/useApiAction';
import { useTranslate } from '@/composables/useTranslate';
import { changedCategory } from '@/lib/expenses';
import { parseMoneyInput } from '@/lib/parseMoneyInput';
import { store } from '@/routes/month-lines';
import type { SplitRule } from '@/typefinder/enums';
import type { CategoryResource } from '@/typefinder/resources';

/**
 * Adds a one-off line to an open month: a cost that is not one of the recurring ones, such as a present.
 */
const props = defineProps<{
    monthKey: string;
    baseCurrency: string;
    groups: { id: number; name: string }[];
    categories: CategoryResource[];
}>();

const open = defineModel<boolean>('open', { required: true });

const { t } = useTranslate();
const { message, run, clear } = useApiAction();

/** The select needs a value for "no group": the API then lists the line under its default group. */
const noGroup = 'none';

const amountText = ref('');
const savingsText = ref('');
const groupValue = ref(noGroup);
const category = ref<number | null>(null);
const localErrors = ref<{ amount?: string; savings?: string }>({});

const form = useHttp({
    name: '',
    cost_group_id: null as number | null,
    currency: props.baseCurrency,
    amount_minor: 0,
    split_rule: 'equal' as SplitRule,
    occurred_on: `${props.monthKey}-01`,
    from_savings_minor: 0,
    note: '',
}).transform((data) => ({
    ...data,
    note: data.note.trim() === '' ? null : data.note,
    ...changedCategory(category.value, null),
}));

watch(open, (isOpen) => {
    if (!isOpen) {
        return;
    }

    form.reset();
    form.currency = props.baseCurrency;
    form.occurred_on = `${props.monthKey}-01`;
    form.clearErrors();
    amountText.value = '';
    savingsText.value = '';
    groupValue.value = noGroup;
    category.value = null;
    localErrors.value = {};
    clear();
});

function save(): void {
    const amountHelp = t(
        'Enter an amount like 12 500 or 12500,50, with at most the decimals the currency has.',
    );
    const currency = form.currency.trim().toUpperCase();
    const amount = parseMoneyInput(amountText.value, currency);
    const savings =
        savingsText.value.trim() === ''
            ? 0
            : parseMoneyInput(savingsText.value, props.baseCurrency);

    localErrors.value = {
        ...(amount === null ? { amount: amountHelp } : {}),
        ...(savings === null ? { savings: amountHelp } : {}),
    };

    if (amount === null || savings === null) {
        return;
    }

    form.currency = currency;
    form.amount_minor = amount;
    form.from_savings_minor = savings;
    form.cost_group_id =
        groupValue.value === noGroup ? null : Number(groupValue.value);

    void run(() => form.submit(store({ month: props.monthKey })), {
        fields: [
            'name',
            'cost_group_id',
            'currency',
            'amount_minor',
            'split_rule',
            'occurred_on',
            'from_savings_minor',
            'note',
            'category_id',
        ],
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
                    <DialogTitle>{{ t('Add a one-off line') }}</DialogTitle>
                    <DialogDescription>
                        {{
                            t(
                                'A cost that is not one of the recurring ones, such as a present.',
                            )
                        }}
                    </DialogDescription>
                </DialogHeader>

                <ApiActionAlert :message="message" />

                <div class="grid gap-2">
                    <Label for="one-off-name">{{ t('Name') }}</Label>
                    <Input
                        id="one-off-name"
                        v-model="form.name"
                        autocomplete="off"
                        maxlength="255"
                    />
                    <InputError :message="form.errors.name" />
                </div>

                <div class="grid gap-2">
                    <Label for="one-off-group">{{ t('Group') }}</Label>
                    <Select v-model="groupValue">
                        <SelectTrigger id="one-off-group" class="w-full">
                            <SelectValue />
                        </SelectTrigger>
                        <SelectContent>
                            <SelectItem :value="noGroup">
                                {{ t('No group (listed under Övrigt)') }}
                            </SelectItem>
                            <SelectItem
                                v-for="group in groups"
                                :key="group.id"
                                :value="String(group.id)"
                            >
                                {{ group.name }}
                            </SelectItem>
                        </SelectContent>
                    </Select>
                    <InputError :message="form.errors.cost_group_id" />
                </div>

                <CategorySelect
                    id="one-off-category"
                    v-model="category"
                    :categories="categories"
                    :error="
                        (form.errors as Record<string, string | undefined>)
                            .category_id
                    "
                />

                <div class="grid gap-4 sm:grid-cols-[1fr_6rem]">
                    <div class="grid gap-2">
                        <Label for="one-off-amount">{{ t('Amount') }}</Label>
                        <Input
                            id="one-off-amount"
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
                    <div class="grid gap-2">
                        <Label for="one-off-currency">
                            {{ t('Currency') }}
                        </Label>
                        <Input
                            id="one-off-currency"
                            v-model="form.currency"
                            autocomplete="off"
                            maxlength="3"
                            class="uppercase"
                        />
                        <InputError :message="form.errors.currency" />
                    </div>
                </div>

                <div class="grid gap-2">
                    <Label for="one-off-split">{{ t('Split') }}</Label>
                    <Select v-model="form.split_rule">
                        <SelectTrigger id="one-off-split" class="w-full">
                            <SelectValue />
                        </SelectTrigger>
                        <SelectContent>
                            <SelectItem value="equal">
                                {{ t('Equal shares') }}
                            </SelectItem>
                            <SelectItem value="income_share">
                                {{ t('By income') }}
                            </SelectItem>
                        </SelectContent>
                    </Select>
                    <InputError :message="form.errors.split_rule" />
                </div>

                <div class="grid gap-2">
                    <Label for="one-off-day">{{ t('Day') }}</Label>
                    <Input
                        id="one-off-day"
                        v-model="form.occurred_on"
                        type="date"
                    />
                    <InputError :message="form.errors.occurred_on" />
                </div>

                <div class="grid gap-2">
                    <Label for="one-off-savings">
                        {{
                            t('From savings (:currency)', {
                                currency: baseCurrency,
                            })
                        }}
                    </Label>
                    <Input
                        id="one-off-savings"
                        v-model="savingsText"
                        inputmode="decimal"
                        autocomplete="off"
                        placeholder="0"
                    />
                    <InputError
                        :message="
                            localErrors.savings ||
                            form.errors.from_savings_minor
                        "
                    />
                </div>

                <div class="grid gap-2">
                    <Label for="one-off-note">{{ t('Note') }}</Label>
                    <Input
                        id="one-off-note"
                        v-model="form.note"
                        autocomplete="off"
                        maxlength="1000"
                    />
                    <InputError :message="form.errors.note" />
                </div>

                <DialogFooter>
                    <Button type="submit" :disabled="form.processing">
                        {{ t('Add line') }}
                    </Button>
                </DialogFooter>
            </form>
        </DialogContent>
    </Dialog>
</template>
