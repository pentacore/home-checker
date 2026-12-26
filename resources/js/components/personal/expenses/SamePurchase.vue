<script setup lang="ts">
import { router, useHttp } from '@inertiajs/vue3';
import { useLocalStorage } from '@vueuse/core';
import { computed, ref } from 'vue';
import ApiActionAlert from '@/components/ApiActionAlert.vue';
import { Button } from '@/components/ui/button';
import { useApiAction } from '@/composables/useApiAction';
import { formatDate, formatMoney } from '@/composables/useFormat';
import { useTranslate } from '@/composables/useTranslate';
import { destroy } from '@/routes/personal-expenses';
import type { PersonalExpensesResource } from '@/typefinder/resources';

/**
 * Asks, one at a time, whether an own expense and one in the ledger are the same purchase, and can take the own one away. A no
 * is remembered in this browser only, by the two ids: nothing of it is told to anyone.
 */
const props = defineProps<{
    pairs: { expense_id: string; entry_id: number }[];
    expenses: PersonalExpensesResource;
}>();

const emit = defineEmits<{ answered: [] }>();

const { t } = useTranslate();
const { message, run, clear } = useApiAction();

const refused = useLocalStorage<string[]>('not-the-same-purchase', [], {
    writeDefaults: false,
});
/** So many answers are kept: the oldest go first. */
const KEPT = 200;

const form = useHttp({});
const busy = ref(false);

const keyOf = (pair: { expense_id: string; entry_id: number }): string =>
    `${pair.expense_id}:${pair.entry_id}`;

/**
 * The first pair without an answer. The two can be on each side of a month's end: it is asked where the own one is, so that
 * nothing is taken away that is not shown.
 */
const asked = computed(() => {
    const pair = props.pairs.find(
        (each) =>
            !refused.value.includes(keyOf(each)) &&
            props.expenses.expenses.some(({ id }) => id === each.expense_id),
    );

    if (pair === undefined) {
        return null;
    }

    const own = props.expenses.expenses.find(
        ({ id }) => id === pair.expense_id,
    );
    const entry = props.expenses.shared.find(({ id }) => id === pair.entry_id);

    return { pair, own, entry };
});

const ownText = computed(() => {
    const own = asked.value?.own;

    return own
        ? `${own.description}, ${formatDate(own.spent_on)}, ${formatMoney(own.total)}`
        : null;
});
const entryText = computed(() => {
    const entry = asked.value?.entry;

    return entry
        ? `${entry.description}, ${formatDate(entry.occurred_on)}, ${formatMoney(entry.total ?? entry.share)}`
        : null;
});

function keepBoth(): void {
    if (asked.value === null) {
        return;
    }

    clear();
    refused.value = [...refused.value, keyOf(asked.value.pair)].slice(-KEPT);
    emit('answered');
}

async function removeOwn(): Promise<void> {
    const pair = asked.value?.pair;

    if (pair === undefined || busy.value) {
        return;
    }

    busy.value = true;

    try {
        await run(() => form.submit(destroy({ expense: pair.expense_id })), {
            onSuccess: () =>
                router.reload({ onSuccess: () => emit('answered') }),
        });
    } finally {
        busy.value = false;
    }
}
</script>

<template>
    <section
        v-if="asked"
        class="max-w-prose space-y-3 rounded-xl border p-4 text-sm"
        data-testid="same-purchase"
    >
        <h2 class="text-base font-medium">
            {{ t('Is it the same purchase?') }}
        </h2>
        <dl class="space-y-1">
            <div>
                <dt class="inline text-muted-foreground">
                    {{ t('Only mine') }}:
                </dt>
                {{ ' ' }}
                <dd class="inline break-words">{{ ownText }}</dd>
            </div>
            <div>
                <dt class="inline text-muted-foreground">{{ t('Ledger') }}:</dt>
                {{ ' ' }}
                <dd class="inline break-words">
                    {{
                        entryText ??
                        t('the same amount, in the month beside this one')
                    }}
                </dd>
            </div>
        </dl>
        <p class="text-muted-foreground">
            {{ t('If it is, it counts twice until you remove your own.') }}
            <template v-if="asked.own?.card">
                {{
                    t(
                        'Your own is marked with :card. Mark the shared one with it afterwards.',
                        { card: asked.own.card.name },
                    )
                }}
            </template>
        </p>
        <ApiActionAlert :message="message" />
        <div class="flex flex-wrap gap-2">
            <Button
                size="sm"
                :disabled="busy"
                data-testid="remove-mine"
                @click="removeOwn"
            >
                {{ t('Remove mine') }}
            </Button>
            <Button
                size="sm"
                variant="outline"
                :disabled="busy"
                data-testid="keep-both"
                @click="keepBoth"
            >
                {{ t('No, keep both') }}
            </Button>
        </div>
    </section>
</template>
