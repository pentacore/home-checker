<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import { Lock, Users } from '@lucide/vue';
import { computed } from 'vue';
import ApiActionAlert from '@/components/ApiActionAlert.vue';
import CategoryRows from '@/components/categories/CategoryRows.vue';
import { useCategoryChoices } from '@/composables/useCategoryChoices';
import { useTranslate } from '@/composables/useTranslate';
import { choiceRows, inOrder, withCategory } from '@/lib/categorise';
import type { ChoiceRows } from '@/lib/categorise';
import { categoryName } from '@/lib/expenses';
import { edit as editCategories } from '@/routes/category-settings';
import { index as ledger } from '@/routes/ledger-pages';
import { categories as here, expenses } from '@/routes/personal-pages';
import type { PageProps } from '@/typefinder/pages';

/**
 * What a category can be chosen for, in one place: the person's own things, and for a manager those of the household, which
 * are shared and so kept apart and said to be. Each choice is saved as it is made.
 */
const props = defineProps<PageProps['personal/Categorise']>();

defineOptions({
    layout: { breadcrumbs: [{ title: 'Choose categories', href: here() }] },
});

const { t } = useTranslate();

const order = Object.values(choiceRows(props))
    .flat()
    .map(({ key }) => key);

const rows = computed(
    () =>
        Object.fromEntries(
            Object.entries(choiceRows(props)).map(([name, list]) => [
                name,
                inOrder(list, order),
            ]),
        ) as ChoiceRows,
);
const own = computed(
    () =>
        rows.value.payments.length +
        rows.value.debts.length +
        rows.value.lines.length,
);
const canChoose = computed(() =>
    props.categories.some(({ removed }) => !removed),
);

const choices = useCategoryChoices(
    computed(() => Object.values(rows.value).flat()),
    (category) =>
        category === null
            ? t('Without a category')
            : categoryName(props.categories, category),
    (row, category) =>
        router.replaceProp(...withCategory(props, row.key, category)),
);
const { announcement, gone, outdated } = choices;
</script>

<template>
    <Head :title="t('Choose categories')" />

    <div class="max-w-3xl space-y-8 p-4">
        <header class="space-y-2">
            <h1 class="text-xl font-semibold tracking-tight">
                {{ t('Choose categories') }}
            </h1>
            <p class="max-w-prose text-sm text-muted-foreground">
                {{
                    t(
                        'Each choice is saved at once and counts for earlier months too. No amount changes.',
                    )
                }}
            </p>
            <p class="max-w-prose text-sm text-muted-foreground">
                <template v-if="household">
                    {{
                        t(
                            'An expense gets its category where it is: your own on My expenses, a shared one in the ledger.',
                        )
                    }}
                </template>
                <template v-else>
                    {{
                        t(
                            'An expense gets its category where it is, on My expenses.',
                        )
                    }}
                </template>
            </p>
            <p class="flex flex-wrap gap-x-4 gap-y-1 text-sm">
                <Link :href="expenses()" class="underline underline-offset-4">
                    {{ t('My expenses') }}
                </Link>
                <template v-if="household">
                    <Link :href="ledger()" class="underline underline-offset-4">
                        {{ t('Ledger') }}
                    </Link>
                    <Link
                        :href="editCategories()"
                        class="underline underline-offset-4"
                    >
                        {{ t('Change the list of categories') }}
                    </Link>
                </template>
            </p>
        </header>

        <p
            v-if="!canChoose"
            class="rounded-xl border border-dashed p-4 text-sm"
            data-testid="no-categories"
        >
            {{ t('The household has no categories to choose from.') }}
        </p>

        <ApiActionAlert :message="outdated" reveal />
        <p class="sr-only" role="status" data-testid="announcement">
            {{ announcement }}
        </p>
        <p
            v-if="gone"
            class="text-sm break-words text-amber-700 dark:text-amber-300"
            role="alert"
        >
            {{ gone }}
        </p>

        <section
            class="space-y-6 rounded-xl border p-4 sm:p-6"
            aria-labelledby="own-heading"
            data-testid="own"
        >
            <div class="space-y-1">
                <h2
                    id="own-heading"
                    class="flex items-center gap-2 text-base font-medium"
                >
                    <Lock class="size-4 shrink-0" aria-hidden="true" />
                    {{ t('Your own') }}
                </h2>
                <p class="text-sm text-muted-foreground">
                    {{
                        t(
                            'Private. Only you see which category you choose, and anyone who may see your expenses.',
                        )
                    }}
                </p>
            </div>
            <p v-if="own === 0" class="text-sm">
                {{ t('You have no payments, debts or one-off lines yet.') }}
            </p>
            <CategoryRows
                :title="t('Payments')"
                :rows="rows.payments"
                :categories="categories"
                :choices="choices"
            />
            <CategoryRows
                :title="t('Debts')"
                :rows="rows.debts"
                :categories="categories"
                :choices="choices"
            />
            <CategoryRows
                :title="t('One-off lines in My month')"
                :rows="rows.lines"
                :categories="categories"
                :choices="choices"
            />
        </section>

        <section
            v-if="household"
            class="space-y-6 rounded-xl border p-4 sm:p-6"
            aria-labelledby="household-heading"
            data-testid="household"
        >
            <div class="space-y-1">
                <h2
                    id="household-heading"
                    class="flex items-center gap-2 text-base font-medium"
                >
                    <Users class="size-4 shrink-0" aria-hidden="true" />
                    {{ t("The household's") }}
                </h2>
                <p class="text-sm text-muted-foreground">
                    {{
                        t(
                            'Shared: every manager sees what you choose here, and it is written in the history.',
                        )
                    }}
                </p>
            </div>
            <p
                v-if="household.costs.length + household.lines.length === 0"
                class="text-sm"
            >
                {{ t('The household has no costs yet.') }}
            </p>
            <CategoryRows
                :title="t('Costs')"
                :rows="rows.costs"
                :categories="categories"
                :choices="choices"
            />
            <CategoryRows
                :title="t('One-off lines in the months')"
                :rows="rows.householdLines"
                :categories="categories"
                :choices="choices"
            />
        </section>
    </div>
</template>
