<script setup lang="ts">
import { router, useHttp } from '@inertiajs/vue3';
import { Hand } from '@lucide/vue';
import { computed, ref } from 'vue';
import ApiActionAlert from '@/components/ApiActionAlert.vue';
import OverrideDialog from '@/components/months/OverrideDialog.vue';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Label } from '@/components/ui/label';
import { useApiAction } from '@/composables/useApiAction';
import { formatDate, formatMoney } from '@/composables/useFormat';
import { useTranslate } from '@/composables/useTranslate';
import { memberName } from '@/lib/months';
import { update } from '@/routes/month-transfers';
import type {
    MemberTransferResource,
    MonthResource,
} from '@/typefinder/resources';

/**
 * What one person transfers to the payer in a month, large: a transfer set by hand with its reason, and whether it was
 * received.
 */
const props = defineProps<{
    month: MonthResource;
    transfer: MemberTransferResource;
    members: { id: number; name: string }[];
}>();

const { t } = useTranslate();
const { message, run } = useApiAction();

const heading = computed(() =>
    t(':name transfers to :payer', {
        name: memberName(props.members, props.transfer.member_id),
        payer: memberName(props.members, props.month.payer_id),
    }),
);
const headingId = computed(() => `transfer-${props.transfer.member_id}`);
const receivedId = computed(
    () => `transfer-received-${props.transfer.member_id}`,
);
const received = computed(() => props.transfer.received_at !== null);
const overrideOpen = ref(false);

const receivedForm = useHttp({ received: false });

function toggleReceived(value: boolean | 'indeterminate'): void {
    receivedForm.received = value === true;

    void run(
        () =>
            receivedForm.submit(
                update({
                    month: props.month.month,
                    member: props.transfer.member_id,
                }),
            ),
        { onSuccess: () => router.reload() },
    );
}
</script>

<template>
    <div
        class="space-y-4"
        role="group"
        :aria-labelledby="headingId"
        data-testid="transfer-row"
        :data-member="transfer.member_id"
    >
        <div class="space-y-1">
            <h2
                :id="headingId"
                class="text-sm font-medium break-words text-muted-foreground"
            >
                {{ heading }}
            </h2>
            <p
                class="font-semibold tracking-tight break-words"
                :class="
                    month.transfers.length === 1
                        ? 'text-3xl sm:text-4xl'
                        : 'text-2xl'
                "
                data-testid="transfer-amount"
            >
                {{ formatMoney(transfer.effective) }}
            </p>
            <p
                v-if="transfer.kind === 'fixed'"
                class="text-sm text-muted-foreground"
            >
                {{ t('Fixed amount') }}
            </p>
            <p
                v-else-if="transfer.reduction.minor > 0"
                class="text-sm text-muted-foreground"
                data-testid="transfer-reduction"
            >
                {{
                    t('Parts of :parts, less :reduction from fixed amounts', {
                        parts: formatMoney(transfer.parts),
                        reduction: formatMoney(transfer.reduction),
                    })
                }}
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

        <div
            v-if="month.status !== 'planned'"
            class="flex flex-col gap-3 sm:flex-row sm:flex-wrap sm:items-center"
        >
            <div class="flex items-center gap-2">
                <Checkbox
                    :id="receivedId"
                    :model-value="received"
                    :disabled="receivedForm.processing"
                    data-testid="transfer-received"
                    @update:model-value="toggleReceived"
                />
                <Label :for="receivedId" class="sm:whitespace-nowrap">
                    {{
                        transfer.received_at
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
                class="sm:ml-auto"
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
            :month-key="month.month"
            :transfer="transfer"
            :heading="heading"
        />
    </div>
</template>
