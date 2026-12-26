<script setup lang="ts">
import InputError from '@/components/InputError.vue';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useTranslate } from '@/composables/useTranslate';

/** An amount in any currency, as it is typed. */
defineProps<{
    /** The start of the ids. */
    id: string;
    /** What the amount is; "Amount" when none is given. */
    label?: string;
    errors: { amount?: string; currency?: string };
}>();

const amount = defineModel<string>('amount', { required: true });
const currency = defineModel<string>('currency', { required: true });

const { t } = useTranslate();
</script>

<template>
    <div class="grid grid-cols-[1fr_6rem] gap-4">
        <div class="grid content-start gap-2">
            <Label :for="`${id}-amount`">{{ label ?? t('Amount') }}</Label>
            <Input
                :id="`${id}-amount`"
                v-model="amount"
                inputmode="decimal"
                autocomplete="off"
                :aria-invalid="errors.amount ? 'true' : undefined"
                :aria-describedby="
                    errors.amount ? `${id}-amount-error` : undefined
                "
            />
            <InputError :id="`${id}-amount-error`" :message="errors.amount" />
        </div>
        <div class="grid content-start gap-2">
            <Label :for="`${id}-currency`">{{ t('Currency') }}</Label>
            <Input
                :id="`${id}-currency`"
                v-model="currency"
                autocomplete="off"
                maxlength="3"
                class="uppercase"
                :aria-invalid="errors.currency ? 'true' : undefined"
                :aria-describedby="
                    errors.currency ? `${id}-currency-error` : undefined
                "
            />
            <InputError
                :id="`${id}-currency-error`"
                :message="errors.currency"
            />
        </div>
    </div>
</template>
