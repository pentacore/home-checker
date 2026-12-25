<script setup lang="ts">
import { router, useHttp } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import ContributionFields from '@/components/members/ContributionFields.vue';
import RefusalAlert from '@/components/members/RefusalAlert.vue';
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
import { useMemberLabels } from '@/composables/useMemberLabels';
import { useTranslate } from '@/composables/useTranslate';
import { monthOf } from '@/lib/costs';
import { readContribution } from '@/lib/members';
import type {
    Contribution,
    ContributionProblem,
    MemberRow,
} from '@/lib/members';
import { moneyInputValue } from '@/lib/parseMoneyInput';
import { destroy, update } from '@/routes/member-contributions';
import type { ContributionKind } from '@/typefinder/enums';

/**
 * Sets what a member contributes from a month on, through the API. A change that is planned for later is listed, since it
 * still applies from its own month, and can be taken back.
 */
const props = defineProps<{
    member: MemberRow | null;
    currency: string;
    startMonth: string;
    minMonth?: string;
}>();

const open = defineModel<boolean>('open', { required: true });

const { t } = useTranslate();
const { lineText } = useMemberLabels();
const { message, run, clear } = useApiAction();

const kind = ref<ContributionKind>('share');
const month = ref(props.startMonth);
const amount = ref('');
const income = ref('');
const problems = ref<ContributionProblem[]>([]);

const form = useHttp({});
const removal = useHttp({});

const errorOf = (field: string): string | undefined =>
    (form.errors as Record<string, string | undefined>)[field];

/** The server marks a refusal that an income would mend with this field, which no field here has. */
const lacksIncome = computed(() =>
    [form, removal].some(({ errors }) => 'income' in errors),
);

const errors = computed(() => ({
    kind: errorOf('kind'),
    month: problems.value.includes('month') ? t('Choose a month.') : undefined,
    amount: problems.value.includes('amount')
        ? t('Enter an amount above zero, like 100 or 50,50.')
        : errorOf('amount_minor'),
    income: problems.value.includes('income')
        ? t(
              'Enter an amount like 12 500 or 12500,50, with at most the decimals the currency has.',
          )
        : errorOf('income_minor'),
}));

// The form starts from what applies now. For someone who contributes nothing, from what their role most often does.
watch(open, (isOpen) => {
    if (!isOpen || props.member === null) {
        return;
    }

    const current = props.member.contribution;

    if (current !== null && current.kind !== 'none') {
        kind.value = current.kind;
    } else {
        kind.value = props.member.role === 'manager' ? 'share' : 'fixed';
    }

    amount.value = current?.amount
        ? moneyInputValue(current.amount.minor, current.amount.currency)
        : '';
    month.value = props.startMonth;
    income.value = '';
    problems.value = [];
    clearRefusal();
});

function clearRefusal(): void {
    form.clearErrors();
    removal.clearErrors();
    clear();
}

function save(): void {
    const member = props.member;

    if (member === null) {
        return;
    }

    const contribution = readContribution(
        {
            kind: kind.value,
            month: month.value,
            amount: amount.value,
            income: income.value,
        },
        props.currency,
        member.income_from,
    );
    problems.value = contribution.problems;

    if (!('amounts' in contribution)) {
        return;
    }

    clearRefusal();
    void run(
        () =>
            form
                .transform(() => ({
                    kind: kind.value,
                    ...contribution.amounts,
                }))
                .submit(update({ member: member.id, month: month.value })),
        {
            fields: ['kind', 'amount_minor', 'income_minor'],
            onSuccess: () => {
                open.value = false;
                router.reload();
            },
        },
    );
}

function remove(planned: Contribution): void {
    const member = props.member;

    if (member === null) {
        return;
    }

    clearRefusal();
    void run(
        () =>
            removal.submit(
                destroy({
                    member: member.id,
                    month: monthOf(planned.valid_from),
                }),
            ),
        { onSuccess: () => router.reload() },
    );
}
</script>

<template>
    <Dialog v-model:open="open">
        <DialogContent class="max-h-[calc(100dvh-2rem)] overflow-y-auto">
            <form v-if="member" class="space-y-5" @submit.prevent="save">
                <DialogHeader>
                    <DialogTitle class="px-4 break-words sm:px-0">
                        {{ t('What :name contributes', { name: member.name }) }}
                    </DialogTitle>
                    <DialogDescription>
                        {{
                            t(
                                'It applies from the month you choose. Closed months do not change.',
                            )
                        }}
                    </DialogDescription>
                </DialogHeader>

                <RefusalAlert :message="message" :needs-income="lacksIncome" />

                <section
                    v-if="member.planned.length > 0"
                    class="space-y-2 rounded-lg border p-3"
                    data-testid="planned-contributions"
                >
                    <h3 class="text-sm font-medium">
                        {{ t('Planned changes') }}
                    </h3>
                    <ul class="space-y-1">
                        <li
                            v-for="planned in member.planned"
                            :key="planned.id"
                            class="flex items-center justify-between gap-2 text-sm"
                        >
                            <span class="min-w-0 break-words">
                                {{
                                    lineText({
                                        contribution: planned,
                                        from: monthOf(planned.valid_from),
                                    })
                                }}
                            </span>
                            <Button
                                type="button"
                                variant="ghost"
                                size="sm"
                                :disabled="removal.processing"
                                :data-testid="`remove-planned-${planned.id}`"
                                @click="remove(planned)"
                            >
                                {{ t('Remove') }}
                            </Button>
                        </li>
                    </ul>
                </section>

                <ContributionFields
                    id="contribution"
                    v-model:kind="kind"
                    v-model:month="month"
                    v-model:amount="amount"
                    v-model:income="income"
                    :currency="currency"
                    :income-from="member.income_from"
                    :min-month="minMonth"
                    :errors="errors"
                />

                <DialogFooter>
                    <Button
                        type="submit"
                        :disabled="form.processing"
                        data-testid="save-contribution"
                    >
                        {{ t('Save') }}
                    </Button>
                </DialogFooter>
            </form>
        </DialogContent>
    </Dialog>
</template>
