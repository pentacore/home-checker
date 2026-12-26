<script setup lang="ts">
import { router, useHttp } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import ApiActionAlert from '@/components/ApiActionAlert.vue';
import CategorySelect from '@/components/CategorySelect.vue';
import MonthField from '@/components/costs/MonthField.vue';
import PaidMonthAfterField from '@/components/costs/PaidMonthAfterField.vue';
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
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { useApiAction } from '@/composables/useApiAction';
import { useTranslate } from '@/composables/useTranslate';
import { firstOfMonth, isMonthKey } from '@/lib/costs';
import { changedCategory } from '@/lib/expenses';
import { parseMoneyInput } from '@/lib/parseMoneyInput';
import { store } from '@/routes/cost-items';
import type { SplitRule } from '@/typefinder/enums';
import type {
    CategoryResource,
    CostGroupResource,
} from '@/typefinder/resources';

/**
 * Adds a recurring cost together with its first version: what it costs and how it is split from a month on. A
 * utility takes no amount; its amount comes from the readings on the utilities page.
 */
const props = defineProps<{
    /** The split rules the server knows. */
    splitRules: SplitRule[];
    groups: CostGroupResource[];
    categories: CategoryResource[];
    baseCurrency: string;
    currentMonth: string;
    /** The group the cost is added to when the dialog opens. */
    groupId: number | null;
}>();

const open = defineModel<boolean>('open', { required: true });

type Kind = 'fixed' | 'electricity' | 'metered';

const { t } = useTranslate();
const { message, run, clear } = useApiAction();

const groupValue = ref('');
const kind = ref<Kind>('fixed');
const amountText = ref('');
const category = ref<number | null>(null);
const monthKey = ref(props.currentMonth);
const localErrors = ref<{
    name?: string;
    group?: string;
    currency?: string;
    unit?: string;
    amount?: string;
    month?: string;
}>({});

const form = useHttp({
    name: '',
    currency: props.baseCurrency,
    utility_unit: '',
    split_rule: 'equal' as SplitRule,
    paid_month_after: false,
});

/** The API's error for a field, which the form's own data may not have. */
const errorOf = (field: string): string | undefined =>
    (form.errors as Record<string, string | undefined>)[field];

const isUtility = computed(() => kind.value !== 'fixed');
const group = computed(() =>
    props.groups.find((candidate) => String(candidate.id) === groupValue.value),
);

watch(open, (isOpen) => {
    if (!isOpen) {
        return;
    }

    const start =
        props.groups.find((candidate) => candidate.id === props.groupId) ??
        props.groups[0];

    form.reset();
    form.currency = props.baseCurrency;
    form.clearErrors();
    groupValue.value = start ? String(start.id) : '';
    form.split_rule = start?.default_split_rule ?? 'equal';
    kind.value = 'fixed';
    amountText.value = '';
    category.value = null;
    monthKey.value = props.currentMonth;
    localErrors.value = {};
    clear();
});

// A new cost starts from the split of its group, which the person can change.
watch(group, (chosen) => {
    if (chosen) {
        form.split_rule = chosen.default_split_rule;
    }
});

const fields = [
    'name',
    'cost_group_id',
    'currency',
    'utility_kind',
    'utility_unit',
    'paid_month_after',
    'amount_minor',
    'split_rule',
    'valid_from',
    'category_id',
];

function save(): void {
    const currency = form.currency.trim().toUpperCase();
    const amount = isUtility.value
        ? 0
        : parseMoneyInput(amountText.value, currency);

    localErrors.value = {
        ...(form.name.trim() === ''
            ? { name: t('Give the cost a name.') }
            : {}),
        ...(group.value === undefined ? { group: t('Choose a group.') } : {}),
        ...(/^[A-Z]{3}$/.test(currency)
            ? {}
            : { currency: t('Enter a currency code like SEK.') }),
        ...(kind.value === 'metered' && form.utility_unit.trim() === ''
            ? { unit: t('Say what the supply is measured in, such as m³.') }
            : {}),
        ...(amount === null
            ? {
                  amount: t(
                      'Enter an amount like 12 500 or 12500,50, with at most the decimals the currency has.',
                  ),
              }
            : {}),
        ...(isMonthKey(monthKey.value) ? {} : { month: t('Choose a month.') }),
    };

    if (
        Object.keys(localErrors.value).length > 0 ||
        group.value === undefined
    ) {
        return;
    }

    const chosen = group.value;

    form.name = form.name.trim();
    form.currency = currency;

    void run(
        () =>
            form
                .transform((data) => ({
                    name: data.name,
                    cost_group_id: chosen.id,
                    currency: data.currency,
                    split_rule: data.split_rule,
                    valid_from: firstOfMonth(monthKey.value),
                    ...changedCategory(category.value, null),
                    ...(isUtility.value
                        ? {
                              utility_kind: kind.value,
                              paid_month_after: data.paid_month_after,
                          }
                        : { amount_minor: amount }),
                    ...(kind.value === 'metered'
                        ? { utility_unit: data.utility_unit.trim() }
                        : {}),
                }))
                .submit(store()),
        {
            fields,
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
                    <DialogTitle>{{ t('Add a cost') }}</DialogTitle>
                    <DialogDescription>
                        {{
                            t(
                                'A recurring cost, with what it costs and how it is split from a month on. Later changes are added as new versions.',
                            )
                        }}
                    </DialogDescription>
                </DialogHeader>

                <ApiActionAlert :message="message" />

                <div class="grid gap-2">
                    <Label for="item-name">{{ t('Name') }}</Label>
                    <Input
                        id="item-name"
                        v-model="form.name"
                        autocomplete="off"
                        maxlength="255"
                    />
                    <InputError
                        :message="localErrors.name || form.errors.name"
                    />
                </div>

                <div class="grid gap-2">
                    <Label for="item-group">{{ t('Group') }}</Label>
                    <Select v-model="groupValue">
                        <SelectTrigger id="item-group" class="w-full">
                            <SelectValue />
                        </SelectTrigger>
                        <SelectContent>
                            <SelectItem
                                v-for="candidate in groups"
                                :key="candidate.id"
                                :value="String(candidate.id)"
                            >
                                {{ candidate.name }}
                            </SelectItem>
                        </SelectContent>
                    </Select>
                    <InputError
                        :message="localErrors.group || errorOf('cost_group_id')"
                    />
                </div>

                <CategorySelect
                    id="item-category"
                    v-model="category"
                    :categories="categories"
                    :error="errorOf('category_id')"
                />

                <div class="grid gap-2">
                    <Label for="item-kind">{{ t('Kind') }}</Label>
                    <Select v-model="kind">
                        <SelectTrigger id="item-kind" class="w-full">
                            <SelectValue />
                        </SelectTrigger>
                        <SelectContent>
                            <SelectItem value="fixed">
                                {{ t('Fixed amount') }}
                            </SelectItem>
                            <SelectItem value="electricity">
                                {{ t('Electricity, from readings') }}
                            </SelectItem>
                            <SelectItem value="metered">
                                {{ t('Metered supply, from readings') }}
                            </SelectItem>
                        </SelectContent>
                    </Select>
                    <InputError :message="errorOf('utility_kind')" />
                </div>

                <div v-if="kind === 'metered'" class="grid gap-2">
                    <Label for="item-unit">{{ t('Unit') }}</Label>
                    <Input
                        id="item-unit"
                        v-model="form.utility_unit"
                        autocomplete="off"
                        maxlength="32"
                        placeholder="m³"
                    />
                    <InputError
                        :message="localErrors.unit || form.errors.utility_unit"
                    />
                </div>

                <PaidMonthAfterField
                    v-if="isUtility"
                    id="item-paid-month-after"
                    v-model="form.paid_month_after"
                    :error="form.errors.paid_month_after"
                />

                <div class="grid gap-4 sm:grid-cols-[1fr_6rem]">
                    <div v-if="!isUtility" class="grid gap-2">
                        <Label for="item-amount">{{ t('Amount') }}</Label>
                        <Input
                            id="item-amount"
                            v-model="amountText"
                            inputmode="decimal"
                            autocomplete="off"
                        />
                        <InputError
                            :message="
                                localErrors.amount || errorOf('amount_minor')
                            "
                        />
                    </div>
                    <p v-else class="self-center text-sm text-muted-foreground">
                        {{
                            t(
                                'The amount of a utility comes from its readings, saved on the utilities page.',
                            )
                        }}
                    </p>
                    <div class="grid gap-2">
                        <Label for="item-currency">{{ t('Currency') }}</Label>
                        <Input
                            id="item-currency"
                            v-model="form.currency"
                            autocomplete="off"
                            maxlength="3"
                            class="uppercase"
                        />
                        <InputError
                            :message="
                                localErrors.currency || form.errors.currency
                            "
                        />
                    </div>
                </div>

                <SplitRuleField
                    id="item-split"
                    v-model="form.split_rule"
                    :rules="splitRules"
                    :label="t('Split')"
                    :error="form.errors.split_rule"
                />

                <MonthField
                    id="item-from"
                    v-model="monthKey"
                    :label="t('Valid from')"
                    :error="localErrors.month || errorOf('valid_from')"
                />

                <DialogFooter>
                    <Button
                        type="submit"
                        :disabled="form.processing"
                        data-testid="save-item"
                    >
                        {{ t('Add cost') }}
                    </Button>
                </DialogFooter>
            </form>
        </DialogContent>
    </Dialog>
</template>
