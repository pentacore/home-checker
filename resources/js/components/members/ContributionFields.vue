<script setup lang="ts">
import { computed } from 'vue';
import MonthField from '@/components/costs/MonthField.vue';
import InputError from '@/components/InputError.vue';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { useMemberLabels } from '@/composables/useMemberLabels';
import { useTranslate } from '@/composables/useTranslate';
import { needsIncome } from '@/lib/members';
import type { ContributionKind } from '@/typefinder/enums';

/**
 * What a member contributes and from which month: with an amount for a fixed contribution, and with an income for a
 * share when the person has none by then.
 */
const props = defineProps<{
    /** The start of the ids, so that two forms on a page do not share any. */
    id: string;
    currency: string;
    /** The first day the member has an income, null without one. */
    incomeFrom: string | null;
    /** The first month that is not closed for good; undefined when none is closed. */
    minMonth?: string;
    errors: Partial<
        Record<'kind' | 'month' | 'amount' | 'income', string | undefined>
    >;
}>();

const kind = defineModel<ContributionKind>('kind', { required: true });
const month = defineModel<string>('month', { required: true });
const amount = defineModel<string>('amount', { required: true });
const income = defineModel<string>('income', { required: true });

const { t } = useTranslate();
const { kindLabel } = useMemberLabels();

const kinds: ContributionKind[] = ['share', 'fixed', 'none'];

const asksIncome = computed(() =>
    needsIncome({ kind: kind.value, month: month.value }, props.incomeFrom),
);

const help = computed(
    () =>
        ({
            share: t(
                'Takes part in the split of every shared cost and transfers their part.',
            ),
            fixed: t(
                'Transfers the same amount every month, which lowers the costs for those who share them.',
            ),
            none: t('Transfers nothing.'),
        })[kind.value],
);
</script>

<template>
    <div class="space-y-5">
        <div class="grid gap-2">
            <Label :for="`${id}-kind`">{{ t('Contribution') }}</Label>
            <Select v-model="kind">
                <SelectTrigger :id="`${id}-kind`" class="w-full">
                    <SelectValue />
                </SelectTrigger>
                <SelectContent>
                    <SelectItem
                        v-for="choice in kinds"
                        :key="choice"
                        :value="choice"
                    >
                        {{ kindLabel(choice) }}
                    </SelectItem>
                </SelectContent>
            </Select>
            <p class="text-sm text-muted-foreground">{{ help }}</p>
            <InputError :message="errors.kind" />
        </div>

        <div v-if="kind === 'fixed'" class="grid gap-2">
            <Label :for="`${id}-amount`">
                {{ t('Amount a month (:currency)', { currency }) }}
            </Label>
            <Input
                :id="`${id}-amount`"
                v-model="amount"
                inputmode="decimal"
                autocomplete="off"
            />
            <InputError :message="errors.amount" />
        </div>

        <MonthField
            :id="`${id}-month`"
            v-model="month"
            :label="t('From month')"
            :min="minMonth"
            :error="errors.month"
        />

        <div v-if="asksIncome" class="grid gap-2">
            <Label :for="`${id}-income`">
                {{ t('Monthly income (:currency)', { currency }) }}
            </Label>
            <Input
                :id="`${id}-income`"
                v-model="income"
                inputmode="decimal"
                autocomplete="off"
            />
            <p class="text-sm text-muted-foreground">
                {{
                    t(
                        'Costs are split by income, and no income is entered from this month.',
                    )
                }}
            </p>
            <InputError :message="errors.income" />
        </div>
    </div>
</template>
