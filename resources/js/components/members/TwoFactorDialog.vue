<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import { watch } from 'vue';
import RefusalAlert from '@/components/members/RefusalAlert.vue';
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
import type { MemberRow } from '@/lib/members';
import { twoFactor } from '@/routes/member-settings';

/**
 * Asks before the two-factor login and passkeys of someone who has lost their phone are removed.
 */
const props = defineProps<{ member: MemberRow | null }>();

const open = defineModel<boolean>('open', { required: true });

const { t } = useTranslate();

const form = useForm({});

const refusal = (): string | null =>
    (form.errors as Record<string, string | undefined>).member ?? null;

watch(open, (isOpen) => {
    if (isOpen) {
        form.clearErrors();
    }
});

function remove(): void {
    if (props.member === null) {
        return;
    }

    form.clearErrors();
    form.submit(twoFactor(props.member), {
        preserveScroll: true,
        onSuccess: () => {
            open.value = false;
        },
    });
}
</script>

<template>
    <Dialog v-model:open="open">
        <DialogContent
            v-if="member"
            class="max-h-[calc(100dvh-2rem)] overflow-y-auto"
        >
            <DialogHeader>
                <DialogTitle class="px-4 break-words sm:px-0">
                    {{
                        t('Remove two-factor login for :name?', {
                            name: member.name,
                        })
                    }}
                </DialogTitle>
                <DialogDescription>
                    {{
                        t(
                            'For someone who has lost their phone. Their passkeys go too, and only the password is asked for until they turn it on again.',
                        )
                    }}
                </DialogDescription>
            </DialogHeader>

            <RefusalAlert :message="refusal()" />

            <DialogFooter class="gap-2">
                <Button type="button" variant="outline" @click="open = false">
                    {{ t('Cancel') }}
                </Button>
                <Button
                    type="button"
                    variant="destructive"
                    :disabled="form.processing"
                    data-testid="confirm-two-factor"
                    @click="remove"
                >
                    {{ t('Remove') }}
                </Button>
            </DialogFooter>
        </DialogContent>
    </Dialog>
</template>
