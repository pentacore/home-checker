<script setup lang="ts">
import { Link, router, useHttp } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import ApiActionAlert from '@/components/ApiActionAlert.vue';
import InputError from '@/components/InputError.vue';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { useApiAction } from '@/composables/useApiAction';
import { formatMoney } from '@/composables/useFormat';
import { useTranslate } from '@/composables/useTranslate';
import type { MortgagePageProps } from '@/lib/mortgage';
import { update } from '@/routes/cost-items';
import { index as costPages } from '@/routes/cost-pages';

/**
 * The Loan line: the household's cost for the loan, linked to the mortgage so that its planned amount follows the
 * baseline (interest plus amortisation) for every month the mortgage has data. A month with the bank's figures for
 * every part uses them. A month you have closed, and a line that has an actual, is never changed by the link.
 */
const props = defineProps<{
    loanLine: NonNullable<MortgagePageProps['loanLine']>;
    costItems: MortgagePageProps['costItems'];
    mortgageId: number;
}>();

const { t } = useTranslate();
const { message, run } = useApiAction();

const chosen = ref('');
const chosenError = ref('');

const form = useHttp({});

/** What the API refused the link for: the cost is a utility, is not in the base currency, or the mortgage has a Loan line. */
const serverError = computed(
    () => (form.errors as Record<string, string | undefined>).mortgage_id,
);

/** The costs that are not linked to the mortgage yet. */
const candidates = (): MortgagePageProps['costItems'] =>
    props.costItems.filter((item) => item.mortgage_id === null);

function link(): void {
    const item = candidates().find(
        (candidate) => String(candidate.id) === chosen.value,
    );

    chosenError.value = item ? '' : t('Choose the cost that is the loan.');

    if (!item) {
        return;
    }

    void run(
        () =>
            form
                .transform(() => ({ mortgage_id: props.mortgageId }))
                .submit(update({ item })),
        {
            fields: ['mortgage_id'],
            onSuccess: () => {
                chosen.value = '';
                router.reload();
            },
        },
    );
}

function unlink(): void {
    const item = props.loanLine.item;

    if (item === null) {
        return;
    }

    void run(
        () =>
            form
                .transform(() => ({ mortgage_id: null }))
                .submit(update({ item })),
        {
            onSuccess: () => router.reload(),
        },
    );
}
</script>

<template>
    <section
        class="space-y-4 rounded-xl border p-4"
        data-testid="loan-line-panel"
    >
        <header class="space-y-1">
            <h2 class="text-base font-medium">{{ t('The Loan line') }}</h2>
            <p class="max-w-prose text-sm text-muted-foreground">
                {{
                    t(
                        "Link the cost that is your loan to the mortgage. Its planned amount is then the baseline's interest plus amortisation for each month the mortgage has data, and the bank's own figures once every loan part has them. A month you have closed, and a line that already has an actual, is never changed.",
                    )
                }}
            </p>
        </header>

        <ApiActionAlert :message="message" />

        <div v-if="loanLine.item" class="space-y-3" data-testid="loan-linked">
            <p class="text-sm">
                {{
                    t('Linked to the cost :name.', { name: loanLine.item.name })
                }}
            </p>
            <p
                v-if="loanLine.planned_this_month"
                class="text-sm text-muted-foreground"
                data-testid="loan-planned"
            >
                {{
                    t(
                        'This month it is planned at :amount: the interest and amortisation of the baseline.',
                        {
                            amount: formatMoney(loanLine.planned_this_month),
                        },
                    )
                }}
            </p>
            <p v-else class="text-sm text-muted-foreground">
                {{
                    t(
                        'The mortgage does not plan the cost this month: the mortgage has no payment then, or the cost has no version in force or is not in the base currency. Months the mortgage plans follow it.',
                    )
                }}
            </p>
            <p
                class="text-sm text-muted-foreground"
                data-testid="loan-unlink-note"
            >
                {{
                    t(
                        "Unlinking gives the open months back to the cost's own amount. A line the bank figures have already set keeps its amount and its From the bank figures mark until you change it, because it has an actual.",
                    )
                }}
            </p>
            <Button
                type="button"
                size="sm"
                variant="outline"
                :disabled="form.processing"
                data-testid="unlink-loan"
                @click="unlink"
            >
                {{ t('Unlink') }}
            </Button>
        </div>

        <div v-else class="space-y-3" data-testid="loan-unlinked">
            <Alert v-if="candidates().length === 0">
                <AlertDescription>
                    {{
                        t(
                            'There is no cost to link yet. Add the loan as a cost first.',
                        )
                    }}
                    <Link
                        :href="costPages()"
                        class="underline underline-offset-4"
                        >{{ t('Costs') }}</Link
                    >
                </AlertDescription>
            </Alert>
            <template v-else>
                <div class="grid gap-2 sm:max-w-sm">
                    <Label for="loan-item">{{
                        t('The cost that is the loan')
                    }}</Label>
                    <Select v-model="chosen">
                        <SelectTrigger id="loan-item" class="w-full">
                            <SelectValue :placeholder="t('Choose a cost')" />
                        </SelectTrigger>
                        <SelectContent>
                            <SelectItem
                                v-for="item in candidates()"
                                :key="item.id"
                                :value="String(item.id)"
                            >
                                {{ item.name }}
                            </SelectItem>
                        </SelectContent>
                    </Select>
                    <InputError
                        :message="chosenError || serverError"
                        data-testid="loan-link-error"
                    />
                </div>
                <Button
                    type="button"
                    size="sm"
                    :disabled="form.processing"
                    data-testid="link-loan"
                    @click="link"
                >
                    {{ t('Link to the mortgage') }}
                </Button>
            </template>
        </div>
    </section>
</template>
