<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { Button } from '@/components/ui/button';
import { useTranslate } from '@/composables/useTranslate';
import { index } from '@/routes/forecast-pages';

/**
 * How far ahead the forecast looks. The horizon is the `months` of the page's query, so a choice is a link that can
 * be shared and survives a reload.
 */
defineProps<{
    horizons: number[];
    count: number;
}>();

const { t } = useTranslate();

const choose = (months: number): void => {
    router.get(
        index({ query: { months } }),
        {},
        { preserveState: true, preserveScroll: true, replace: true },
    );
};
</script>

<template>
    <div
        role="group"
        class="flex flex-wrap gap-2"
        :aria-label="t('How far ahead')"
        data-testid="horizons"
    >
        <Button
            v-for="months in horizons"
            :key="months"
            size="sm"
            :variant="months === count ? 'default' : 'outline'"
            :aria-pressed="months === count"
            :data-horizon="months"
            @click="choose(months)"
        >
            {{
                months === 12
                    ? t('1 year')
                    : months % 12 === 0
                      ? t(':count years', { count: months / 12 })
                      : t(':count months', { count: months })
            }}
        </Button>
    </div>
</template>
