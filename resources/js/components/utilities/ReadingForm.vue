<script setup lang="ts">
import { Link, router, useHttp } from '@inertiajs/vue3';
import { Lock } from '@lucide/vue';
import { computed, ref, watch } from 'vue';
import ApiActionAlert from '@/components/ApiActionAlert.vue';
import InputError from '@/components/InputError.vue';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useApiAction } from '@/composables/useApiAction';
import { formatMonth, formatMonthName } from '@/composables/useFormat';
import { useTranslate } from '@/composables/useTranslate';
import { isMonthKey, monthOf } from '@/lib/costs';
import { parseDecimalInput } from '@/lib/decimalInput';
import type { DecimalLimits } from '@/lib/decimalInput';
import { shiftMonth } from '@/lib/months';
import { moneyInputValue, parseMoneyInput } from '@/lib/parseMoneyInput';
import { show } from '@/routes/month-pages';
import { update } from '@/routes/utility-readings';
import type {
    CostItemResource,
    UtilityReadingResource,
} from '@/typefinder/resources';

/**
 * Saves the reading of one utility for a month. The fields follow the kind of the utility: electricity has its
 * price in three parts, the kWh and the grid fee; a metered supply has a unit price and a quantity. A month that is
 * closed is shown as it was read and cannot be changed until it is reopened. Saving a month that has a reading
 * replaces it, since a reading is the month's input and not a rule.
 *
 * `month` is the month the person picks: the month of use. A reading is saved under the month its cost counts in, which
 * for a utility that is paid the month after it is used is the month after the picked one.
 */
const props = defineProps<{
    item: CostItemResource;
    readings: UtilityReadingResource[];
    closedMonths: string[];
    currentMonth: string;
}>();

const month = defineModel<string>('month', { required: true });

const { t } = useTranslate();
const { message, run, clear } = useApiAction();

const price: DecimalLimits = { whole: 6, decimals: 4 };
const usage: DecimalLimits = { whole: 9, decimals: 3 };

const texts = ref<Record<string, string>>({});
const localErrors = ref<Record<string, string>>({});

const form = useHttp({ inputs: {} as Record<string, string | number> });

const electricity = computed(() => props.item.utility_kind === 'electricity');
const unit = computed(() => props.item.utility_unit ?? '');
const paidMonthAfter = computed(() => props.item.paid_month_after);
/** The month the cost of the reading counts in, which is the one its address names and the one that can be closed. */
const countedMonth = computed(() =>
    paidMonthAfter.value && isMonthKey(month.value)
        ? shiftMonth(month.value, 1)
        : month.value,
);
const closed = computed(() => props.closedMonths.includes(countedMonth.value));
const existing = computed(
    () =>
        props.readings.find(
            (reading) => monthOf(reading.month) === countedMonth.value,
        ) ?? null,
);

type Field = {
    key: string;
    label: string;
    kind: 'price' | 'usage' | 'money';
};

const fields = computed<Field[]>(() =>
    electricity.value
        ? [
              {
                  key: 'spot_ore',
                  label: t('Spot price (öre per kWh)'),
                  kind: 'price',
              },
              {
                  key: 'variable_ore',
                  label: t('Variable price (öre per kWh)'),
                  kind: 'price',
              },
              {
                  key: 'markup_ore',
                  label: t('Supplier markup (öre per kWh)'),
                  kind: 'price',
              },
              { key: 'kwh', label: t('Usage (kWh)'), kind: 'usage' },
              {
                  key: 'grid_fee_minor',
                  label: t('Grid fee (:currency)', {
                      currency: props.item.currency,
                  }),
                  kind: 'money',
              },
          ]
        : [
              {
                  key: 'unit_price_minor',
                  label: t('Price per :unit (:currency)', {
                      unit: unit.value,
                      currency: props.item.currency,
                  }),
                  kind: 'money',
              },
              {
                  key: 'quantity',
                  label: t('Quantity (:unit)', { unit: unit.value }),
                  kind: 'usage',
              },
          ],
);

/** What a saved reading holds, as the text of each field: decimals as they were saved, money as major units. */
function textsOf(
    reading: UtilityReadingResource | null,
): Record<string, string> {
    if (reading === null) {
        return {};
    }

    return Object.fromEntries(
        Object.entries(reading.inputs).map(([key, value]) => [
            key,
            typeof value === 'number'
                ? moneyInputValue(value, props.item.currency)
                : value,
        ]),
    );
}

// Choosing a month shows what it holds, or an empty form for a month with no reading.
watch(
    [month, existing],
    () => {
        texts.value = textsOf(existing.value);
        localErrors.value = {};
        form.clearErrors();
        clear();
    },
    { immediate: true },
);

const limitsOf = (kind: Field['kind']): DecimalLimits =>
    kind === 'price' ? price : usage;

function save(): void {
    const inputs: Record<string, string | number> = {};
    const errors: Record<string, string> = {};

    for (const field of fields.value) {
        const text = texts.value[field.key] ?? '';

        if (field.kind === 'money') {
            const minor = parseMoneyInput(text, props.item.currency);

            if (minor === null) {
                errors[field.key] = t(
                    'Enter an amount like 38 000 or 38000,50, with at most the decimals the currency has.',
                );
            } else {
                inputs[field.key] = minor;
            }

            continue;
        }

        const limits = limitsOf(field.kind);
        const decimal = parseDecimalInput(text, limits);

        if (decimal === null) {
            errors[field.key] = t(
                'Enter a number like 66.79, with at most :decimals decimals.',
                { decimals: limits.decimals },
            );
        } else {
            inputs[field.key] = decimal;
        }
    }

    if (!isMonthKey(month.value) || month.value > props.currentMonth) {
        errors.month = t('Choose a month that has begun.');
    }

    localErrors.value = errors;

    if (Object.keys(errors).length > 0) {
        return;
    }

    form.inputs = inputs;

    void run(
        () =>
            form.submit(
                update({ item: props.item, month: countedMonth.value }),
            ),
        {
            fields: [
                'month',
                'inputs',
                ...fields.value.map((field) => `inputs.${field.key}`),
            ],
            onSuccess: () => router.reload(),
        },
    );
}

const fieldError = (key: string): string | undefined =>
    localErrors.value[key] ||
    (form.errors as Record<string, string | undefined>)[`inputs.${key}`];
</script>

<template>
    <form
        class="space-y-4 rounded-lg border p-3"
        :data-testid="`reading-form-${item.id}`"
        @submit.prevent="save"
    >
        <h3 class="text-sm font-medium">
            {{
                existing
                    ? t('Reading for :month', { month: formatMonth(month) })
                    : t('Add a reading')
            }}
        </h3>

        <ApiActionAlert :message="message" />

        <div class="grid gap-2 sm:max-w-xs">
            <Label :for="`reading-month-${item.id}`">
                {{ paidMonthAfter ? t('Month of use') : t('Month') }}
            </Label>
            <Input
                :id="`reading-month-${item.id}`"
                v-model="month"
                type="month"
                placeholder="2026-12"
                autocomplete="off"
                :max="currentMonth"
            />
            <p
                v-if="paidMonthAfter && isMonthKey(month)"
                class="text-sm text-muted-foreground"
                data-testid="reading-paid-in"
            >
                {{
                    t('Use in :used, paid in :month', {
                        used: formatMonthName(month),
                        month: formatMonthName(countedMonth),
                    })
                }}
            </p>
            <InputError
                :message="
                    localErrors.month ||
                    (form.errors as Record<string, string | undefined>).month
                "
            />
        </div>

        <Alert v-if="closed" data-testid="reading-closed">
            <Lock />
            <AlertDescription class="break-words">
                <p>
                    {{
                        paidMonthAfter
                            ? t(
                                  'The use in :used is paid in :month, which is closed, so its reading is shown as it was and cannot be changed.',
                                  {
                                      used: formatMonth(month),
                                      month: formatMonth(countedMonth),
                                  },
                              )
                            : t(
                                  ':month is closed, so its reading is shown as it was and cannot be changed.',
                                  { month: formatMonth(month) },
                              )
                    }}
                </p>
                <Link
                    :href="show(countedMonth)"
                    class="underline underline-offset-4"
                >
                    {{ t('Open the month to reopen it') }}
                </Link>
            </AlertDescription>
        </Alert>

        <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
            <div v-for="field in fields" :key="field.key" class="grid gap-2">
                <Label :for="`reading-${item.id}-${field.key}`">
                    {{ field.label }}
                </Label>
                <Input
                    :id="`reading-${item.id}-${field.key}`"
                    v-model="texts[field.key]"
                    inputmode="decimal"
                    autocomplete="off"
                    :disabled="closed"
                />
                <InputError :message="fieldError(field.key)" />
            </div>
        </div>

        <Button
            type="submit"
            :disabled="closed || form.processing"
            data-testid="save-reading"
        >
            {{ existing ? t('Replace the reading') : t('Save the reading') }}
        </Button>
    </form>
</template>
