<script setup lang="ts">
import { router, useHttp, usePage } from '@inertiajs/vue3';
import { computed, nextTick, ref, watch } from 'vue';
import ApiActionAlert from '@/components/ApiActionAlert.vue';
import CategorySelect from '@/components/CategorySelect.vue';
import InputError from '@/components/InputError.vue';
import ShareFields from '@/components/ledger/ShareFields.vue';
import TextField from '@/components/mortgage/TextField.vue';
import AmountFields from '@/components/personal/AmountFields.vue';
import ChoiceField from '@/components/personal/ChoiceField.vue';
import PaidWithField from '@/components/personal/expenses/PaidWithField.vue';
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
import { formatMoney } from '@/composables/useFormat';
import { useShareSplit } from '@/composables/useShareSplit';
import { useTranslate } from '@/composables/useTranslate';
import { parseDecimalInput } from '@/lib/decimalInput';
import {
    TEXT_LENGTH,
    suggestedCategory,
    usableCards,
    whoSees,
} from '@/lib/expenses';
import type { Card, Category, Suggestion } from '@/lib/expenses';
import { parsePartyKey, partiesFor, partyKey } from '@/lib/ledger';
import { moneyInputValue, parseMoneyInput } from '@/lib/parseMoneyInput';
import { currencyCode } from '@/lib/personal';
import { showFieldError } from '@/lib/showFieldError';
import { store as storeEntry } from '@/routes/ledger-entries';
import { update as updateCard } from '@/routes/personal-card-marks';
import { share, store, update } from '@/routes/personal-expenses';
import type {
    PartyResource,
    PersonalExpenseResource,
} from '@/typefinder/resources';

/**
 * Writes down money that was spent. What was bought for oneself is an own expense; what is shared is an entry of the ledger,
 * by the ledger's own rules. An own expense can be changed here, and made a shared one, which cannot be undone.
 *
 * Which card paid is private, so for an entry of the ledger it is a second request. When that one fails the entry is there
 * already: the dialog then has nothing left but the card to try again, so that the purchase can never be entered twice.
 */
const props = defineProps<{
    /** Null to add one. */
    expense: PersonalExpenseResource | null;
    categories: Category[];
    cards: Card[];
    /** Who can share an expense; null for someone who cannot write in the ledger, who then has no such choice. */
    parties: PartyResource[] | null;
    /** The ids of the other members who read all of the ledger. */
    ledgerReaders: number[];
    suggestions: Suggestion[];
    baseCurrency: string;
    today: string;
    /** Whether the expense is in a closed month, where only its category can be changed. */
    closed?: boolean;
}>();

const open = defineModel<boolean>('open', { required: true });

const emit = defineEmits<{
    /** What was written down, after the page was read again. */
    saved: [purchase: { text: string; day: string }];
    remove: [expense: PersonalExpenseResource];
}>();

const { t } = useTranslate();
const { message, run, clear } = useApiAction();
const page = usePage();

const amountText = ref('');
const currencyText = ref('');
const rateText = ref('');
const description = ref('');
const day = ref('');
const category = ref<number | null>(null);
/** What the category is as long as no text suggests another and nobody has chosen one. */
const startCategory = ref<number | null>(null);
const categoryTouched = ref(false);
const isShared = ref(false);
const payerKey = ref('');
const card = ref<string | null>(null);

const localErrors = ref<Record<string, string>>({});
const formElement = ref<HTMLFormElement | null>(null);

/** Set at once, before any request: a second press or Enter must find it. */
const busy = ref(false);
/** What was saved last while the dialog stays open for more. */
const savedText = ref('');
/** The entry that is in the ledger, but whose card is not saved. */
const pending = ref<{ entry: number; text: string; day: string } | null>(null);

let body: Record<string, unknown> = {};
const form = useHttp({}).transform(() => body);

const errorOf = (...fields: string[]): string | undefined =>
    fields
        .map(
            (field) =>
                localErrors.value[field] ??
                (form.errors as Record<string, string | undefined>)[field],
        )
        .find((text) => text);

const me = computed(() => `member:${page.props.auth.user?.id}`);
const code = computed(() => currencyText.value.trim().toUpperCase());
const currency = computed(() => currencyCode(currencyText.value));
const foreign = computed(
    () => currency.value !== null && currency.value !== props.baseCurrency,
);
const totalMinor = computed(() =>
    parseMoneyInput(amountText.value, code.value),
);

const people = computed(() => partiesFor('expense', props.parties ?? [], null));
const split = useShareSplit({ choices: people, payerKey, totalMinor, code });

/** Whether an own expense is about to leave the private page. */
const becomesShared = computed(() => props.expense !== null && isShared.value);
const paidMyself = computed(
    () => !isShared.value || payerKey.value === me.value,
);
const offeredCards = computed(() =>
    paidMyself.value ? usableCards(props.cards, day.value) : [],
);
const isAhead = computed(() => day.value > props.today);
const seenBy = computed(() =>
    whoSees(
        props.parties ?? [],
        props.ledgerReaders,
        page.props.auth.user?.id ?? 0,
        [...split.holders.value, payerKey.value],
    ),
);

/**
 * A new purchase, on the same day and in the same category when it is one after another. The rest starts over, above all that
 * it is only one's own: what is shared is chosen each time, as it cannot be taken back.
 */
function startNew(sameDay?: string, sameCategory: number | null = null): void {
    currencyText.value = props.baseCurrency;
    isShared.value = false;
    payerKey.value = me.value;
    card.value = null;
    split.startEqual(props.parties ?? []);
    day.value = sameDay ?? props.today;
    startCategory.value = sameCategory;
    category.value = sameCategory;
    categoryTouched.value = false;
    amountText.value = '';
    rateText.value = '';
    description.value = '';
    localErrors.value = {};
    form.clearErrors();
}

/** A decimal string without the zeros at its end. */
const withoutZeros = (decimal: string): string =>
    decimal.replace(/(\.\d*?)0+$/, '$1').replace(/\.$/, '');

function startEdit(expense: PersonalExpenseResource): void {
    day.value = expense.spent_on;
    description.value = expense.description;
    amountText.value = moneyInputValue(
        expense.total.minor,
        expense.total.currency,
    );
    currencyText.value = expense.total.currency;
    rateText.value =
        expense.rate_overridden && expense.rate
            ? withoutZeros(expense.rate)
            : '';
    category.value = expense.category_id;
    // What is there already is not changed by a suggestion.
    categoryTouched.value = true;
    card.value = expense.card?.id ?? null;
    localErrors.value = {};
    form.clearErrors();
}

watch(open, (isOpen) => {
    if (!isOpen) {
        return;
    }

    busy.value = false;
    pending.value = null;
    savedText.value = '';
    clear();
    startNew();

    if (props.expense !== null) {
        startEdit(props.expense);
    }
});

watch(description, (text) => {
    if (!categoryTouched.value) {
        category.value =
            suggestedCategory(props.suggestions, text) ?? startCategory.value;
    }
});

function chooseCategory(chosen: number | null): void {
    category.value = chosen;
    categoryTouched.value = true;
}

// A card that cannot have paid it is not sent, nor hidden with its choice still made.
watch(offeredCards, (offered) => {
    if (!offered.some(({ id }) => id === card.value)) {
        card.value = null;
    }
});

/** Stays open while something is being saved: closed and opened again, it would let the same purchase be entered twice. */
function setOpen(value: boolean): void {
    if (value || !busy.value) {
        open.value = value;
    }
}

type Purchase = {
    day: string;
    description: string;
    minor: number;
    currency: string;
    rate: string | null;
};

/** What both kinds have, or null with the reasons in localErrors. */
function readPurchase(): Purchase | null {
    const typed = description.value.trim();
    const minor = totalMinor.value;
    const rate =
        foreign.value && rateText.value.trim() !== ''
            ? parseDecimalInput(rateText.value, { whole: 10, decimals: 8 })
            : null;
    const errors: Record<string, string> = {};

    if (currency.value === null) {
        errors.currency = t('Enter a currency code like SEK.');
    } else if (minor === null || minor <= 0) {
        errors.total_minor = t(
            'Enter an amount like 12 500 or 12500,50, with at most the decimals the currency has.',
        );
    }

    if (typed === '') {
        errors.description = t('Say what it was for.');
    }

    if (day.value === '') {
        errors.spent_on = t('Choose a day.');
    }

    if (foreign.value && rateText.value.trim() !== '' && rate === null) {
        errors.rate = t(
            'Enter a rate like 11,4825, with at most eight decimals.',
        );
    }

    if (isShared.value && split.check.value.status !== 'ok') {
        errors.shares = split.checkText.value;
    }

    localErrors.value = errors;

    return Object.keys(errors).length > 0 ||
        minor === null ||
        currency.value === null
        ? null
        : {
              day: day.value,
              description: typed,
              minor,
              currency: currency.value,
              rate,
          };
}

/** What differs from the expense there is, so that nothing changed elsewhere is put back. */
function changesOf(
    expense: PersonalExpenseResource,
    purchase: Purchase,
): Record<string, unknown> {
    const isOther =
        purchase.minor !== expense.total.minor ||
        purchase.currency !== expense.total.currency;
    const rateOf = (rate: string | null): string | null =>
        rate === null ? null : withoutZeros(rate);
    const sameRate =
        rateOf(purchase.rate) ===
        rateOf(expense.rate_overridden ? expense.rate : null);

    return {
        ...(purchase.day === expense.spent_on
            ? {}
            : { spent_on: purchase.day }),
        ...(purchase.description === expense.description
            ? {}
            : { description: purchase.description }),
        ...(isOther
            ? { total_minor: purchase.minor, currency: purchase.currency }
            : {}),
        ...(sameRate || !foreign.value ? {} : { rate: purchase.rate }),
        ...categoryChange(expense),
        ...(card.value === (expense.card?.id ?? null)
            ? {}
            : { debt_id: card.value }),
    };
}

const categoryChange = (
    expense: PersonalExpenseResource,
): Record<string, unknown> =>
    category.value === expense.category_id
        ? {}
        : { category_id: category.value };

const ownBody = (purchase: Purchase): Record<string, unknown> => ({
    spent_on: purchase.day,
    description: purchase.description,
    total_minor: purchase.minor,
    currency: purchase.currency,
    ...(purchase.rate === null ? {} : { rate: purchase.rate }),
    category_id: category.value,
    debt_id: card.value,
});

const entryBody = (purchase: Purchase): Record<string, unknown> => ({
    kind: 'expense',
    occurred_on: purchase.day,
    description: purchase.description,
    payer: parsePartyKey(payerKey.value),
    total_minor: purchase.minor,
    currency: purchase.currency,
    rate: purchase.rate,
    split: split.mode.value,
    parts: split.parts(),
    category_id: category.value,
});

const FIELDS = [
    'spent_on',
    'occurred_on',
    'description',
    'total_minor',
    'currency',
    'category_id',
];

/** The fields there is a place for an error at as the form is now: any other error goes to the alert. */
const shownFields = (): string[] => [
    ...FIELDS,
    ...(foreign.value ? ['rate'] : []),
    ...(offeredCards.value.length > 0 ? ['debt_id'] : []),
    ...(isShared.value ? ['payer.type', 'payer.id', 'split', 'parts'] : []),
];

const written = (purchase: Purchase): string =>
    `${purchase.description}, ${formatMoney({ minor: purchase.minor, currency: purchase.currency })}`;

/** The id of an entry in the answer that made it. */
const idOf = (answer: unknown): number | null => {
    const id = (answer as { data?: { id?: unknown } } | undefined)?.data?.id;

    return typeof id === 'number' ? id : null;
};

/** It is stored: closes, or makes room for the next one. */
function finish(text: string, savedDay: string, more: boolean): void {
    const purchase = { text, day: savedDay };

    if (more) {
        startNew(savedDay, category.value);
        savedText.value = t('Saved: :what', { what: text });
        focusAmount();
        router.reload();

        return;
    }

    open.value = false;
    router.reload({ onSuccess: () => emit('saved', purchase) });
}

function focusAmount(): void {
    void nextTick(() =>
        formElement.value
            ?.querySelector<HTMLInputElement>('#expense-amount')
            ?.focus(),
    );
}

/** To the first field with an error, so that it is where one goes on from with the keyboard too. */
async function goToError(): Promise<void> {
    const field = await showFieldError(formElement.value);

    field
        ?.querySelector<HTMLElement>('input, button, [role="combobox"]')
        ?.focus();
}

async function save(more: boolean): Promise<void> {
    if (busy.value || pending.value !== null) {
        return;
    }

    busy.value = true;
    savedText.value = '';

    try {
        await send(more);
    } finally {
        busy.value = false;
    }

    if (pending.value !== null) {
        // The button that was pressed is gone with the form.
        await nextTick();
        document
            .querySelector<HTMLElement>('[data-testid="retry-card"]')
            ?.focus();
    }
}

async function send(more: boolean): Promise<void> {
    const { expense } = props;

    if (expense !== null && props.closed) {
        await sendChanges(expense, categoryChange(expense), {
            text: expense.description,
            day: expense.spent_on,
        });

        return;
    }

    const purchase = readPurchase();

    if (purchase === null) {
        clear();
        await goToError();

        return;
    }

    const done = { text: written(purchase), day: purchase.day };

    if (expense !== null && !isShared.value) {
        await sendChanges(expense, changesOf(expense, purchase), done);

        return;
    }

    const toLedger = isShared.value;
    let entry: number | null = null;

    body = toLedger ? entryBody(purchase) : ownBody(purchase);

    const saved = await run(
        async () => {
            const target =
                expense !== null
                    ? share({ expense: expense.id })
                    : toLedger
                      ? storeEntry()
                      : store();
            const answer = await form.submit(target);

            entry = idOf(answer);

            return answer;
        },
        { fields: shownFields() },
    );

    if (!saved) {
        await goToError();

        return;
    }

    // An own expense that becomes a shared one takes its card with it.
    const cardThere = expense?.card?.id ?? null;

    if (toLedger && entry !== null && card.value !== cardThere) {
        const left = { entry, ...done };

        if (!(await saveCard(left))) {
            pending.value = left;
            router.reload();

            return;
        }
    }

    finish(done.text, done.day, more);
}

async function sendChanges(
    expense: PersonalExpenseResource,
    changes: Record<string, unknown>,
    done: { text: string; day: string },
): Promise<void> {
    if (Object.keys(changes).length === 0) {
        open.value = false;

        return;
    }

    body = changes;

    const saved = await run(
        () => form.submit(update({ expense: expense.id })),
        { fields: props.closed ? ['category_id'] : shownFields() },
    );

    if (saved) {
        finish(done.text, done.day, false);
    } else {
        await goToError();
    }
}

function saveCard({ entry }: { entry: number }): Promise<boolean> {
    body = { debt_id: card.value };

    return run(() => form.submit(updateCard({ entry })));
}

async function retryCard(): Promise<void> {
    const left = pending.value;

    if (left === null || busy.value) {
        return;
    }

    busy.value = true;

    try {
        if (await saveCard(left)) {
            finish(left.text, left.day, false);
        }
    } finally {
        busy.value = false;
    }
}

const title = computed(() => {
    if (pending.value !== null) {
        return t('The expense is saved, but not the card');
    }

    return props.expense === null
        ? t('Add expense')
        : t('Edit :name', { name: props.expense.description });
});
</script>

<template>
    <Dialog :open="open" @update:open="setOpen">
        <DialogContent class="max-h-[calc(100dvh-2rem)] overflow-y-auto">
            <div v-if="pending" class="space-y-5" data-testid="card-pending">
                <DialogHeader>
                    <DialogTitle class="px-4 break-words sm:px-0">
                        {{ title }}
                    </DialogTitle>
                    <DialogDescription class="break-words">
                        {{
                            t(
                                ':what is in the ledger. Do not enter it again. Without the card it counts as paid from an account or with cash.',
                                { what: pending.text },
                            )
                        }}
                    </DialogDescription>
                </DialogHeader>
                <ApiActionAlert :message="message" reveal />
                <DialogFooter class="gap-2">
                    <Button
                        type="button"
                        variant="outline"
                        data-testid="leave-card"
                        @click="open = false"
                    >
                        {{ t('Leave it without the card') }}
                    </Button>
                    <Button
                        type="button"
                        :disabled="busy"
                        data-testid="retry-card"
                        @click="retryCard"
                    >
                        {{ t('Try the card again') }}
                    </Button>
                </DialogFooter>
            </div>

            <form
                v-else
                ref="formElement"
                class="space-y-5"
                data-testid="expense-form"
                @submit.prevent="save(false)"
            >
                <DialogHeader>
                    <DialogTitle class="px-4 break-words sm:px-0">
                        {{ title }}
                    </DialogTitle>
                    <DialogDescription>
                        {{
                            closed
                                ? t(
                                      'The month is closed, so only the category can be changed. Reopen the month to change the rest.',
                                  )
                                : t(
                                      'Something you have bought or will buy. What comes back is added on My payments.',
                                  )
                        }}
                    </DialogDescription>
                </DialogHeader>

                <ApiActionAlert :message="message" reveal />
                <p
                    role="status"
                    class="text-sm break-words text-emerald-700 empty:hidden dark:text-emerald-300"
                    data-testid="saved-one"
                >
                    {{ savedText }}
                </p>

                <template v-if="!closed">
                    <AmountFields
                        id="expense"
                        v-model:amount="amountText"
                        v-model:currency="currencyText"
                        :errors="{
                            amount: errorOf('total_minor'),
                            currency: errorOf('currency'),
                        }"
                    />

                    <TextField
                        v-if="foreign"
                        id="expense-rate"
                        v-model="rateText"
                        inputmode="decimal"
                        :label="t('Exchange rate (optional)')"
                        :placeholder="
                            t(':base per :currency', {
                                base: baseCurrency,
                                currency: code,
                            })
                        "
                        :hint="
                            t(
                                'Leave it empty to use the rate of the day. A rate you type is kept and marked as set by hand.',
                            )
                        "
                        :error="errorOf('rate')"
                    />

                    <div class="grid gap-2">
                        <Label for="expense-what">{{ t('What') }}</Label>
                        <Input
                            id="expense-what"
                            v-model="description"
                            autocomplete="off"
                            :maxlength="TEXT_LENGTH"
                        />
                        <InputError :message="errorOf('description')" />
                    </div>

                    <div class="space-y-2">
                        <TextField
                            id="expense-day"
                            v-model="day"
                            type="date"
                            :label="t('Day')"
                            :error="errorOf('spent_on', 'occurred_on')"
                        />
                        <p
                            v-if="isAhead"
                            class="text-xs text-muted-foreground"
                            data-testid="ahead"
                        >
                            {{
                                isShared
                                    ? t(
                                          'Upcoming: it counts in that month already. In the balance between you it counts at once.',
                                      )
                                    : t(
                                          'Upcoming: it counts in that month already.',
                                      )
                            }}
                        </p>
                    </div>
                </template>

                <CategorySelect
                    id="expense-category"
                    :model-value="category"
                    :categories="categories"
                    :current="expense?.category_id"
                    :error="errorOf('category_id')"
                    @update:model-value="chooseCategory"
                />

                <template v-if="!closed">
                    <fieldset v-if="parties" class="space-y-2">
                        <legend class="sr-only">
                            {{ t('Who it is for') }}
                        </legend>
                        <div class="flex flex-wrap gap-x-6 gap-y-1">
                            <label
                                v-for="choice in [
                                    { value: false, label: t('Only mine') },
                                    { value: true, label: t('Shared expense') },
                                ]"
                                :key="String(choice.value)"
                                class="flex min-h-9 items-center gap-2 text-sm"
                            >
                                <input
                                    v-model="isShared"
                                    type="radio"
                                    name="expense-shared"
                                    :value="choice.value"
                                    class="size-4 accent-primary"
                                    :data-testid="
                                        choice.value ? 'is-shared' : 'is-own'
                                    "
                                />
                                {{ choice.label }}
                            </label>
                        </div>
                        <template v-if="isShared">
                            <p
                                class="text-sm break-words"
                                data-testid="seen-by"
                            >
                                {{
                                    seenBy.length > 0
                                        ? t('Seen in the ledger by :names.', {
                                              names: seenBy.join(', '),
                                          })
                                        : t(
                                              'It is written in the ledger of the household.',
                                          )
                                }}
                            </p>
                            <p
                                v-if="becomesShared"
                                class="text-sm break-words text-amber-700 dark:text-amber-300"
                                data-testid="no-way-back"
                            >
                                {{
                                    t(
                                        'It moves from your expenses to the ledger, and cannot be made only yours again.',
                                    )
                                }}
                            </p>
                        </template>
                    </fieldset>

                    <template v-if="isShared">
                        <ChoiceField
                            v-if="!becomesShared"
                            id="expense-payer"
                            v-model="payerKey"
                            :label="t('Paid for by')"
                            :choices="
                                people.map((party) => ({
                                    value: partyKey(party),
                                    label: party.name,
                                }))
                            "
                            :error="errorOf('payer.id', 'payer.type')"
                        />
                        <ShareFields
                            id="expense"
                            :split="split"
                            :errors="{
                                split: errorOf('split'),
                                shares: errorOf('shares', 'parts'),
                            }"
                        />
                    </template>

                    <PaidWithField
                        v-if="offeredCards.length > 0"
                        id="expense-card"
                        v-model="card"
                        :cards="offeredCards"
                        :error="errorOf('debt_id')"
                    />
                </template>

                <DialogFooter class="gap-2">
                    <Button
                        v-if="expense && !closed"
                        type="button"
                        variant="outline"
                        class="sm:mr-auto"
                        :disabled="busy"
                        data-testid="remove-expense"
                        @click="emit('remove', expense)"
                    >
                        {{ t('Remove') }}
                    </Button>
                    <Button
                        v-if="!expense"
                        type="button"
                        variant="outline"
                        :disabled="busy"
                        data-testid="save-and-more"
                        @click="save(true)"
                    >
                        {{ t('Save and add another') }}
                    </Button>
                    <Button
                        type="submit"
                        :disabled="busy"
                        data-testid="save-expense"
                    >
                        {{ becomesShared ? t('Save as shared') : t('Save') }}
                    </Button>
                </DialogFooter>
            </form>
        </DialogContent>
    </Dialog>
</template>
