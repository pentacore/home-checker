<script setup lang="ts">
import { router, useHttp, usePage } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import ApiActionAlert from '@/components/ApiActionAlert.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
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
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { useApiAction } from '@/composables/useApiAction';
import { formatMoneyLoose } from '@/composables/useFormat';
import { useTranslate } from '@/composables/useTranslate';
import { parseDecimalInput } from '@/lib/decimalInput';
import {
    checkShares,
    equalShares,
    formatPercent,
    inferSplit,
    inShareOrder,
    parsePartyKey,
    partiesFor,
    parsePercent,
    partyKey,
} from '@/lib/ledger';
import type { PartyRef, ShareRow } from '@/lib/ledger';
import { moneyInputValue, parseMoneyInput } from '@/lib/parseMoneyInput';
import { store, update } from '@/routes/ledger-entries';
import type { EntryKind, SplitMode } from '@/typefinder/enums';
import type {
    LedgerEntryResource,
    PartyResource,
} from '@/typefinder/resources';

/**
 * What a new entry starts from: the kind the button asked for, and for a settle-up the debtor as the payer, the
 * creditor as the recipient and the amount owed.
 */
export type EntryDraft = {
    kind: EntryKind;
    payer?: string;
    recipient?: string;
    totalMinor?: number;
    currency?: string;
    description?: string;
};

/**
 * The one dialog for an expense, an IOU and a payment, new or edited. An expense is split between the people ticked
 * or typed, equally, by amount or by percentage, with a live check that the shares add up; an IOU and a payment name
 * one other person, who holds the whole total. It sends the entry to the API with the amount in integer minor units
 * and the shares as the API takes them, then reloads the page.
 */
const props = defineProps<{
    parties: PartyResource[];
    baseCurrency: string;
    /** The day the household is on. */
    today: string;
    /** The entry to change, or null to add one. */
    entry: LedgerEntryResource | null;
    /** What an added entry starts from. */
    draft: EntryDraft | null;
}>();

const open = defineModel<boolean>('open', { required: true });

const { t } = useTranslate();
const { message, run, clear } = useApiAction();
const page = usePage();

const kind = ref<EntryKind>('expense');
const day = ref('');
const description = ref('');
const payerKey = ref('');
const recipientKey = ref('');
const totalText = ref('');
const currency = ref('');
const rateText = ref('');
const mode = ref<SplitMode>('equal');
/** The keys of an edited entry's shares in their stored order; empty for a new entry. */
const shareOrder = ref<string[]>([]);
const included = ref<Record<string, boolean>>({});
const texts = ref<Record<string, string>>({});
const errors = ref<{
    description?: string;
    total?: string;
    currency?: string;
    rate?: string;
    shares?: string;
}>({});

const form = useHttp({
    kind: 'expense' as EntryKind,
    occurred_on: '',
    description: '',
    payer: { type: 'member', id: 0 } as PartyRef,
    total_minor: 0,
    currency: '',
    rate: null as string | null,
    split: null as SplitMode | null,
    parts: [] as {
        party: PartyRef;
        amount_minor?: number;
        percent?: string;
    }[],
});

const isExpense = computed(() => kind.value === 'expense');
const code = computed(() => currency.value.trim().toUpperCase());
const knownCurrency = computed(() => /^[A-Z]{3}$/.test(code.value));
const foreign = computed(
    () => knownCurrency.value && code.value !== props.baseCurrency,
);
const totalMinor = computed(() => parseMoneyInput(totalText.value, code.value));
const keyOf = (party: PartyResource): string => partyKey(party);
const partyOf = (key: string): PartyRef | null => parsePartyKey(key);

/** Who can be chosen for this kind of entry. */
const choices = computed(() =>
    partiesFor(kind.value, props.parties, props.entry),
);

const firstOther = (key: string): string =>
    choices.value.map(keyOf).find((other) => other !== key) ?? '';

/** The person signed in, or else the first who can be chosen. */
function defaultPayer(): string {
    const me = page.props.auth.user?.id;
    const party =
        choices.value.find(
            (choice) => choice.type === 'member' && choice.id === me,
        ) ?? choices.value[0];

    return party ? keyOf(party) : '';
}

const rows = computed<ShareRow[]>(() =>
    choices.value.map((party) => ({
        key: keyOf(party),
        included: included.value[keyOf(party)] === true,
        text: texts.value[keyOf(party)] ?? '',
    })),
);

const check = computed(() =>
    checkShares(
        mode.value,
        totalMinor.value !== null && totalMinor.value > 0
            ? totalMinor.value
            : null,
        code.value,
        payerKey.value,
        rows.value,
    ),
);

/** In an equal split, what each ticked person holds, in the order the API will allocate the remainder. */
const equalAmounts = computed<Record<string, number>>(() => {
    const ticked = inShareOrder(rows.value, shareOrder.value).filter(
        (row) => row.included,
    );

    if (totalMinor.value === null || totalMinor.value <= 0) {
        return {};
    }

    const amounts = equalShares(totalMinor.value, ticked.length);

    return Object.fromEntries(
        ticked.map((row, index) => [row.key, amounts[index] ?? 0]),
    );
});

const others = computed(() =>
    choices.value.filter((party) => keyOf(party) !== payerKey.value),
);

const money = (minor: number): string =>
    formatMoneyLoose({ minor, currency: code.value });

/** The live line under the shares: what is missing, or that they add up. */
const checkText = computed(() => {
    const result = check.value;

    if (mode.value === 'equal') {
        return result.status === 'ok'
            ? t('Shared equally by :count', {
                  count: rows.value.filter((row) => row.included).length,
              })
            : t('Tick at least one person besides the payer.');
    }

    const amount = (value: number): string =>
        mode.value === 'amounts'
            ? money(value)
            : `${formatPercent(value).replace('.', ',')} %`;
    const difference = Math.abs(result.expected - result.placed);

    // Only the message of the status that holds is built.
    switch (result.status) {
        case 'ok':
            return mode.value === 'amounts'
                ? t('The shares add up to the total.')
                : t('The shares add up to 100 %.');
        case 'no_total':
            return t('Enter the total first.');
        case 'invalid':
            return mode.value === 'amounts'
                ? t(
                      'Enter amounts like 12 500 or 12500,50, with at most the decimals the currency has.',
                  )
                : t('Enter percentages like 33,33, with at most six decimals.');
        case 'short':
            return t(':amount left to place', { amount: amount(difference) });
        case 'over':
            return t(':amount too much', { amount: amount(difference) });
        default:
            return t('Someone besides the payer must hold a share.');
    }
});

const title = computed(() => {
    if (props.entry !== null) {
        return t('Edit :name', { name: props.entry.description });
    }

    return {
        expense: t('Add an expense'),
        debt: t('Add an IOU'),
        payment: t('Record a payment'),
    }[kind.value];
});

const blurb = computed(
    () =>
        ({
            expense: t(
                'Someone paid for something that is shared between several people. The payer may be one of them: their own share is nobody’s debt.',
            ),
            debt: t(
                'Someone lent money to one other person, who now owes the whole amount.',
            ),
            payment: t(
                'Money handed over to settle a debt. It is counted as the other way round of an IOU, so the balance between the two shrinks.',
            ),
        })[kind.value],
);

/** The start of a new entry: all active members share it equally, and the person signed in paid. */
function startNew(draft: EntryDraft | null): void {
    kind.value = draft?.kind ?? 'expense';
    day.value = props.today;
    description.value = draft?.description ?? '';
    payerKey.value = draft?.payer ?? defaultPayer();
    currency.value = draft?.currency ?? props.baseCurrency;
    totalText.value =
        draft?.totalMinor === undefined
            ? ''
            : moneyInputValue(draft.totalMinor, currency.value);
    rateText.value = '';
    mode.value = 'equal';
    included.value = Object.fromEntries(
        props.parties
            .filter((party) => party.type === 'member' && party.active)
            .map((party) => [keyOf(party), true]),
    );
    texts.value = {};
    shareOrder.value = [];
    recipientKey.value = draft?.recipient ?? firstOther(payerKey.value);
}

/** The start of an edit: what the entry holds, the split recognised from its shares. */
function startEdit(entry: LedgerEntryResource): void {
    kind.value = entry.kind;
    day.value = entry.occurred_on;
    description.value = entry.description;
    payerKey.value = partyKey(entry.payer);
    currency.value = entry.total.currency;
    totalText.value = moneyInputValue(entry.total.minor, entry.total.currency);
    rateText.value =
        entry.rate_overridden && entry.rate
            ? entry.rate.replace(/(\.\d*?)0+$/, '$1').replace(/\.$/, '')
            : '';
    texts.value = {};
    included.value = {};
    shareOrder.value = entry.shares.map((share) => partyKey(share.party));
    recipientKey.value = '';

    const shares = entry.shares.map((share) => ({
        key: partyKey(share.party),
        minor: share.amount.minor,
    }));

    if (entry.kind !== 'expense') {
        recipientKey.value = shares[0]?.key ?? '';
        mode.value = 'equal';

        return;
    }

    mode.value = inferSplit(entry.total.minor, shares);

    for (const share of shares) {
        included.value[share.key] = true;
        texts.value[share.key] = moneyInputValue(
            share.minor,
            entry.total.currency,
        );
    }
}

watch(open, (isOpen) => {
    if (!isOpen) {
        return;
    }

    if (props.entry === null) {
        startNew(props.draft);
    } else {
        startEdit(props.entry);
    }

    form.clearErrors();
    errors.value = {};
    clear();
});

// A recipient is needed once the entry is an IOU or a payment, and an expense that is edited has none yet. Someone who
// can only be named in a payment is taken off when it becomes something else.
watch(kind, () => {
    const keys = choices.value.map(keyOf);

    if (!keys.includes(payerKey.value)) {
        payerKey.value = defaultPayer();
    }

    if (
        !keys.includes(recipientKey.value) ||
        recipientKey.value === payerKey.value
    ) {
        recipientKey.value = firstOther(payerKey.value);
    }
});

// A person cannot owe themselves: choosing the payer as the recipient moves the recipient on.
watch(payerKey, (key) => {
    if (recipientKey.value === key) {
        recipientKey.value = firstOther(key);
    }
});

/** The shares as the API takes them, or null when they cannot be sent. */
function partsOf(): typeof form.parts | null {
    if (!isExpense.value) {
        const recipient = partyOf(recipientKey.value);

        return recipient === null ? null : [{ party: recipient }];
    }

    if (check.value.status !== 'ok') {
        return null;
    }

    const parts: typeof form.parts = [];

    for (const row of inShareOrder(rows.value, shareOrder.value)) {
        const party = partyOf(row.key);

        if (party === null) {
            continue;
        }

        if (mode.value === 'equal') {
            if (row.included) {
                parts.push({ party });
            }
        } else if (row.text.trim() !== '') {
            const amount = parseMoneyInput(row.text, code.value);
            const percent = parsePercent(row.text);

            if (mode.value === 'amounts' && amount !== null) {
                parts.push({ party, amount_minor: amount });
            } else if (mode.value === 'percentages' && percent) {
                parts.push({ party, percent: formatPercent(percent) });
            }
        }
    }

    return parts;
}

function save(): void {
    const rate =
        rateText.value.trim() === '' || !foreign.value
            ? null
            : parseDecimalInput(rateText.value, { whole: 10, decimals: 8 });
    const payer = partyOf(payerKey.value);
    const parts = partsOf();

    errors.value = {
        ...(description.value.trim() === ''
            ? { description: t('Say what it was for.') }
            : {}),
        ...(!knownCurrency.value
            ? { currency: t('Enter a three-letter currency code.') }
            : {}),
        ...(totalMinor.value === null || totalMinor.value <= 0
            ? {
                  total: t(
                      'Enter an amount like 12 500 or 12500,50, with at most the decimals the currency has.',
                  ),
              }
            : {}),
        ...(foreign.value && rateText.value.trim() !== '' && rate === null
            ? {
                  rate: t(
                      'Enter a rate like 11,4825, with at most eight decimals.',
                  ),
              }
            : {}),
        ...(parts === null ? { shares: checkText.value } : {}),
    };

    if (
        Object.keys(errors.value).length > 0 ||
        payer === null ||
        parts === null ||
        totalMinor.value === null
    ) {
        return;
    }

    form.kind = kind.value;
    form.occurred_on = day.value;
    form.description = description.value.trim();
    form.payer = payer;
    form.total_minor = totalMinor.value;
    form.currency = code.value;
    form.rate = rate;
    form.split = isExpense.value ? mode.value : null;
    form.parts = parts;

    void run(
        () =>
            form.submit(
                props.entry === null
                    ? store()
                    : update({ entry: props.entry.id }),
            ),
        {
            fields: [
                'kind',
                'occurred_on',
                'description',
                'payer.type',
                'payer.id',
                'total_minor',
                'currency',
                'rate',
                'split',
            ],
            onSuccess: () => {
                open.value = false;
                router.reload();
            },
        },
    );
}
</script>

<template>
    <Dialog v-model:open="open">
        <DialogContent class="max-h-[calc(100dvh-2rem)] overflow-y-auto">
            <form
                class="space-y-5"
                data-testid="entry-form"
                @submit.prevent="save"
            >
                <DialogHeader>
                    <DialogTitle class="break-words">{{ title }}</DialogTitle>
                    <DialogDescription>{{ blurb }}</DialogDescription>
                </DialogHeader>

                <ApiActionAlert :message="message" />

                <div class="grid grid-cols-1 gap-2">
                    <Label for="entry-kind">{{ t('Kind') }}</Label>
                    <Select v-model="kind">
                        <SelectTrigger
                            id="entry-kind"
                            class="w-full *:data-[slot=select-value]:min-w-0 *:data-[slot=select-value]:overflow-hidden"
                        >
                            <SelectValue />
                        </SelectTrigger>
                        <SelectContent>
                            <SelectItem value="expense">
                                {{ t('Expense') }}
                            </SelectItem>
                            <SelectItem value="debt">{{ t('IOU') }}</SelectItem>
                            <SelectItem value="payment">
                                {{ t('Payment') }}
                            </SelectItem>
                        </SelectContent>
                    </Select>
                    <InputError :message="form.errors.kind" />
                </div>

                <div class="grid grid-cols-1 gap-2">
                    <Label for="entry-day">{{ t('Day') }}</Label>
                    <Input id="entry-day" v-model="day" type="date" />
                    <InputError :message="form.errors.occurred_on" />
                </div>

                <div class="grid grid-cols-1 gap-2">
                    <Label for="entry-description">{{
                        t('Description')
                    }}</Label>
                    <Input
                        id="entry-description"
                        v-model="description"
                        autocomplete="off"
                        maxlength="255"
                    />
                    <InputError
                        :message="errors.description || form.errors.description"
                    />
                </div>

                <div class="grid grid-cols-1 gap-2">
                    <Label for="entry-payer">
                        {{ kind === 'debt' ? t('Lent by') : t('Paid by') }}
                    </Label>
                    <Select v-model="payerKey">
                        <SelectTrigger
                            id="entry-payer"
                            class="w-full *:data-[slot=select-value]:min-w-0 *:data-[slot=select-value]:overflow-hidden"
                        >
                            <SelectValue />
                        </SelectTrigger>
                        <SelectContent>
                            <SelectItem
                                v-for="party in choices"
                                :key="keyOf(party)"
                                :value="keyOf(party)"
                            >
                                {{ party.name }}
                            </SelectItem>
                        </SelectContent>
                    </Select>
                    <InputError
                        :message="
                            form.errors['payer.id'] || form.errors['payer.type']
                        "
                    />
                </div>

                <div class="grid grid-cols-[1fr_5.5rem] gap-3">
                    <div class="grid min-w-0 grid-cols-1 gap-2">
                        <Label for="entry-total">{{ t('Total') }}</Label>
                        <Input
                            id="entry-total"
                            v-model="totalText"
                            inputmode="decimal"
                            autocomplete="off"
                        />
                        <InputError
                            :message="errors.total || form.errors.total_minor"
                        />
                    </div>
                    <div class="grid min-w-0 grid-cols-1 gap-2">
                        <Label for="entry-currency">{{ t('Currency') }}</Label>
                        <Input
                            id="entry-currency"
                            v-model="currency"
                            autocomplete="off"
                            maxlength="3"
                            class="uppercase"
                        />
                        <InputError
                            :message="errors.currency || form.errors.currency"
                        />
                    </div>
                </div>

                <div v-if="foreign" class="grid grid-cols-1 gap-2">
                    <Label for="entry-rate">
                        {{ t('Exchange rate (optional)') }}
                    </Label>
                    <Input
                        id="entry-rate"
                        v-model="rateText"
                        inputmode="decimal"
                        autocomplete="off"
                        :placeholder="
                            t(':base per :currency', {
                                base: baseCurrency,
                                currency: code,
                            })
                        "
                    />
                    <p class="text-xs text-muted-foreground">
                        {{
                            t(
                                'Leave it empty to use the rate of the day. A rate you type is kept and marked as set by hand.',
                            )
                        }}
                    </p>
                    <InputError :message="errors.rate || form.errors.rate" />
                </div>

                <template v-if="isExpense">
                    <div class="grid grid-cols-1 gap-2">
                        <Label for="entry-split">{{ t('Split') }}</Label>
                        <Select v-model="mode">
                            <SelectTrigger
                                id="entry-split"
                                class="w-full *:data-[slot=select-value]:min-w-0 *:data-[slot=select-value]:overflow-hidden"
                            >
                                <SelectValue />
                            </SelectTrigger>
                            <SelectContent>
                                <SelectItem value="equal">
                                    {{ t('Equally') }}
                                </SelectItem>
                                <SelectItem value="amounts">
                                    {{ t('By amount') }}
                                </SelectItem>
                                <SelectItem value="percentages">
                                    {{ t('By percentage') }}
                                </SelectItem>
                            </SelectContent>
                        </Select>
                        <InputError :message="form.errors.split" />
                    </div>

                    <fieldset
                        class="grid grid-cols-1 gap-2"
                        data-testid="shares"
                    >
                        <legend class="text-sm font-medium">
                            {{
                                mode === 'equal'
                                    ? t('Who shares it')
                                    : mode === 'amounts'
                                      ? t('Amount for each')
                                      : t('Percentage for each')
                            }}
                        </legend>
                        <div
                            v-for="(party, index) in choices"
                            :key="keyOf(party)"
                            class="flex items-center gap-3"
                            :data-share="party.name"
                        >
                            <template v-if="mode === 'equal'">
                                <Checkbox
                                    :id="`share-${index}`"
                                    :model-value="
                                        included[keyOf(party)] === true
                                    "
                                    @update:model-value="
                                        included[keyOf(party)] = $event === true
                                    "
                                />
                                <Label
                                    :for="`share-${index}`"
                                    class="min-w-0 flex-1 font-normal break-words"
                                >
                                    {{ party.name }}
                                </Label>
                                <span
                                    v-if="
                                        equalAmounts[keyOf(party)] !== undefined
                                    "
                                    class="text-sm whitespace-nowrap text-muted-foreground"
                                >
                                    {{ money(equalAmounts[keyOf(party)] ?? 0) }}
                                </span>
                            </template>
                            <template v-else>
                                <Label
                                    :for="`share-${index}`"
                                    class="min-w-0 flex-1 font-normal break-words"
                                >
                                    {{ party.name }}
                                </Label>
                                <Input
                                    :id="`share-${index}`"
                                    v-model="texts[keyOf(party)]"
                                    inputmode="decimal"
                                    autocomplete="off"
                                    class="w-28 text-right"
                                    :placeholder="
                                        mode === 'amounts' ? '0' : '0 %'
                                    "
                                />
                            </template>
                        </div>
                        <p
                            class="text-sm"
                            :class="
                                check.status === 'ok'
                                    ? 'text-emerald-700 dark:text-emerald-300'
                                    : 'text-muted-foreground'
                            "
                            role="status"
                            :data-status="check.status"
                            data-testid="share-check"
                        >
                            {{ checkText }}
                        </p>
                        <InputError :message="errors.shares" />
                    </fieldset>
                </template>

                <div v-else class="grid grid-cols-1 gap-2">
                    <Label for="entry-recipient">
                        {{ kind === 'debt' ? t('Borrowed by') : t('Paid to') }}
                    </Label>
                    <Select v-model="recipientKey">
                        <SelectTrigger
                            id="entry-recipient"
                            class="w-full *:data-[slot=select-value]:min-w-0 *:data-[slot=select-value]:overflow-hidden"
                        >
                            <SelectValue />
                        </SelectTrigger>
                        <SelectContent>
                            <SelectItem
                                v-for="party in others"
                                :key="keyOf(party)"
                                :value="keyOf(party)"
                            >
                                {{ party.name }}
                            </SelectItem>
                        </SelectContent>
                    </Select>
                    <InputError :message="errors.shares" />
                </div>

                <DialogFooter>
                    <Button
                        type="submit"
                        :disabled="form.processing"
                        data-testid="save-entry"
                    >
                        {{ entry === null ? t('Add') : t('Save') }}
                    </Button>
                </DialogFooter>
            </form>
        </DialogContent>
    </Dialog>
</template>
