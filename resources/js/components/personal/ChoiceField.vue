<script setup lang="ts" generic="T extends string">
import InputError from '@/components/InputError.vue';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';

/** One of a few choices, each with its text. */
defineProps<{
    id: string;
    label: string;
    choices: { value: T; label: string }[];
    error?: string;
    /** Whether the error can come from a change elsewhere in the form, so that it is announced. */
    alerts?: boolean;
}>();

const model = defineModel<T>({ required: true });
</script>

<template>
    <div class="grid gap-2">
        <Label :for="id">{{ label }}</Label>
        <Select v-model="model">
            <SelectTrigger
                :id="id"
                class="w-full"
                :aria-invalid="error ? 'true' : undefined"
                :aria-describedby="error ? `${id}-error` : undefined"
            >
                <SelectValue />
            </SelectTrigger>
            <SelectContent>
                <SelectItem
                    v-for="choice in choices"
                    :key="choice.value"
                    :value="choice.value"
                >
                    {{ choice.label }}
                </SelectItem>
            </SelectContent>
        </Select>
        <InputError
            :id="`${id}-error`"
            :role="alerts ? 'alert' : undefined"
            :message="error"
        />
    </div>
</template>
