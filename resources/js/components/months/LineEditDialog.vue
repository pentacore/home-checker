<script setup lang="ts">
import { router, useHttp } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import ApiActionAlert from '@/components/ApiActionAlert.vue';
import CategorySelect from '@/components/CategorySelect.vue';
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
import { useApiAction } from '@/composables/useApiAction';
import { formatMoney, formatRate } from '@/composables/useFormat';
import { useTranslate } from '@/composables/useTranslate';
import { changedCategory } from '@/lib/expenses';
import { isForeign } from '@/lib/months';
import { moneyInputValue, parseMoneyInput } from '@/lib/parseMoneyInput';
import { destroy, update } from '@/routes/month-lines';
import type { UpdateMonthLineRequest } from '@/typefinder/requests';
import type {
    CategoryResource,
    MonthLineResource,
} from '@/typefinder/resources';

/**
 * Edits a line of an open month: what was paid, the day, a rate typed by hand, the part from savings and a note, and for a
 * one-off line its category. Only the fields that changed are sent, so an untouched day or rate never converts the line
 * again. A one-off line can be deleted here too.
 */
const props = defineProps<{
    monthKey: string;
    line: MonthLineResource | null;
    categories: CategoryResource[];
}>();

const open = defineModel<boolean>('open', { required: true });

const { t } = useTranslate();
const { message, run, clear } = useApiAction();

const actualText = ref('');
const rateText = ref('');
const savingsText = ref('');
const category = ref<number | null>(null);
const localErrors = ref<{ actual?: string; rate?: string; savings?: string }>(
    {},
);
const confirmingDelete = ref(false);

let changes: UpdateMonthLineRequest = {};
const form = useHttp({
    actual_minor: null as number | null,
    occurred_on: '',
    rate: null as string | null,
    from_savings_minor: 0,
    note: '',
}).transform(() => changes);
const deleteForm = useHttp({});

const foreign = computed(() => (props.line ? isForeign(props.line) : false));
const monthFirst = computed(() => `${props.monthKey}-01`);
const monthLast = computed(() => {
    const [year = 0, month = 1] = props.monthKey.split('-').map(Number);

    return `${props.monthKey}-${String(new Date(Date.UTC(year, month, 0)).getUTCDate()).padStart(2, '0')}`;
});

watch(open, (isOpen) => {
    const line = props.line;

    if (!isOpen || line === null) {
        return;
    }

    actualText.value = line.actual
        ? moneyInputValue(line.actual.minor, line.actual.currency)
        : '';
    rateText.value = line.rate_overridden ? (line.rate ?? '') : '';
    savingsText.value = moneyInputValue(
        line.from_savings.minor,
        line.from_savings.currency,
    );
    category.value = line.category_id;
    form.occurred_on = line.occurred_on ?? monthFirst.value;
    form.note = line.note ?? '';
    localErrors.value = {};
    confirmingDelete.value = false;
    form.clearErrors();
    clear();
});

/**
 * What the form says, against the line as it is. Null when a field cannot be read, with the reason in localErrors.
 */
function changesOf(line: MonthLineResource): UpdateMonthLineRequest | null {
    const errors: typeof localErrors.value = {};
    const amountHelp = t(
        'Enter an amount like 12 500 or 12500,50, with at most the decimals the currency has.',
    );

    const actual =
        actualText.value.trim() === ''
            ? null
            : parseMoneyInput(actualText.value, line.original.currency);

    if (actualText.value.trim() !== '' && actual === null) {
        errors.actual = amountHelp;
    }

    const savings =
        savingsText.value.trim() === ''
            ? 0
            : parseMoneyInput(savingsText.value, line.from_savings.currency);

    if (savings === null) {
        errors.savings = amountHelp;
    }

    const rate =
        rateText.value.trim() === ''
            ? null
            : rateText.value.trim().replace(',', '.');

    if (rate !== null && !/^\d{1,6}(\.\d{1,8})?$/.test(rate)) {
        errors.rate = t('Enter a rate like 11.4825.');
    }

    localErrors.value = errors;

    if (Object.keys(errors).length > 0 || savings === null) {
        return null;
    }

    const result: UpdateMonthLineRequest = {};

    if (actual !== (line.actual?.minor ?? null)) {
        result.actual_minor = actual;
    }

    if (form.occurred_on !== (line.occurred_on ?? monthFirst.value)) {
        result.occurred_on = form.occurred_on;
    }

    if (foreign.value && rate !== (line.rate_overridden ? line.rate : null)) {
        result.rate = rate;
    }

    if (savings !== line.from_savings.minor) {
        result.from_savings_minor = savings;
    }

    const note = form.note.trim() === '' ? null : form.note;

    if (note !== line.note) {
        result.note = note;
    }

    Object.assign(result, changedCategory(category.value, line.category_id));

    return result;
}

const done = (): void => {
    open.value = false;
    router.reload();
};

function save(): void {
    const line = props.line;

    if (line === null || line.id === null) {
        return;
    }

    const result = changesOf(line);

    if (result === null) {
        return;
    }

    if (Object.keys(result).length === 0) {
        open.value = false;

        return;
    }

    changes = result;

    void run(
        () =>
            form.submit(update({ month: props.monthKey, line: line.id ?? 0 })),
        {
            fields: [
                'actual_minor',
                'occurred_on',
                'rate',
                'from_savings_minor',
                'note',
                'category_id',
            ],
            onSuccess: done,
        },
    );
}

function remove(): void {
    const line = props.line;

    if (line === null || line.id === null) {
        return;
    }

    void run(
        () =>
            deleteForm.submit(
                destroy({ month: props.monthKey, line: line.id ?? 0 }),
            ),
        { onSuccess: done },
    );
}
</script>

<template>
    <Dialog v-model:open="open">
        <DialogContent class="max-h-[calc(100dvh-2rem)] overflow-y-auto">
            <form v-if="line" class="space-y-5" @submit.prevent="save">
                <DialogHeader>
                    <DialogTitle class="break-words">{{
                        line.name
                    }}</DialogTitle>
                    <DialogDescription>
                        {{
                            t(
                                'Planned :amount. Leave the paid amount empty to count the planned one.',
                                {
                                    amount: formatMoney(line.planned),
                                },
                            )
                        }}
                    </DialogDescription>
                </DialogHeader>

                <ApiActionAlert :message="message" />

                <div class="grid gap-2">
                    <Label for="line-actual">
                        {{
                            t('Paid (:currency)', {
                                currency: line.original.currency,
                            })
                        }}
                    </Label>
                    <Input
                        id="line-actual"
                        v-model="actualText"
                        inputmode="decimal"
                        autocomplete="off"
                        :placeholder="
                            moneyInputValue(
                                line.planned.minor,
                                line.planned.currency,
                            )
                        "
                    />
                    <InputError
                        :message="
                            localErrors.actual || form.errors.actual_minor
                        "
                    />
                </div>

                <div class="grid gap-2">
                    <Label for="line-occurred-on">{{ t('Day') }}</Label>
                    <Input
                        id="line-occurred-on"
                        v-model="form.occurred_on"
                        type="date"
                        :min="monthFirst"
                        :max="monthLast"
                    />
                    <InputError :message="form.errors.occurred_on" />
                </div>

                <div v-if="foreign" class="grid gap-2">
                    <Label for="line-rate">
                        {{
                            t(':base per :currency', {
                                base: line.shared.currency,
                                currency: line.original.currency,
                            })
                        }}
                    </Label>
                    <Input
                        id="line-rate"
                        v-model="rateText"
                        inputmode="decimal"
                        autocomplete="off"
                        :placeholder="line.rate ? formatRate(line.rate) : ''"
                    />
                    <p class="text-xs text-muted-foreground">
                        {{ t("Leave empty to use the day's rate.") }}
                    </p>
                    <InputError
                        :message="localErrors.rate || form.errors.rate"
                    />
                </div>

                <div class="grid gap-2">
                    <Label for="line-savings">
                        {{
                            t('From savings (:currency)', {
                                currency: line.from_savings.currency,
                            })
                        }}
                    </Label>
                    <Input
                        id="line-savings"
                        v-model="savingsText"
                        inputmode="decimal"
                        autocomplete="off"
                    />
                    <InputError
                        :message="
                            localErrors.savings ||
                            form.errors.from_savings_minor
                        "
                    />
                </div>

                <CategorySelect
                    v-if="line.item_id === null"
                    id="line-category"
                    v-model="category"
                    :categories="categories"
                    :current="line.category_id"
                    :error="
                        (form.errors as Record<string, string | undefined>)
                            .category_id
                    "
                />

                <div class="grid gap-2">
                    <Label for="line-note">{{ t('Note') }}</Label>
                    <Input
                        id="line-note"
                        v-model="form.note"
                        autocomplete="off"
                        maxlength="1000"
                    />
                    <InputError :message="form.errors.note" />
                </div>

                <DialogFooter class="gap-2 sm:justify-between">
                    <div
                        v-if="line.source === 'manual'"
                        class="flex flex-wrap gap-2"
                    >
                        <Button
                            v-if="!confirmingDelete"
                            type="button"
                            variant="outline"
                            @click="confirmingDelete = true"
                        >
                            {{ t('Delete line') }}
                        </Button>
                        <template v-else>
                            <Button
                                type="button"
                                variant="destructive"
                                :disabled="deleteForm.processing"
                                data-testid="confirm-delete-line"
                                @click="remove"
                            >
                                {{ t('Delete for good') }}
                            </Button>
                            <Button
                                type="button"
                                variant="ghost"
                                @click="confirmingDelete = false"
                            >
                                {{ t('Cancel') }}
                            </Button>
                        </template>
                    </div>
                    <Button
                        type="submit"
                        :disabled="form.processing"
                        data-testid="save-line"
                    >
                        {{ t('Save') }}
                    </Button>
                </DialogFooter>
            </form>
        </DialogContent>
    </Dialog>
</template>
