<script setup lang="ts">
import InputError from '@/components/InputError.vue';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { useTranslate } from '@/composables/useTranslate';
import type { SplitRule } from '@/typefinder/enums';

/**
 * How a cost is split: half each, or by the members' incomes.
 */
defineProps<{
    id: string;
    label: string;
    /** The rules the server knows, in the order to offer them. */
    rules: SplitRule[];
    error?: string;
}>();

const model = defineModel<SplitRule>({ required: true });

const { t } = useTranslate();
</script>

<template>
    <div class="grid gap-2">
        <Label :for="id">{{ label }}</Label>
        <Select v-model="model">
            <SelectTrigger :id="id" class="w-full">
                <SelectValue />
            </SelectTrigger>
            <SelectContent>
                <SelectItem v-for="rule in rules" :key="rule" :value="rule">
                    {{ rule === 'equal' ? t('Equal shares') : t('By income') }}
                </SelectItem>
            </SelectContent>
        </Select>
        <InputError :message="error" />
    </div>
</template>
