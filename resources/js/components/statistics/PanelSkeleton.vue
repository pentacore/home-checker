<script setup lang="ts">
import { Skeleton } from '@/components/ui/skeleton';
import { useTranslate } from '@/composables/useTranslate';

/** What a tab shows while its figures are on their way. */
const { t } = useTranslate();
</script>

<template>
    <div
        role="status"
        aria-busy="true"
        class="space-y-4"
        data-testid="statistics-skeleton"
    >
        <span class="sr-only">{{ t('Loading the figures') }}</span>
        <Skeleton class="h-64 w-full" />
        <Skeleton class="h-6 w-2/3" />
        <Skeleton class="h-40 w-full" />
    </div>
</template>
