<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { useTranslate } from '@/composables/useTranslate';
import { index as monthPages } from '@/routes/month-pages';
import { index as mortgagePages } from '@/routes/mortgage-pages';

/**
 * Why a tab has nothing to show, and where to go about it: no closed month at all (statistics read closed months, and
 * the months page is where one is closed), no closed or no opened month in the range asked for, or no mortgage to read interest from.
 */
defineProps<{
    reason:
        | 'closed-months'
        | 'opened-months'
        | 'range'
        | 'mortgage'
        | 'mortgage-range';
}>();

const { t } = useTranslate();
</script>

<template>
    <div
        class="space-y-2 rounded-xl border border-dashed p-6 text-sm"
        data-testid="statistics-empty"
        :data-reason="reason"
    >
        <template v-if="reason === 'closed-months'">
            <p class="font-medium">{{ t('No closed months yet') }}</p>
            <p class="max-w-prose text-muted-foreground">
                {{
                    t(
                        'Statistics read the months you have closed. A month that is open or only planned is not counted, and nothing is made up for it. Close a month and its figures appear here.',
                    )
                }}
            </p>
            <Link
                :href="monthPages()"
                class="font-medium underline underline-offset-4"
            >
                {{ t('Go to the months') }}
            </Link>
        </template>
        <template v-else-if="reason === 'opened-months'">
            <p class="font-medium">
                {{ t('No opened month in this range') }}
            </p>
            <p class="max-w-prose text-muted-foreground">
                {{
                    t(
                        'The categories are read from the months you have opened. Open a month, or choose another range.',
                    )
                }}
            </p>
            <Link
                :href="monthPages()"
                class="font-medium underline underline-offset-4"
            >
                {{ t('Go to the months') }}
            </Link>
        </template>
        <template v-else-if="reason === 'range'">
            <p class="font-medium">
                {{ t('No closed month in this range') }}
            </p>
            <p class="max-w-prose text-muted-foreground">
                {{
                    t(
                        'Only closed months count. Choose a range that holds a month you have closed.',
                    )
                }}
            </p>
        </template>
        <template v-else-if="reason === 'mortgage'">
            <p class="font-medium">{{ t('There is no mortgage to read') }}</p>
            <p class="max-w-prose text-muted-foreground">
                {{
                    t(
                        'The interest comes from the mortgage and its loan parts. Add them on the mortgage page.',
                    )
                }}
            </p>
            <Link
                :href="mortgagePages()"
                class="font-medium underline underline-offset-4"
            >
                {{ t('Go to the mortgage') }}
            </Link>
        </template>
        <template v-else>
            <p class="font-medium">{{ t('No interest in this range') }}</p>
            <p class="max-w-prose text-muted-foreground">
                {{
                    t(
                        'No loan part is open in these months. Choose a range where the mortgage has a balance.',
                    )
                }}
            </p>
        </template>
    </div>
</template>
