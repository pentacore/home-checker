<script setup lang="ts">
import { Pencil } from '@lucide/vue';
import { computed } from 'vue';
import { Button } from '@/components/ui/button';
import {
    formatDate,
    formatMoney,
    formatMonthName,
} from '@/composables/useFormat';
import { useTranslate } from '@/composables/useTranslate';
import { categoryName } from '@/lib/expenses';
import type { Category } from '@/lib/expenses';
import type {
    PersonalExpenseResource,
    PersonalExpensesResource,
} from '@/typefinder/resources';

/** What is entered for the days to come, in any month, the nearest first. */
const props = defineProps<{
    coming: PersonalExpensesResource;
    categories: Category[];
}>();

const emit = defineEmits<{ edit: [expense: PersonalExpenseResource] }>();

const { t } = useTranslate();

const purchases = computed(() =>
    [
        ...props.coming.expenses.map((expense) => ({
            key: expense.id,
            day: expense.spent_on,
            name: expense.description,
            amount: expense.base,
            about: [
                categoryName(props.categories, expense.category_id),
                expense.card
                    ? t('paid with :card', { card: expense.card.name })
                    : '',
            ],
            counts: true,
            expense: expense as PersonalExpenseResource | null,
        })),
        ...props.coming.shared.map((entry) => ({
            key: String(entry.id),
            day: entry.occurred_on,
            name: entry.description,
            amount: entry.share,
            about: [
                entry.counts
                    ? ''
                    : t('does not count in :month', {
                          month: formatMonthName(entry.occurred_on),
                      }),
                categoryName(props.categories, entry.category_id),
                t('your share, the ledger'),
                entry.card
                    ? t('paid with :card', { card: entry.card.name })
                    : '',
            ],
            counts: entry.counts,
            expense: null,
        })),
    ]
        .toSorted((a, b) => a.day.localeCompare(b.day))
        .map((purchase) => ({
            ...purchase,
            about: purchase.about.filter((text) => text !== '').join(' · '),
        })),
);
</script>

<template>
    <ul class="divide-y rounded-lg border" data-testid="coming-expenses">
        <li
            v-for="purchase in purchases"
            :key="purchase.key"
            class="flex items-start gap-2 py-2 pr-1 pl-3 text-sm"
            :data-coming="purchase.name"
        >
            <div class="min-w-0 flex-1 space-y-0.5 py-1">
                <p class="font-medium break-words">{{ purchase.name }}</p>
                <p class="text-xs break-words text-muted-foreground">
                    {{ formatDate(purchase.day)
                    }}<template v-if="purchase.about">
                        · {{ purchase.about }}</template
                    >
                </p>
            </div>
            <span
                class="shrink-0 py-1 whitespace-nowrap tabular-nums"
                :class="
                    purchase.counts ? 'font-medium' : 'text-muted-foreground'
                "
            >
                {{ formatMoney(purchase.amount) }}
            </span>
            <Button
                v-if="purchase.expense"
                variant="ghost"
                size="icon"
                class="size-8 shrink-0"
                :aria-label="t('Edit :name', { name: purchase.name })"
                @click="emit('edit', purchase.expense)"
            >
                <Pencil />
            </Button>
            <span v-else class="w-8 shrink-0" />
        </li>
    </ul>
</template>
