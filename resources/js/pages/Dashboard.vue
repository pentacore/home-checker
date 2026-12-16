<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { House } from '@lucide/vue';
import { Button } from '@/components/ui/button';
import { useTranslate } from '@/composables/useTranslate';
import { dashboard } from '@/routes';
import { edit as editHousehold } from '@/routes/household-settings';

const { t } = useTranslate();

defineOptions({
    layout: {
        breadcrumbs: [
            {
                title: 'Home',
                href: dashboard(),
            },
        ],
    },
});
</script>

<template>
    <Head :title="t('Home')" />

    <div class="flex flex-1 items-center justify-center p-4">
        <div
            class="flex w-full max-w-md flex-col items-center gap-4 rounded-xl border border-dashed p-8 text-center"
        >
            <House class="size-10 text-muted-foreground" aria-hidden="true" />
            <h1 class="text-xl font-semibold tracking-tight">
                {{ t('Nothing to show yet') }}
            </h1>
            <p class="text-sm text-muted-foreground">
                {{
                    t(
                        'Your household overview will appear here once there are bills to follow. Start by checking the household settings.',
                    )
                }}
            </p>
            <Button as-child>
                <Link :href="editHousehold()">
                    {{ t('Open household settings') }}
                </Link>
            </Button>
        </div>
    </div>
</template>
