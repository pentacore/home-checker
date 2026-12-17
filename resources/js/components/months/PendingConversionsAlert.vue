<script setup lang="ts">
import { TriangleAlert } from '@lucide/vue';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { useTranslate } from '@/composables/useTranslate';

defineProps<{
    count: number;
}>();

const { t } = useTranslate();
</script>

<template>
    <Alert
        v-if="count > 0"
        class="border-amber-500/50 text-amber-900 dark:text-amber-200"
        data-testid="pending-conversions"
    >
        <TriangleAlert />
        <AlertTitle>{{ t('Figures incomplete') }}</AlertTitle>
        <AlertDescription>
            {{
                count === 1
                    ? t(
                          '1 line is waiting for an exchange rate and counts zero until it has one.',
                      )
                    : t(
                          ':count lines are waiting for an exchange rate and count zero until they have one.',
                          { count },
                      )
            }}
        </AlertDescription>
    </Alert>
</template>
