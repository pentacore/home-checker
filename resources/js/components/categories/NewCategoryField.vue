<script setup lang="ts">
import { router, useHttp, usePage } from '@inertiajs/vue3';
import { computed, nextTick, ref, watchEffect } from 'vue';
import ApiActionAlert from '@/components/ApiActionAlert.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useApiAction } from '@/composables/useApiAction';
import { useTranslate } from '@/composables/useTranslate';
import { namesake, withMade } from '@/lib/categoryList';
import { rememberSignIn } from '@/lib/signedOutPages';
import { index, store } from '@/routes/categories';
import type { CategoryResource } from '@/typefinder/resources';

/**
 * The name of a new category, typed inside the form where one is chosen. The category is saved at once and put in the list of
 * the page, whatever becomes of the form. Nothing else of the page is read again, so what is filled in stays. A name that is in
 * use stands for the category that has it.
 */
const props = defineProps<{
    id: string;
    categories: CategoryResource[];
}>();

const emit = defineEmits<{
    chosen: [category: number];
    cancel: [];
}>();

const { t } = useTranslate();
const { message, run, clear } = useApiAction();
const { run: runRead } = useApiAction();
const form = useHttp({ name: '' });
const list = useHttp({});

const isBusy = ref(false);
const isNameMissing = ref(false);
const root = ref<HTMLElement | null>(null);

const nameError = computed(() => {
    if (isBusy.value) {
        return undefined;
    }

    return isNameMissing.value
        ? t('Give the category a name.')
        : form.errors.name;
});

const field = (): HTMLInputElement | null =>
    root.value?.querySelector('input') ?? null;

const focus = (): void => field()?.focus();

/** Whether the focus is here, or nowhere: a button that waits loses it. */
const hasFocus = (): boolean =>
    document.activeElement === document.body ||
    root.value?.contains(document.activeElement) === true;

defineExpose({ focus, hasFocus });

// The form around it is not to be saved without the category that is being typed.
watchEffect(
    () =>
        field()?.setCustomValidity(
            isBusy.value || form.name.trim() !== ''
                ? t('Add the category or cancel it first.')
                : '',
        ),
    { flush: 'post' },
);

/** Changes the list of the page that is shown, if it has one. */
function changeList(
    change: (categories: CategoryResource[]) => CategoryResource[],
): void {
    if (Array.isArray(usePage().props.categories)) {
        router.replaceProp('categories', change);
    }
}

/** Somebody else can have added the name after the page was read. */
async function findNamesake(name: string): Promise<number | undefined> {
    let found: CategoryResource | undefined;

    await runRead(
        async () => {
            const answer = (await list.submit(index())) as
                | { data: CategoryResource[] }
                | undefined;

            found = namesake(answer?.data ?? [], name);

            if (answer !== undefined && found !== undefined) {
                changeList(() => answer.data);
            }

            return answer;
        },
        { isReading: true },
    );

    return found?.id;
}

async function save(name: string): Promise<number | undefined> {
    const signIn = rememberSignIn();
    let made: CategoryResource | undefined;

    const isSaved = await run(
        async () => {
            const answer = (await form.submit(store())) as
                | { data: CategoryResource }
                | undefined;

            made = answer?.data;

            return answer;
        },
        {
            fields: ['name'],
            onSuccess: () => {
                const category = made;

                if (category !== undefined) {
                    changeList((categories) => withMade(categories, category));
                }
            },
        },
    );

    if (isSaved) {
        return made?.id;
    }

    return form.errors.name && signIn.isSame() ? findNamesake(name) : undefined;
}

async function add(): Promise<void> {
    if (isBusy.value) {
        return;
    }

    const name = form.name.trim();

    clear();
    form.clearErrors();
    isNameMissing.value = name === '';

    if (name === '') {
        focus();

        return;
    }

    form.name = name;
    isBusy.value = true;

    const chosen = namesake(props.categories, name)?.id ?? (await save(name));

    if (chosen !== undefined) {
        emit('chosen', chosen);

        return;
    }

    isBusy.value = false;
    await nextTick();

    if (hasFocus()) {
        focus();
    }
}

/** While a character is being composed, Enter only ends that. */
function pressEnter(event: KeyboardEvent): void {
    if (!event.isComposing) {
        event.preventDefault();
        void add();
    }
}

function cancel(): void {
    if (!isBusy.value) {
        emit('cancel');
    }
}
</script>

<template>
    <div
        ref="root"
        role="group"
        :aria-label="t('New category')"
        class="grid min-w-0 gap-2"
        data-testid="new-category"
        @keydown.esc.stop.prevent="cancel"
    >
        <Label :for="id">{{ t('New category') }}</Label>
        <Input
            :id="id"
            v-model="form.name"
            autocomplete="off"
            :readonly="isBusy"
            :aria-invalid="nameError ? 'true' : undefined"
            :aria-describedby="`${id}-error`"
            @keydown.enter="pressEnter"
        />
        <InputError :id="`${id}-error`" role="alert" :message="nameError" />
        <ApiActionAlert :message="message" />
        <div class="flex flex-wrap gap-2">
            <Button
                type="button"
                size="sm"
                :disabled="isBusy"
                data-testid="add-new-category"
                @click="add"
            >
                {{ t('Add') }}
            </Button>
            <Button
                type="button"
                variant="outline"
                size="sm"
                :disabled="isBusy"
                data-testid="cancel-new-category"
                @click="cancel"
            >
                {{ t('Cancel') }}
            </Button>
        </div>
    </div>
</template>
