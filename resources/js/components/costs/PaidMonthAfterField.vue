<script setup lang="ts">
import InputError from '@/components/InputError.vue';
import { Checkbox } from '@/components/ui/checkbox';
import { Label } from '@/components/ui/label';
import { useTranslate } from '@/composables/useTranslate';

/** Whether a utility is paid the month after it is used, with what that means. */
defineProps<{
    id: string;
    error?: string;
}>();

const model = defineModel<boolean>({ required: true });

const { t } = useTranslate();
</script>

<template>
    <div class="grid gap-2">
        <div class="flex items-start gap-3">
            <Checkbox :id="id" v-model="model" class="mt-0.5" />
            <div class="grid gap-1">
                <Label :for="id" class="leading-snug">
                    {{ t('Paid the month after it is used') }}
                </Label>
                <p class="text-xs text-muted-foreground">
                    {{
                        t(
                            'What is used in November is paid in December. This only decides which month the use is shown in; no amount changes.',
                        )
                    }}
                </p>
            </div>
        </div>
        <InputError :message="error" />
    </div>
</template>
