<script setup lang="ts">
import { computed, nextTick, ref } from 'vue';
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
import { useExpenseForm } from '@/composables/useExpenseForm';
import { formatMonthName } from '@/composables/useFormat';
import { useTranslate } from '@/composables/useTranslate';
import { TEXT_LENGTH } from '@/lib/expenses';
import type { Card, Category, SavedPurchase, Suggestion } from '@/lib/expenses';
import { partyKey } from '@/lib/ledger';
import { showFieldError } from '@/lib/showFieldError';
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
    /** The months (`YYYY-MM`) opened before the ledger counted. */
    uncountedMonths: string[];
    suggestions: Suggestion[];
    baseCurrency: string;
    today: string;
    /** Whether the expense is in a closed month, where only its category can be changed. */
    closed?: boolean;
}>();

const open = defineModel<boolean>('open', { required: true });

const emit = defineEmits<{
    /** What was written down since it was opened, once it is closed. */
    saved: [purchases: SavedPurchase[]];
    remove: [expense: PersonalExpenseResource];
}>();

const { t } = useTranslate();
const {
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
} = useExpenseForm(props, open, (purchases) => emit('saved', purchases));

const formElement = ref<HTMLFormElement | null>(null);

/** To the first field with an error, so that it is where one goes on from with the keyboard too. */
async function goToError(): Promise<void> {
    const field = await showFieldError(formElement.value);

    field
        ?.querySelector<HTMLElement>('input, button, [role="combobox"]')
        ?.focus();
}

async function press(more: boolean): Promise<void> {
    // As the browser does by itself for the button that submits.
    if (formElement.value?.reportValidity() === false) {
        return;
    }

    const result = await save(more);

    if (result === 'refused') {
        await goToError();

        return;
    }

    await nextTick();

    if (result === 'more') {
        formElement.value
            ?.querySelector<HTMLInputElement>('#expense-amount')
            ?.focus();
    } else if (result === 'card') {
        // The button that was pressed is gone with the form.
        document
            .querySelector<HTMLElement>(
                '[data-testid="retry-card"], [data-testid="leave-card"]:only-child',
            )
            ?.focus();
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
                            pending.entry === null
                                ? t(
                                      ':what is in the ledger. Do not enter it again. The card could not be saved: choose it in the list under My expenses.',
                                      { what: pending.text },
                                  )
                                : t(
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
                        :disabled="busy"
                        data-testid="leave-card"
                        @click="setOpen(false)"
                    >
                        {{
                            pending.entry === null
                                ? t('Close')
                                : t('Leave it without the card')
                        }}
                    </Button>
                    <Button
                        v-if="pending.entry !== null"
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
                @submit.prevent="press(false)"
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
                            :aria-invalid="
                                errorOf('description') ? 'true' : undefined
                            "
                            :aria-describedby="
                                errorOf('description')
                                    ? 'expense-what-error'
                                    : undefined
                            "
                        />
                        <InputError
                            id="expense-what-error"
                            :message="errorOf('description')"
                        />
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
                            v-if="isAhead && uncountedMonth === null"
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
                                v-if="uncountedMonth"
                                class="text-sm break-words text-amber-700 dark:text-amber-300"
                                data-testid="not-counted"
                            >
                                {{
                                    t(
                                        'The ledger does not count in :month, so it is in no figure there. It counts in the balance between you.',
                                        {
                                            month: formatMonthName(
                                                uncountedMonth,
                                            ),
                                        },
                                    )
                                }}
                                <template v-if="raisesLeft">
                                    {{
                                        t(
                                            'As your own it is in what you have left, but not as a shared one, so what is left rises.',
                                        )
                                    }}
                                </template>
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
                        @click="press(true)"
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
