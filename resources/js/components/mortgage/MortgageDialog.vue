<script setup lang="ts">
import { router, useHttp } from '@inertiajs/vue3';
import { ref, watch } from 'vue';
import ApiActionAlert from '@/components/ApiActionAlert.vue';
import InputError from '@/components/InputError.vue';
import TextField from '@/components/mortgage/TextField.vue';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Label } from '@/components/ui/label';
import { useApiAction } from '@/composables/useApiAction';
import { useTranslate } from '@/composables/useTranslate';
import { update } from '@/routes/mortgage';
import type { MortgageResource } from '@/typefinder/resources';

/**
 * Creates the household's mortgage, or changes its name, its note and whether it is exempt from the amortisation
 * requirement. A household has one mortgage, so this makes it the first time.
 */
const props = defineProps<{
    /** The mortgage to change, or null to create it. */
    mortgage: MortgageResource | null;
}>();

const open = defineModel<boolean>('open', { required: true });

const { t } = useTranslate();
const { message, run, clear } = useApiAction();

const name = ref('');
const note = ref('');
const exempt = ref(false);
const localError = ref('');

const form = useHttp({});

const serverError = (field: string): string | undefined =>
    (form.errors as Record<string, string | undefined>)[field];

watch(open, (isOpen) => {
    if (!isOpen) {
        return;
    }

    name.value = props.mortgage?.name ?? '';
    note.value = props.mortgage?.note ?? '';
    exempt.value = props.mortgage?.exempt_from_requirement ?? false;
    localError.value = '';
    form.clearErrors();
    clear();
});

function save(): void {
    localError.value =
        name.value.trim() === '' ? t('Give the mortgage a name.') : '';

    if (localError.value !== '') {
        return;
    }

    void run(
        () =>
            form
                .transform(() => ({
                    name: name.value.trim(),
                    note: note.value.trim() === '' ? null : note.value.trim(),
                    exempt_from_requirement: exempt.value,
                }))
                .submit(update()),
        {
            fields: ['name', 'note', 'exempt_from_requirement'],
            onSuccess: () => {
                open.value = false;
                router.reload();
            },
        },
    );
}
</script>

<template>
    <Dialog v-model:open="open">
        <DialogContent class="max-h-[calc(100dvh-2rem)] overflow-y-auto">
            <form class="space-y-5" @submit.prevent="save">
                <DialogHeader>
                    <DialogTitle>
                        {{
                            mortgage === null
                                ? t('Create the mortgage')
                                : t('Edit the mortgage')
                        }}
                    </DialogTitle>
                    <DialogDescription>
                        {{
                            t(
                                'The mortgage holds the loan parts. After you create it you add its parts, one for each loan with its own balance and rate.',
                            )
                        }}
                    </DialogDescription>
                </DialogHeader>

                <ApiActionAlert :message="message" />

                <TextField
                    id="mortgage-name"
                    v-model="name"
                    :label="t('Name')"
                    :error="localError || serverError('name')"
                />
                <TextField
                    id="mortgage-note"
                    v-model="note"
                    :label="t('Note')"
                    :error="serverError('note')"
                />

                <div class="flex items-start gap-3">
                    <Checkbox
                        id="mortgage-exempt"
                        v-model="exempt"
                        class="mt-0.5"
                    />
                    <div class="grid gap-1">
                        <Label for="mortgage-exempt">
                            {{ t('Exempt from the amortisation requirement') }}
                        </Label>
                        <p class="text-xs text-muted-foreground">
                            {{
                                t(
                                    'For a loan the requirement does not apply to, such as one granted before it began. No requirement is shown for an exempt mortgage.',
                                )
                            }}
                        </p>
                        <InputError
                            :message="serverError('exempt_from_requirement')"
                        />
                    </div>
                </div>

                <DialogFooter>
                    <Button
                        type="submit"
                        :disabled="form.processing"
                        data-testid="save-mortgage"
                    >
                        {{
                            mortgage === null
                                ? t('Create the mortgage')
                                : t('Save')
                        }}
                    </Button>
                </DialogFooter>
            </form>
        </DialogContent>
    </Dialog>
</template>
