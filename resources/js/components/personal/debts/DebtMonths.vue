<script setup lang="ts">
import { useHttp } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import ApiActionAlert from '@/components/ApiActionAlert.vue';
import { Button } from '@/components/ui/button';
import { useApiAction } from '@/composables/useApiAction';
import { formatMoney, formatMonthShort } from '@/composables/useFormat';
import { useTranslate } from '@/composables/useTranslate';
import type { Debt } from '@/lib/debts';
import { show } from '@/routes/personal-debts';
import { debt as sharedDebt } from '@/routes/personal-shared';
import type { WrappedResource } from '@/typefinder/helpers';

/**
 * The debt month by month: what is paid, what of it is interest, fee and amortisation, and what is left. It scrolls inside
 * its own box, and the rest of a very long one is fetched when it is asked for.
 */
const props = defineProps<{ debt: Debt; ownerId: number | null }>();

const { t } = useTranslate();
const { message, run } = useApiAction();
const form = useHttp({});

const months = ref(props.debt.months);
const nextFrom = ref(props.debt.next_from);

watch(
    () => props.debt,
    (debt) => {
        months.value = debt.months;
        nextFrom.value = debt.next_from;
    },
);

/** The interest and the fee of a card go on the next bill, so all that is paid is amortisation there. */
const isCard = computed(() => props.debt.kind === 'card');

type Month = Debt['months'][number];

const amortised = ({ owed, left }: Month): string =>
    formatMoney({ ...left, minor: owed.minor - left.minor });

function load(): void {
    const from = nextFrom.value;
    const debt = props.debt;

    if (from === null || form.processing) {
        return;
    }

    void run(
        async () => {
            const body = (await form.submit(
                props.ownerId === null
                    ? show({ debt: debt.id }, { query: { from } })
                    : sharedDebt(
                          { owner: props.ownerId, sharedDebt: debt.id },
                          { query: { from } },
                      ),
            )) as WrappedResource<Debt> | undefined;

            // Not onto a debt that has been read again in the meantime.
            if (body !== undefined && debt === props.debt) {
                months.value = [...months.value, ...body.data.months];
                nextFrom.value = body.data.next_from;
            }

            return body;
        },
        { isReading: true },
    );
}
</script>

<template>
    <section
        v-if="months.length > 0"
        class="space-y-3"
        data-testid="debt-months"
    >
        <div class="space-y-1">
            <h2 class="text-base font-medium">{{ t('Month by month') }}</h2>
            <p v-if="isCard" class="text-sm text-muted-foreground">
                {{ t('Interest, fee and new purchases go on the next bill.') }}
            </p>
        </div>
        <div
            class="max-h-96 overflow-auto rounded-lg border"
            tabindex="0"
            role="region"
            :aria-label="t('Month by month')"
            data-testid="debt-months-box"
        >
            <table class="sticky-first-column w-full text-sm">
                <thead
                    class="sticky top-0 z-10 bg-background text-right text-muted-foreground"
                >
                    <tr>
                        <th scope="col" class="px-3 py-2 text-left font-medium">
                            {{ t('Month') }}
                        </th>
                        <th scope="col" class="px-3 py-2 font-medium">
                            {{ t('Payment') }}
                        </th>
                        <th scope="col" class="px-3 py-2 font-medium">
                            {{ t('Interest') }}
                        </th>
                        <th scope="col" class="px-3 py-2 font-medium">
                            {{ t('Fee') }}
                        </th>
                        <th
                            v-if="!isCard"
                            scope="col"
                            class="px-3 py-2 font-medium"
                        >
                            {{ t('Amortisation') }}
                        </th>
                        <th scope="col" class="px-3 py-2 font-medium">
                            {{ t('Left') }}
                        </th>
                    </tr>
                </thead>
                <tbody>
                    <tr
                        v-for="month in months"
                        :key="month.month"
                        class="border-t text-right whitespace-nowrap tabular-nums"
                        :data-debt-month="month.month"
                    >
                        <th
                            scope="row"
                            class="px-3 py-1.5 text-left font-normal"
                        >
                            {{ formatMonthShort(month.month) }}
                        </th>
                        <td class="px-3 py-1.5">
                            {{ formatMoney(month.paid) }}
                        </td>
                        <td class="px-3 py-1.5">
                            {{ formatMoney(month.interest) }}
                        </td>
                        <td class="px-3 py-1.5">
                            {{ formatMoney(month.fee) }}
                        </td>
                        <td v-if="!isCard" class="px-3 py-1.5">
                            {{ amortised(month) }}
                        </td>
                        <td class="px-3 py-1.5">
                            {{ formatMoney(month.left) }}
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
        <ApiActionAlert :message="message" />
        <Button
            v-if="nextFrom !== null"
            type="button"
            size="sm"
            variant="outline"
            :disabled="form.processing"
            data-testid="more-months"
            @click="load"
        >
            {{ t('Show more months') }}
        </Button>
    </section>
</template>
