<script setup lang="ts">
import { router, usePage } from '@inertiajs/vue3';
import { Info } from '@lucide/vue';
import { computed, ref } from 'vue';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { formatDateMinute } from '@/composables/useFormat';
import { useTranslate } from '@/composables/useTranslate';
import { seen } from '@/routes/notices';
import type { PageNotice } from '@/types/ui';

/**
 * Tells the signed-in person what a manager did to their account, on every page until they dismiss it.
 */
const { t } = useTranslate();
const page = usePage();

const notices = computed(() => page.props.notices);
const processing = ref(false);

function textOf(notice: PageNotice): string {
    const name = notice.by ?? t('A manager');

    switch (notice.kind) {
        case 'member_added':
            return t(':name added you to the household.', { name });
        case 'account_changed':
            return t(':name changed your email address or your role.', {
                name,
            });
        case 'two_factor_removed':
            return t(':name removed your two-factor login and passkeys.', {
                name,
            });
        case 'deactivated':
            return t(':name deactivated your account.', { name });
        case 'reactivated':
            return t(':name reactivated your account.', { name });
        case 'link_created':
            return t(
                ':name made a link with which a new password for your account can be chosen.',
                { name },
            );
        default:
            return t(':name changed your account.', { name });
    }
}

function dismiss(): void {
    router.post(
        seen(),
        { ids: notices.value.map((notice) => notice.id) },
        {
            only: ['notices'],
            preserveScroll: true,
            preserveState: true,
            onStart: () => {
                processing.value = true;
            },
            onFinish: () => {
                processing.value = false;
            },
        },
    );
}
</script>

<template>
    <div v-if="notices.length > 0" class="px-4 pt-4">
        <Alert role="status" data-testid="notice-banner">
            <Info />
            <AlertDescription
                class="flex flex-col gap-3 text-foreground sm:flex-row sm:items-start sm:justify-between"
            >
                <ul class="min-w-0 space-y-1">
                    <li
                        v-for="notice in notices"
                        :key="notice.id"
                        class="break-words"
                    >
                        {{ textOf(notice) }}
                        <span class="text-muted-foreground">
                            {{ formatDateMinute(notice.created_at) }}
                        </span>
                    </li>
                </ul>
                <Button
                    type="button"
                    variant="outline"
                    size="sm"
                    class="shrink-0"
                    :disabled="processing"
                    data-testid="dismiss-notices"
                    @click="dismiss"
                >
                    {{ t('Got it') }}
                </Button>
            </AlertDescription>
        </Alert>
    </div>
</template>
