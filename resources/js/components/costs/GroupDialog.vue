<script setup lang="ts">
import { router, useHttp } from '@inertiajs/vue3';
import { ref, watch } from 'vue';
import ApiActionAlert from '@/components/ApiActionAlert.vue';
import SplitRuleField from '@/components/costs/SplitRuleField.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useApiAction } from '@/composables/useApiAction';
import { useTranslate } from '@/composables/useTranslate';
import { store, update } from '@/routes/cost-groups';
import type { SplitRule } from '@/typefinder/enums';
import type { CostGroupResource } from '@/typefinder/resources';

/**
 * Adds a cost group, or renames one. A group's split rule is only the default for costs made afterwards; it does
 * not change a cost that exists.
 */
const props = defineProps<{
    /** The split rules the server knows. */
    splitRules: SplitRule[];
    /** The group to change, or null to add one. */
    group: CostGroupResource | null;
}>();

const open = defineModel<boolean>('open', { required: true });

const { t } = useTranslate();
const { message, run, clear } = useApiAction();

const nameError = ref('');

const form = useHttp({
    name: '',
    default_split_rule: 'equal' as SplitRule,
});

watch(open, (isOpen) => {
    if (!isOpen) {
        return;
    }

    form.name = props.group?.name ?? '';
    form.default_split_rule = props.group?.default_split_rule ?? 'equal';
    form.clearErrors();
    nameError.value = '';
    clear();
});

function save(): void {
    nameError.value =
        form.name.trim() === '' ? t('Give the group a name.') : '';

    if (nameError.value !== '') {
        return;
    }

    form.name = form.name.trim();

    void run(
        () =>
            form.submit(
                props.group === null ? store() : update({ group: props.group }),
            ),
        {
            fields: ['name', 'default_split_rule'],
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
                            group === null
                                ? t('Add a group')
                                : t('Rename the group')
                        }}
                    </DialogTitle>
                    <DialogDescription>
                        {{
                            t(
                                'A group is a heading the costs are listed under. Its split is the starting point for costs you add to it; it does not change the costs that are in it.',
                            )
                        }}
                    </DialogDescription>
                </DialogHeader>

                <ApiActionAlert :message="message" />

                <div class="grid gap-2">
                    <Label for="group-name">{{ t('Name') }}</Label>
                    <Input
                        id="group-name"
                        v-model="form.name"
                        autocomplete="off"
                        maxlength="255"
                    />
                    <InputError :message="nameError || form.errors.name" />
                </div>

                <SplitRuleField
                    id="group-split"
                    v-model="form.default_split_rule"
                    :rules="splitRules"
                    :label="t('Split for new costs')"
                    :error="form.errors.default_split_rule"
                />

                <DialogFooter>
                    <Button
                        type="submit"
                        :disabled="form.processing"
                        data-testid="save-group"
                    >
                        {{ group === null ? t('Add group') : t('Save') }}
                    </Button>
                </DialogFooter>
            </form>
        </DialogContent>
    </Dialog>
</template>
