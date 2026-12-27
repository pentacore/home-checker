<script setup lang="ts">
import { Plus, Trash2 } from '@lucide/vue';
import { computed, nextTick } from 'vue';
import TextField from '@/components/mortgage/TextField.vue';
import InstalmentDialog from '@/components/personal/debts/InstalmentDialog.vue';
import NewDebtField from '@/components/personal/debts/NewDebtField.vue';
import { Button } from '@/components/ui/button';
import { useTranslate } from '@/composables/useTranslate';
import { emptyLoan, markMoved } from '@/lib/loans';
import type { LoanInput, UsedInstalment } from '@/lib/loans';

/** The loans of a debt as they are first entered, one at least: what each is, what is owed on it, its interest and its lowest amount. */
const props = defineProps<{
    /** The start of the ids. */
    id: string;
    /** By the names the API has for the fields, such as `loans.0.name`. */
    errors: Record<string, string | undefined>;
    /** How many there can be. */
    max: number;
    currency: string;
    /** The debts that move here: a loan that came with one of them is not asked whether it is new. */
    moves: string[];
}>();

const rows = defineModel<LoanInput[]>({ required: true });

const { t } = useTranslate();

/** By place, as it is when it is saved: a single loan came with a move without being asked about. */
const cameWithMove = computed(() =>
    markMoved(rows.value, props.moves).map((row) => row.cameWithMove),
);

const fieldId = (key: number, field: string): string =>
    `${props.id}-${key}-${field}`;

const focus = (id: string): void =>
    void nextTick(() => document.getElementById(id)?.focus());

function set<
    Field extends 'name' | 'balance' | 'percent' | 'minimum' | 'isNew',
>(index: number, field: Field, value: LoanInput[Field]): void {
    rows.value = rows.value.map((row, place) =>
        place === index ? { ...row, [field]: value } : row,
    );
}

/** Fills in what was worked out for a loan; the rest of what is typed stays. */
function use(
    index: number,
    { percent, minimum, balance }: UsedInstalment,
): void {
    rows.value = rows.value.map((row, place) =>
        place === index
            ? { ...row, percent, minimum, balance: balance ?? row.balance }
            : row,
    );
}

function add(): void {
    const key = Math.max(...rows.value.map((row) => row.key)) + 1;

    rows.value = [...rows.value, emptyLoan(key)];
    focus(fieldId(key, 'name'));
}

function remove(index: number): void {
    rows.value = rows.value.filter((_row, place) => place !== index);
    focus(`${props.id}-add`);
}
</script>

<template>
    <div class="space-y-3">
        <div
            v-for="(row, index) in rows"
            :key="row.key"
            role="group"
            :aria-label="t('Loan :number', { number: index + 1 })"
            class="space-y-3 rounded-lg border p-3"
            data-testid="loan-row"
        >
            <div
                v-if="rows.length > 1"
                class="flex min-h-8 items-center justify-between gap-2"
            >
                <p class="text-sm font-medium" aria-hidden="true">
                    {{ t('Loan :number', { number: index + 1 }) }}
                </p>
                <Button
                    type="button"
                    variant="ghost"
                    size="icon-sm"
                    :aria-label="
                        t('Remove :name', {
                            name:
                                row.name.trim() ||
                                t('Loan :number', { number: index + 1 }),
                        })
                    "
                    @click="remove(index)"
                >
                    <Trash2 />
                </Button>
            </div>
            <TextField
                :id="fieldId(row.key, 'name')"
                :model-value="row.name"
                :label="t('Name of the loan')"
                :error="errors[`loans.${index}.name`]"
                @update:model-value="set(index, 'name', $event)"
            />
            <div class="grid grid-cols-2 gap-3 sm:grid-cols-3">
                <TextField
                    :id="fieldId(row.key, 'balance')"
                    :model-value="row.balance"
                    class="col-span-2 content-start sm:col-span-1"
                    :label="t('Left to pay')"
                    inputmode="decimal"
                    :error="errors[`loans.${index}.balance_minor`]"
                    @update:model-value="set(index, 'balance', $event)"
                />
                <TextField
                    :id="fieldId(row.key, 'percent')"
                    :model-value="row.percent"
                    class="content-start"
                    :label="t('Interest (%)')"
                    inputmode="decimal"
                    :error="errors[`loans.${index}.percent`]"
                    @update:model-value="set(index, 'percent', $event)"
                />
                <div class="grid min-w-0 content-start gap-2">
                    <TextField
                        :id="fieldId(row.key, 'minimum')"
                        :model-value="row.minimum"
                        :label="t('Lowest amount')"
                        inputmode="decimal"
                        :error="errors[`loans.${index}.minimum_minor`]"
                        @update:model-value="set(index, 'minimum', $event)"
                    />
                    <InstalmentDialog
                        :id="fieldId(row.key, 'instalment')"
                        :currency="currency"
                        :percent="row.percent"
                        asks-paid
                        @use="use(index, $event)"
                    />
                </div>
            </div>
            <NewDebtField
                v-if="!cameWithMove[index]"
                :id="fieldId(row.key, 'is-new')"
                :model-value="row.isNew"
                :error="errors[`loans.${index}.is_new`]"
                @update:model-value="set(index, 'isNew', $event)"
            />
        </div>
        <Button
            v-if="rows.length < max"
            :id="`${id}-add`"
            type="button"
            variant="outline"
            size="sm"
            data-testid="another-loan"
            @click="add"
        >
            <Plus />
            {{ t('Another loan') }}
        </Button>
    </div>
</template>
