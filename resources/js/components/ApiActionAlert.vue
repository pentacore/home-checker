<script setup lang="ts">
import { AlertCircle } from '@lucide/vue';
import { nextTick, ref, watch } from 'vue';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { useTranslate } from '@/composables/useTranslate';
import { drawnMark, isOfAnother } from '@/lib/signedOutPages';

/**
 * The refusal of an API change, as useApiAction keeps it: the API's message, in the member's language, and the
 * names of the lines it concerns. Names are the household's own text, so they are not translated. The slot is for what helps
 * against it, such as a link. After another sign-in nothing can be saved on the page that is still on the screen, so there is a
 * button that loads it again.
 */
const props = defineProps<{
    message: string | null;
    lines?: string[];
    /** Scrolls to the message when it comes, for a form that is longer than the screen with its button at the end. */
    reveal?: boolean;
}>();

const { t } = useTranslate();

/** Asked when a message comes: that is when somebody has tried. */
const mustReload = ref(false);

const reload = (): void => window.location.reload();

const box = ref<InstanceType<typeof Alert> | null>(null);

watch(
    () => props.message,
    async (message) => {
        mustReload.value = message !== null && isOfAnother(drawnMark());

        if (message !== null && props.reveal) {
            await nextTick();
            (box.value?.$el as Element | undefined)?.scrollIntoView({
                block: 'center',
            });
        }
    },
    { immediate: true },
);
</script>

<template>
    <Alert
        v-if="message"
        ref="box"
        variant="destructive"
        role="alert"
        data-testid="api-action-alert"
    >
        <AlertCircle />
        <AlertDescription class="break-words">
            <p>{{ message }}</p>
            <ul
                v-if="lines && lines.length > 0"
                class="list-inside list-disc"
                data-testid="refused-lines"
            >
                <li v-for="line in lines" :key="line">{{ line }}</li>
            </ul>
            <slot />
            <Button
                v-if="mustReload"
                type="button"
                variant="outline"
                size="sm"
                class="mt-2 text-foreground"
                data-testid="reload-page"
                @click="reload"
            >
                {{ t('Reload the page') }}
            </Button>
        </AlertDescription>
    </Alert>
</template>
