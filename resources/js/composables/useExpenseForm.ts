import { router, useHttp, usePage } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import type { Ref } from 'vue';
import { useApiAction } from '@/composables/useApiAction';
import { formatMoney } from '@/composables/useFormat';
import { useShareSplit } from '@/composables/useShareSplit';
import { useTranslate } from '@/composables/useTranslate';
import { parseDecimalInput } from '@/lib/decimalInput';
import {
    categoryChange,
    changesOf,
    entryBody,
    idOf,
    ownBody,
    withoutZeros,
} from '@/lib/expenseForm';
import type { Purchase } from '@/lib/expenseForm';
import { suggestedCategory, usableCards, whoSees } from '@/lib/expenses';
import type { Card, SavedPurchase, Suggestion } from '@/lib/expenses';
import { partiesFor } from '@/lib/ledger';
import { moneyInputValue, parseMoneyInput } from '@/lib/parseMoneyInput';
import { currencyCode } from '@/lib/personal';
import { rememberSignIn } from '@/lib/signedOutPages';
import type { RememberedSignIn } from '@/lib/signedOutPages';
import { store as storeEntry } from '@/routes/ledger-entries';
import { update as updateCard } from '@/routes/personal-card-marks';
import { share, store, update } from '@/routes/personal-expenses';
import type {
    PartyResource,
    PersonalExpenseResource,
} from '@/typefinder/resources';

export type ExpenseFormOptions = {
    /** Null to add one. */
    expense: PersonalExpenseResource | null;
    cards: Card[];
    /** Who can share an expense; null for someone who cannot write in the ledger. */
    parties: PartyResource[] | null;
    /** The ids of the other members who read all of the ledger. */
    ledgerReaders: number[];
    /** The months (`YYYY-MM`) opened before the ledger counted, where a shared expense is in no figure. */
    uncountedMonths: string[];
    suggestions: Suggestion[];
    baseCurrency: string;
    today: string;
    /** Whether only the category can be changed. */
    closed?: boolean;
};

/**
 * What became of a press on save: `closed` when it is stored and the form is done, `more` when there is room for the next,
 * `refused` when something is wrong, `card` when only the card is left, and `nothing` when the press did not count.
 */
export type SaveResult = 'closed' | 'more' | 'refused' | 'card' | 'nothing';

const FIELDS = [
    'spent_on',
    'occurred_on',
    'description',
    'total_minor',
    'currency',
    'category_id',
];

/**
 * The form for an expense, own or shared: what is typed, what can be chosen, and the requests that save it. `ExpenseDialog`
 * draws it.
 *
 * Which card paid is private, so for a new entry of the ledger it is a second request. When that one fails the entry is there
 * already: `pending` then has all that is left to do, so that the purchase can never be entered twice.
 */
export function useExpenseForm(
    props: Readonly<ExpenseFormOptions>,
    open: Ref<boolean>,
    /** Told what was written down since the form was opened, once it is closed. */
    onSaved: (purchases: SavedPurchase[]) => void,
) {
    const { t } = useTranslate();
    const { message, lost, run, clear } = useApiAction();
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
    /** The card that was chosen last, also while it cannot be: see `card`. */
    const chosenCard = ref<string | null>(null);

    const localErrors = ref<Record<string, string>>({});

    /** Set at once, before any request: a second press or Enter must find it. */
    const busy = ref(false);
    /** What was saved last while the form stays open for more. */
    const savedText = ref('');
    /** What is in the ledger, but whose card is not saved. Without an id, the card can only be set from the list. */
    const pending = ref<
        | (SavedPurchase & {
              entry: number | null;
              card: string | null;
          })
        | null
    >(null);
    /** All that was saved since the form was opened. */
    let done: SavedPurchase[] = [];
    /** Which opening of the form it is: an answer to an earlier one has nothing to do with it. */
    let opening = 0;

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

    const people = computed(() =>
        partiesFor('expense', props.parties ?? [], null),
    );
    const split = useShareSplit({
        choices: people,
        payerKey,
        totalMinor,
        code,
    });

    /** Whether an own expense is about to leave the private page. */
    const becomesShared = computed(
        () => props.expense !== null && isShared.value,
    );
    const paidMyself = computed(
        () => !isShared.value || payerKey.value === me.value,
    );
    const offeredCards = computed(() =>
        paidMyself.value ? usableCards(props.cards, day.value) : [],
    );
    /**
     * The card that is shown and sent: the chosen one, as long as it can have paid. The choice itself is kept, so that it is
     * there again when a day is typed anew or the payer is changed back.
     */
    const card = computed({
        get: () =>
            offeredCards.value.some(({ id }) => id === chosenCard.value)
                ? chosenCard.value
                : null,
        set: (chosen) => {
            chosenCard.value = chosen;
        },
    });
    /** The month of a shared expense when the ledger does not count in it, or null. */
    const uncountedMonth = computed(() => {
        const month = day.value.slice(0, 7);

        return isShared.value && props.uncountedMonths.includes(month)
            ? month
            : null;
    });
    /** Whether what is left rises when it is saved: the own expense is in it, unless a card paid, and the shared one is not. */
    const raisesLeft = computed(
        () =>
            uncountedMonth.value !== null &&
            props.expense !== null &&
            props.expense.card === null,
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
     * A new purchase, on the same day and in the same category when it is one after another. The rest starts over, above all
     * that it is only one's own: what is shared is chosen each time, as it cannot be taken back.
     */
    function startNew(
        sameDay?: string,
        sameCategory: number | null = null,
    ): void {
        currencyText.value = props.baseCurrency;
        isShared.value = false;
        payerKey.value = me.value;
        chosenCard.value = null;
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
        chosenCard.value = expense.card?.id ?? null;
    }

    watch(
        open,
        (isOpen) => {
            if (!isOpen) {
                return;
            }

            opening++;
            done = [];
            busy.value = false;
            pending.value = null;
            savedText.value = '';
            clear();
            startNew();

            if (props.expense !== null) {
                startEdit(props.expense);
            }
        },
        { immediate: true },
    );

    watch(description, (text) => {
        if (!categoryTouched.value) {
            category.value =
                suggestedCategory(props.suggestions, text) ??
                startCategory.value;
        }
    });

    function chooseCategory(chosen: number | null): void {
        category.value = chosen;
        categoryTouched.value = true;
    }

    /** Stays open while something is being saved: closed and opened again, it would let the same purchase be entered twice. */
    function setOpen(value: boolean): void {
        if (value) {
            open.value = true;
        } else if (!busy.value) {
            open.value = false;

            if (done.length > 0) {
                onSaved(done);
            }
        }
    }

    /** What is typed, or null with the reasons in localErrors. */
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
                  category: category.value,
                  card: card.value,
              };
    }

    /** The fields there is a place for an error at as the form is now: any other error goes to the alert. */
    const shownFields = (): string[] => [
        ...FIELDS,
        ...(foreign.value ? ['rate'] : []),
        ...(offeredCards.value.length > 0 ? ['debt_id'] : []),
        ...(isShared.value ? ['payer.type', 'payer.id', 'split', 'parts'] : []),
    ];

    /** It is stored: closes, or makes room for the next one. */
    function finish(purchase: SavedPurchase, more: boolean): SaveResult {
        done.push(purchase);

        if (more) {
            startNew(purchase.day, category.value);
            savedText.value = t('Saved: :what', { what: purchase.text });
            router.reload();

            return 'more';
        }

        const saved = done;

        open.value = false;
        router.reload({ onSuccess: () => onSaved(saved) });

        return 'closed';
    }

    /** Runs what a press started, unless something is on its way already. */
    async function once(
        action: (
            isCurrent: () => boolean,
            signIn: RememberedSignIn,
        ) => Promise<SaveResult>,
    ): Promise<SaveResult> {
        if (busy.value) {
            return 'nothing';
        }

        const mine = opening;
        const signIn = rememberSignIn();
        const isSameOpening = (): boolean => mine === opening;
        // Also after another sign-in, as long as the form is still in front of whoever typed in it.
        const isCurrent = (): boolean => isSameOpening() && signIn.isDrawn();

        busy.value = true;

        try {
            const result = await action(isCurrent, signIn);

            if (isCurrent()) {
                return result;
            }

            // The form is about something else by now, but the page can have changed.
            if (signIn.isSame()) {
                router.reload();
            }

            return 'nothing';
        } finally {
            if (isSameOpening()) {
                busy.value = false;
            }
        }
    }

    const save = (more: boolean): Promise<SaveResult> =>
        once(async (isCurrent, signIn) => {
            const { expense } = props;

            if (pending.value !== null) {
                return 'nothing';
            }

            savedText.value = '';

            if (expense !== null && props.closed) {
                return sendChanges(
                    expense,
                    categoryChange(expense, category.value),
                    { text: expense.description, day: expense.spent_on },
                    isCurrent,
                );
            }

            const purchase = readPurchase();

            if (purchase === null) {
                clear();

                return 'refused';
            }

            const { minor, currency: paidIn } = purchase;
            const saved = {
                text: `${purchase.description}, ${formatMoney({ minor, currency: paidIn })}`,
                day: purchase.day,
            };

            return expense !== null && !isShared.value
                ? sendChanges(
                      expense,
                      changesOf(expense, purchase, props.baseCurrency),
                      saved,
                      isCurrent,
                  )
                : sendNew(expense, purchase, saved, more, isCurrent, signIn);
        });

    /** What makes a new row: an own expense, an entry of the ledger, or an own expense that becomes one. */
    async function sendNew(
        expense: PersonalExpenseResource | null,
        purchase: Purchase,
        saved: SavedPurchase,
        more: boolean,
        isCurrent: () => boolean,
        signIn: RememberedSignIn,
    ): Promise<SaveResult> {
        const toLedger = isShared.value;
        const target =
            expense !== null
                ? share({ expense: expense.id })
                : toLedger
                  ? storeEntry()
                  : store();
        let entry: number | null = null;

        body = toLedger
            ? {
                  ...entryBody(purchase, {
                      payerKey: payerKey.value,
                      mode: split.mode.value,
                      parts: split.parts(),
                  }),
                  // An own expense becomes a shared one together with its card.
                  ...(expense === null ? {} : { debt_id: purchase.card }),
              }
            : ownBody(purchase);

        const isSaved = await run(
            async () => {
                const answer = await form.submit(target);

                entry = idOf(answer);

                return answer;
            },
            { fields: shownFields() },
        );

        if (!isCurrent()) {
            return 'nothing';
        }

        if (!isSaved) {
            // After another sign-in the message says what to do, and nothing is read for the next one.
            if (lost.value && signIn.isSame()) {
                message.value = t(
                    'It may have been saved. Look in the list before you save again.',
                );
                router.reload();
            }

            return 'refused';
        }

        if (toLedger && expense === null && purchase.card !== null) {
            const left = { ...saved, entry, card: purchase.card };
            const isMarked = await saveCard(left);

            if (!isCurrent()) {
                return 'nothing';
            }

            if (!isMarked) {
                done.push(saved);
                leaveCard(left, signIn);

                return 'card';
            }
        }

        return finish(saved, more);
    }

    async function sendChanges(
        expense: PersonalExpenseResource,
        changes: Record<string, unknown>,
        saved: SavedPurchase,
        isCurrent: () => boolean,
    ): Promise<SaveResult> {
        if (Object.keys(changes).length === 0) {
            open.value = false;

            return 'closed';
        }

        body = changes;

        const isSaved = await run(
            () => form.submit(update({ expense: expense.id })),
            { fields: props.closed ? ['category_id'] : shownFields() },
        );

        if (!isCurrent()) {
            return 'nothing';
        }

        return isSaved ? finish(saved, false) : 'refused';
    }

    async function saveCard(left: {
        entry: number | null;
        card: string | null;
    }): Promise<boolean> {
        const { entry } = left;

        if (entry === null) {
            return false;
        }

        body = { debt_id: left.card };

        return run(() => form.submit(updateCard({ entry })));
    }

    /** The entry is made, and only its card is left. After another sign-in it can only be chosen in the list. */
    function leaveCard(
        left: NonNullable<typeof pending.value>,
        signIn: RememberedSignIn,
    ): void {
        if (signIn.isSame()) {
            pending.value = left;
            router.reload();
        } else {
            pending.value = { ...left, entry: null };
        }
    }

    const retryCard = (): Promise<SaveResult> =>
        once(async (isCurrent, signIn) => {
            const left = pending.value;

            if (left === null) {
                return 'nothing';
            }

            const isMarked = await saveCard(left);

            if (!isCurrent()) {
                return 'nothing';
            }

            if (!isMarked) {
                if (!signIn.isSame()) {
                    leaveCard(left, signIn);
                }

                return 'nothing';
            }

            // It is among what was saved already.
            done.pop();

            return finish({ text: left.text, day: left.day }, false);
        });

    return {
        amountText,
        currencyText,
        rateText,
        description,
        day,
        category,
        isShared,
        payerKey,
        card,
        code,
        foreign,
        people,
        split,
        becomesShared,
        offeredCards,
        isAhead,
        uncountedMonth,
        raisesLeft,
        seenBy,
        busy,
        savedText,
        pending,
        message,
        errorOf,
        chooseCategory,
        setOpen,
        save,
        retryCard,
    };
}
