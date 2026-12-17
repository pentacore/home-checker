<script setup lang="ts">
import { router, useHttp } from '@inertiajs/vue3';
import { Hand } from '@lucide/vue';
import { computed, ref } from 'vue';
import ApiActionAlert from '@/components/ApiActionAlert.vue';
import OverrideDialog from '@/components/months/OverrideDialog.vue';
import PendingConversionsAlert from '@/components/months/PendingConversionsAlert.vue';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Label } from '@/components/ui/label';
import { useApiAction } from '@/composables/useApiAction';
import { formatDate, formatMoney } from '@/composables/useFormat';
import { useTranslate } from '@/composables/useTranslate';
import { update } from '@/routes/months';
import type { MonthResource } from '@/typefinder/resources';

/**
 * What the partner transfers to the payer in a month, large: a transfer set by hand with its reason, whether it was
 * received, and a warning while figures wait for an exchange rate. Every place that shows the transfer uses this.
 */
const props = defineProps<{
    month: MonthResource;
    members: { id: number; name: string }[];
}>();

const { t } = useTranslate();
const { message, run } = useApiAction();

const nameOf = (id: number): string =>
    props.members.find((member) => member.id === id)?.name ?? '';

const transfer = computed(() => props.month.transfer);
const received = computed(() => transfer.value.received_at !== null);
const overrideOpen = ref(false);

const receivedForm = useHttp({ transfer_received: false });

function toggleReceived(value: boolean | 'indeterminate'): void {
    receivedForm.transfer_received = value === true;

    void run(() => receivedForm.submit(update({ month: props.month.month })), {
        onSuccess: () => router.reload(),
    });
}
</script>

<template>
    <section
        class="space-y-4 rounded-xl border p-4 sm:p-6"
        data-testid="transfer-card"
    >
        <div class="space-y-1">
            <h2 class="text-sm font-medium text-muted-foreground">
                {{
                    t(':partner transfers to :payer', {
                        partner: nameOf(month.partner_id),
                        payer: nameOf(month.payer_id),
                    })
                }}
            </h2>
            <p
                class="text-3xl font-semibold tracking-tight break-words sm:text-4xl"
                data-testid="transfer-amount"
            >
                {{ formatMoney(transfer.effective) }}
            </p>
        </div>

        <Alert v-if="transfer.override" data-testid="override-banner">
            <Hand />
            <AlertTitle>{{ t('Transfer set by hand') }}</AlertTitle>
            <AlertDescription class="break-words">
                <p>{{ transfer.override_reason }}</p>
                <p>
                    {{
                        t('Calculated: :amount', {
                            amount: formatMoney(transfer.calculated),
                        })
                    }}
                </p>
            </AlertDescription>
        </Alert>

        <PendingConversionsAlert :count="month.totals.pending_conversions" />

        <div
            class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between"
        >
            <div
                v-if="month.status !== 'planned'"
                class="flex items-center gap-2"
            >
                <Checkbox
                    id="transfer-received"
                    :model-value="received"
                    :disabled="receivedForm.processing"
                    @update:model-value="toggleReceived"
                />
                <Label for="transfer-received">
                    {{
                        received && transfer.received_at
                            ? t('Received :date', {
                                  date: formatDate(transfer.received_at),
                              })
                            : t('Received')
                    }}
                </Label>
            </div>

            <Button
                v-if="month.status === 'open'"
                variant="outline"
                size="sm"
                data-testid="set-override"
                @click="overrideOpen = true"
            >
                {{ t('Set the transfer by hand') }}
            </Button>
        </div>

        <ApiActionAlert :message="message" />

        <OverrideDialog
            v-if="month.status === 'open'"
            v-model:open="overrideOpen"
            :month="month"
        />
    </section>
</template>
