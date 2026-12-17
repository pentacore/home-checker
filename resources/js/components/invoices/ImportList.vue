<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { LoaderCircle } from '@lucide/vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { formatDateTime, formatMoney } from '@/composables/useFormat';
import { useTranslate } from '@/composables/useTranslate';
import {
    canDiscard,
    isPending,
    statusLabel,
    statusVariant,
} from '@/lib/invoices';
import { review } from '@/routes/invoice-pages';
import { show as monthPage } from '@/routes/month-pages';
import type { PageProps } from '@/typefinder/pages';
import type { InvoiceImportResource } from '@/typefinder/resources';

/**
 * The uploaded invoices, newest first, one card each so that nothing is wider than a phone: a name that wraps, its
 * status, what the AI read, and what can be done next. The list is not a table, so there is nothing to scroll.
 */
defineProps<{
    imports: InvoiceImportResource[];
    bookings: PageProps['invoices/Index']['bookings'];
}>();

const emit = defineEmits<{
    discard: [invoice: InvoiceImportResource];
}>();

const { t } = useTranslate();
</script>

<template>
    <ul class="space-y-3" data-testid="imports">
        <li
            v-for="invoice in imports"
            :key="invoice.id"
            class="flex flex-col gap-3 rounded-lg border p-3 sm:flex-row sm:items-start sm:justify-between"
            :data-import="invoice.original_name"
            :data-status="invoice.status"
        >
            <div class="min-w-0 space-y-1">
                <div class="flex flex-wrap items-center gap-2">
                    <Link
                        :href="review({ import: invoice.id })"
                        class="font-medium break-words hover:underline"
                    >
                        {{ invoice.original_name }}
                    </Link>
                    <Badge
                        :variant="statusVariant(invoice.status)"
                        data-testid="import-status"
                    >
                        <LoaderCircle
                            v-if="isPending(invoice)"
                            class="animate-spin"
                            aria-hidden="true"
                        />
                        {{ statusLabel(invoice.status, t) }}
                    </Badge>
                    <Badge
                        v-if="invoice.duplicate_of !== null"
                        variant="outline"
                    >
                        {{ t('Same file as an earlier upload') }}
                    </Badge>
                </div>

                <p
                    v-if="invoice.extracted"
                    class="text-sm break-words text-muted-foreground"
                    data-testid="import-summary"
                >
                    {{
                        [
                            invoice.extracted.supplier,
                            invoice.extracted.invoice_number,
                            invoice.extracted.total
                                ? formatMoney(invoice.extracted.total)
                                : null,
                        ]
                            .filter((part) => part)
                            .join(' · ')
                    }}
                </p>

                <p
                    v-if="invoice.status === 'failed' && invoice.error"
                    class="text-sm break-words text-destructive"
                    data-testid="import-error"
                >
                    {{ invoice.error }}
                </p>

                <p
                    v-if="invoice.created_at"
                    class="text-xs text-muted-foreground"
                >
                    {{ formatDateTime(invoice.created_at) }}
                </p>

                <template
                    v-for="booking in bookings.filter(
                        (candidate) => candidate.import_id === invoice.id,
                    )"
                    :key="booking.line_id"
                >
                    <Link
                        :href="`${monthPage({ month: booking.month }).url}#line-${booking.line_id}`"
                        class="text-sm underline"
                        data-testid="booking-link"
                    >
                        {{ t('Booked on :month', { month: booking.month }) }}
                    </Link>
                </template>
            </div>

            <div class="flex shrink-0 flex-wrap gap-2">
                <Button as-child size="sm" variant="outline">
                    <Link :href="review({ import: invoice.id })">
                        {{
                            invoice.status === 'extracted'
                                ? t('Review')
                                : t('View')
                        }}
                    </Link>
                </Button>
                <Button
                    v-if="canDiscard(invoice)"
                    size="sm"
                    variant="ghost"
                    data-testid="discard-import"
                    @click="emit('discard', invoice)"
                >
                    {{ t('Discard') }}
                </Button>
            </div>
        </li>
    </ul>
</template>
