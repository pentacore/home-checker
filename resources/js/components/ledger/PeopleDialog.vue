<script setup lang="ts">
import { router, useHttp } from '@inertiajs/vue3';
import { Check, Pencil, Trash2, X } from '@lucide/vue';
import { computed, ref, watch } from 'vue';
import ApiActionAlert from '@/components/ApiActionAlert.vue';
import InputError from '@/components/InputError.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useApiAction } from '@/composables/useApiAction';
import { useTranslate } from '@/composables/useTranslate';
import { destroy, store, update } from '@/routes/contacts';
import type { PartyResource } from '@/typefinder/resources';

/**
 * The people a ledger entry can name: the household's members, who are managed in the settings, and its contacts,
 * who are added, renamed and deleted here. A contact that an entry names cannot be deleted, and the API says so.
 */
const props = defineProps<{
    parties: PartyResource[];
}>();

const open = defineModel<boolean>('open', { required: true });

const { t } = useTranslate();
const { message, run, clear } = useApiAction();

const members = computed(() =>
    props.parties.filter((party) => party.type === 'member'),
);
const contacts = computed(() =>
    props.parties.filter((party) => party.type === 'contact'),
);

const addForm = useHttp({ name: '' });
const renameForm = useHttp({ name: '' });
const removeForm = useHttp({});

const addError = ref('');
const renameError = ref('');
/** The contact being renamed, and the one a delete is being confirmed for. */
const renaming = ref<number | null>(null);
const removing = ref<number | null>(null);

watch(open, (isOpen) => {
    if (!isOpen) {
        return;
    }

    addForm.reset();
    addForm.clearErrors();
    renameForm.clearErrors();
    addError.value = '';
    renameError.value = '';
    renaming.value = null;
    removing.value = null;
    clear();
});

const done = (): void => {
    renaming.value = null;
    removing.value = null;
    router.reload();
};

function add(): void {
    addError.value =
        addForm.name.trim() === '' ? t('Give the person a name.') : '';

    if (addError.value !== '') {
        return;
    }

    addForm.name = addForm.name.trim();

    void run(() => addForm.submit(store()), {
        fields: ['name'],
        onSuccess: () => {
            addForm.reset();
            done();
        },
    });
}

function startRename(contact: PartyResource): void {
    renaming.value = contact.id;
    removing.value = null;
    renameForm.name = contact.name;
    renameForm.clearErrors();
    renameError.value = '';
    clear();
}

function rename(contact: PartyResource): void {
    renameError.value =
        renameForm.name.trim() === '' ? t('Give the person a name.') : '';

    if (renameError.value !== '') {
        return;
    }

    renameForm.name = renameForm.name.trim();

    void run(() => renameForm.submit(update({ contact: contact.id })), {
        fields: ['name'],
        onSuccess: done,
    });
}

function startRemove(contact: PartyResource): void {
    removing.value = contact.id;
    renaming.value = null;
    clear();
}

function remove(contact: PartyResource): void {
    void run(() => removeForm.submit(destroy({ contact: contact.id })), {
        onSuccess: done,
    });
}
</script>

<template>
    <Dialog v-model:open="open">
        <DialogContent class="max-h-[calc(100dvh-2rem)] overflow-y-auto">
            <DialogHeader>
                <DialogTitle>{{ t('People') }}</DialogTitle>
                <DialogDescription>
                    {{
                        t(
                            'Everyone a ledger entry can name: the members of the household and the contacts you add here, such as a grandparent. A contact that an entry names cannot be deleted.',
                        )
                    }}
                </DialogDescription>
            </DialogHeader>

            <ApiActionAlert :message="message" />

            <ul class="divide-y rounded-lg border" data-testid="people">
                <li
                    v-for="member in members"
                    :key="`member-${member.id}`"
                    class="flex items-center justify-between gap-3 px-3 py-2 text-sm"
                >
                    <span class="min-w-0 break-words">{{ member.name }}</span>
                    <Badge variant="secondary">{{ t('Member') }}</Badge>
                </li>

                <li
                    v-for="contact in contacts"
                    :key="`contact-${contact.id}`"
                    class="px-3 py-2 text-sm"
                    :data-contact="contact.name"
                >
                    <form
                        v-if="renaming === contact.id"
                        class="space-y-2"
                        @submit.prevent="rename(contact)"
                    >
                        <Label :for="`rename-${contact.id}`" class="sr-only">
                            {{ t('Name') }}
                        </Label>
                        <div class="flex items-center gap-2">
                            <Input
                                :id="`rename-${contact.id}`"
                                v-model="renameForm.name"
                                autocomplete="off"
                                maxlength="255"
                                class="min-w-0 flex-1"
                            />
                            <Button
                                type="submit"
                                size="icon"
                                :aria-label="t('Save')"
                                :disabled="renameForm.processing"
                                data-testid="save-contact"
                            >
                                <Check />
                            </Button>
                            <Button
                                type="button"
                                variant="ghost"
                                size="icon"
                                :aria-label="t('Cancel')"
                                @click="renaming = null"
                            >
                                <X />
                            </Button>
                        </div>
                        <InputError
                            :message="renameError || renameForm.errors.name"
                        />
                    </form>

                    <div
                        v-else-if="removing === contact.id"
                        class="flex flex-wrap items-center justify-between gap-2"
                    >
                        <span class="min-w-0 break-words">
                            {{ t('Delete :name?', { name: contact.name }) }}
                        </span>
                        <span class="flex gap-2">
                            <Button
                                type="button"
                                variant="outline"
                                size="sm"
                                @click="removing = null"
                            >
                                {{ t('Cancel') }}
                            </Button>
                            <Button
                                type="button"
                                variant="destructive"
                                size="sm"
                                :disabled="removeForm.processing"
                                data-testid="confirm-delete-contact"
                                @click="remove(contact)"
                            >
                                {{ t('Delete') }}
                            </Button>
                        </span>
                    </div>

                    <div v-else class="flex items-center justify-between gap-3">
                        <span class="min-w-0 break-words">
                            {{ contact.name }}
                        </span>
                        <span class="flex shrink-0">
                            <Button
                                type="button"
                                variant="ghost"
                                size="icon"
                                :aria-label="
                                    t('Rename :name', { name: contact.name })
                                "
                                data-testid="rename-contact"
                                @click="startRename(contact)"
                            >
                                <Pencil />
                            </Button>
                            <Button
                                type="button"
                                variant="ghost"
                                size="icon"
                                :aria-label="
                                    t('Delete :name', { name: contact.name })
                                "
                                data-testid="delete-contact"
                                @click="startRemove(contact)"
                            >
                                <Trash2 />
                            </Button>
                        </span>
                    </div>
                </li>
            </ul>

            <form class="space-y-2" @submit.prevent="add">
                <Label for="contact-name">{{ t('Add a contact') }}</Label>
                <div class="flex items-center gap-2">
                    <Input
                        id="contact-name"
                        v-model="addForm.name"
                        autocomplete="off"
                        maxlength="255"
                        class="min-w-0 flex-1"
                        :placeholder="t('Name')"
                    />
                    <Button
                        type="submit"
                        :disabled="addForm.processing"
                        data-testid="add-contact"
                    >
                        {{ t('Add') }}
                    </Button>
                </div>
                <InputError :message="addError || addForm.errors.name" />
            </form>
        </DialogContent>
    </Dialog>
</template>
