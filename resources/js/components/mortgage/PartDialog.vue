<script setup lang="ts">
import { router, useHttp } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import ApiActionAlert from '@/components/ApiActionAlert.vue';
import InputError from '@/components/InputError.vue';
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
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { useApiAction } from '@/composables/useApiAction';
import { useTranslate } from '@/composables/useTranslate';
import { firstOfMonth, isMonthKey, monthOf } from '@/lib/costs';
import { parseDecimalInput } from '@/lib/decimalInput';
import { isPercentInRange } from '@/lib/mortgage';
import { moneyInputValue, parseMoneyInput } from '@/lib/parseMoneyInput';
import { store, update } from '@/routes/mortgage-parts';
import type { RateType } from '@/typefinder/enums';
import type { MortgagePartResource } from '@/typefinder/resources';

/**
 * Adds a loan part with its first term (its rate and monthly amortisation), or changes a part's name, rate type and
 * the end of its rate binding. The opening month and balance are fixed when a part is made, and the rate and the
 * amortisation change by adding a term from a month on, so a part's history is never rewritten.
 */
const props = defineProps<{
    /** The part to change, or null to add one. */
    part: MortgagePartResource | null;
    currency: string;
    currentMonth: string;
}>();

const open = defineModel<boolean>('open', { required: true });

const { t } = useTranslate();
const { message, run, clear } = useApiAction();

const name = ref('');
const openingMonth = ref('');
const balanceText = ref('');
const rateType = ref<RateType>('fixed');
const bindingEnds = ref('');
const rateText = ref('');
const amortisationText = ref('');
const errors = ref<Record<string, string>>({});

const form = useHttp({});

const creating = computed(() => props.part === null);

watch(open, (isOpen) => {
    if (!isOpen) {
        return;
    }

    const part = props.part;

    name.value = part?.name ?? '';
    openingMonth.value = part
        ? monthOf(part.opening_month)
        : props.currentMonth;
    balanceText.value = part
        ? moneyInputValue(part.opening_balance.minor, props.currency)
        : '';
    rateType.value = part?.rate_type ?? 'fixed';
    bindingEnds.value = part?.rate_binding_ends_on ?? '';
    rateText.value = '';
    amortisationText.value = '';
    errors.value = {};
    form.clearErrors();
    clear();
});

const errorOf = (field: string): string | undefined =>
    errors.value[field] ||
    (form.errors as Record<string, string | undefined>)[field];

function save(): void {
    const found: Record<string, string> = {};
    const moneyError = t(
        'Enter an amount like 12 500 or 12500,50, with at most the decimals the currency has.',
    );
    const rateError = t(
        'Enter a rate like 2,95, from 0 to 100 with at most 4 decimals.',
    );
    const fixed = rateType.value === 'fixed';

    if (name.value.trim() === '') {
        found.name = t('Give the part a name.');
    }

    if (
        fixed &&
        bindingEnds.value !== '' &&
        !/^\d{4}-\d{2}-\d{2}$/.test(bindingEnds.value)
    ) {
        found.rate_binding_ends_on = t('Choose a date.');
    }

    const body: Record<string, unknown> = {
        name: name.value.trim(),
        rate_type: rateType.value,
        rate_binding_ends_on:
            fixed && bindingEnds.value !== '' ? bindingEnds.value : null,
    };

    if (creating.value) {
        const balance = parseMoneyInput(balanceText.value, props.currency);
        const amortisation = parseMoneyInput(
            amortisationText.value,
            props.currency,
        );
        const rate = parseDecimalInput(rateText.value, {
            whole: 3,
            decimals: 4,
        });

        if (!isMonthKey(openingMonth.value)) {
            found.opening_month = t('Choose a month.');
        }

        if (balance === null) {
            found.opening_balance_minor = moneyError;
        }

        if (rate === null || !isPercentInRange(rate)) {
            found.rate = rateError;
        }

        if (amortisation === null) {
            found.monthly_amortisation_minor = moneyError;
        }

        body.opening_month = firstOfMonth(openingMonth.value);
        body.opening_balance_minor = balance;
        body.rate = rate;
        body.monthly_amortisation_minor = amortisation;

        if (!fixed || bindingEnds.value === '') {
            delete body.rate_binding_ends_on;
        }
    }

    errors.value = found;

    if (Object.keys(found).length > 0) {
        return;
    }

    void run(
        () =>
            form
                .transform(() => body)
                .submit(
                    props.part === null
                        ? store()
                        : update({ part: props.part }),
                ),
        {
            fields: [
                'name',
                'opening_month',
                'opening_balance_minor',
                'rate_type',
                'rate_binding_ends_on',
                'rate',
                'monthly_amortisation_minor',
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
            <form class="space-y-5" @submit.prevent="save">
                <DialogHeader>
                    <DialogTitle class="break-words">
                        {{
                            part === null
                                ? t('Add a loan part')
                                : t('Edit :name', { name: part.name })
                        }}
                    </DialogTitle>
                    <DialogDescription>
                        {{
                            part === null
                                ? t(
                                      'A loan part has its own balance and rate. The first term is made with it: its rate and the amortisation of each month, from the opening month. Change them later by adding a term.',
                                  )
                                : t(
                                      'The opening month and balance stay as they were, and the rate and amortisation change by adding a term from a month on, so what a part was is never rewritten.',
                                  )
                        }}
                    </DialogDescription>
                </DialogHeader>

                <ApiActionAlert :message="message" />

                <TextField
                    id="part-name"
                    v-model="name"
                    :label="t('Name')"
                    :error="errorOf('name')"
                />

                <div v-if="creating" class="grid gap-4 sm:grid-cols-2">
                    <TextField
                        id="part-opening-month"
                        v-model="openingMonth"
                        type="month"
                        placeholder="2026-12"
                        :label="t('Opening month')"
                        :error="errorOf('opening_month')"
                    />
                    <TextField
                        id="part-balance"
                        v-model="balanceText"
                        inputmode="decimal"
                        :label="
                            t('Balance at the start (:currency)', { currency })
                        "
                        :error="errorOf('opening_balance_minor')"
                    />
                </div>

                <div class="grid gap-2">
                    <Label for="part-rate-type">{{ t('Rate') }}</Label>
                    <Select v-model="rateType">
                        <SelectTrigger id="part-rate-type" class="w-full">
                            <SelectValue />
                        </SelectTrigger>
                        <SelectContent>
                            <SelectItem value="fixed">
                                {{ t('Fixed: bound until a date') }}
                            </SelectItem>
                            <SelectItem value="variable">
                                {{ t('Variable: the bank can change it') }}
                            </SelectItem>
                        </SelectContent>
                    </Select>
                    <InputError :message="errorOf('rate_type')" />
                </div>

                <TextField
                    v-if="rateType === 'fixed'"
                    id="part-binding-ends"
                    v-model="bindingEnds"
                    type="date"
                    :label="t('Rate bound until')"
                    :hint="
                        t(
                            'The last day of the binding. You are warned six months before it.',
                        )
                    "
                    :error="errorOf('rate_binding_ends_on')"
                />

                <div v-if="creating" class="grid gap-4 sm:grid-cols-2">
                    <TextField
                        id="part-rate"
                        v-model="rateText"
                        inputmode="decimal"
                        :label="t('Interest rate (% a year)')"
                        :error="errorOf('rate')"
                    />
                    <TextField
                        id="part-amortisation"
                        v-model="amortisationText"
                        inputmode="decimal"
                        :label="
                            t('Amortisation each month (:currency)', {
                                currency,
                            })
                        "
                        :error="errorOf('monthly_amortisation_minor')"
                    />
                </div>

                <DialogFooter>
                    <Button
                        type="submit"
                        :disabled="form.processing"
                        data-testid="save-part"
                    >
                        {{ part === null ? t('Add the part') : t('Save') }}
                    </Button>
                </DialogFooter>
            </form>
        </DialogContent>
    </Dialog>
</template>
