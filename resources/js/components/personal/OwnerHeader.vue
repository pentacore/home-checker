<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { Button } from '@/components/ui/button';
import { useTranslate } from '@/composables/useTranslate';
import {
    sharedDebts,
    sharedExpenses,
    sharedMonth,
    sharedPayments,
} from '@/routes/personal-pages';

/** The top of the pages of someone who shares their whole page: whose they are, and the way between them. */
defineProps<{
    /** `expenses` says whether there is such a page: not until the owner has said yes to it. */
    owner: { id: number; name: string; expenses: boolean };
    current: 'months' | 'expenses' | 'payments' | 'debts';
}>();

const { t } = useTranslate();
</script>

<template>
    <div class="space-y-3">
        <h1 class="text-xl font-semibold tracking-tight break-words">
            {{ owner.name }}
        </h1>
        <nav class="flex flex-wrap gap-2" :aria-label="owner.name">
            <Button
                size="sm"
                :variant="current === 'months' ? 'secondary' : 'ghost'"
                as-child
            >
                <Link
                    :href="sharedMonth({ owner: owner.id })"
                    :aria-current="current === 'months' ? 'page' : undefined"
                >
                    {{ t('Months') }}
                </Link>
            </Button>
            <Button
                v-if="owner.expenses"
                size="sm"
                :variant="current === 'expenses' ? 'secondary' : 'ghost'"
                as-child
            >
                <Link
                    :href="sharedExpenses({ owner: owner.id })"
                    :aria-current="current === 'expenses' ? 'page' : undefined"
                >
                    {{ t('Expenses') }}
                </Link>
            </Button>
            <Button
                size="sm"
                :variant="current === 'payments' ? 'secondary' : 'ghost'"
                as-child
            >
                <Link
                    :href="sharedPayments({ owner: owner.id })"
                    :aria-current="current === 'payments' ? 'page' : undefined"
                >
                    {{ t('Payments') }}
                </Link>
            </Button>
            <Button
                size="sm"
                :variant="current === 'debts' ? 'secondary' : 'ghost'"
                as-child
            >
                <Link
                    :href="sharedDebts({ owner: owner.id })"
                    :aria-current="current === 'debts' ? 'page' : undefined"
                >
                    {{ t('Debts') }}
                </Link>
            </Button>
        </nav>
    </div>
</template>
