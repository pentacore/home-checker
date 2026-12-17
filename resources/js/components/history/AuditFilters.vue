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
import { useAuditLabels } from '@/composables/useAuditLabels';
import { useTranslate } from '@/composables/useTranslate';
import { index } from '@/routes/history-pages';
import type { PageProps } from '@/typefinder/pages';

/**
 * The filters of the history: kind of record, channel and a range of days, the API's own query. A change of one
 * visits the page again with the query, so the filters are in the address and the first page is shown.
 */
const props = defineProps<{
    filters: PageProps['history/Index']['filters'];
    types: string[];
    channels: string[];
}>();

const { t } = useTranslate();
const { typeLabel, channelLabel } = useAuditLabels();

/** Select items cannot hold an empty value, so "any" has a value of its own. */
const ANY = 'any';

const type = ref(props.filters.auditable_type ?? ANY);
const channel = ref(props.filters.channel ?? ANY);
const from = ref(props.filters.from ?? '');
const to = ref(props.filters.to ?? '');

watch(
    () => props.filters,
    (filters) => {
        type.value = filters.auditable_type ?? ANY;
        channel.value = filters.channel ?? ANY;
        from.value = filters.from ?? '';
        to.value = filters.to ?? '';
    },
);

const hasFilters = computed(
    () =>
        props.filters.auditable_type !== null ||
        props.filters.auditable_id !== null ||
        props.filters.channel !== null ||
        props.filters.from !== null ||
        props.filters.to !== null,
);

/** A date field reports each complete date (or its clearing) as it is entered, so the filter applies at once. */
const setDay = (day: 'from' | 'to', value: string | number): void => {
    (day === 'from' ? from : to).value = String(value);
    apply();
};

const visit = (query: Record<string, string | number>): void => {
    router.get(
        index({ query }),
        {},
        { preserveState: true, preserveScroll: true, replace: true },
    );
};

const apply = (): void => {
    const query: Record<string, string | number> = {};

    if (type.value !== ANY) {
        query.auditable_type = type.value;

        // A record id only means something with its kind, and stays while the kind does.
        if (
            props.filters.auditable_id !== null &&
            type.value === props.filters.auditable_type
        ) {
            query.auditable_id = props.filters.auditable_id;
        }
    }

    if (channel.value !== ANY) {
        query.channel = channel.value;
    }

    if (from.value !== '') {
        query.from = from.value;
    }

    if (to.value !== '') {
        query.to = to.value;
    }

    visit(query);
};
</script>

<template>
    <form
        class="grid gap-3 sm:grid-cols-2 lg:grid-cols-4"
        data-testid="audit-filters"
        @submit.prevent="apply"
    >
        <div class="grid min-w-0 gap-2">
            <Label for="filter-type">{{ t('Record') }}</Label>
            <Select v-model="type" @update:model-value="apply">
                <SelectTrigger id="filter-type" class="w-full">
                    <SelectValue />
                </SelectTrigger>
                <SelectContent>
                    <SelectItem :value="ANY">{{ t('Any record') }}</SelectItem>
                    <SelectItem v-for="kind in types" :key="kind" :value="kind">
                        {{ typeLabel(kind) }}
                    </SelectItem>
                </SelectContent>
            </Select>
        </div>

        <div class="grid min-w-0 gap-2">
            <Label for="filter-channel">{{ t('Channel') }}</Label>
            <Select v-model="channel" @update:model-value="apply">
                <SelectTrigger id="filter-channel" class="w-full">
                    <SelectValue />
                </SelectTrigger>
                <SelectContent>
                    <SelectItem :value="ANY">{{ t('Any channel') }}</SelectItem>
                    <SelectItem
                        v-for="kind in channels"
                        :key="kind"
                        :value="kind"
                    >
                        {{ channelLabel(kind) }}
                    </SelectItem>
                </SelectContent>
            </Select>
        </div>

        <div class="grid min-w-0 gap-2">
            <Label for="filter-from">{{ t('From day') }}</Label>
            <Input
                id="filter-from"
                :model-value="from"
                type="date"
                :max="to || undefined"
                @update:model-value="setDay('from', $event)"
            />
        </div>

        <div class="grid min-w-0 gap-2">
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
            class="flex flex-wrap items-center gap-3 sm:col-span-2 lg:col-span-4"
        >
            <p
                v-if="filters.auditable_id !== null"
                class="text-sm text-muted-foreground"
                data-testid="filter-record-id"
            >
                {{ t('Record number :id', { id: filters.auditable_id }) }}
            </p>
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
