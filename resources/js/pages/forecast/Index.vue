<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import ApiActionAlert from '@/components/ApiActionAlert.vue';
import ForecastTable from '@/components/forecast/ForecastTable.vue';
import HorizonSwitch from '@/components/forecast/HorizonSwitch.vue';
import { formatMonth } from '@/composables/useFormat';
import { useTranslate } from '@/composables/useTranslate';
import { index } from '@/routes/forecast-pages';
import type { PageProps } from '@/typefinder/pages';

const { t } = useTranslate();

defineProps<PageProps['forecast/Index']>();

defineOptions({
    layout: {
        breadcrumbs: [
            {
                title: 'Forecast',
                href: index(),
            },
        ],
    },
});
</script>

<template>
    <Head :title="t('Forecast')" />

    <div class="space-y-6 p-4">
        <header class="space-y-2">
            <div class="flex flex-wrap items-center justify-between gap-3">
                <h1 class="text-xl font-semibold tracking-tight">
                    {{ t('Forecast') }}
                </h1>
                <HorizonSwitch :horizons="horizons" :count="count" />
            </div>
            <p
                class="max-w-prose text-sm text-muted-foreground"
                data-testid="forecast-note"
            >
                {{
                    t(
                        "The planned months are projections from the cost rules in force and from estimates, not what will be paid. A utility without a reading is estimated from the last three before it, an amount in a foreign currency is converted at today's rate, and a month you have opened is shown as stored.",
                    )
                }}
            </p>
            <p v-if="months.length > 0" class="text-sm text-muted-foreground">
                {{
                    t(':count months from :month', {
                        count: count,
                        month: formatMonth(from),
                    })
                }}
            </p>
        </header>

        <ApiActionAlert :message="problem" />

        <ForecastTable
            v-if="months.length > 0"
            :months="months"
            :estimates="estimates"
            :members="members"
        />
    </div>
</template>
