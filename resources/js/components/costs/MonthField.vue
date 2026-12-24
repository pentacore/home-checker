<script setup lang="ts">
import InputError from '@/components/InputError.vue';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';

/**
 * A month the person picks, as `YYYY-MM`. A browser without a month picker shows a text field, where the same
 * format is typed.
 */
defineProps<{
    id: string;
    label: string;
    error?: string;
    min?: string;
    max?: string;
}>();

const model = defineModel<string>({ required: true });
</script>

<template>
    <div class="grid gap-2">
        <Label :for="id">{{ label }}</Label>
        <Input
            :id="id"
            v-model="model"
            type="month"
            placeholder="2026-12"
            autocomplete="off"
            :min="min"
            :max="max"
        />
        <InputError :message="error" />
    </div>
</template>
