<script setup lang="ts">
import { useHttp } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import ApiActionAlert from '@/components/ApiActionAlert.vue';
import TextField from '@/components/mortgage/TextField.vue';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
    DialogTrigger,
} from '@/components/ui/dialog';
import { useApiAction } from '@/composables/useApiAction';
import { formatMoney } from '@/composables/useFormat';
import { useLatestAnswer } from '@/composables/useLatestAnswer';
import { useTranslate } from '@/composables/useTranslate';
import { readInstalment } from '@/lib/loans';
import type { InstalmentBody, UsedInstalment } from '@/lib/loans';
import { moneyInputValue } from '@/lib/parseMoneyInput';
import { show } from '@/routes/personal-debt-instalment';
import type { WrappedResource } from '@/typefinder/helpers';
import type { PersonalLoanInstalmentResource } from '@/typefinder/resources';

/**
 * A button that opens a dialog of its own, on top of the one it is in: the lowest amount of a loan, worked out from what the
 * lender does show. The server is asked as the person types and nothing is stored. "Use" gives the figures to the form.
 */
const props = defineProps<{
    /** The start of the ids. */
    id: string;
    currency: string;
    /** The interest as it is typed in the form. */
    percent: string;
    /** Whether the form has what is left to pay, which is worked out from the payments made. */
    asksPaid?: boolean;
}>();

const emit = defineEmits<{ use: [figures: UsedInstalment] }>();

const { t } = useTranslate();
const { message, run, clear: clearMessage } = useApiAction();

const open = ref(false);
const original = ref('');
const interest = ref('');
const months = ref('');
const paid = ref('');

const localErrors = ref<Record<string, string>>({});

let body: InstalmentBody | null = null;
const form = useHttp({}).transform(() => body ?? {});

const errorOf = (field: string): string | undefined =>
    localErrors.value[field] ??
    (form.errors as Record<string, string | undefined>)[field];

/** The figures with what they were worked out from: something else may be typed by now. */
type Answer = {
    figures: PersonalLoanInstalmentResource;
    question: InstalmentBody;
};

const { answer, isAsking, request, clear } = useLatestAnswer<
    InstalmentBody,
    Answer
>(async (asked, isLatest) => {
    let given: Answer | null = null;

    await run(
        async () => {
            // It may have waited for another call, and something else been typed since.
            if (!isLatest()) {
                return null;
            }

            body = asked;
            const answered = (await form.submit(show())) as
                | WrappedResource<PersonalLoanInstalmentResource>
                | undefined;

            if (answered !== undefined) {
                given = { figures: answered.data, question: asked };
            }

            return answered;
        },
        {
            fields: ['original_minor', 'percent', 'months', 'paid'],
            isReading: true,
        },
    );

    // What was wrong with something else that was typed.
    if (!isLatest()) {
        form.clearErrors();
        clearMessage();
    }

    return given;
});

const isAnswered = computed(() => answer.value !== null && !isAsking.value);
/** What is left to pay, only when the payments made are among what it was worked out from; else it would be all of the loan. */
const left = computed(() =>
    answer.value?.question.paid === undefined
        ? null
        : answer.value.figures.left,
);

watch(open, (isOpen) => {
    if (isOpen) {
        original.value = '';
        interest.value = props.percent;
        months.value = '';
        paid.value = '';
        localErrors.value = {};
        form.clearErrors();
        clearMessage();
    }

    clear();
});

watch([original, interest, months, paid], () => {
    const read = readInstalment(t, props.currency, {
        original: original.value,
        percent: interest.value,
        months: months.value,
        paid: paid.value,
    });

    localErrors.value = read.errors;
    form.clearErrors();
    clearMessage();

    if (read.body === null) {
        clear();
    } else {
        request(read.body);
    }
});

function use(): void {
    if (answer.value === null || isAsking.value) {
        return;
    }

    const { monthly } = answer.value.figures;

    emit('use', {
        percent: interest.value,
        minimum: moneyInputValue(monthly.minor, monthly.currency),
        balance:
            left.value === null
                ? null
                : moneyInputValue(left.value.minor, left.value.currency),
    });
    open.value = false;
}
</script>

<template>
    <Dialog v-model:open="open">
        <DialogTrigger as-child>
            <Button
                type="button"
                variant="outline"
                size="sm"
                class="justify-self-start"
                :aria-label="t('Work out the lowest amount')"
                data-testid="work-out"
            >
                {{ t('Work out') }}
            </Button>
        </DialogTrigger>
        <DialogContent class="max-h-[calc(100dvh-2rem)] overflow-y-auto">
            <form class="min-w-0 space-y-5" @submit.prevent="use">
                <DialogHeader>
                    <DialogTitle class="px-4 break-words sm:px-0">
                        {{ t('Work out the lowest amount') }}
                    </DialogTitle>
                    <DialogDescription>
                        {{
                            t(
                                'Use the nominal interest, not the effective one. The lender may round in another way or add fees.',
                            )
                        }}
                    </DialogDescription>
                </DialogHeader>

                <ApiActionAlert :message="message" reveal />

                <div class="grid gap-4 sm:grid-cols-2">
                    <TextField
                        :id="`${id}-original`"
                        v-model="original"
                        class="content-start"
                        :label="t('Original amount')"
                        inputmode="decimal"
                        :error="errorOf('original_minor')"
                    />
                    <TextField
                        :id="`${id}-interest`"
                        v-model="interest"
                        class="content-start"
                        :label="t('Interest (%)')"
                        inputmode="decimal"
                        :error="errorOf('percent')"
                    />
                    <TextField
                        :id="`${id}-months`"
                        v-model="months"
                        class="content-start"
                        :label="t('Repayment time, months')"
                        inputmode="numeric"
                        :error="errorOf('months')"
                    />
                    <TextField
                        v-if="asksPaid"
                        :id="`${id}-paid`"
                        v-model="paid"
                        class="content-start"
                        :label="t('Payments made (optional)')"
                        inputmode="numeric"
                        :error="errorOf('paid')"
                    />
                </div>

                <div
                    role="status"
                    :aria-busy="isAsking"
                    class="rounded-lg bg-muted/50 p-3 text-sm transition-opacity"
                    :class="{ 'opacity-50': isAsking }"
                    data-testid="instalment"
                >
                    <p class="break-words">
                        {{ t('Lowest amount') }}:
                        <span class="font-medium" data-testid="monthly">
                            {{
                                answer
                                    ? t(':amount per month', {
                                          amount: formatMoney(
                                              answer.figures.monthly,
                                          ),
                                      })
                                    : '–'
                            }}
                        </span>
                    </p>
                    <p v-if="left" class="break-words">
                        {{ t('Left to pay') }}:
                        <span class="font-medium" data-testid="left-to-pay">
                            {{ formatMoney(left) }}
                        </span>
                    </p>
                </div>

                <DialogFooter>
                    <Button
                        type="submit"
                        :disabled="!isAnswered"
                        data-testid="use-instalment"
                    >
                        {{ t('Use') }}
                    </Button>
                </DialogFooter>
            </form>
        </DialogContent>
    </Dialog>
</template>
