<script setup lang="ts">
import { router, usePage } from '@inertiajs/vue3';
import { Check, Copy } from '@lucide/vue';
import { computed, ref, watch } from 'vue';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { useTranslate } from '@/composables/useTranslate';

type MemberLink = { name: string; url: string; days: number };

const { t } = useTranslate();

/**
 * Shows a one-time link when a response brings one. It is in the flash data of that one response, which Inertia keeps out
 * of the props and the history, and here in memory until the dialog is closed. A tap beside the dialog does not close it,
 * since the link cannot be shown again.
 */
const page = usePage();
const link = ref<MemberLink | null>(null);
const copied = ref<'yes' | 'no' | null>(null);
const shown = ref<HTMLElement | null>(null);

watch(
    () => page.flash.memberLink as MemberLink | undefined,
    (value) => {
        if (value) {
            link.value = value;
            copied.value = null;
        }
    },
    { immediate: true },
);

const open = computed({
    get: () => link.value !== null,
    set: (isOpen) => {
        if (!isOpen) {
            link.value = null;
            router.flash(() => ({}));
        }
    },
});

async function copy(): Promise<void> {
    if (link.value === null) {
        return;
    }

    try {
        await navigator.clipboard.writeText(link.value.url);
        copied.value = 'yes';
    } catch {
        // No clipboard, as on an address without https: mark the link, so that the person can copy it.
        if (shown.value !== null) {
            window.getSelection()?.selectAllChildren(shown.value);
        }

        copied.value = 'no';
    }
}
</script>

<template>
    <Dialog v-model:open="open">
        <DialogContent
            v-if="link"
            class="max-h-[calc(100dvh-2rem)] overflow-y-auto"
            @interact-outside.prevent
        >
            <DialogHeader>
                <DialogTitle class="px-4 break-words sm:px-0">
                    {{ t('Password link for :name', { name: link.name }) }}
                </DialogTitle>
                <DialogDescription>
                    {{
                        t(
                            'Give :name the link, with which they choose their own password. It is valid for :days days, works once and is only shown now.',
                            { name: link.name, days: link.days },
                        )
                    }}
                </DialogDescription>
            </DialogHeader>

            <code
                ref="shown"
                class="block rounded-md border bg-muted p-3 text-xs break-all"
                data-testid="member-link"
                >{{ link.url }}</code
            >
            <p class="text-sm text-muted-foreground">
                {{
                    t(
                        'Whoever has the link can use it, so send it only to them.',
                    )
                }}
            </p>
            <p v-if="copied === 'no'" class="text-sm" role="status">
                {{ t('The link could not be copied. It is marked: copy it.') }}
            </p>

            <DialogFooter class="gap-2">
                <Button type="button" variant="outline" @click="open = false">
                    {{ t('Done') }}
                </Button>
                <Button
                    type="button"
                    data-testid="copy-member-link"
                    @click="copy"
                >
                    <component :is="copied === 'yes' ? Check : Copy" />
                    {{ copied === 'yes' ? t('Copied') : t('Copy link') }}
                </Button>
            </DialogFooter>
        </DialogContent>
    </Dialog>
</template>
