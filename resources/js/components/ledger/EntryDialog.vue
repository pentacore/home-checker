<script setup lang="ts">
import { router, useHttp, usePage } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import ApiActionAlert from '@/components/ApiActionAlert.vue';
import CategorySelect from '@/components/CategorySelect.vue';
import InputError from '@/components/InputError.vue';
import ShareFields from '@/components/ledger/ShareFields.vue';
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
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { useApiAction } from '@/composables/useApiAction';
import { useShareSplit } from '@/composables/useShareSplit';
import type { SharePart } from '@/composables/useShareSplit';
import { useTranslate } from '@/composables/useTranslate';
import { parseDecimalInput } from '@/lib/decimalInput';
import { changedCategory } from '@/lib/expenses';
import { inferSplit, parsePartyKey, partiesFor, partyKey } from '@/lib/ledger';
import type { PartyRef } from '@/lib/ledger';
import { moneyInputValue, parseMoneyInput } from '@/lib/parseMoneyInput';
import { store, update } from '@/routes/ledger-entries';
import type { EntryKind, SplitMode } from '@/typefinder/enums';
import type {
    CategoryResource,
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
    /** What an expense can be for. */
    categories: CategoryResource[];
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
const category = ref<number | null>(null);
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
    parts: [] as SharePart[],
}).transform((data) => ({
    ...data,
    ...(isExpense.value
        ? changedCategory(category.value, props.entry?.category_id ?? null)
        : {}),
}));

/** The API's error for a field that the form's own data does not have. */
const errorOf = (field: string): string | undefined =>
    (form.errors as Record<string, string | undefined>)[field];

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

const split = useShareSplit({ choices, payerKey, totalMinor, code });

const others = computed(() =>
    choices.value.filter((party) => keyOf(party) !== payerKey.value),
);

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
                'Money that someone handed over to one other person, who now owes the whole amount. If something was bought for the other person, choose Expense instead and give them the whole share.',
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
    split.startEqual(props.parties);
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
    split.texts.value = {};
    split.included.value = {};
    split.order.value = entry.shares.map((share) => partyKey(share.party));
    recipientKey.value = '';

    const shares = entry.shares.map((share) => ({
        key: partyKey(share.party),
        minor: share.amount.minor,
    }));

    if (entry.kind !== 'expense') {
        recipientKey.value = shares[0]?.key ?? '';
        split.mode.value = 'equal';

        return;
    }

    split.mode.value = inferSplit(entry.total.minor, shares);

    for (const share of shares) {
        split.included.value[share.key] = true;
        split.texts.value[share.key] = moneyInputValue(
            share.minor,
            entry.total.currency,
        );
    }
}

watch(open, (isOpen) => {
    if (!isOpen) {
        return;
    }

    category.value = props.entry?.category_id ?? null;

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

    return split.parts();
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
        ...(parts === null ? { shares: split.checkText.value } : {}),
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
    form.split = isExpense.value ? split.mode.value : null;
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
                'category_id',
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

                <CategorySelect
                    v-if="isExpense"
                    id="entry-category"
                    v-model="category"
                    :categories="categories"
                    :current="entry?.category_id"
                    :error="errorOf('category_id')"
                />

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

                <ShareFields
                    v-if="isExpense"
                    id="entry"
                    :split="split"
                    :errors="{
                        split: form.errors.split,
                        shares: errors.shares,
                    }"
                />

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
