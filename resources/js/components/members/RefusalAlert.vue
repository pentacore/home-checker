<script setup lang="ts">
import { nextTick, useTemplateRef, watch } from 'vue';
import ApiActionAlert from '@/components/ApiActionAlert.vue';
import TextLink from '@/components/TextLink.vue';
import { useTranslate } from '@/composables/useTranslate';
import { edit as editHousehold } from '@/routes/household-settings';

/**
 * Why a change of a member was refused. On a phone the button can be far below it, so it comes into view and takes the
 * focus when it appears. Clear the message before a new try, or the same refusal is not brought into view again.
 */
const props = defineProps<{
    message: string | null;
    /** Whether an income would mend it: then it says where incomes are entered. */
    needsIncome?: boolean;
}>();

const { t } = useTranslate();
const alert = useTemplateRef<HTMLElement>('alert');

watch(
    () => props.message,
    async (message) => {
        if (message === null) {
            return;
        }

        await nextTick();
        alert.value?.focus({ preventScroll: true });
        alert.value?.scrollIntoView({ block: 'center' });
    },
    { immediate: true },
);
</script>

<template>
    <div v-if="message" ref="alert" tabindex="-1" class="outline-none">
        <ApiActionAlert :message="message">
            <p v-if="needsIncome">
                {{ t('Incomes are entered in') }}
                <TextLink :href="editHousehold()">
                    {{ t('Household settings') }}</TextLink
                >.
            </p>
        </ApiActionAlert>
    </div>
</template>
