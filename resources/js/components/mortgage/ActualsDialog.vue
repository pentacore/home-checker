<script setup lang="ts">
import { router, useHttp } from '@inertiajs/vue3';
import { Pencil, Trash2 } from '@lucide/vue';
import { ref, watch } from 'vue';
import ApiActionAlert from '@/components/ApiActionAlert.vue';
import TextField from '@/components/mortgage/TextField.vue';
import { Alert, AlertDescription } from '@/components/ui/alert';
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
import { formatMoney, formatMonth } from '@/composables/useFormat';
import { useTranslate } from '@/composables/useTranslate';
import { isMonthKey, monthOf } from '@/lib/costs';
import { moneyInputValue, parseMoneyInput } from '@/lib/parseMoneyInput';
import { destroy, index, update } from '@/routes/mortgage-actuals';
import type {
    MortgageActualResource,
    MortgagePartResource,
} from '@/typefinder/resources';

/**
 * The bank's real figures for a loan part, month by month. A month with an actual uses the bank's interest and
 * amortisation instead of the calculation, and the balance carries on from it. Saving a month that has one replaces
 * it. Only open months of the forecast follow the figures; a month you have closed keeps the cost line it closed with.
 */
const props = defineProps<{
    part: MortgagePartResource | null;
    currency: string;
    currentMonth: string;
}>();

const open = defineModel<boolean>('open', { required: true });

const { t } = useTranslate();
const { message, run, clear } = useApiAction();

const actuals = ref<MortgageActualResource[]>([]);
const loaded = ref(false);
const month = ref('');
const interestText = ref('');
const amortisationText = ref('');
const note = ref('');
const errors = ref<Record<string, string>>({});
const confirming = ref<string | null>(null);

const form = useHttp({});
const list = useHttp({});

const errorOf = (field: string): string | undefined =>
    errors.value[field] ||
    (form.errors as Record<string, string | undefined>)[field];

async function load(): Promise<void> {
    const part = props.part;

    if (part === null) {
        return;
    }

    await run(
        async () => {
            const body = (await list.submit(index({ part }))) as
                | { data: MortgageActualResource[] }
                | undefined;

            if (body !== undefined) {
                actuals.value = body.data;
                loaded.value = true;
            }

            return body;
        },
        { isReading: true },
    );
}

watch(open, (isOpen) => {
    if (!isOpen || props.part === null) {
        return;
    }

    actuals.value = [];
    loaded.value = false;
    month.value = props.currentMonth;
    interestText.value = '';
    amortisationText.value = '';
    note.value = '';
    errors.value = {};
    confirming.value = null;
    form.clearErrors();
    clear();
    void load();
});

/** Puts a saved month in the form, to replace it. */
function edit(actual: MortgageActualResource): void {
    month.value = actual.month;
    interestText.value = moneyInputValue(actual.interest.minor, props.currency);
    amortisationText.value = moneyInputValue(
        actual.amortisation.minor,
        props.currency,
    );
    note.value = actual.note ?? '';
    errors.value = {};
    clear();
}

function save(): void {
    const part = props.part;

    if (part === null) {
        return;
    }

    const found: Record<string, string> = {};
    const interest = parseMoneyInput(interestText.value, props.currency);
    const amortisation = parseMoneyInput(
        amortisationText.value,
        props.currency,
    );
    const moneyError = t(
        'Enter an amount like 12 500 or 12500,50, with at most the decimals the currency has.',
    );

    if (!isMonthKey(month.value) || month.value > props.currentMonth) {
        found.month = t('Choose a month that has begun.');
    } else if (month.value < monthOf(part.opening_month)) {
        found.month = t(
            'The part opens in :month, so there is nothing to report before it.',
            {
                month: formatMonth(part.opening_month),
            },
        );
    }

    if (interest === null) {
        found.interest_minor = moneyError;
    }

    if (amortisation === null) {
        found.amortisation_minor = moneyError;
    }

    errors.value = found;

    if (Object.keys(found).length > 0) {
        return;
    }

    void run(
        () =>
            form
                .transform(() => ({
                    interest_minor: interest,
                    amortisation_minor: amortisation,
                    note: note.value.trim() === '' ? null : note.value.trim(),
                }))
                .submit(update({ part, month: month.value })),
        {
            fields: ['month', 'interest_minor', 'amortisation_minor', 'note'],
            onSuccess: () => {
                interestText.value = '';
                amortisationText.value = '';
                note.value = '';
                router.reload();
                void load();
            },
        },
    );
}

function remove(actual: MortgageActualResource): void {
    const part = props.part;

    if (part === null) {
        return;
    }

    void run(() => form.submit(destroy({ part, month: actual.month })), {
        onSuccess: () => {
            confirming.value = null;
            router.reload();
            void load();
        },
    });
}
</script>

<template>
    <Dialog v-model:open="open">
        <DialogContent
            class="max-h-[calc(100dvh-2rem)] overflow-y-auto sm:max-w-2xl"
        >
            <div v-if="part" class="min-w-0 space-y-5">
                <DialogHeader>
                    <DialogTitle class="break-words">
                        {{ t('Bank figures for :name', { name: part.name }) }}
                    </DialogTitle>
                    <DialogDescription>
                        {{
                            t(
                                "Enter what the bank charged and what was amortised for a month. The calculation then uses the bank's figures for that month and carries the balance on from it.",
                            )
                        }}
                    </DialogDescription>
                </DialogHeader>

                <Alert>
                    <AlertDescription>
                        {{
                            t(
                                'Open months follow the bank: the Loan line of a month is set once every loan part has its figures. A month you have closed keeps the cost line it closed with and is never changed from here.',
                            )
                        }}
                    </AlertDescription>
                </Alert>

                <ApiActionAlert :message="message" />

                <form class="space-y-4" @submit.prevent="save">
                    <div class="grid gap-4 sm:grid-cols-3">
                        <TextField
                            id="actual-month"
                            v-model="month"
                            type="month"
                            placeholder="2026-12"
                            :max="currentMonth"
                            :min="monthOf(part.opening_month)"
                            :label="t('Month')"
                            :error="errorOf('month')"
                        />
                        <TextField
                            id="actual-interest"
                            v-model="interestText"
                            inputmode="decimal"
                            :label="t('Interest (:currency)', { currency })"
                            :error="errorOf('interest_minor')"
                        />
                        <TextField
                            id="actual-amortisation"
                            v-model="amortisationText"
                            inputmode="decimal"
                            :label="t('Amortised (:currency)', { currency })"
                            :error="errorOf('amortisation_minor')"
                        />
                    </div>
                    <TextField
                        id="actual-note"
                        v-model="note"
                        :label="t('Note')"
                        :error="errorOf('note')"
                    />
                    <DialogFooter>
                        <Button
                            type="submit"
                            :disabled="form.processing"
                            data-testid="save-actual"
                        >
                            {{ t('Save the bank figures') }}
                        </Button>
                    </DialogFooter>
                </form>

                <div class="space-y-2">
                    <h3 class="text-sm font-medium">{{ t('Saved months') }}</h3>
                    <p v-if="!loaded" class="text-sm text-muted-foreground">
                        {{ t('Loading…') }}
                    </p>
                    <p
                        v-else-if="actuals.length === 0"
                        class="text-sm text-muted-foreground"
                        data-testid="no-actuals"
                    >
                        {{ t('No bank figures yet.') }}
                    </p>
                    <div
                        v-else
                        class="max-h-72 overflow-auto rounded-lg border"
                        tabindex="0"
                        :aria-label="t('Saved months')"
                        data-testid="actuals-table"
                    >
                        <table class="w-full min-w-[30rem] text-sm">
                            <thead class="sticky top-0 bg-background text-left">
                                <tr>
                                    <th class="px-3 py-2 font-medium">
                                        {{ t('Month') }}
                                    </th>
                                    <th
                                        class="px-3 py-2 text-right font-medium"
                                    >
                                        {{ t('Interest') }}
                                    </th>
                                    <th
                                        class="px-3 py-2 text-right font-medium"
                                    >
                                        {{ t('Amortised') }}
                                    </th>
                                    <th class="px-3 py-2">
                                        <span class="sr-only">{{
                                            t('Actions')
                                        }}</span>
                                    </th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr
                                    v-for="actual in actuals"
                                    :key="actual.id"
                                    class="border-t"
                                    :data-actual="actual.month"
                                >
                                    <td class="px-3 py-1.5 whitespace-nowrap">
                                        {{ formatMonth(actual.month) }}
                                    </td>
                                    <td
                                        class="px-3 py-1.5 text-right whitespace-nowrap tabular-nums"
                                    >
                                        {{ formatMoney(actual.interest) }}
                                    </td>
                                    <td
                                        class="px-3 py-1.5 text-right whitespace-nowrap tabular-nums"
                                    >
                                        {{ formatMoney(actual.amortisation) }}
                                    </td>
                                    <td
                                        class="px-3 py-1.5 text-right whitespace-nowrap"
                                    >
                                        <template
                                            v-if="confirming === actual.month"
                                        >
                                            <Button
                                                type="button"
                                                size="sm"
                                                variant="destructive"
                                                :disabled="form.processing"
                                                data-testid="confirm-delete-actual"
                                                @click="remove(actual)"
                                            >
                                                {{ t('Delete') }}
                                            </Button>
                                            <Button
                                                type="button"
                                                size="sm"
                                                variant="ghost"
                                                @click="confirming = null"
                                            >
                                                {{ t('Cancel') }}
                                            </Button>
                                        </template>
                                        <template v-else>
                                            <Button
                                                type="button"
                                                size="icon"
                                                variant="ghost"
                                                :aria-label="
                                                    t(
                                                        'Replace the figures of :month',
                                                        {
                                                            month: formatMonth(
                                                                actual.month,
                                                            ),
                                                        },
                                                    )
                                                "
                                                @click="edit(actual)"
                                            >
                                                <Pencil />
                                            </Button>
                                            <Button
                                                type="button"
                                                size="icon"
                                                variant="ghost"
                                                :aria-label="
                                                    t(
                                                        'Delete the figures of :month',
                                                        {
                                                            month: formatMonth(
                                                                actual.month,
                                                            ),
                                                        },
                                                    )
                                                "
                                                @click="
                                                    confirming = actual.month
                                                "
                                            >
                                                <Trash2 />
                                            </Button>
                                        </template>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </DialogContent>
    </Dialog>
</template>
