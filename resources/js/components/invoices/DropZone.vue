<script setup lang="ts">
import { router, useHttp } from '@inertiajs/vue3';
import { FileUp } from '@lucide/vue';
import { onBeforeUnmount, onMounted, ref } from 'vue';
import ApiActionAlert from '@/components/ApiActionAlert.vue';
import { Button } from '@/components/ui/button';
import { useApiAction } from '@/composables/useApiAction';
import { useTranslate } from '@/composables/useTranslate';
import { limitLabel, uploadProblems } from '@/lib/invoices';
import { store } from '@/routes/invoice-imports';

/**
 * Takes invoice PDFs: dropped on the area, or chosen with the button, which is what works on a phone. They go to the
 * API in one request; the answer is the list of imports, which the page then reads again. What can be seen before
 * sending (a file that is no PDF, too many, too large) is said at once; the API has the last word and each of its
 * refusals names the file.
 */
const props = defineProps<{
    limits: { maxFiles: number; maxFileKb: number };
}>();

const { t } = useTranslate();
const { message, run, clear } = useApiAction();

const input = ref<HTMLInputElement | null>(null);
const dragging = ref(false);
const problems = ref<string[]>([]);

const form = useHttp({ files: [] as File[] });

function upload(files: File[]): void {
    clear();
    form.clearErrors();
    problems.value = uploadProblems(files, props.limits, t);

    if (files.length === 0 || problems.value.length > 0) {
        return;
    }

    form.files = files;

    void run(() => form.submit(store()), {
        // A refusal of one file is `files.<n>`; they are listed below the area, so the alert stays for the rest.
        fields: ['files', ...files.map((_, index) => `files.${index}`)],
        onSuccess: () => {
            form.reset();
            router.reload({ only: ['imports', 'bookings'] });
        },
    });
}

function choose(event: Event): void {
    const target = event.target as HTMLInputElement;

    upload(Array.from(target.files ?? []));
    // So that the same file can be chosen again.
    target.value = '';
}

function drop(event: DragEvent): void {
    dragging.value = false;

    // A drop while files are on their way is ignored, so the same files are not sent twice.
    if (form.processing) {
        return;
    }

    upload(Array.from(event.dataTransfer?.files ?? []));
}

/** The area is left only when the pointer goes outside it, not when it moves onto something inside it. */
function leave(event: DragEvent): void {
    const area = event.currentTarget as Node;

    if (
        !(
            event.relatedTarget instanceof Node &&
            area.contains(event.relatedTarget)
        )
    ) {
        dragging.value = false;
    }
}

/** Files dropped beside the area would make the browser open them in place of the page, so they are ignored. */
const ignoreStrayFiles = (event: DragEvent): void => {
    if (event.dataTransfer?.types.includes('Files')) {
        event.preventDefault();
    }
};

onMounted(() => {
    window.addEventListener('dragover', ignoreStrayFiles);
    window.addEventListener('drop', ignoreStrayFiles);
});

onBeforeUnmount(() => {
    window.removeEventListener('dragover', ignoreStrayFiles);
    window.removeEventListener('drop', ignoreStrayFiles);
});

/** What the API refused, one line each, as it worded them. */
const refusals = (): string[] =>
    Object.values(form.errors).filter(
        (error): error is string => typeof error === 'string',
    );
</script>

<template>
    <div class="space-y-3">
        <div
            class="flex flex-col items-center gap-3 rounded-lg border-2 border-dashed p-6 text-center transition-colors"
            :class="
                dragging
                    ? 'border-primary bg-primary/5'
                    : 'border-muted-foreground/30'
            "
            data-testid="drop-zone"
            @dragenter.prevent="dragging = true"
            @dragover.prevent="dragging = true"
            @dragleave.prevent="leave"
            @drop.prevent="drop"
        >
            <FileUp class="size-8 text-muted-foreground" aria-hidden="true" />
            <p class="max-w-prose text-sm break-words">
                {{
                    t('Drop invoice PDFs here, or choose them on your device.')
                }}
            </p>
            <p class="max-w-prose text-xs text-muted-foreground">
                {{
                    t('Up to :count PDFs at a time, each at most :size.', {
                        count: limits.maxFiles,
                        size: limitLabel(limits.maxFileKb),
                    })
                }}
            </p>
            <Button
                type="button"
                :disabled="form.processing"
                data-testid="choose-files"
                @click="input?.click()"
            >
                {{ form.processing ? t('Uploading…') : t('Choose PDFs') }}
            </Button>
            <input
                ref="input"
                type="file"
                multiple
                accept="application/pdf,.pdf"
                class="sr-only"
                tabindex="-1"
                :aria-label="t('Invoice PDFs')"
                data-testid="file-input"
                @change="choose"
            />
        </div>

        <ApiActionAlert :message="message" />

        <ul
            v-if="problems.length > 0 || refusals().length > 0"
            class="list-inside list-disc space-y-1 text-sm break-words text-destructive"
            role="alert"
            data-testid="upload-problems"
        >
            <li v-for="problem in problems" :key="problem">{{ problem }}</li>
            <li v-for="refusal in refusals()" :key="refusal">{{ refusal }}</li>
        </ul>
    </div>
</template>
