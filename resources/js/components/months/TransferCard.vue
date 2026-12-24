<script setup lang="ts">
import TransferRow from '@/components/months/TransferRow.vue';
import type { MonthResource } from '@/typefinder/resources';

/**
 * What everyone transfers to the payer in a month, a row per person. A month the payer carries alone has no card.
 */
defineProps<{
    month: MonthResource;
    members: { id: number; name: string }[];
}>();
</script>

<template>
    <section
        v-if="month.transfers.length > 0"
        class="self-start rounded-xl border p-4 sm:p-6"
        data-testid="transfer-card"
    >
        <TransferRow
            v-for="transfer in month.transfers"
            :key="transfer.member_id"
            class="not-first:mt-4 not-first:border-t not-first:pt-4 sm:not-first:mt-6 sm:not-first:pt-6"
            :month="month"
            :transfer="transfer"
            :members="members"
        />
    </section>
</template>
