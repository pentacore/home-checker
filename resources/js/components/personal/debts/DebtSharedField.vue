<script setup lang="ts">
import InputError from '@/components/InputError.vue';
import { Checkbox } from '@/components/ui/checkbox';
import { Label } from '@/components/ui/label';
import { useTranslate } from '@/composables/useTranslate';

/** Whether those who see picked payments see that of a debt, and what it tells them. */
defineProps<{
    id: string;
    /** Whether the payment tells about the interest, and so about what is owed. */
    isStraight?: boolean;
    error?: string;
}>();

const shared = defineModel<boolean>({ required: true });

const { t } = useTranslate();
</script>

<template>
    <div class="grid gap-2">
        <div class="flex items-start gap-3">
            <Checkbox
                :id="id"
                :model-value="shared"
                class="mt-0.5"
                :aria-describedby="`${id}-help`"
                @update:model-value="shared = $event === true"
            />
            <div class="grid gap-1">
                <Label :for="id" class="leading-snug">
                    {{ t('Show to others') }}
                </Label>
                <p :id="`${id}-help`" class="text-xs text-muted-foreground">
                    {{
                        t(
                            'Those you share picked payments with see the payment and the comment. What you owe is usually not shown, but the last payment shows what was left.',
                        )
                    }}
                    <template v-if="isStraight">
                        {{
                            t(
                                'With straight amortisation the amounts also tell them roughly what you owe.',
                            )
                        }}
                    </template>
                </p>
            </div>
        </div>
        <InputError :message="error" />
    </div>
</template>
