<script setup lang="ts">
import { AlertTriangle, Info } from '@lucide/vue';
import { computed } from 'vue';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Badge } from '@/components/ui/badge';
import {
    formatDate,
    formatDecimal,
    formatMoney,
    formatMonth,
} from '@/composables/useFormat';
import { useTranslate } from '@/composables/useTranslate';
import { crossingLowers, generationsOf, isStatusWarning } from '@/lib/mortgage';
import type { StatusWarning } from '@/lib/mortgage';
import type {
    AmortisationRuleResource,
    AmortisationStatusResource,
} from '@/typefinder/resources';

/**
 * What the amortisation requirement asks of the household today: the loan to value, the yearly amount required
 * against the yearly amount planned, the shortfall, the bands the credit will pass, and every warning. It is guidance
 * worked out from the household's own data and says so: a bank decides from its own valuation, and the application
 * does not predict a revaluation.
 */
const props = defineProps<{
    status: AmortisationStatusResource | null;
    rules: AmortisationRuleResource[];
    today: string;
}>();

const { t } = useTranslate();

/** The generation of rules in force today: where the percentages come from and from which day. */
const inForce = computed(
    () =>
        generationsOf(props.rules, props.today).find(
            (generation) => generation.state === 'in_force',
        ) ?? null,
);

const sentence = (key: StatusWarning): string => {
    const status = props.status;

    switch (key) {
        case 'no_valuation':
            return t(
                'Add a purchase price or a revaluation of the home: without one the loan to value and the requirement cannot be worked out.',
            );
        case 'no_rule':
            return t(
                'No amortisation rule is in force today, so nothing is required. Add the rules below.',
            );
        case 'no_band':
            return t(
                'The amortisation rules in force are incomplete, so nothing is required: add the missing bands.',
            );
        case 'below_requirement':
            return t(
                'The plan amortises :planned over the next twelve months, :shortfall less than the :required the requirement asks for.',
                {
                    planned: status ? formatMoney(status.planned_yearly) : '',
                    shortfall: status
                        ? formatMoney(status.shortfall_yearly)
                        : '',
                    required: status ? formatMoney(status.required_yearly) : '',
                },
            );
        case 'crossing_ahead':
            return t(
                'The loan to value passes the edge of a band within the next twelve months; from then on the requirement can change.',
            );
        case 'valuation_old':
            return t(
                'The valuation is five years old, so a new revaluation may be allowed: five years after the purchase or after the last revaluation that changed the amortisation, and earlier only after a considerable change in market value for reasons other than general price trends. Ask your bank. A new value can change the loan to value and with it the requirement.',
            );
    }
};

/** The warnings the page knows, in a fixed order. An unknown key is left out rather than shown as a code. */
const warnings = computed<StatusWarning[]>(() =>
    (props.status?.warnings ?? []).filter(isStatusWarning),
);

/**
 * The sentence for a crossing. Entering a band that requires less is a requirement that can be lowered, not one that drops by
 * itself (the lender adjusts it); entering one that requires more is a requirement that can apply.
 */
const crossingSentence = (index: number): string => {
    const status = props.status;
    const crossing = status?.crossings[index];

    if (!status || !crossing) {
        return '';
    }

    const previous =
        index === 0
            ? status.required_percent
            : status.crossings[index - 1].new_required_percent;
    const replacements = {
        month: formatMonth(crossing.month),
        threshold: formatDecimal(crossing.threshold),
        percent: formatDecimal(crossing.new_required_percent),
    };

    return crossingLowers(previous, crossing.new_required_percent)
        ? t(
              'From :month the loan to value is at most :threshold %. The requirement can then be lowered to :percent % of the highest credit a year.',
              replacements,
          )
        : t(
              'From :month the loan to value is above :threshold %. :percent % of the highest credit a year can then be required.',
              replacements,
          );
};

const isAdvice = (key: StatusWarning): boolean =>
    key === 'below_requirement' ||
    key === 'crossing_ahead' ||
    key === 'valuation_old';
</script>

<template>
    <section
        class="space-y-4 rounded-xl border p-4"
        data-testid="amortisation-panel"
    >
        <header class="space-y-1">
            <h2 class="text-base font-medium">
                {{ t('Amortisation requirement') }}
            </h2>
            <p
                class="max-w-prose text-sm text-muted-foreground"
                data-testid="amortisation-caveat"
            >
                {{
                    t(
                        "This is guidance worked out from your household's own data, not a decision by a lender. A bank decides from its own valuation and applies the rules to the loan it granted. The application does not predict a revaluation: a band is passed when the credit falls through its edge against the valuation you have entered.",
                    )
                }}
            </p>
        </header>

        <p v-if="!status" class="text-sm text-muted-foreground">
            {{ t('Create the mortgage to see the requirement.') }}
        </p>

        <p
            v-else-if="status.exempt"
            class="text-sm"
            data-testid="amortisation-exempt"
        >
            {{
                t(
                    'This mortgage is marked as exempt from the amortisation requirement, so none is shown.',
                )
            }}
        </p>

        <template v-else>
            <ul
                v-if="warnings.length > 0"
                class="space-y-2"
                data-testid="amortisation-warnings"
            >
                <li v-for="key in warnings" :key="key" :data-warning="key">
                    <Alert>
                        <AlertTriangle v-if="isAdvice(key)" />
                        <Info v-else />
                        <AlertDescription class="break-words">
                            {{ sentence(key) }}
                        </AlertDescription>
                    </Alert>
                </li>
            </ul>

            <dl
                class="grid grid-cols-1 gap-x-6 gap-y-3 text-sm sm:grid-cols-2 lg:grid-cols-3"
            >
                <div>
                    <dt class="text-muted-foreground">
                        {{ t('Loan to value now') }}
                    </dt>
                    <dd
                        class="text-lg font-medium tabular-nums"
                        data-testid="ltv"
                    >
                        <template v-if="status.ltv_percent">
                            {{ formatDecimal(status.ltv_percent) }} %
                        </template>
                        <template v-else>–</template>
                    </dd>
                </div>
                <div>
                    <dt class="text-muted-foreground">
                        {{ t('Valuation counted') }}
                    </dt>
                    <dd class="tabular-nums">
                        <template
                            v-if="status.valuation && status.valuation_date"
                        >
                            {{ formatMoney(status.valuation) }}
                            <span class="block text-xs text-muted-foreground">
                                {{ formatDate(status.valuation_date) }}
                            </span>
                        </template>
                        <template v-else>–</template>
                    </dd>
                </div>
                <div>
                    <dt class="text-muted-foreground">{{ t('Credit now') }}</dt>
                    <dd class="tabular-nums">
                        {{ formatMoney(status.current_credit) }}
                    </dd>
                </div>
                <div>
                    <dt class="text-muted-foreground">
                        {{ t('Highest credit since the valuation') }}
                    </dt>
                    <dd class="tabular-nums">
                        <template v-if="status.peak_credit">{{
                            formatMoney(status.peak_credit)
                        }}</template>
                        <template v-else>–</template>
                    </dd>
                </div>
                <div>
                    <dt class="text-muted-foreground">
                        {{
                            t('Required each year (:percent %)', {
                                percent: formatDecimal(status.required_percent),
                            })
                        }}
                    </dt>
                    <dd class="tabular-nums" data-testid="required-yearly">
                        {{ formatMoney(status.required_yearly) }}
                    </dd>
                </div>
                <div>
                    <dt class="text-muted-foreground">
                        {{ t('Planned the next twelve months') }}
                    </dt>
                    <dd class="tabular-nums" data-testid="planned-yearly">
                        {{ formatMoney(status.planned_yearly) }}
                    </dd>
                </div>
                <div>
                    <dt class="text-muted-foreground">
                        {{ t('Shortfall each year') }}
                    </dt>
                    <dd class="tabular-nums" data-testid="shortfall-yearly">
                        {{ formatMoney(status.shortfall_yearly) }}
                    </dd>
                </div>
            </dl>

            <div
                v-if="status.crossings.length > 0"
                class="space-y-2"
                data-testid="crossings"
            >
                <h3 class="text-sm font-medium">{{ t('Bands passed') }}</h3>
                <ul class="space-y-1 text-sm">
                    <li
                        v-for="(crossing, index) in status.crossings"
                        :key="crossing.month"
                    >
                        {{ crossingSentence(index) }}
                    </li>
                </ul>
            </div>

            <p
                class="flex flex-wrap items-center gap-2 text-sm text-muted-foreground"
                data-testid="rule-source"
            >
                <template v-if="inForce">
                    <Badge variant="outline">{{ t('Rules in force') }}</Badge>
                    {{
                        t('From :date, :source', {
                            date: formatDate(inForce.validFrom),
                            source: inForce.source,
                        })
                    }}
                </template>
                <template v-else>{{
                    t('No rules are in force today.')
                }}</template>
            </p>
        </template>
    </section>
</template>
