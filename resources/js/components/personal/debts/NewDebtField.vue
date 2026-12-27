<script setup lang="ts">
import InputError from '@/components/InputError.vue';
import { Checkbox } from '@/components/ui/checkbox';
import { Label } from '@/components/ui/label';
import { useTranslate } from '@/composables/useTranslate';

/** Whether a debt or a loan was taken when it began to be followed here: only the history goes by it. */
defineProps<{ id: string; error?: string }>();

const isNew = defineModel<boolean>({ required: true });

const { t } = useTranslate();
</script>

<template>
    <div class="grid gap-2">
        <div class="flex items-start gap-3">
            <Checkbox
                :id="id"
                :model-value="isNew"
                class="mt-0.5"
                :aria-invalid="error ? 'true' : undefined"
                :aria-describedby="
                    error ? `${id}-help ${id}-error` : `${id}-help`
                "
                @update:model-value="isNew = $event === true"
            />
            <div class="grid gap-1">
                <Label :for="id" class="leading-snug">
                    {{ t('Is it a new debt?') }}
                </Label>
                <p :id="`${id}-help`" class="text-xs text-muted-foreground">
                    {{
                        t(
                            'Tick it if the money was borrowed in the first month here. The history then counts it as new debt, and not as one you had before.',
                        )
                    }}
                </p>
            </div>
        </div>
        <InputError :id="`${id}-error`" :message="error" />
    </div>
</template>
