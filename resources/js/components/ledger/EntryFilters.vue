<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { useTranslate } from '@/composables/useTranslate';
import { partyKey } from '@/lib/ledger';
import { index } from '@/routes/ledger-pages';
import type { PageProps } from '@/typefinder/pages';

/**
 * The filters of the entries: kind, a party and a second party (the entries between the two), and a range of days,
 * the API's own query. A change of one visits the page again with the query, so the filters are in the address and
 * the first page is shown.
 */
const props = defineProps<{
    filters: PageProps['ledger/Index']['filters'];
    parties: PageProps['ledger/Index']['parties'];
}>();

const { t } = useTranslate();

/** Select items cannot hold an empty value, so "any" has a value of its own. */
const ANY = 'any';

const kind = ref(props.filters.kind ?? ANY);
const party = ref(props.filters.party ?? ANY);
const withParty = ref(props.filters.with ?? ANY);
const from = ref(props.filters.from ?? '');
const to = ref(props.filters.to ?? '');

watch(
    () => props.filters,
    (filters) => {
        kind.value = filters.kind ?? ANY;
        party.value = filters.party ?? ANY;
        withParty.value = filters.with ?? ANY;
        from.value = filters.from ?? '';
        to.value = filters.to ?? '';
    },
);

const hasFilters = computed(() =>
    Object.values(props.filters).some((value) => value !== null),
);

const otherParties = computed(() =>
    props.parties.filter((candidate) => partyKey(candidate) !== party.value),
);

const visit = (query: Record<string, string>): void => {
    router.get(
        index({ query }),
        {},
        { preserveState: true, preserveScroll: true, replace: true },
    );
};

const apply = (): void => {
    // The second party only means something next to the first, and is not the first.
    if (party.value === ANY || withParty.value === party.value) {
        withParty.value = ANY;
    }

    const query: Record<string, string> = {};

    if (kind.value !== ANY) {
        query.kind = kind.value;
    }

    if (party.value !== ANY) {
        query.party = party.value;
    }

    if (withParty.value !== ANY) {
        query.with = withParty.value;
    }

    if (from.value !== '') {
        query.from = from.value;
    }

    if (to.value !== '') {
        query.to = to.value;
    }

    visit(query);
};

/** A date field reports each complete date (or its clearing) as it is entered, so the filter applies at once. */
const setDay = (day: 'from' | 'to', value: string | number): void => {
    (day === 'from' ? from : to).value = String(value);
    apply();
};
</script>

<template>
    <form
        class="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-5"
        data-testid="entry-filters"
        @submit.prevent="apply"
    >
        <div class="grid min-w-0 grid-cols-1 gap-2">
            <Label for="filter-kind">{{ t('Kind') }}</Label>
            <Select v-model="kind" @update:model-value="apply">
                <SelectTrigger
                    id="filter-kind"
                    class="w-full *:data-[slot=select-value]:min-w-0 *:data-[slot=select-value]:overflow-hidden"
                >
                    <SelectValue />
                </SelectTrigger>
                <SelectContent>
                    <SelectItem :value="ANY">{{ t('Any kind') }}</SelectItem>
                    <SelectItem value="expense">{{ t('Expense') }}</SelectItem>
                    <SelectItem value="debt">{{ t('IOU') }}</SelectItem>
                    <SelectItem value="payment">{{ t('Payment') }}</SelectItem>
                </SelectContent>
            </Select>
        </div>

        <div class="grid min-w-0 grid-cols-1 gap-2">
            <Label for="filter-party">{{ t('Person') }}</Label>
            <Select v-model="party" @update:model-value="apply">
                <SelectTrigger
                    id="filter-party"
                    class="w-full *:data-[slot=select-value]:min-w-0 *:data-[slot=select-value]:overflow-hidden"
                >
                    <SelectValue />
                </SelectTrigger>
                <SelectContent>
                    <SelectItem :value="ANY">{{ t('Anyone') }}</SelectItem>
                    <SelectItem
                        v-for="candidate in parties"
                        :key="partyKey(candidate)"
                        :value="partyKey(candidate)"
                    >
                        {{ candidate.name }}
                    </SelectItem>
                </SelectContent>
            </Select>
        </div>

        <div class="grid min-w-0 grid-cols-1 gap-2">
            <Label for="filter-with">{{ t('Together with') }}</Label>
            <Select
                v-model="withParty"
                :disabled="party === ANY"
                @update:model-value="apply"
            >
                <SelectTrigger
                    id="filter-with"
                    class="w-full *:data-[slot=select-value]:min-w-0 *:data-[slot=select-value]:overflow-hidden"
                >
                    <SelectValue />
                </SelectTrigger>
                <SelectContent>
                    <SelectItem :value="ANY">{{ t('Anyone') }}</SelectItem>
                    <SelectItem
                        v-for="candidate in otherParties"
                        :key="partyKey(candidate)"
                        :value="partyKey(candidate)"
                    >
                        {{ candidate.name }}
                    </SelectItem>
                </SelectContent>
            </Select>
        </div>

        <div class="grid min-w-0 grid-cols-1 gap-2">
            <Label for="filter-from">{{ t('From day') }}</Label>
            <Input
                id="filter-from"
                :model-value="from"
                type="date"
                :max="to || undefined"
                @update:model-value="setDay('from', $event)"
            />
        </div>

        <div class="grid min-w-0 grid-cols-1 gap-2">
            <Label for="filter-to">{{ t('To day') }}</Label>
            <Input
                id="filter-to"
                :model-value="to"
                type="date"
                :min="from || undefined"
                @update:model-value="setDay('to', $event)"
            />
        </div>

        <div
            v-if="hasFilters"
            class="flex flex-wrap items-center gap-3 sm:col-span-2 lg:col-span-5"
        >
            <Button
                type="button"
                variant="outline"
                size="sm"
                data-testid="clear-filters"
                @click="visit({})"
            >
                {{ t('Clear filters') }}
            </Button>
        </div>
    </form>
</template>
