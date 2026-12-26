<script setup lang="ts">
import { Link, router, useHttp } from '@inertiajs/vue3';
import { TriangleAlert } from '@lucide/vue';
import { computed, reactive, ref, watch } from 'vue';
import ApiActionAlert from '@/components/ApiActionAlert.vue';
import InputError from '@/components/InputError.vue';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectGroup,
    SelectItem,
    SelectLabel,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { useApiAction } from '@/composables/useApiAction';
import { formatMoney } from '@/composables/useFormat';
import { useTranslate } from '@/composables/useTranslate';
import {
    confirmBody,
    isFutureMonth,
    isMonthKey,
    NO_GROUP,
} from '@/lib/invoices';
import type { ConfirmBody, ConfirmState, TargetType } from '@/lib/invoices';
import { moneyInputValue } from '@/lib/parseMoneyInput';
import { confirm } from '@/routes/invoice-imports';
import { review as reviewPage } from '@/routes/invoice-pages';
import { show as showMonth } from '@/routes/months';
import type { PageProps } from '@/typefinder/pages';
import type {
    InvoiceImportResource,
    MonthLineResource,
} from '@/typefinder/resources';

/**
 * The decisions that turn an invoice the AI has read into a line of a month: the month, the amount (the total it read,
 * to correct), where it goes (a cost, a line, a new cost or a one-off line) and the flags it needs a person's word on.
 * The suggested cost is only a suggestion, chosen from the start and easy to change. Nothing is saved until Confirm,
 * which is one call to the API; its refusals (a closed month, a duplicate, a month that has not begun) are shown here.
 */
const props = defineProps<{
    invoice: InvoiceImportResource;
    groups: PageProps['invoices/Review']['groups'];
    items: PageProps['invoices/Review']['items'];
    currentMonth: string;
}>();

const emit = defineEmits<{
    discard: [];
}>();

const { t } = useTranslate();
const { message, run, clear } = useApiAction();
const lineApi = useApiAction();

const suggestion = props.invoice.review?.suggested_item_id ?? null;
const total = props.invoice.extracted?.total ?? null;
const isCredit = props.invoice.extracted?.document_type === 'credit_note';

/** A credit note's total is a magnitude that would raise the cost it credits, so the amount is typed. */
const startAmount =
    total !== null && !isCredit
        ? moneyInputValue(total.minor, total.currency)
        : '';

const state = reactive<ConfirmState>({
    month: props.invoice.review?.month ?? '',
    amountText: startAmount,
    currency: total?.currency ?? '',
    occurredOn: '',
    targetType: 'item',
    itemId: suggestion === null ? '' : String(suggestion),
    lineId: '',
    name: props.invoice.extracted?.supplier ?? '',
    groupId: NO_GROUP,
    splitRule: 'equal',
    reopen: false,
    closeAgain: false,
    allowDuplicate: false,
    rememberSupplier: true,
});

const localErrors = ref<Record<string, string>>({});
const sawRefusal = ref(false);

let pending: ConfirmBody | null = null;
const form = useHttp({}).transform(() => ({ ...pending }));

const review = computed(() => props.invoice.review ?? null);
const duplicateOf = computed(() => review.value?.duplicate_of_import ?? null);

/** Where the month stands, as far as the review knows: only for the month it was worked out for. */
const knownStatus = computed(() =>
    state.month === review.value?.month ? review.value.month_status : null,
);

const future = computed(() => isFutureMonth(state.month, props.currentMonth));

/** Whether to offer to reopen the month: it is closed, or it is a month the review has not looked at. */
const offerReopen = computed(
    () =>
        knownStatus.value === 'closed' ||
        knownStatus.value === null ||
        sawRefusal.value,
);

const itemGroups = computed(() => {
    const groups = new Map<string, PageProps['invoices/Review']['items']>();

    for (const item of props.items) {
        groups.set(item.group, [...(groups.get(item.group) ?? []), item]);
    }

    return [...groups.entries()];
});

const lines = ref<MonthLineResource[]>([]);

const linesHttp = useHttp({});

/** The lines of the chosen month that can take an invoice: stored, and without one already. */
async function loadLines(): Promise<void> {
    lines.value = [];

    if (state.targetType !== 'line' || !isMonthKey(state.month)) {
        return;
    }

    const month = state.month;
    let body: unknown;

    const loaded = await lineApi.run(
        async () => {
            body = await linesHttp.submit(showMonth({ month }));

            return body;
        },
        { isReading: true },
    );

    // The person may have changed the month or the target while the answer was on its way.
    if (!loaded || month !== state.month || state.targetType !== 'line') {
        return;
    }

    const stored =
        typeof body === 'object' && body !== null && 'data' in body
            ? ((body as { data: { lines?: MonthLineResource[] } }).data.lines ??
              [])
            : [];

    lines.value = stored.filter(
        (line) => line.id !== null && line.invoice === null,
    );

    if (!lines.value.some((line) => String(line.id) === state.lineId)) {
        state.lineId = '';
    }
}

watch(() => [state.targetType, state.month], loadLines);

const targetLabel = (type: TargetType): string =>
    ({
        item: t('A recurring cost'),
        line: t('A line of the month'),
        new_item: t('A new recurring cost'),
        one_off: t('A one-off line'),
    })[type];

const targetTypes: TargetType[] = ['item', 'line', 'new_item', 'one_off'];

const errorOf = (field: string): string | undefined =>
    localErrors.value[field] ??
    (form.errors as Record<string, string | undefined>)[field];

/** The fields this form shows an error under, for the target in force; an error on any other reaches the alert. */
const shownFields = (): string[] => [
    'month',
    'amount_minor',
    'currency',
    'occurred_on',
    'target',
    ...(state.targetType === 'item' ? ['target.item_id'] : []),
    ...(state.targetType === 'line' ? ['target.line_id'] : []),
    ...(state.targetType === 'new_item' || state.targetType === 'one_off'
        ? ['target.name', 'target.cost_group_id', 'target.split_rule']
        : []),
];

/** Whether a confirmation is on its way, the page's reload after it included: a second click or Enter does nothing. */
const submitting = ref(false);

async function submit(): Promise<void> {
    if (submitting.value) {
        return;
    }

    clear();
    form.clearErrors();
    localErrors.value = {};

    const built = confirmBody(state, t);

    if ('errors' in built) {
        localErrors.value = built.errors;

        return;
    }

    pending = built.body;
    submitting.value = true;

    try {
        const saved = await run(
            () => form.submit(confirm({ import: props.invoice.id })),
            { fields: shownFields() },
        );

        // The reopen block stays for a refusal, so it is not gone while a ticked box is still sent.
        sawRefusal.value = !saved;

        if (saved) {
            await new Promise<void>((resolve) => {
                router.reload({ onFinish: () => resolve() });
            });
        }
    } finally {
        submitting.value = false;
    }
}
</script>

<template>
    <form class="space-y-5" data-testid="confirm-form" @submit.prevent="submit">
        <Alert
            v-if="duplicateOf !== null"
            variant="destructive"
            data-testid="duplicate-warning"
        >
            <TriangleAlert />
            <AlertDescription class="break-words">
                <p>
                    {{
                        t(
                            'This looks like an invoice that is already confirmed: the same supplier, invoice number and period.',
                        )
                    }}
                    <Link
                        :href="reviewPage({ import: duplicateOf })"
                        class="underline"
                    >
                        {{ t('Open the earlier one') }}
                    </Link>
                </p>
                <div class="mt-2 flex items-center gap-2">
                    <Checkbox
                        id="confirm-duplicate"
                        v-model="state.allowDuplicate"
                        data-testid="allow-duplicate"
                    />
                    <Label for="confirm-duplicate">
                        {{ t('Book it anyway') }}
                    </Label>
                </div>
            </AlertDescription>
        </Alert>

        <Alert
            v-if="review?.deviation_percent && review.previous_amount"
            data-testid="deviation-warning"
        >
            <TriangleAlert />
            <AlertDescription class="break-words">
                {{
                    t(
                        'The total is :percent % from what this cost counted the month before (:previous). Check the amount.',
                        {
                            percent: review.deviation_percent,
                            previous: formatMoney(review.previous_amount),
                        },
                    )
                }}
            </AlertDescription>
        </Alert>

        <div class="grid gap-4 sm:grid-cols-2">
            <div class="grid gap-2">
                <Label for="confirm-month">{{ t('Month') }}</Label>
                <Input
                    id="confirm-month"
                    v-model="state.month"
                    inputmode="numeric"
                    autocomplete="off"
                    placeholder="2026-11"
                    maxlength="7"
                />
                <InputError :message="errorOf('month')" />
                <p
                    v-if="knownStatus === 'planned' && !future"
                    class="text-xs text-muted-foreground"
                    data-testid="month-planned"
                >
                    {{
                        t(
                            'This month is not opened yet. It is opened when you confirm.',
                        )
                    }}
                </p>
                <p
                    v-else-if="knownStatus === 'open' && !future"
                    class="text-xs text-muted-foreground"
                >
                    {{ t('This month is open.') }}
                </p>
            </div>

            <div class="grid gap-2">
                <Label for="confirm-day">{{ t('Day (optional)') }}</Label>
                <Input
                    id="confirm-day"
                    v-model="state.occurredOn"
                    type="date"
                />
                <InputError :message="errorOf('occurred_on')" />
            </div>
        </div>

        <Alert v-if="future" variant="destructive" data-testid="future-month">
            <TriangleAlert />
            <AlertDescription class="break-words">
                {{
                    t(
                        'The month :month has not begun, so this invoice cannot be confirmed yet. It can be from the first day of the month.',
                        { month: state.month },
                    )
                }}
            </AlertDescription>
        </Alert>

        <div class="grid gap-4 sm:grid-cols-[1fr_7rem]">
            <div class="grid gap-2">
                <Label for="confirm-amount">{{ t('Amount') }}</Label>
                <Input
                    id="confirm-amount"
                    v-model="state.amountText"
                    inputmode="decimal"
                    autocomplete="off"
                />
                <InputError :message="errorOf('amount_minor')" />
                <p
                    v-if="isCredit"
                    class="text-xs text-muted-foreground"
                    data-testid="credit-note-hint"
                >
                    {{
                        t(
                            'This is a credit note. Enter the amount the line should count.',
                        )
                    }}
                </p>
                <p
                    v-else-if="total === null"
                    class="text-xs text-muted-foreground"
                    data-testid="no-total-hint"
                >
                    {{ t('No total could be read. Enter the amount.') }}
                </p>
            </div>
            <div class="grid gap-2">
                <Label for="confirm-currency">{{ t('Currency') }}</Label>
                <Input
                    id="confirm-currency"
                    v-model="state.currency"
                    autocomplete="off"
                    maxlength="3"
                    class="uppercase"
                />
                <InputError :message="errorOf('currency')" />
            </div>
        </div>

        <fieldset class="space-y-3 rounded-lg border p-3">
            <legend class="px-1 text-sm font-medium">
                {{ t('Where it goes') }}
            </legend>

            <div class="grid gap-2">
                <Label for="confirm-target">{{ t('Put the amount on') }}</Label>
                <Select v-model="state.targetType">
                    <SelectTrigger id="confirm-target" class="w-full">
                        <SelectValue />
                    </SelectTrigger>
                    <SelectContent>
                        <SelectItem
                            v-for="type in targetTypes"
                            :key="type"
                            :value="type"
                        >
                            {{ targetLabel(type) }}
                        </SelectItem>
                    </SelectContent>
                </Select>
            </div>

            <div v-if="state.targetType === 'item'" class="grid gap-2">
                <Label for="confirm-item">{{ t('Cost') }}</Label>
                <Select v-model="state.itemId">
                    <SelectTrigger id="confirm-item" class="w-full">
                        <SelectValue :placeholder="t('Choose a cost')" />
                    </SelectTrigger>
                    <SelectContent>
                        <SelectGroup
                            v-for="[group, groupItems] in itemGroups"
                            :key="group"
                        >
                            <SelectLabel>{{ group }}</SelectLabel>
                            <SelectItem
                                v-for="item in groupItems"
                                :key="item.id"
                                :value="String(item.id)"
                            >
                                {{ item.name }}
                            </SelectItem>
                        </SelectGroup>
                    </SelectContent>
                </Select>
                <p
                    v-if="
                        suggestion !== null &&
                        state.itemId === String(suggestion)
                    "
                    class="text-xs text-muted-foreground"
                    data-testid="suggested"
                >
                    {{
                        t(
                            'Suggested from the supplier. Change it if it is wrong.',
                        )
                    }}
                </p>
                <InputError
                    :message="errorOf('target') ?? errorOf('target.item_id')"
                />
            </div>

            <div v-else-if="state.targetType === 'line'" class="grid gap-2">
                <Label for="confirm-line">{{ t('Line') }}</Label>
                <Select v-model="state.lineId">
                    <SelectTrigger id="confirm-line" class="w-full">
                        <SelectValue :placeholder="t('Choose a line')" />
                    </SelectTrigger>
                    <SelectContent>
                        <SelectItem
                            v-for="line in lines"
                            :key="line.id ?? line.name"
                            :value="String(line.id)"
                        >
                            {{ line.name }}
                        </SelectItem>
                    </SelectContent>
                </Select>
                <p
                    v-if="lines.length === 0 && !lineApi.message.value"
                    class="text-xs text-muted-foreground"
                >
                    {{
                        t(
                            'This month has no line without an invoice. Put the amount on a cost, or add a one-off line.',
                        )
                    }}
                </p>
                <ApiActionAlert :message="lineApi.message.value" />
                <InputError
                    :message="errorOf('target') ?? errorOf('target.line_id')"
                />
            </div>

            <template v-else>
                <div class="grid gap-2">
                    <Label for="confirm-name">{{ t('Name') }}</Label>
                    <Input
                        id="confirm-name"
                        v-model="state.name"
                        autocomplete="off"
                        maxlength="255"
                    />
                    <InputError :message="errorOf('target.name')" />
                </div>
                <div class="grid gap-4 sm:grid-cols-2">
                    <div class="grid min-w-0 gap-2">
                        <Label for="confirm-group">{{ t('Group') }}</Label>
                        <Select v-model="state.groupId">
                            <SelectTrigger
                                id="confirm-group"
                                class="w-full *:data-[slot=select-value]:min-w-0 *:data-[slot=select-value]:overflow-hidden"
                            >
                                <SelectValue
                                    :placeholder="t('Choose a group')"
                                />
                            </SelectTrigger>
                            <SelectContent>
                                <SelectItem
                                    v-if="state.targetType === 'one_off'"
                                    :value="NO_GROUP"
                                >
                                    {{ t('No group (listed under Övrigt)') }}
                                </SelectItem>
                                <SelectItem
                                    v-for="group in groups"
                                    :key="group.id"
                                    :value="String(group.id)"
                                >
                                    {{ group.name }}
                                </SelectItem>
                            </SelectContent>
                        </Select>
                        <InputError
                            :message="errorOf('target.cost_group_id')"
                        />
                    </div>
                    <div class="grid min-w-0 gap-2">
                        <Label for="confirm-split">{{ t('Split') }}</Label>
                        <Select v-model="state.splitRule">
                            <SelectTrigger id="confirm-split" class="w-full">
                                <SelectValue />
                            </SelectTrigger>
                            <SelectContent>
                                <SelectItem value="equal">
                                    {{ t('Equal shares') }}
                                </SelectItem>
                                <SelectItem value="income_share">
                                    {{ t('By income') }}
                                </SelectItem>
                            </SelectContent>
                        </Select>
                        <InputError :message="errorOf('target.split_rule')" />
                    </div>
                </div>
                <InputError :message="errorOf('target')" />
                <p
                    v-if="state.targetType === 'new_item'"
                    class="text-xs text-muted-foreground"
                >
                    {{
                        t(
                            'A new cost counts from this month, at this amount, and is planned in the months after it.',
                        )
                    }}
                </p>
            </template>

            <div
                v-if="state.targetType !== 'one_off'"
                class="flex items-center gap-2"
            >
                <Checkbox
                    id="confirm-remember"
                    v-model="state.rememberSupplier"
                    data-testid="remember-supplier"
                />
                <Label for="confirm-remember">
                    {{ t('Suggest this cost for this supplier next time') }}
                </Label>
            </div>
        </fieldset>

        <div
            v-if="offerReopen"
            class="space-y-3 rounded-lg border p-3"
            data-testid="reopen-options"
        >
            <Alert
                v-if="knownStatus === 'closed'"
                variant="destructive"
                data-testid="closed-month"
            >
                <TriangleAlert />
                <AlertDescription class="break-words">
                    {{
                        t(
                            'The month :month is closed. To put the invoice on it, reopen it; the reopening is recorded in the history.',
                            { month: state.month },
                        )
                    }}
                </AlertDescription>
            </Alert>
            <p v-else class="text-sm text-muted-foreground">
                {{
                    t(
                        'If the month turns out to be closed, it is not changed unless you reopen it here.',
                    )
                }}
            </p>
            <div class="flex items-center gap-2">
                <Checkbox
                    id="confirm-reopen"
                    v-model="state.reopen"
                    data-testid="reopen"
                />
                <Label for="confirm-reopen">
                    {{ t('Reopen the month for this invoice') }}
                </Label>
            </div>
            <div v-if="state.reopen" class="flex items-center gap-2">
                <Checkbox
                    id="confirm-close-again"
                    v-model="state.closeAgain"
                    data-testid="close-again"
                />
                <Label for="confirm-close-again">
                    {{ t('Close it again afterwards') }}
                </Label>
            </div>
        </div>

        <ApiActionAlert :message="message" />

        <div class="flex flex-wrap gap-2">
            <Button
                type="submit"
                :disabled="submitting || future"
                data-testid="confirm-import"
            >
                {{ t('Confirm') }}
            </Button>
            <Button
                type="button"
                variant="outline"
                data-testid="discard-import"
                @click="emit('discard')"
            >
                {{ t('Discard') }}
            </Button>
        </div>
    </form>
</template>
