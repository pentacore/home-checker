<script setup lang="ts">
import InputError from '@/components/InputError.vue';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';

/**
 * A labelled text, number, date or month input with the error under it. The value is the text as it is typed; the
 * form that owns it parses it (money and percents never pass through a float).
 */
defineProps<{
    id: string;
    label: string;
    type?: string;
    inputmode?: 'decimal' | 'numeric' | 'text';
    error?: string;
    hint?: string;
    placeholder?: string;
    min?: string;
    max?: string;
    disabled?: boolean;
}>();

const model = defineModel<string>({ required: true });
</script>

<template>
    <div class="grid min-w-0 gap-2">
        <Label :for="id">{{ label }}</Label>
        <Input
            :id="id"
            v-model="model"
            :type="type ?? 'text'"
            :inputmode="inputmode"
            :placeholder="placeholder"
            :min="min"
            :max="max"
            :disabled="disabled"
            autocomplete="off"
            :aria-invalid="error ? 'true' : undefined"
            :aria-describedby="error ? `${id}-error` : undefined"
        />
        <p v-if="hint" class="text-xs text-muted-foreground">{{ hint }}</p>
        <InputError :id="`${id}-error`" :message="error" />
    </div>
</template>
