<script setup lang="ts">
import { Head, router } from '@inertiajs/vue3';
import { ChevronLeft, ChevronRight, ShieldAlert } from '@lucide/vue';
import { computed, ref } from 'vue';
import DeleteDialog from '@/components/costs/DeleteDialog.vue';
import DropZone from '@/components/invoices/DropZone.vue';
import ImportList from '@/components/invoices/ImportList.vue';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { usePollWhile } from '@/composables/usePollWhile';
import { useTranslate } from '@/composables/useTranslate';
import { anyPending, statusLabel } from '@/lib/invoices';
import { destroy } from '@/routes/invoice-imports';
import { index } from '@/routes/invoice-pages';
import type { PageProps } from '@/typefinder/pages';
import type { InvoiceImportResource } from '@/typefinder/resources';
import type { RouteDefinition } from '@/wayfinder';

const { t } = useTranslate();

const props = defineProps<PageProps['invoices/Index']>();

defineOptions({
    layout: {
        breadcrumbs: [
            {
                title: 'Invoices',
                href: index(),
            },
        ],
    },
});

const imports = computed(() => props.imports.data);

/** The statuses to filter by; without one the list holds all but the discarded. */
const statuses = [
    'extracted',
    'queued',
    'failed',
    'confirmed',
    'discarded',
] as const;

const filterBy = (status: string | null): void => {
    router.get(
        index({ query: status === null ? {} : { status } }),
        {},
        { preserveState: true, preserveScroll: true, replace: true },
    );
};

const goTo = (cursor: string): void => {
    router.get(
        index({
            query: {
                ...(props.filters.status === null
                    ? {}
                    : { status: props.filters.status }),
                cursor,
            },
        }),
        {},
        { preserveState: true },
    );
};

// While the AI is still reading an invoice, ask again every few seconds; stop when none is.
usePollWhile(
    () => anyPending(imports.value),
    () =>
        new Promise<void>((resolve) => {
            router.reload({
                only: ['imports', 'bookings'],
                onFinish: () => resolve(),
            });
        }),
);

const discardOpen = ref(false);
const discardTarget = ref<RouteDefinition<'delete'> | null>(null);
const discardTitle = ref('');

function askToDiscard(invoice: InvoiceImportResource): void {
    discardTitle.value = t('Discard :name?', { name: invoice.original_name });
    discardTarget.value = destroy({ import: invoice.id });
    discardOpen.value = true;
}
</script>

<template>
    <Head :title="t('Invoices')" />

    <div class="space-y-6 p-4">
        <header class="space-y-3">
            <h1 class="text-xl font-semibold tracking-tight">
                {{ t('Invoices') }}
            </h1>
            <p class="max-w-prose text-sm text-muted-foreground">
                {{
                    t(
                        'Upload invoice PDFs and an AI reads them. Nothing is saved to the months until you have reviewed an invoice and confirmed it.',
                    )
                }}
            </p>
            <Alert data-testid="provider-notice">
                <ShieldAlert />
                <AlertDescription>
                    {{
                        t(
                            'The invoice file is sent to the AI provider this installation is configured with. An invoice can hold names, addresses and customer numbers.',
                        )
                    }}
                </AlertDescription>
            </Alert>
        </header>

        <section class="space-y-3">
            <h2 class="text-base font-medium">{{ t('Upload') }}</h2>
            <DropZone :limits="limits" />
        </section>

        <section class="space-y-3">
            <h2 class="text-base font-medium">{{ t('Uploaded invoices') }}</h2>

            <div
                role="group"
                class="flex flex-wrap gap-2"
                :aria-label="t('Show')"
                data-testid="status-filter"
            >
                <Button
                    size="sm"
                    :variant="filters.status === null ? 'default' : 'outline'"
                    :aria-pressed="filters.status === null"
                    @click="filterBy(null)"
                >
                    {{ t('All') }}
                </Button>
                <Button
                    v-for="status in statuses"
                    :key="status"
                    size="sm"
                    :variant="filters.status === status ? 'default' : 'outline'"
                    :aria-pressed="filters.status === status"
                    :data-status-filter="status"
                    @click="filterBy(status)"
                >
                    {{ statusLabel(status, t) }}
                </Button>
            </div>

            <p
                v-if="imports.length === 0"
                class="text-sm text-muted-foreground"
                data-testid="no-imports"
            >
                {{ t('No invoices here yet.') }}
            </p>
            <ImportList
                v-else
                :imports="imports"
                :bookings="bookings"
                @discard="askToDiscard"
            />

            <nav
                v-if="
                    props.imports.meta.prev_cursor ||
                    props.imports.meta.next_cursor
                "
                class="flex items-center justify-between gap-3"
                :aria-label="t('Pages')"
            >
                <Button
                    variant="outline"
                    size="sm"
                    :disabled="!props.imports.meta.prev_cursor"
                    @click="
                        props.imports.meta.prev_cursor &&
                        goTo(props.imports.meta.prev_cursor)
                    "
                >
                    <ChevronLeft />
                    {{ t('Newer') }}
                </Button>
                <Button
                    variant="outline"
                    size="sm"
                    :disabled="!props.imports.meta.next_cursor"
                    @click="
                        props.imports.meta.next_cursor &&
                        goTo(props.imports.meta.next_cursor)
                    "
                >
                    {{ t('Older') }}
                    <ChevronRight />
                </Button>
            </nav>
        </section>

        <DeleteDialog
            v-model:open="discardOpen"
            :title="discardTitle"
            :description="
                t(
                    'The PDF is deleted and the invoice is no longer listed. The change is recorded in the history.',
                )
            "
            :confirm-label="t('Discard')"
            :target="discardTarget"
        />
    </div>
</template>
