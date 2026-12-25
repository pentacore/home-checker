<script setup lang="ts">
import { Head, setLayoutProps } from '@inertiajs/vue3';
import { computed } from 'vue';
import { formatMonthName } from '@/composables/useFormat';
import { useTranslate } from '@/composables/useTranslate';
import { figure, paymentFacts } from '@/lib/personal';
import { shared as sharedPages, sharedPayments } from '@/routes/personal-pages';
import type { PageProps } from '@/typefinder/pages';

/**
 * The payments someone shows. It must say nothing that hints at others: not that they are picked, nor how many, and an empty
 * list reads the same as for a person without payments.
 */
const props = defineProps<PageProps['personal/SharedPayments']>();

const { t } = useTranslate();

setLayoutProps({
    breadcrumbs: [
        { title: 'Shared with me', href: sharedPages() },
        {
            title: props.owner.name,
            href: sharedPayments({ owner: props.owner.id }),
        },
    ],
});

const sum = computed(() => figure(props.shared.data.sum));
</script>

<template>
    <Head :title="owner.name" />

    <div class="max-w-4xl space-y-6 p-4">
        <h1 class="text-xl font-semibold tracking-tight break-words">
            {{ owner.name }}
        </h1>
        <p
            v-if="shared.data.payments.length === 0"
            class="text-sm text-muted-foreground"
            data-testid="no-payments"
        >
            {{ t('There are no payments yet.') }}
        </p>
        <section v-else class="space-y-2">
            <h2 class="text-base font-medium">{{ t('Payments') }}</h2>
            <ul class="divide-y rounded-lg border">
                <li
                    v-for="(payment, index) in shared.data.payments"
                    :key="index"
                    class="space-y-1 p-3"
                    :data-payment="payment.name"
                >
                    <h3 class="font-medium break-words">{{ payment.name }}</h3>
                    <p
                        v-if="payment.comment"
                        class="text-sm break-words whitespace-pre-line text-muted-foreground"
                    >
                        {{ payment.comment }}
                    </p>
                    <p class="text-sm break-words">
                        {{ paymentFacts(t, payment).join(' · ') }}
                    </p>
                </li>
            </ul>
            <div
                class="flex flex-wrap justify-between gap-x-4 px-3 pt-2 font-medium"
                data-testid="sum"
            >
                <p>
                    {{
                        t('Due in :month', {
                            month: formatMonthName(currentMonth),
                        })
                    }}
                </p>
                <p class="whitespace-nowrap tabular-nums">{{ sum.text }}</p>
            </div>
            <p
                v-if="shared.data.sum === null"
                class="px-3 text-sm text-amber-700 dark:text-amber-300"
            >
                {{ t('An exchange rate is missing right now.') }}
            </p>
        </section>
    </div>
</template>
