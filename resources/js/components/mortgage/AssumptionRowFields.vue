<script setup lang="ts">
import { X } from '@lucide/vue';
import InputError from '@/components/InputError.vue';
import TextField from '@/components/mortgage/TextField.vue';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { useTranslate } from '@/composables/useTranslate';
import type { AssumptionMode, AssumptionRow } from '@/lib/mortgage';
import type { MortgagePartResource } from '@/typefinder/resources';

/**
 * The fields of one what-if of a scenario. They follow the type of the what-if: a rate change sets the rate or moves
 * it, an amortisation change sets what a part amortises each month, a lump sum is paid off a part in a month, and a
 * valuation sets the value of the home or its growth.
 */
const props = defineProps<{
    parts: MortgagePartResource[];
    currency: string;
    index: number;
    problems?: { part?: true; month?: true; value?: true };
    /** What the API refused about this row, by field; it counts when the row itself found nothing wrong. */
    serverErrors?: {
        part?: string;
        month?: string;
        value?: string;
        other?: string;
    };
}>();

const emit = defineEmits<{ remove: [] }>();

const row = defineModel<AssumptionRow>({ required: true });

const { t } = useTranslate();

const id = (field: string): string => `assumption-${row.value.key}-${field}`;

const heading = (): string => {
    switch (row.value.type) {
        case 'rate_change':
            return t('A rate change');
        case 'amortisation_change':
            return t('An amortisation change');
        case 'lump_sum':
            return t('A lump sum');
        case 'valuation':
            return t('The value of the home');
    }
};

const modes = (): { value: AssumptionMode; label: string }[] =>
    row.value.type === 'rate_change'
        ? [
              { value: 'rate', label: t('Set the rate to (%)') },
              { value: 'delta', label: t('Change the rate by (% points)') },
          ]
        : row.value.type === 'valuation'
          ? [
                {
                    value: 'amount',
                    label: t('Set the value to (:currency)', {
                        currency: props.currency,
                    }),
                },
                { value: 'growth', label: t('Growth each year (%)') },
            ]
          : [];

const valueLabel = (): string =>
    row.value.type === 'amortisation_change'
        ? t('Amortisation each month (:currency)', { currency: props.currency })
        : row.value.type === 'lump_sum'
          ? t('Amount paid off (:currency)', { currency: props.currency })
          : (modes().find((mode) => mode.value === row.value.mode)?.label ??
            '');

const hasMode = (): boolean => modes().length > 0;
</script>

<template>
    <div
        class="min-w-0 space-y-3 rounded-lg border p-3"
        :data-assumption="row.type"
    >
        <div class="flex items-center justify-between gap-2">
            <h4 class="text-sm font-medium">{{ heading() }}</h4>
            <Button
                type="button"
                size="icon-sm"
                variant="ghost"
                :aria-label="t('Remove what-if :number', { number: index + 1 })"
                @click="emit('remove')"
            >
                <X />
            </Button>
        </div>

        <div class="grid gap-3 sm:grid-cols-2">
            <div v-if="row.type !== 'valuation'" class="grid min-w-0 gap-2">
                <Label :for="id('part')">{{ t('Loan part') }}</Label>
                <Select v-model="row.part">
                    <SelectTrigger :id="id('part')" class="w-full">
                        <SelectValue />
                    </SelectTrigger>
                    <SelectContent>
                        <SelectItem
                            v-if="row.type === 'rate_change'"
                            value="all"
                        >
                            {{ t('Every part') }}
                        </SelectItem>
                        <SelectItem
                            v-for="part in parts"
                            :key="part.id"
                            :value="String(part.id)"
                        >
                            {{ part.name }}
                        </SelectItem>
                    </SelectContent>
                </Select>
                <InputError
                    :message="
                        problems?.part
                            ? t('Choose a loan part.')
                            : serverErrors?.part
                    "
                />
            </div>

            <TextField
                :id="id('month')"
                v-model="row.month"
                type="month"
                placeholder="2027-01"
                :label="
                    row.type === 'lump_sum' ? t('In month') : t('From month')
                "
                :error="
                    problems?.month ? t('Choose a month.') : serverErrors?.month
                "
            />

            <div v-if="hasMode()" class="grid min-w-0 gap-2">
                <Label :for="id('mode')">{{ t('What changes') }}</Label>
                <Select v-model="row.mode">
                    <SelectTrigger :id="id('mode')" class="w-full">
                        <SelectValue />
                    </SelectTrigger>
                    <SelectContent>
                        <SelectItem
                            v-for="mode in modes()"
                            :key="mode.value"
                            :value="mode.value"
                        >
                            {{ mode.label }}
                        </SelectItem>
                    </SelectContent>
                </Select>
            </div>

            <TextField
                :id="id('value')"
                v-model="row.value"
                inputmode="decimal"
                :label="valueLabel()"
                :error="
                    problems?.value
                        ? t('Enter a valid number for this what-if.')
                        : serverErrors?.value
                "
            />
        </div>
        <InputError
            :message="serverErrors?.other"
            data-testid="assumption-row-error"
        />
    </div>
</template>
