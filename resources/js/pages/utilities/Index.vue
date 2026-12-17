<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import UtilityPanel from '@/components/utilities/UtilityPanel.vue';
import { useTranslate } from '@/composables/useTranslate';
import { index as costPages } from '@/routes/cost-pages';
import { index } from '@/routes/utility-pages';
import type { PageProps } from '@/typefinder/pages';

const { t } = useTranslate();

const props = defineProps<PageProps['utilities/Index']>();

defineOptions({
    layout: {
        breadcrumbs: [
            {
                title: 'Utilities',
                href: index(),
            },
        ],
    },
});

const readingsOf = (itemId: number) =>
    props.readings.find((entry) => entry.item_id === itemId)?.readings ?? [];

const estimateOf = (itemId: number) =>
    props.estimates.find((entry) => entry.item_id === itemId) ?? null;
</script>

<template>
    <Head :title="t('Utilities')" />

    <div class="space-y-6 p-4">
        <header class="space-y-2">
            <h1 class="text-xl font-semibold tracking-tight">
                {{ t('Utilities') }}
            </h1>
            <p class="max-w-prose text-sm text-muted-foreground">
                {{
                    t(
                        'A utility costs what its readings say. Save a reading each month; a month with no reading yet is planned from the last three. A closed month keeps its reading.',
                    )
                }}
            </p>
        </header>

        <p v-if="items.length === 0" class="text-sm text-muted-foreground">
            {{
                t(
                    'There are no utilities yet. Add one as a cost of the kind electricity or metered supply.',
                )
            }}
            <Link :href="costPages()" class="underline underline-offset-4">
                {{ t('Costs') }}
            </Link>
        </p>

        <UtilityPanel
            v-for="item in items"
            :key="item.id"
            :item="item"
            :readings="readingsOf(item.id)"
            :estimate="estimateOf(item.id)"
            :closed-months="closedMonths"
            :current-month="currentMonth"
        />
    </div>
</template>
