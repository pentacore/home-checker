<script setup lang="ts">
import { computed } from 'vue';
import MonthField from '@/components/costs/MonthField.vue';
import TextField from '@/components/mortgage/TextField.vue';
import ChoiceField from '@/components/personal/ChoiceField.vue';
import BelowMinimums from '@/components/personal/debts/BelowMinimums.vue';
import type { MoneyAmount } from '@/composables/useFormat';
import { useTranslate } from '@/composables/useTranslate';
import { hasAmount, wayLabel, waysFor } from '@/lib/debts';
import type { DebtInterval, PlanInput } from '@/lib/debts';
import { parseMoneyInput } from '@/lib/parseMoneyInput';
import { intervalLabel } from '@/lib/personal';
import type { DebtKind } from '@/typefinder/enums';

/**
 * How a debt is paid, with only the questions that its kind and the chosen way have: a card its new purchases, a quarterly
 * payment its next month. For collected loans it says when the amount is less than they want together.
 */
const props = defineProps<{
    /** The start of the ids. */
    id: string;
    kind: DebtKind;
    currency: string;
    /** The first of the coming due months is that of a new debt, or the next of one there is. */
    dueLabel: string;
    errors: Record<string, string | undefined>;
    /** Whether every quarter is a choice. */
    asksInterval: boolean;
    /** What the lowest amounts of collected loans come to; none for another kind. */
    minimums?: MoneyAmount | null;
}>();

const input = defineModel<PlanInput>({ required: true });

const { t } = useTranslate();

const INTERVALS: DebtInterval[] = ['month', 'quarter'];

function set<K extends keyof PlanInput>(field: K, value: PlanInput[K]): void {
    input.value = { ...input.value, [field]: value };
}

const isCollected = computed(() => props.kind === 'collected');

const amountLabel = computed(
    () =>
        ({
            same: t('Payment each time (:currency)', {
                currency: props.currency,
            }),
            straight: t('Amortisation each time (:currency)', {
                currency: props.currency,
            }),
            full: '',
            lowest: t('At least (:currency)', { currency: props.currency }),
            minimum: '',
        })[input.value.way],
);

const wayHint = computed(
    () =>
        ({
            same: isCollected.value
                ? t(
                      'One sum for all the loans together. It stays the same when one of them is paid off.',
                  )
                : t('The same sum each time, with interest and any fee in it.'),
            straight: t(
                'The same amortisation each time. Interest and any fee come on top, so the payment gets smaller.',
            ),
            full: t('All that is owed, each month.'),
            lowest: t('A percent of the bill, but never less than an amount.'),
            minimum: t(
                'The lowest amount of each loan, added together. The payment gets smaller each time one of them is paid off.',
            ),
        })[input.value.way],
);
const amountMinor = computed(() =>
    parseMoneyInput(input.value.amount, props.currency),
);
</script>

<template>
    <div class="space-y-2">
        <ChoiceField
            :id="`${id}-way`"
            :model-value="input.way"
            :label="t('How it is paid')"
            :choices="
                waysFor(kind).map((way) => ({
                    value: way,
                    label: wayLabel(t, way, kind),
                }))
            "
            :error="errors.way"
            @update:model-value="set('way', $event)"
        />
        <p class="text-sm text-muted-foreground">{{ wayHint }}</p>
    </div>

    <TextField
        v-if="input.way === 'lowest'"
        :id="`${id}-percent`"
        :model-value="input.percent"
        :label="t('Percent of the bill')"
        inputmode="decimal"
        :error="errors.lowest_percent"
        @update:model-value="set('percent', $event)"
    />
    <div v-if="hasAmount(input.way)" class="space-y-2">
        <TextField
            :id="`${id}-amount`"
            :model-value="input.amount"
            :label="amountLabel"
            inputmode="decimal"
            :error="errors.amount_minor"
            @update:model-value="set('amount', $event)"
        />
        <BelowMinimums
            v-if="isCollected"
            :amount="amountMinor"
            :minimums="minimums ?? null"
        />
    </div>

    <template v-if="kind !== 'card' && !isCollected && asksInterval">
        <ChoiceField
            :id="`${id}-interval`"
            :model-value="input.interval"
            :label="t('How often')"
            :choices="
                INTERVALS.map((value) => ({
                    value,
                    label: intervalLabel(t, value),
                }))
            "
            :error="errors.interval"
            @update:model-value="set('interval', $event)"
        />
        <div v-if="input.interval === 'quarter'" class="space-y-2">
            <MonthField
                :id="`${id}-due`"
                :model-value="input.dueFrom"
                :label="dueLabel"
                :error="errors.due_from"
                @update:model-value="set('dueFrom', $event)"
            />
            <p class="text-sm text-muted-foreground">
                {{ t('Then every third month after it.') }}
            </p>
        </div>
    </template>

    <TextField
        v-if="kind === 'card'"
        :id="`${id}-purchases`"
        :model-value="input.purchases"
        :label="t('New purchases each month (:currency)', { currency })"
        inputmode="decimal"
        :hint="
            t(
                'About what you will buy with the card. With 0, everything is counted without new purchases.',
            )
        "
        :error="errors.purchases_minor"
        @update:model-value="set('purchases', $event)"
    />
</template>
