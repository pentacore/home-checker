<script setup lang="ts">
import { router, useHttp } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import ApiActionAlert from '@/components/ApiActionAlert.vue';
import MonthField from '@/components/costs/MonthField.vue';
import PlanFields from '@/components/personal/debts/PlanFields.vue';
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
import { formatDecimal, formatMonth } from '@/composables/useFormat';
import { useTranslate } from '@/composables/useTranslate';
import { isMonthKey } from '@/lib/costs';
import { dueSuggestion, hasAmount, planInForce, readPlan } from '@/lib/debts';
import type { Debt, DebtInterval, PlanInput } from '@/lib/debts';
import { moneyInputValue } from '@/lib/parseMoneyInput';
import { showFieldError } from '@/lib/showFieldError';
import { store } from '@/routes/personal-debt-plans';

/**
 * Another way of paying a debt from a month on: all there is to say of it, where trying one changes only the amount. A
 * quarterly payment keeps its months until another is chosen, and payments entered for later months stay.
 */
const props = defineProps<{ debt: Debt; currentMonth: string }>();

const open = defineModel<boolean>('open', { required: true });
const emit = defineEmits<{ saved: [] }>();

const { t } = useTranslate();
const { message, run, clear } = useApiAction();

const localErrors = ref<Record<string, string>>({});
const formElement = ref<HTMLFormElement | null>(null);

let body: Record<string, unknown> = {};
const form = useHttp({}).transform(() => body);

const errorOf = (field: string): string | undefined =>
    localErrors.value[field] ??
    (form.errors as Record<string, string | undefined>)[field];

const from = ref('');
const input = ref<PlanInput>({
    way: 'same',
    amount: '',
    percent: '',
    interval: 'month',
    dueFrom: '',
    purchases: '',
});
/** The due month that was suggested last: another one is the person's own choice, and stays. */
const suggested = ref('');

/** A card and collected loans are always paid every month. */
const asksInterval = computed(
    () => props.debt.kind !== 'card' && props.debt.kind !== 'collected',
);

const later = computed(() =>
    props.debt.plans
        .filter((plan) => plan.from > from.value)
        .map((plan) => formatMonth(plan.from))
        .join(', '),
);

watch(open, (isOpen) => {
    if (!isOpen) {
        return;
    }

    const { debt } = props;
    const start = debt.counted_from ?? props.currentMonth;
    const plan = planInForce(debt.plans, start);
    const interval = (plan?.interval ?? 'month') as DebtInterval;

    from.value = start;
    suggested.value = dueSuggestion(debt, start, interval);
    input.value = {
        way: plan?.way ?? 'same',
        amount:
            plan && hasAmount(plan.way)
                ? moneyInputValue(plan.amount.minor, debt.currency)
                : '',
        percent: plan?.lowest_percent ? formatDecimal(plan.lowest_percent) : '',
        interval,
        dueFrom: suggested.value,
        purchases: moneyInputValue(plan?.purchases.minor ?? 0, debt.currency),
    };
    localErrors.value = {};
    form.clearErrors();
    clear();
});

watch([from, () => input.value.interval], ([start, interval]) => {
    if (!isMonthKey(start)) {
        return;
    }

    const isChosen =
        interval === 'quarter' && input.value.dueFrom !== suggested.value;

    suggested.value = dueSuggestion(props.debt, start, interval);

    if (!isChosen) {
        input.value = { ...input.value, dueFrom: suggested.value };
    }
});

async function save(): Promise<void> {
    if (form.processing) {
        return;
    }

    const read = readPlan(t, props.debt.kind, props.debt.currency, input.value);
    const errors: Record<string, string> = {
        ...read.errors,
        ...(isMonthKey(from.value) ? {} : { from: t('Choose a month.') }),
    };

    localErrors.value = errors;

    if (Object.keys(errors).length > 0) {
        await showFieldError(formElement.value);

        return;
    }

    body = { from: from.value, ...read.body };

    const saved = await run(() => form.submit(store({ debt: props.debt.id })), {
        fields: [
            'from',
            'way',
            ...(hasAmount(input.value.way) ? ['amount_minor'] : []),
            ...(input.value.way === 'lowest' ? ['lowest_percent'] : []),
            ...(props.debt.kind === 'card' ? ['purchases_minor'] : []),
            ...(asksInterval.value ? ['interval'] : []),
            ...(input.value.interval === 'quarter' ? ['due_from'] : []),
        ],
        onSuccess: () => {
            open.value = false;
            // The button that was used may be gone by then.
            router.reload({ onSuccess: () => emit('saved') });
        },
    });

    if (!saved) {
        await showFieldError(formElement.value);
    }
}
</script>

<template>
    <Dialog v-model:open="open">
        <DialogContent class="max-h-[calc(100dvh-2rem)] overflow-y-auto">
            <form
                v-if="open"
                ref="formElement"
                class="space-y-5"
                @submit.prevent="save"
            >
                <DialogHeader>
                    <DialogTitle class="px-4 break-words sm:px-0">
                        {{ t('New payment of :name', { name: debt.name }) }}
                    </DialogTitle>
                    <DialogDescription>
                        {{
                            t(
                                'It counts from the month you choose. What you paid before it does not change.',
                            )
                        }}
                    </DialogDescription>
                </DialogHeader>

                <ApiActionAlert :message="message" reveal />

                <MonthField
                    id="plan-from"
                    v-model="from"
                    :label="t('Counts from')"
                    :error="errorOf('from')"
                />
                <PlanFields
                    id="plan"
                    v-model="input"
                    :kind="debt.kind"
                    :currency="debt.currency"
                    :due-label="t('Next payment')"
                    :asks-interval="asksInterval"
                    :minimums="debt.minimums"
                    :errors="{
                        way: errorOf('way'),
                        amount_minor: errorOf('amount_minor'),
                        lowest_percent: errorOf('lowest_percent'),
                        interval: errorOf('interval'),
                        due_from: errorOf('due_from'),
                        purchases_minor: errorOf('purchases_minor'),
                    }"
                />
                <p
                    v-if="later"
                    class="text-sm break-words text-amber-700 dark:text-amber-300"
                    data-testid="later-plans"
                >
                    {{
                        t(
                            'You have also entered payments from: :months. They stay, and take over then.',
                            { months: later },
                        )
                    }}
                </p>

                <DialogFooter>
                    <Button
                        type="submit"
                        :disabled="form.processing"
                        data-testid="save-plan"
                    >
                        {{ t('Save') }}
                    </Button>
                </DialogFooter>
            </form>
        </DialogContent>
    </Dialog>
</template>
