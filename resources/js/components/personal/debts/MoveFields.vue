<script setup lang="ts">
import { computed, watch } from 'vue';
import InputError from '@/components/InputError.vue';
import { Checkbox } from '@/components/ui/checkbox';
import { Label } from '@/components/ui/label';
import { formatMonth } from '@/composables/useFormat';
import { useTranslate } from '@/composables/useTranslate';
import type { LoanInput, MovableDebt } from '@/lib/loans';

/**
 * The debts that become part of a collected one with the loans of the form. Once one is picked it asks which of the loans came
 * from it, when there is more than one.
 */
const props = defineProps<{
    /** The start of the ids. */
    id: string;
    /** Those in the currency of the collected debt. Without any there is nothing to ask. */
    movable: MovableDebt[];
    /** The month the loans start, which is when the debts move. */
    month: string;
    error?: string;
}>();

/** The ids of the debts that move. */
const moves = defineModel<string[]>('moves', { required: true });
const loans = defineModel<LoanInput[]>('loans', { required: true });

const { t } = useTranslate();

const choices = computed(() =>
    props.movable.map((debt) => ({
        ...debt,
        isTooEarly: debt.from > props.month,
    })),
);

/** What was picked may no longer be able to move, by another month or currency. */
watch(choices, (list) => {
    const able = list.filter(({ isTooEarly }) => !isTooEarly);
    const kept = moves.value.filter((id) =>
        able.some((debt) => debt.id === id),
    );

    if (kept.length < moves.value.length) {
        moves.value = kept;
    }
});

function pick(id: string, isPicked: boolean): void {
    moves.value = isPicked
        ? [...moves.value, id]
        : moves.value.filter((other) => other !== id);
}

function mark(key: number, cameWithMove: boolean): void {
    loans.value = loans.value.map((loan) =>
        loan.key === key ? { ...loan, cameWithMove } : loan,
    );
}
</script>

<template>
    <div v-if="movable.length > 0" class="space-y-4" data-testid="moves">
        <fieldset class="space-y-3">
            <legend class="text-sm font-medium">
                {{ t('Move a debt here') }}
            </legend>
            <p class="text-sm text-muted-foreground">
                {{
                    t(
                        'Choose a debt here if it is one of the loans above, or several of them. It then ends when the loans start, so that nothing is counted twice, and can be brought back.',
                    )
                }}
            </p>
            <div
                v-for="debt in choices"
                :key="debt.id"
                class="flex items-start gap-3"
            >
                <Checkbox
                    :id="`${id}-${debt.id}`"
                    :model-value="moves.includes(debt.id)"
                    class="mt-0.5"
                    :disabled="debt.isTooEarly"
                    :aria-describedby="
                        debt.isTooEarly ? `${id}-${debt.id}-from` : undefined
                    "
                    :data-move="debt.name"
                    @update:model-value="pick(debt.id, $event === true)"
                />
                <div class="grid min-w-0 gap-1">
                    <Label
                        :for="`${id}-${debt.id}`"
                        class="min-w-0 leading-snug break-words"
                    >
                        {{ debt.name }}
                    </Label>
                    <p
                        v-if="debt.isTooEarly"
                        :id="`${id}-${debt.id}-from`"
                        class="text-xs text-muted-foreground"
                    >
                        {{
                            t(
                                'Can move from :month, after what is entered on it.',
                                { month: formatMonth(debt.from) },
                            )
                        }}
                    </p>
                </div>
            </div>
        </fieldset>
        <fieldset
            v-if="moves.length > 0 && loans.length > 1"
            class="space-y-3"
            data-testid="came-with-move"
        >
            <legend class="text-sm font-medium">
                {{ t('Which of the loans come from there?') }}
            </legend>
            <div
                v-for="(loan, index) in loans"
                :key="loan.key"
                class="flex items-start gap-3"
            >
                <Checkbox
                    :id="`${id}-loan-${loan.key}`"
                    :model-value="loan.cameWithMove"
                    class="mt-0.5"
                    @update:model-value="mark(loan.key, $event === true)"
                />
                <Label
                    :for="`${id}-loan-${loan.key}`"
                    class="min-w-0 leading-snug break-words"
                >
                    {{
                        loan.name.trim() ||
                        t('Loan :number', { number: index + 1 })
                    }}
                </Label>
            </div>
        </fieldset>
        <InputError :message="error" />
    </div>
</template>
