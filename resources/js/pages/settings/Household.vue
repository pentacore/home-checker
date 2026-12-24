<script setup lang="ts">
import { Head, router, useHttp } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import DeleteDialog from '@/components/costs/DeleteDialog.vue';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { formatDate, formatMoney } from '@/composables/useFormat';
import { useTranslate } from '@/composables/useTranslate';
import { moneyInputValue, parseMoneyInput } from '@/lib/parseMoneyInput';
import { update as updateHousehold } from '@/routes/household';
import { edit } from '@/routes/household-settings';
import { update as updateMe } from '@/routes/me';
import {
    destroy as destroyIncome,
    store as storeIncome,
} from '@/routes/member-incomes';
import type { WrappedResource } from '@/typefinder/helpers';
import type {
    HouseholdResource,
    MeResource,
    MemberIncomeResource,
} from '@/typefinder/resources';

const { t } = useTranslate();

type Props = {
    me: WrappedResource<MeResource>;
    household: WrappedResource<HouseholdResource> | null;
    memberIncomes: { member_id: number; incomes: MemberIncomeResource[] }[];
};

const props = defineProps<Props>();

defineOptions({
    layout: {
        breadcrumbs: [
            {
                title: 'Household settings',
                href: edit(),
            },
        ],
    },
});

const household = computed(() => props.household?.data ?? null);
const me = computed(() => props.me.data);

/** Who a form can choose. The stored incomes are listed for everyone. */
const activeMembers = computed(
    () => household.value?.members.filter((member) => member.active) ?? [],
);
const payerChoices = computed(() =>
    activeMembers.value.filter((member) => member.role === 'manager'),
);
const baseCurrency = computed(() => household.value?.base_currency ?? 'SEK');

/** Set when a call fails for a reason other than validation (a 403, a lost connection). */
const failed = ref(false);

/**
 * Sends a change to the API as the signed-in session and reloads the page props when it went through. A 422 puts
 * its messages on the form's errors; anything else shows one general message.
 */
async function send(
    action: () => Promise<unknown>,
    onSaved?: () => void,
): Promise<void> {
    failed.value = false;

    try {
        const response = await action();

        if (response !== undefined) {
            onSaved?.();
        }
    } catch {
        failed.value = true;
    }
}

// Language of the signed-in member

const languages = computed(() => [
    { value: 'sv', label: t('Swedish') },
    { value: 'en', label: t('English') },
]);

const localeForm = useHttp({ locale: me.value.locale });

function changeLocale(value: unknown): void {
    if (typeof value !== 'string' || value === me.value.locale) {
        return;
    }

    localeForm.locale = value;

    // The new language applies to the page props, so reload them (and the translations that come with them).
    void send(
        () => localeForm.submit(updateMe()),
        () => router.reload(),
    );
}

// Who pays and how the transfers to them are rounded

const payerForm = useHttp({
    payer_id: household.value?.payer_id ?? 0,
    transfer_rounding_minor: household.value?.transfer_rounding.minor ?? 0,
});
const roundingText = ref(
    household.value
        ? moneyInputValue(
              household.value.transfer_rounding.minor,
              household.value.transfer_rounding.currency,
          )
        : '',
);
const roundingError = ref('');

function savePayer(): void {
    const minor = parseMoneyInput(roundingText.value, baseCurrency.value);

    if (minor === null || minor < 1) {
        roundingError.value = t(
            'Enter an amount above zero, like 100 or 50,50.',
        );

        return;
    }

    roundingError.value = '';
    payerForm.transfer_rounding_minor = minor;

    void send(
        () => payerForm.submit(updateHousehold()),
        () => router.reload(),
    );
}

// Incomes

const incomeMemberId = ref(String(me.value.id));
const incomeAmount = ref('');
const incomeAmountError = ref('');
const incomeForm = useHttp({
    amount_minor: 0,
    currency: baseCurrency.value,
    valid_from: new Date().toISOString().slice(0, 10),
});

const incomesOf = (memberId: number): MemberIncomeResource[] =>
    props.memberIncomes.find((entry) => entry.member_id === memberId)
        ?.incomes ?? [];

// Deleting an income: only one that starts after the latest stored month can go; the API says so when it cannot.
const deletingIncome = ref<MemberIncomeResource | null>(null);
const deleteIncomeOpen = ref(false);

function askDeleteIncome(income: MemberIncomeResource): void {
    deletingIncome.value = income;
    deleteIncomeOpen.value = true;
}

const deleteIncomeTarget = computed(() =>
    deletingIncome.value === null
        ? null
        : destroyIncome({ income: deletingIncome.value.id }),
);

const deleteIncomeDescription = computed(() =>
    deletingIncome.value === null
        ? ''
        : t(
              'The income of :amount from :date is removed. Only an income that starts after the latest stored month can be deleted; the months already stored keep theirs.',
              {
                  amount: formatMoney(deletingIncome.value.amount),
                  date: formatDate(deletingIncome.value.valid_from),
              },
          ),
);

function addIncome(): void {
    const currency = baseCurrency.value;
    const minor = parseMoneyInput(incomeAmount.value, currency);

    if (minor === null) {
        incomeAmountError.value = t(
            'Enter an amount like 38 000 or 38000,50, with at most the decimals the currency has.',
        );

        return;
    }

    incomeAmountError.value = '';
    incomeForm.currency = currency;
    incomeForm.amount_minor = minor;

    void send(
        () =>
            incomeForm.submit(
                storeIncome({ member: Number(incomeMemberId.value) }),
            ),
        () => {
            incomeAmount.value = '';
            router.reload();
        },
    );
}
</script>

<template>
    <Head :title="t('Household settings')" />

    <h1 class="sr-only">{{ t('Household settings') }}</h1>

    <div class="space-y-12">
        <p
            v-if="failed"
            role="alert"
            class="text-sm text-red-600 dark:text-red-500"
        >
            {{ t('Something went wrong. Reload the page and try again.') }}
        </p>

        <section class="space-y-4">
            <Heading
                variant="small"
                :title="t('Language')"
                :description="
                    t(
                        'The language of the app for you. Each member chooses their own.',
                    )
                "
            />

            <div class="grid gap-2">
                <Label for="locale">{{ t('Language') }}</Label>
                <Select
                    :model-value="me.locale"
                    :disabled="localeForm.processing"
                    @update:model-value="changeLocale"
                >
                    <SelectTrigger id="locale" class="w-full sm:w-64">
                        <SelectValue />
                    </SelectTrigger>
                    <SelectContent>
                        <SelectItem
                            v-for="language in languages"
                            :key="language.value"
                            :value="language.value"
                        >
                            {{ language.label }}
                        </SelectItem>
                    </SelectContent>
                </Select>
                <InputError :message="localeForm.errors.locale" />
            </div>
        </section>

        <section class="space-y-4" data-testid="invoice-ai-notice">
            <Heading
                variant="small"
                :title="t('Invoice import')"
                :description="
                    t(
                        'An invoice PDF you upload is sent to the AI provider this installation is configured with, so that an AI can read it, and to no other. An invoice can hold names, addresses and customer numbers.',
                    )
                "
            />
        </section>

        <p v-if="!household" class="text-sm text-muted-foreground">
            {{ t('You are not a member of a household yet.') }}
        </p>

        <template v-else>
            <section class="space-y-4">
                <Heading
                    variant="small"
                    :title="t('Payer and rounding')"
                    :description="
                        t(
                            'The payer pays the bills. Everyone else on a share of the costs transfers their part, rounded up to a multiple of the rounding step.',
                        )
                    "
                />

                <form class="space-y-6" @submit.prevent="savePayer">
                    <div class="grid gap-2">
                        <Label for="payer">{{ t('Payer') }}</Label>
                        <Select
                            :model-value="String(payerForm.payer_id)"
                            @update:model-value="
                                (value) => (payerForm.payer_id = Number(value))
                            "
                        >
                            <SelectTrigger id="payer" class="w-full sm:w-64">
                                <SelectValue />
                            </SelectTrigger>
                            <SelectContent>
                                <SelectItem
                                    v-for="member in payerChoices"
                                    :key="member.id"
                                    :value="String(member.id)"
                                >
                                    {{ member.name }}
                                </SelectItem>
                            </SelectContent>
                        </Select>
                        <InputError :message="payerForm.errors.payer_id" />
                    </div>

                    <div class="grid gap-2">
                        <Label for="rounding">
                            {{
                                t('Rounding step (:currency)', {
                                    currency: baseCurrency,
                                })
                            }}
                        </Label>
                        <Input
                            id="rounding"
                            v-model="roundingText"
                            class="w-full sm:w-64"
                            inputmode="decimal"
                            autocomplete="off"
                        />
                        <InputError
                            :message="
                                roundingError ||
                                payerForm.errors.transfer_rounding_minor
                            "
                        />
                    </div>

                    <Button type="submit" :disabled="payerForm.processing">
                        {{ t('Save') }}
                    </Button>
                </form>
            </section>

            <section class="space-y-4">
                <Heading
                    variant="small"
                    :title="t('Incomes')"
                    :description="
                        t(
                            'The monthly income of each member decides how income-share costs are split. A change of income is a new entry from a date, never an edit.',
                        )
                    "
                />

                <div
                    v-for="member in household.members"
                    :key="member.id"
                    class="space-y-2"
                >
                    <h3 class="text-sm font-medium break-words">
                        {{ member.name }}
                    </h3>

                    <p
                        v-if="incomesOf(member.id).length === 0"
                        class="text-sm text-muted-foreground"
                    >
                        {{ t('No income entered yet.') }}
                    </p>

                    <ul v-else class="space-y-2">
                        <li
                            v-for="income in incomesOf(member.id)"
                            :key="income.id"
                            class="flex flex-col gap-1 rounded-lg border p-3 sm:flex-row sm:items-center sm:justify-between"
                            :data-testid="`income-${income.id}`"
                        >
                            <span class="text-sm text-muted-foreground">
                                {{
                                    t('From :date', {
                                        date: formatDate(income.valid_from),
                                    })
                                }}
                            </span>
                            <span
                                class="flex flex-wrap items-center gap-2 sm:justify-end"
                            >
                                <span class="font-medium">
                                    {{ formatMoney(income.amount) }}
                                </span>
                                <Button
                                    type="button"
                                    variant="ghost"
                                    size="sm"
                                    :data-testid="`delete-income-${income.id}`"
                                    @click="askDeleteIncome(income)"
                                >
                                    {{ t('Delete') }}
                                </Button>
                            </span>
                        </li>
                    </ul>
                </div>

                <form
                    class="space-y-4 rounded-lg border p-4"
                    @submit.prevent="addIncome"
                >
                    <h3 class="text-sm font-medium">
                        {{ t('Add an income') }}
                    </h3>

                    <div class="grid gap-2">
                        <Label for="income-member">{{ t('Member') }}</Label>
                        <Select v-model="incomeMemberId">
                            <SelectTrigger
                                id="income-member"
                                class="w-full sm:w-64"
                            >
                                <SelectValue />
                            </SelectTrigger>
                            <SelectContent>
                                <SelectItem
                                    v-for="member in activeMembers"
                                    :key="member.id"
                                    :value="String(member.id)"
                                >
                                    {{ member.name }}
                                </SelectItem>
                            </SelectContent>
                        </Select>
                    </div>

                    <div class="grid gap-4 sm:grid-cols-[1fr_6rem]">
                        <div class="grid gap-2">
                            <Label for="income-amount">
                                {{ t('Monthly income') }}
                            </Label>
                            <Input
                                id="income-amount"
                                v-model="incomeAmount"
                                inputmode="decimal"
                                autocomplete="off"
                                placeholder="38000"
                            />
                            <InputError
                                :message="
                                    incomeAmountError ||
                                    incomeForm.errors.amount_minor
                                "
                            />
                        </div>

                        <div class="grid gap-2">
                            <Label for="income-currency">
                                {{ t('Currency') }}
                            </Label>
                            <Input
                                id="income-currency"
                                v-model="incomeForm.currency"
                                readonly
                                autocomplete="off"
                                class="uppercase"
                            />
                            <InputError :message="incomeForm.errors.currency" />
                        </div>
                    </div>

                    <div class="grid gap-2">
                        <Label for="income-valid-from">
                            {{ t('In force from') }}
                        </Label>
                        <Input
                            id="income-valid-from"
                            v-model="incomeForm.valid_from"
                            type="date"
                            class="w-full sm:w-64"
                        />
                        <InputError :message="incomeForm.errors.valid_from" />
                    </div>

                    <Button type="submit" :disabled="incomeForm.processing">
                        {{ t('Add income') }}
                    </Button>
                </form>
            </section>
        </template>
        <DeleteDialog
            v-model:open="deleteIncomeOpen"
            :title="t('Delete this income?')"
            :description="deleteIncomeDescription"
            :target="deleteIncomeTarget"
        />
    </div>
</template>
