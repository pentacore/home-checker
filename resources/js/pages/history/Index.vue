<script setup lang="ts">
import { Head, router } from '@inertiajs/vue3';
import { ChevronLeft, ChevronRight } from '@lucide/vue';
import AuditEntry from '@/components/history/AuditEntry.vue';
import AuditFilters from '@/components/history/AuditFilters.vue';
import { Button } from '@/components/ui/button';
import { useTranslate } from '@/composables/useTranslate';
import { index } from '@/routes/history-pages';
import type { PageProps } from '@/typefinder/pages';

const { t } = useTranslate();

const props = defineProps<PageProps['history/Index']>();

defineOptions({
    layout: {
        breadcrumbs: [
            {
                title: 'History',
                href: index(),
            },
        ],
    },
});

/** The filters in force as the query, without the empty ones. */
const queryOf = (): Record<string, string | number> =>
    Object.fromEntries(
        Object.entries(props.filters).filter(
            (entry): entry is [string, string | number] => entry[1] !== null,
        ),
    );

const goTo = (cursor: string): void => {
    router.get(
        index({ query: { ...queryOf(), cursor } }),
        {},
        { preserveState: true },
    );
};
</script>

<template>
    <Head :title="t('History')" />

    <div class="space-y-6 p-4">
        <header class="space-y-2">
            <h1 class="text-xl font-semibold tracking-tight">
                {{ t('History') }}
            </h1>
            <p class="max-w-prose text-sm text-muted-foreground">
                {{
                    t(
                        'Every change to the household is recorded here, newest first: who made it, through which channel, and the columns before and after. An entry is never edited or removed.',
                    )
                }}
            </p>
        </header>

        <AuditFilters :filters="filters" :types="types" :channels="channels" />

        <p
            v-if="audits.data.length === 0"
            class="text-sm text-muted-foreground"
            data-testid="no-entries"
        >
            {{ t('No changes match.') }}
        </p>

        <ol v-else class="space-y-2" data-testid="audit-list">
            <li v-for="audit in audits.data" :key="audit.id">
                <AuditEntry
                    :audit="audit"
                    :subjects="subjects"
                    :members="members"
                    :tokens="tokens"
                    :base-currency="baseCurrency"
                />
            </li>
        </ol>

        <nav
            v-if="audits.meta.prev_cursor || audits.meta.next_cursor"
            class="flex items-center justify-between gap-3"
            :aria-label="t('Pages')"
        >
            <Button
                variant="outline"
                size="sm"
                :disabled="!audits.meta.prev_cursor"
                data-testid="previous-page"
                @click="
                    audits.meta.prev_cursor && goTo(audits.meta.prev_cursor)
                "
            >
                <ChevronLeft />
                {{ t('Newer') }}
            </Button>
            <Button
                variant="outline"
                size="sm"
                :disabled="!audits.meta.next_cursor"
                data-testid="next-page"
                @click="
                    audits.meta.next_cursor && goTo(audits.meta.next_cursor)
                "
            >
                {{ t('Older') }}
                <ChevronRight />
            </Button>
        </nav>
    </div>
</template>
