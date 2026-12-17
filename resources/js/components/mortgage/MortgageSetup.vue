<script setup lang="ts">
import { ref } from 'vue';
import MortgageDialog from '@/components/mortgage/MortgageDialog.vue';
import PropertyDialog from '@/components/mortgage/PropertyDialog.vue';
import { Button } from '@/components/ui/button';
import { useTranslate } from '@/composables/useTranslate';

/**
 * What the page shows before the household has a mortgage: the two things to make, in the order they are useful. The
 * home gives the valuations the amortisation requirement is measured against; the mortgage holds the loan parts.
 */
defineProps<{
    hasProperty: boolean;
}>();

const { t } = useTranslate();

const propertyOpen = ref(false);
const mortgageOpen = ref(false);
</script>

<template>
    <section
        class="space-y-4 rounded-xl border p-4"
        data-testid="mortgage-setup"
    >
        <h2 class="text-base font-medium">{{ t('Set up the mortgage') }}</h2>
        <p class="max-w-prose text-sm text-muted-foreground">
            {{
                t(
                    'There is no mortgage yet. Create it, then add a loan part for each loan with its balance, rate and amortisation. Add your home and what it is worth to see the amortisation requirement.',
                )
            }}
        </p>
        <ol class="space-y-3 text-sm">
            <li class="flex flex-wrap items-center gap-3">
                <span class="font-medium">{{ t('1. Your home') }}</span>
                <Button
                    v-if="!hasProperty"
                    type="button"
                    size="sm"
                    variant="outline"
                    data-testid="setup-property"
                    @click="propertyOpen = true"
                >
                    {{ t('Add your home') }}
                </Button>
                <span v-else class="text-muted-foreground">{{
                    t('Added')
                }}</span>
            </li>
            <li class="flex flex-wrap items-center gap-3">
                <span class="font-medium">{{ t('2. Your mortgage') }}</span>
                <Button
                    type="button"
                    size="sm"
                    data-testid="setup-mortgage"
                    @click="mortgageOpen = true"
                >
                    {{ t('Create the mortgage') }}
                </Button>
            </li>
        </ol>

        <PropertyDialog v-model:open="propertyOpen" :name="null" />
        <MortgageDialog v-model:open="mortgageOpen" :mortgage="null" />
    </section>
</template>
