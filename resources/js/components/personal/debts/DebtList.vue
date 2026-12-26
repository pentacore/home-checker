<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { formatMoney, formatMonth } from '@/composables/useFormat';
import { useTranslate } from '@/composables/useTranslate';
import {
    amountText,
    endedOwingText,
    kindLabel,
    monthBeside,
    outcomeOf,
} from '@/lib/debts';
import type { DebtSummary } from '@/lib/debts';
import type { RouteDefinition } from '@/wayfinder';

/** Debts, each the way to its own page: what is left, what is paid and when it is paid off, or a warning that it never is. */
defineProps<{
    debts: DebtSummary[];
    /** Those that are paid off, ended or moved: there is nothing to pay on them. */
    over?: boolean;
    readOnly: boolean;
    currentMonth: string;
    hrefOf: (debt: DebtSummary) => RouteDefinition<'get'>;
}>();

const emit = defineEmits<{ pay: [debt: DebtSummary] }>();

const { t } = useTranslate();

/** The button for what was paid, by the first of the open months; null when there is none to choose. */
function payText(debt: DebtSummary, currentMonth: string): string | null {
    const month = debt.payable?.at(0)?.month;

    return month === undefined
        ? null
        : t('What was paid in :month', {
              month: monthBeside(month, currentMonth),
          });
}

/** Where a debt goes; an ended card that owes something has its own warning. */
function goesTo(debt: DebtSummary): { text: string; warning: boolean } {
    const owing = endedOwingText(t, debt);

    return owing === null
        ? outcomeOf(t, debt.forecast, debt.in_use)
        : { text: owing, warning: true };
}

/** The end of a debt that is over: where it moved, when the card was ended, or the last payment made. */
function endOf(debt: DebtSummary): string {
    if (debt.moved !== null) {
        return t('Moved to :name', { name: debt.moved.to_name });
    }

    if (debt.ended_from !== null) {
        return t('ended from :month', { month: formatMonth(debt.ended_from) });
    }

    return debt.forecast.payoff_month === null
        ? t('Paid off')
        : outcomeOf(t, debt.forecast, false).text;
}
</script>

<template>
    <ul class="divide-y rounded-lg border">
        <li
            v-for="debt in debts"
            :key="debt.id"
            class="relative space-y-1 p-3 text-sm hover:bg-muted/40"
            :data-debt="debt.name"
        >
            <div class="flex flex-wrap items-baseline justify-between gap-x-4">
                <h3 class="min-w-0 text-base font-medium break-words">
                    <!-- The link covers the row, and is read by its name alone. -->
                    <Link
                        :href="hrefOf(debt)"
                        class="rounded-sm underline-offset-4 outline-none after:absolute after:inset-0 hover:underline focus-visible:ring-[3px] focus-visible:ring-ring/50"
                    >
                        {{ debt.name }}
                    </Link>
                    <Badge
                        v-if="debt.shared && !readOnly"
                        variant="outline"
                        class="ml-2 align-middle"
                    >
                        {{ t('Shown to others') }}
                    </Badge>
                </h3>
                <p
                    v-if="!over"
                    class="whitespace-nowrap tabular-nums"
                    data-testid="debt-left"
                >
                    {{ t(':amount left', { amount: formatMoney(debt.left) }) }}
                </p>
            </div>
            <p v-if="over" class="text-muted-foreground">
                {{ kindLabel(t, debt.kind) }} · {{ endOf(debt) }}
            </p>
            <template v-else>
                <p class="break-words text-muted-foreground">
                    {{ kindLabel(t, debt.kind)
                    }}<template v-if="debt.next_payment">
                        ·
                        {{
                            amountText(
                                t,
                                debt.next_payment.amount,
                                debt.next_payment.interval,
                            )
                        }}<template
                            v-if="debt.next_payment.interval === 'quarter'"
                            >,
                            {{
                                t('next in :month', {
                                    month: formatMonth(debt.next_payment.month),
                                })
                            }}</template
                        ></template
                    >
                    <template v-if="!goesTo(debt).warning">
                        ·
                        <span data-testid="debt-outcome">{{
                            goesTo(debt).text
                        }}</span>
                    </template>
                </p>
                <p
                    v-if="goesTo(debt).warning"
                    class="break-words text-amber-700 dark:text-amber-300"
                    data-testid="debt-warning"
                >
                    {{ goesTo(debt).text
                    }}<template v-if="debt.lowest_payment"
                        >.
                        {{
                            t(
                                'The lowest payment that pays it off is :amount.',
                                {
                                    amount: amountText(
                                        t,
                                        debt.lowest_payment,
                                        debt.next_payment?.interval ?? 'month',
                                    ),
                                },
                            )
                        }}</template
                    >
                </p>
                <p
                    v-if="debt.without_purchases"
                    class="text-xs text-muted-foreground"
                    data-testid="without-purchases"
                >
                    {{ t('counted without new purchases') }}
                </p>
            </template>
            <!-- Above the link that covers the row. -->
            <Button
                v-if="!readOnly && payText(debt, currentMonth)"
                variant="outline"
                size="sm"
                class="relative z-10 mt-2"
                :aria-label="`${payText(debt, currentMonth)}: ${debt.name}`"
                data-testid="pay-debt"
                @click="emit('pay', debt)"
            >
                {{ payText(debt, currentMonth) }}
            </Button>
        </li>
    </ul>
</template>
