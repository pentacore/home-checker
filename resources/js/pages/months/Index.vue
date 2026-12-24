<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import ApiActionAlert from '@/components/ApiActionAlert.vue';
import MonthSummaryItem from '@/components/months/MonthSummaryItem.vue';
import { Button } from '@/components/ui/button';
import { formatMonth } from '@/composables/useFormat';
import { useTranslate } from '@/composables/useTranslate';
import { index, show } from '@/routes/month-pages';
import type { PageProps } from '@/typefinder/pages';

const { t } = useTranslate();

defineProps<PageProps['months/Index']>();

defineOptions({
    layout: {
        breadcrumbs: [
            {
                title: 'Months',
                href: index(),
            },
        ],
    },
});
</script>

<template>
    <Head :title="t('Months')" />

    <div class="space-y-6 p-4">
        <header class="flex flex-wrap items-center justify-between gap-3">
            <h1 class="text-xl font-semibold tracking-tight">
                {{ t('Months') }}
            </h1>
            <Button variant="outline" size="sm" as-child>
                <Link :href="show(currentMonth)">
                    {{ formatMonth(currentMonth) }}
                </Link>
            </Button>
        </header>

        <ApiActionAlert :message="problem" />

        <p
            v-if="!problem && months.length === 0"
            class="text-sm text-muted-foreground"
        >
            {{
                t(
                    'No month has been opened yet. A month opens by itself on the 1st, or open the current one from its page.',
                )
            }}
        </p>

        <ul v-else class="space-y-2">
            <li v-for="month in months" :key="month.month">
                <MonthSummaryItem :month="month" :members="members" />
            </li>
        </ul>
    </div>
</template>
