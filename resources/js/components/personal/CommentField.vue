<script setup lang="ts">
import InputError from '@/components/InputError.vue';
import { Label } from '@/components/ui/label';
import { Textarea } from '@/components/ui/textarea';
import { COMMENT_LENGTH } from '@/lib/personal';

/** A comment or a note, as long as the API takes. */
defineProps<{ id: string; label: string; error?: string }>();

const model = defineModel<string>({ required: true });
</script>

<template>
    <div class="grid gap-2">
        <Label :for="id">{{ label }}</Label>
        <Textarea :id="id" v-model="model" :maxlength="COMMENT_LENGTH" />
        <InputError :message="error" />
    </div>
</template>
