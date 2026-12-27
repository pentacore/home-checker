<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import { Pencil } from '@lucide/vue';
import { computed, ref } from 'vue';
import AmortisationPanel from '@/components/mortgage/AmortisationPanel.vue';
import LoanLinePanel from '@/components/mortgage/LoanLinePanel.vue';
import MortgageDialog from '@/components/mortgage/MortgageDialog.vue';
import MortgageSetup from '@/components/mortgage/MortgageSetup.vue';
import PartsPanel from '@/components/mortgage/PartsPanel.vue';
import ProjectionPanel from '@/components/mortgage/ProjectionPanel.vue';
import RulesPanel from '@/components/mortgage/RulesPanel.vue';
import ScenariosPanel from '@/components/mortgage/ScenariosPanel.vue';
import ValuationsPanel from '@/components/mortgage/ValuationsPanel.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { useTranslate } from '@/composables/useTranslate';
import { fingerprint } from '@/lib/mortgage';
import { index } from '@/routes/mortgage-pages';
import type { PageProps } from '@/typefinder/pages';

const { t } = useTranslate();

const props = defineProps<PageProps['mortgage/Index']>();

defineOptions({
    layout: {
        breadcrumbs: [
            {
                title: 'Mortgage',
                href: index(),
            },
        ],
    },
});

/** The single resources come wrapped in `data`, as the API sends them. */
const mortgage = computed(() => props.mortgage?.data ?? null);
const property = computed(() => props.property?.data ?? null);
const amortisation = computed(() => props.amortisation?.data ?? null);

const editing = ref(false);

/**
 * What the comparison and the months were worked out from. When any of it changes (a write reloads the page) the panels
 * that hold such an answer start over, so it is never shown beside the new figures.
 */
const figures = computed(() =>
    fingerprint([props.mortgage, props.scenarios, props.projection]),
);
</script>

<template>
    <Head :title="t('Mortgage')" />

    <div class="space-y-6 p-4">
        <header class="space-y-2">
            <div class="flex flex-wrap items-center justify-between gap-3">
                <div class="flex min-w-0 flex-wrap items-center gap-2">
                    <h1 class="text-xl font-semibold tracking-tight">
                        {{ t('Mortgage') }}
                    </h1>
                    <Badge
                        v-if="mortgage"
                        variant="outline"
                        class="break-words"
                        data-testid="mortgage-name"
                    >
                        {{ mortgage.name }}
                    </Badge>
                    <Button
                        v-if="mortgage"
                        type="button"
                        size="icon-sm"
                        variant="ghost"
                        :aria-label="t('Edit the mortgage')"
                        data-testid="edit-mortgage"
                        @click="editing = true"
                    >
                        <Pencil />
                    </Button>
                </div>
            </div>
            <p class="max-w-prose text-sm text-muted-foreground">
                {{
                    t(
                        'The loan parts of your home, what they cost month by month until they are paid off, and what-if scenarios next to them. A change here changes the forecast from its month on; a month you have closed is never changed.',
                    )
                }}
            </p>
        </header>

        <MortgageSetup v-if="!mortgage" :has-property="property !== null" />

        <template v-if="!mortgage">
            <ValuationsPanel
                :property="property"
                :valuations="valuations"
                :currency="baseCurrency"
                :today="today"
            />
        </template>

        <template v-else>
            <PartsPanel
                :parts="mortgage.parts"
                :remaining="remaining"
                :currency="baseCurrency"
                :today="today"
                :current-month="currentMonth"
            />

            <ProjectionPanel
                v-if="projection"
                :key="figures"
                :projection="projection"
            />

            <AmortisationPanel
                :status="amortisation"
                :rules="rules"
                :today="today"
            />

            <ValuationsPanel
                :property="property"
                :valuations="valuations"
                :currency="baseCurrency"
                :today="today"
            />

            <ScenariosPanel
                :figures="figures"
                :scenarios="scenarios"
                :parts="mortgage.parts"
                :currency="baseCurrency"
                :current-month="currentMonth"
            />

            <LoanLinePanel
                v-if="loanLine"
                :loan-line="loanLine"
                :cost-items="costItems"
                :mortgage-id="mortgage.id"
            />

            <RulesPanel :rules="rules" :today="today" />

            <MortgageDialog v-model:open="editing" :mortgage="mortgage" />
        </template>
    </div>
</template>
