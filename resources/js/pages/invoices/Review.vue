<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import { ArrowLeft, ExternalLink, LoaderCircle } from '@lucide/vue';
import { computed, ref } from 'vue';
import DeleteDialog from '@/components/costs/DeleteDialog.vue';
import ConfirmForm from '@/components/invoices/ConfirmForm.vue';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    formatDate,
    formatDateTime,
    formatMoney,
} from '@/composables/useFormat';
import { usePollWhile } from '@/composables/usePollWhile';
import { useTranslate } from '@/composables/useTranslate';
import {
    canDiscard,
    documentTypeLabel,
    flagMessage,
    isPending,
    statusLabel,
    statusVariant,
} from '@/lib/invoices';
import { destroy, file } from '@/routes/invoice-imports';
import { index, review as reviewPage } from '@/routes/invoice-pages';
import { show as monthPage } from '@/routes/month-pages';
import type { PageProps } from '@/typefinder/pages';

const { t } = useTranslate();

const props = defineProps<PageProps['invoices/Review']>();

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

const invoice = computed(() => props.import.data);

/** The PDF, through the API's own file route; the session of the page is what lets the frame read it. */
const fileUrl = computed(() => file({ import: invoice.value.id }).url);

const hasPdf = computed(() => invoice.value.status !== 'discarded');

// While the AI is still reading the invoice, ask again every few seconds; stop when it is done.
usePollWhile(
    () => isPending(invoice.value),
    () =>
        new Promise<void>((resolve) => {
            router.reload({
                only: ['import'],
                onFinish: () => resolve(),
            });
        }),
);

const discardOpen = ref(false);

/** The fields the AI read that are worth showing next to the PDF, as label and text, those it found only. */
const details = computed(() => {
    const read = invoice.value.extracted;

    if (read === null) {
        return [];
    }

    const day = (value: string | null): string | null =>
        value === null ? null : formatDate(value);
    const period =
        read.period_start && read.period_end
            ? `${formatDate(read.period_start)} – ${formatDate(read.period_end)}`
            : (day(read.period_start) ?? day(read.period_end));

    const rows: [string, string | null][] = [
        [t('Supplier'), read.supplier],
        [t('Document'), documentTypeLabel(read.document_type, t)],
        [t('Invoice number'), read.invoice_number],
        [t('Period'), period],
        [t('Issued'), day(read.issue_date)],
        [t('Due'), day(read.due_date)],
        [t('Total'), read.total ? formatMoney(read.total) : null],
        [t('VAT'), read.vat ? formatMoney(read.vat) : null],
        [t('Electricity'), read.kwh ? `${read.kwh} ${t('kWh')}` : null],
        [
            t('Price per kWh'),
            read.price_per_kwh_ore
                ? `${read.price_per_kwh_ore} ${t('öre')}`
                : null,
        ],
        [t('Grid fee'), read.grid_fee ? formatMoney(read.grid_fee) : null],
        [
            t('Quantity'),
            read.quantity
                ? `${read.quantity}${read.unit ? ` ${read.unit}` : ''}`
                : null,
        ],
    ];

    return rows.filter((row): row is [string, string] => row[1] !== null);
});
</script>

<template>
    <Head :title="invoice.original_name" />

    <div class="space-y-6 p-4">
        <header class="space-y-3">
            <Button as-child variant="ghost" size="sm" class="-ml-2">
                <Link :href="index()">
                    <ArrowLeft />
                    {{ t('Invoices') }}
                </Link>
            </Button>
            <div class="flex flex-wrap items-center gap-2">
                <h1
                    class="min-w-0 text-xl font-semibold tracking-tight break-words"
                >
                    {{ invoice.original_name }}
                </h1>
                <Badge
                    :variant="statusVariant(invoice.status)"
                    data-testid="import-status"
                >
                    {{ statusLabel(invoice.status, t) }}
                </Badge>
            </div>
            <p v-if="invoice.created_at" class="text-xs text-muted-foreground">
                {{
                    t('Uploaded :time', {
                        time: formatDateTime(invoice.created_at),
                    })
                }}
            </p>
        </header>

        <div class="grid gap-6 lg:grid-cols-2">
            <section
                v-if="hasPdf"
                class="min-w-0 space-y-2 lg:sticky lg:top-4 lg:self-start"
                :aria-label="t('The invoice PDF')"
            >
                <iframe
                    :src="fileUrl"
                    :title="t('The invoice PDF')"
                    class="h-[60dvh] min-h-80 w-full rounded-lg border bg-muted/30 lg:h-[calc(100dvh-9rem)]"
                    data-testid="pdf-frame"
                />
                <p class="text-sm">
                    <a
                        :href="fileUrl"
                        target="_blank"
                        rel="noopener"
                        class="inline-flex items-center gap-1 underline"
                        data-testid="open-pdf"
                    >
                        {{ t('Open the PDF') }}
                        <ExternalLink class="size-3.5" aria-hidden="true" />
                    </a>
                    <span class="text-muted-foreground">
                        {{ t('(if it does not show here)') }}
                    </span>
                </p>
            </section>

            <section class="min-w-0 space-y-5">
                <Alert
                    v-if="invoice.status === 'queued'"
                    data-testid="queued-note"
                >
                    <LoaderCircle class="animate-spin" />
                    <AlertDescription>
                        {{
                            t(
                                'The AI is reading this invoice. The page updates by itself.',
                            )
                        }}
                    </AlertDescription>
                </Alert>

                <Alert
                    v-if="invoice.status === 'failed'"
                    variant="destructive"
                    data-testid="failed-note"
                >
                    <AlertDescription class="break-words">
                        {{ invoice.error }}
                    </AlertDescription>
                </Alert>

                <Alert
                    v-if="invoice.status === 'discarded'"
                    data-testid="discarded-note"
                >
                    <AlertDescription>
                        {{
                            t(
                                'This invoice was discarded and its PDF is deleted.',
                            )
                        }}
                    </AlertDescription>
                </Alert>

                <Alert
                    v-if="invoice.status === 'confirmed'"
                    data-testid="confirmed-note"
                >
                    <AlertDescription>
                        <span v-if="invoice.confirmed_at">
                            {{
                                t('Confirmed :time.', {
                                    time: formatDateTime(invoice.confirmed_at),
                                })
                            }}
                        </span>
                        <Link
                            v-if="booking"
                            :href="`${monthPage({ month: booking.month }).url}#line-${booking.line_id}`"
                            class="ml-1 underline"
                            data-testid="booking-link"
                        >
                            {{
                                t('Booked on :month', { month: booking.month })
                            }}
                        </Link>
                    </AlertDescription>
                </Alert>

                <Alert
                    v-if="invoice.duplicate_of !== null"
                    data-testid="same-file-note"
                >
                    <AlertDescription>
                        {{
                            t(
                                'This is exactly the same file as an earlier upload.',
                            )
                        }}
                        <Link
                            :href="reviewPage({ import: invoice.duplicate_of })"
                            class="underline"
                        >
                            {{ t('Open the earlier one') }}
                        </Link>
                    </AlertDescription>
                </Alert>

                <section
                    v-if="invoice.extracted"
                    class="space-y-3"
                    data-testid="extracted"
                >
                    <h2 class="text-base font-medium">
                        {{ t('What the AI read') }}
                    </h2>
                    <ul
                        v-if="invoice.flags.length > 0"
                        class="list-inside list-disc space-y-1 text-sm break-words text-amber-700 dark:text-amber-300"
                        data-testid="extraction-flags"
                    >
                        <li v-for="flag in invoice.flags" :key="flag">
                            {{ flagMessage(flag, t) }}
                        </li>
                    </ul>
                    <dl
                        class="grid grid-cols-[minmax(0,8rem)_minmax(0,1fr)] gap-x-4 gap-y-1 text-sm"
                    >
                        <template v-for="[label, text] in details" :key="label">
                            <dt class="text-muted-foreground">{{ label }}</dt>
                            <dd class="break-words">{{ text }}</dd>
                        </template>
                    </dl>
                </section>

                <section
                    v-if="invoice.status === 'extracted'"
                    class="space-y-3"
                >
                    <h2 class="text-base font-medium">
                        {{ t('Put it on a month') }}
                    </h2>
                    <p class="text-sm text-muted-foreground">
                        {{
                            t(
                                'The AI saves nothing. Check what it read against the PDF, then choose where the amount goes.',
                            )
                        }}
                    </p>
                    <ConfirmForm
                        :invoice="invoice"
                        :groups="groups"
                        :items="items"
                        :current-month="currentMonth"
                        @discard="discardOpen = true"
                    />
                </section>

                <div
                    v-else-if="canDiscard(invoice)"
                    class="flex flex-wrap gap-2"
                >
                    <Button
                        variant="outline"
                        data-testid="discard-import"
                        @click="discardOpen = true"
                    >
                        {{ t('Discard') }}
                    </Button>
                </div>
            </section>
        </div>

        <DeleteDialog
            v-model:open="discardOpen"
            :title="t('Discard :name?', { name: invoice.original_name })"
            :description="
                t(
                    'The PDF is deleted and the invoice is no longer listed. The change is recorded in the history.',
                )
            "
            :confirm-label="t('Discard')"
            :target="destroy({ import: invoice.id })"
        />
    </div>
</template>
