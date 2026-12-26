<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { Button } from '@/components/ui/button';
import { useTranslate } from '@/composables/useTranslate';
import {
    shared,
    sharedDebts,
    sharedExpenses,
    sharedMonth,
    sharedPayments,
} from '@/routes/personal-pages';
import type { PageProps } from '@/typefinder/pages';

/** The people who share something with the person, with the way to it. */
defineProps<PageProps['personal/Shared']>();

defineOptions({
    layout: { breadcrumbs: [{ title: 'Shared with me', href: shared() }] },
});

const { t } = useTranslate();
</script>

<template>
    <Head :title="t('Shared with me')" />

    <div class="max-w-4xl space-y-6 p-4">
        <h1 class="text-xl font-semibold tracking-tight">
            {{ t('Shared with me') }}
        </h1>
        <p v-if="people.length === 0" class="text-sm text-muted-foreground">
            {{ t('Nobody shares anything with you right now.') }}
        </p>
        <ul v-else class="divide-y rounded-lg border">
            <li
                v-for="person in people"
                :key="person.owner_id"
                class="flex flex-wrap items-center justify-between gap-3 p-3"
                :data-person="person.name"
            >
                <h2 class="min-w-0 font-medium break-words">
                    {{ person.name }}
                </h2>
                <div class="flex flex-wrap gap-2">
                    <Button
                        v-if="person.views.includes('months')"
                        variant="outline"
                        size="sm"
                        as-child
                    >
                        <Link
                            :href="sharedMonth({ owner: person.owner_id })"
                            :aria-label="`${person.name}: ${t('Months')}`"
                        >
                            {{ t('Months') }}
                        </Link>
                    </Button>
                    <Button
                        v-if="person.views.includes('expenses')"
                        variant="outline"
                        size="sm"
                        as-child
                    >
                        <Link
                            :href="sharedExpenses({ owner: person.owner_id })"
                            :aria-label="`${person.name}: ${t('Expenses')}`"
                        >
                            {{ t('Expenses') }}
                        </Link>
                    </Button>
                    <Button
                        v-if="person.views.includes('payments')"
                        variant="outline"
                        size="sm"
                        as-child
                    >
                        <Link
                            :href="sharedPayments({ owner: person.owner_id })"
                            :aria-label="`${person.name}: ${t('Payments')}`"
                        >
                            {{ t('Payments') }}
                        </Link>
                    </Button>
                    <!-- The debts go with the whole page, as the months do. -->
                    <Button
                        v-if="person.views.includes('months')"
                        variant="outline"
                        size="sm"
                        as-child
                    >
                        <Link
                            :href="sharedDebts({ owner: person.owner_id })"
                            :aria-label="`${person.name}: ${t('Debts')}`"
                        >
                            {{ t('Debts') }}
                        </Link>
                    </Button>
                </div>
            </li>
        </ul>
    </div>
</template>
