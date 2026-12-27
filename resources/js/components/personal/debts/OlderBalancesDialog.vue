<script setup lang="ts">
import { router, useHttp } from '@inertiajs/vue3';
import { Plus, Trash2 } from '@lucide/vue';
import { computed, nextTick, ref, watch } from 'vue';
import ApiActionAlert from '@/components/ApiActionAlert.vue';
import MonthField from '@/components/costs/MonthField.vue';
import TextField from '@/components/mortgage/TextField.vue';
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
import { useTranslate } from '@/composables/useTranslate';
import type { Debt } from '@/lib/debts';
import { shiftMonth } from '@/lib/months';
import {
    OLDER_MONTHS_BACK,
    earliestOlder,
    firstMonthOf,
    loansWithOlder,
    nextOlderMonth,
    readOlder,
} from '@/lib/olderBalances';
import type { OlderBody, OlderInput } from '@/lib/olderBalances';
import { showFieldError } from '@/lib/showFieldError';
import { store } from '@/routes/personal-debt-older-balances';

/** What was owed in months before the debt was followed here, several at once. Only the history uses it. */
const props = defineProps<{
    debt: Debt;
    currentMonth: string;
    /** The months that have an older balance already; null when that is not known, and then no month is suggested. */
    entered: string[] | null;
    /** What to look over when the loans of a debt have changed. */
    note: string | null;
}>();

const open = defineModel<boolean>('open', { required: true });
const emit = defineEmits<{ saved: [] }>();

const { t } = useTranslate();
const { message, run, clear } = useApiAction();

const rows = ref<OlderInput[]>([]);
const localErrors = ref<Record<string, string>>({});
const formElement = ref<HTMLFormElement | null>(null);

let body: { balances: OlderBody[] } = { balances: [] };
const form = useHttp({}).transform(() => body);

const errors = computed<Record<string, string | undefined>>(() => ({
    ...form.errors,
    ...localErrors.value,
}));

const firstMonth = computed(() => firstMonthOf(props.debt));
const earliest = computed(() => earliestOlder(props.currentMonth));
const loanNames = computed(() =>
    props.debt.kind === 'collected'
        ? loansWithOlder(props.debt)
              .map(({ name }) => name)
              .join(', ')
        : '',
);

/** What was saved since the page last told which months are entered. */
const justSaved = ref<string[]>([]);

watch(
    () => props.entered,
    () => {
        justSaved.value = [];
    },
);

/** The month of the next row; null when none is left, and empty when it is not known which are entered. */
const nextMonth = computed(() =>
    props.entered === null
        ? ''
        : nextOlderMonth(
              firstMonth.value,
              [
                  ...props.entered,
                  ...justSaved.value,
                  ...rows.value.map(({ month }) => month),
              ],
              earliest.value,
          ),
);

const nextRow = (key: number): OlderInput => ({
    key,
    month: nextMonth.value ?? '',
    amount: '',
});

/** Where to begin in a row: at the month when none is suggested. */
const startOfRow = ({ key, month }: OlderInput): string =>
    fieldId(key, month === '' ? 'month' : 'amount');

const fieldId = (key: number, field: string): string => `older-${key}-${field}`;

const focus = (id: string): void =>
    void nextTick(() => document.getElementById(id)?.focus());

watch(open, (isOpen) => {
    if (!isOpen) {
        return;
    }

    rows.value = [];
    rows.value = [nextRow(1)];
    localErrors.value = {};
    form.clearErrors();
    clear();
});

function add(): void {
    const key = Math.max(0, ...rows.value.map((row) => row.key)) + 1;

    const row = nextRow(key);

    rows.value = [...rows.value, row];
    focus(startOfRow(row));
}

function remove(index: number): void {
    rows.value = rows.value.filter((_row, place) => place !== index);
    // An error is about the row in its place, and those after it have moved.
    localErrors.value = {};
    form.clearErrors();

    // There is no such button when no month is left to add.
    const last = rows.value.at(-1);

    focus(
        nextMonth.value === null && last !== undefined
            ? startOfRow(last)
            : 'older-add',
    );
}

function focusFirst(event: Event): void {
    event.preventDefault();

    const [first] = rows.value;

    if (first !== undefined) {
        document.getElementById(startOfRow(first))?.focus();
    }
}

async function save(): Promise<void> {
    if (form.processing) {
        return;
    }

    const read = readOlder(t, rows.value, props.debt.currency);

    localErrors.value = read.errors;

    if (Object.keys(read.errors).length > 0) {
        await showFieldError(formElement.value);

        return;
    }

    body = { balances: read.balances };

    const saved = await run(() => form.submit(store({ debt: props.debt.id })), {
        fields: rows.value.flatMap((_row, index) => [
            `balances.${index}.month`,
            `balances.${index}.amount_minor`,
        ]),
        onSuccess: () => {
            justSaved.value = [
                ...justSaved.value,
                ...read.balances.map(({ month }) => month),
            ];
            open.value = false;
            emit('saved');
            router.reload();
        },
    });

    if (!saved) {
        await showFieldError(formElement.value);
    }
}
</script>

<template>
    <Dialog v-model:open="open">
        <DialogContent
            class="max-h-[calc(100dvh-2rem)] overflow-y-auto"
            @open-auto-focus="focusFirst"
        >
            <form
                ref="formElement"
                class="min-w-0 space-y-5"
                novalidate
                @submit.prevent="save"
            >
                <DialogHeader>
                    <DialogTitle class="px-4 break-words sm:px-0">
                        {{ t('Older balances of :name', { name: debt.name }) }}
                    </DialogTitle>
                    <DialogDescription>
                        {{
                            t(
                                'What was owed before you began to follow the debt here. Only the history uses it: no month and no forecast changes.',
                            )
                        }}
                    </DialogDescription>
                </DialogHeader>

                <ApiActionAlert :message="message" reveal />

                <p
                    v-if="loanNames"
                    class="text-sm break-words"
                    data-testid="older-of"
                >
                    {{
                        t('Enter the sum of what was owed on: :names.', {
                            names: loanNames,
                        })
                    }}
                </p>
                <p v-if="note" class="text-sm text-muted-foreground">
                    {{ note }}
                </p>

                <div class="space-y-5 sm:space-y-3">
                    <div
                        v-for="(row, index) in rows"
                        :key="row.key"
                        role="group"
                        :aria-label="
                            t('Balance :number', { number: index + 1 })
                        "
                        class="flex items-start gap-2"
                        data-testid="older-row"
                    >
                        <div
                            class="grid min-w-0 flex-1 gap-2 sm:grid-cols-2 sm:gap-3"
                        >
                            <MonthField
                                :id="fieldId(row.key, 'month')"
                                v-model="row.month"
                                class="min-w-0 content-start"
                                :label="t('Month')"
                                :min="earliest"
                                :max="shiftMonth(firstMonth, -1)"
                                :error="errors[`balances.${index}.month`]"
                            />
                            <TextField
                                :id="fieldId(row.key, 'amount')"
                                v-model="row.amount"
                                class="content-start"
                                :label="
                                    t('Owed (:currency)', {
                                        currency: debt.currency,
                                    })
                                "
                                inputmode="decimal"
                                :error="
                                    errors[`balances.${index}.amount_minor`]
                                "
                            />
                        </div>
                        <Button
                            v-if="rows.length > 1"
                            type="button"
                            variant="ghost"
                            size="icon-sm"
                            class="mt-6"
                            :disabled="form.processing"
                            :aria-label="
                                t('Remove balance :number', {
                                    number: index + 1,
                                })
                            "
                            @click="remove(index)"
                        >
                            <Trash2 />
                        </Button>
                    </div>
                    <Button
                        v-if="
                            nextMonth !== null &&
                            rows.length < OLDER_MONTHS_BACK
                        "
                        id="older-add"
                        type="button"
                        variant="outline"
                        size="sm"
                        :disabled="form.processing"
                        @click="add"
                    >
                        <Plus />
                        {{ t('Another month') }}
                    </Button>
                </div>
                <p class="text-sm text-muted-foreground">
                    {{
                        debt.kind === 'card'
                            ? t(
                                  'Enter the whole bill of each month. A month that has a balance gets the new one.',
                              )
                            : t(
                                  "Enter what was owed before each month's payment. A month that has a balance gets the new one.",
                              )
                    }}
                </p>

                <DialogFooter>
                    <Button
                        type="submit"
                        :disabled="form.processing"
                        data-testid="save-older"
                    >
                        {{ t('Save') }}
                    </Button>
                </DialogFooter>
            </form>
        </DialogContent>
    </Dialog>
</template>
