<script setup lang="ts">
import { Head, Link, router, useHttp } from '@inertiajs/vue3';
import { ArrowDown, ArrowUp, Pencil, Trash2 } from '@lucide/vue';
import { computed, nextTick, ref } from 'vue';
import ApiActionAlert from '@/components/ApiActionAlert.vue';
import RenameCategoryDialog from '@/components/categories/RenameCategoryDialog.vue';
import DeleteDialog from '@/components/costs/DeleteDialog.vue';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useApiAction } from '@/composables/useApiAction';
import { useTranslate } from '@/composables/useTranslate';
import { moved } from '@/lib/categoryList';
import { rememberSignIn } from '@/lib/signedOutPages';
import { destroy, store, update } from '@/routes/categories';
import { edit } from '@/routes/category-settings';
import { categories as choose } from '@/routes/personal-pages';
import type { PageProps } from '@/typefinder/pages';
import type { CategoryResource } from '@/typefinder/resources';

/**
 * The household's categories: their names, their order and which can be chosen. Another manager can change them at the same
 * time, so each change is one of its own at the server, and the list is read again after it.
 */
const props = defineProps<PageProps['settings/Categories']>();

defineOptions({
    layout: {
        breadcrumbs: [{ title: 'Categories', href: edit() }],
    },
});

const { t } = useTranslate();

/** What was done last, in words: on the page, and for a screen reader. */
const told = ref('');

const inUse = computed(() =>
    props.categories.filter(({ removed }) => !removed),
);
const removed = computed(() =>
    props.categories.filter((category) => category.removed),
);

// Adding

const { message: addMessage, run: runAdd, clear: clearAdd } = useApiAction();
const addForm = useHttp({ name: '' });
const nameError = ref('');

function add(): void {
    addForm.name = addForm.name.trim();
    nameError.value = addForm.name === '' ? t('Give the category a name.') : '';
    told.value = '';

    if (nameError.value !== '') {
        return;
    }

    let made: CategoryResource | undefined;

    void runAdd(
        async () => {
            const answer = (await addForm.submit(store())) as
                | { data: CategoryResource }
                | undefined;

            made = answer?.data;

            return answer;
        },
        {
            fields: ['name'],
            onSuccess: () => {
                const wasRemoved = removed.value.some(
                    ({ id }) => id === made?.id,
                );
                const name = made?.name ?? addForm.name;

                told.value = wasRemoved
                    ? t(':name was removed and is back.', { name })
                    : t(':name is added.', { name });
                // Not reset(): what was sent is what the form would go back to.
                addForm.name = '';
                void readAgain();
            },
        },
    );
}

// Order

const { message: listMessage, run: runList, clear: clearList } = useApiAction();
let change: { position?: number; removed?: false } = {};
const listForm = useHttp({}).transform(() => change);

/** The order while it is being saved; null when the page has it. */
const order = ref<number[] | null>(null);
let moves = 0;
/** Of the last change that was refused: what comes after it must not hide it. */
const listError = ref<string | null>(null);

const shown = computed(() => {
    const ids = order.value;

    return ids === null
        ? inUse.value
        : ids.flatMap(
              (id) => inUse.value.find((category) => category.id === id) ?? [],
          );
});

let reading: Promise<void> = Promise.resolve();

/** One reading at a time: an older one that came last would show a list that is no longer so. None for the next to sign in. */
function readAgain(): Promise<void> {
    const signIn = rememberSignIn();

    reading = reading.then(
        () =>
            new Promise((resolve) => {
                if (signIn.isSame()) {
                    router.reload({ onFinish: () => resolve() });
                } else {
                    resolve();
                }
            }),
    );

    return reading;
}

const buttonOf = (id: number, step: -1 | 1): HTMLButtonElement | null =>
    document.querySelector(`[data-move="${id}:${step}"]`);

async function move(category: CategoryResource, step: -1 | 1): Promise<void> {
    const ids = moved(
        shown.value.map(({ id }) => id),
        category.id,
        step,
    );

    if (ids === null) {
        return;
    }

    const position = ids.indexOf(category.id) + 1;

    order.value = ids;
    listError.value = null;
    told.value = t(':name is number :position of :count.', {
        name: category.name,
        position,
        count: ids.length,
    });
    const mine = ++moves;

    // The row is moved in the page, which takes the focus from its button; at an end that button is of no use any longer.
    await nextTick();
    const button = buttonOf(category.id, step);
    (button?.disabled
        ? buttonOf(category.id, step === 1 ? -1 : 1)
        : button
    )?.focus();

    const isSaved = await runList(() => {
        change = { position };

        return listForm.submit(update({ category: category.id }));
    });

    if (!isSaved) {
        listError.value = listMessage.value;
        told.value = '';
    }

    // Moved again meanwhile: the last one reads the list, and lets go of the order that is shown.
    if (mine !== moves) {
        return;
    }

    await readAgain();

    if (mine === moves) {
        order.value = null;
    }
}

async function bringBack(category: CategoryResource): Promise<void> {
    listError.value = null;
    told.value = '';

    const isSaved = await runList(() => {
        change = { removed: false };

        return listForm.submit(update({ category: category.id }));
    });

    if (isSaved) {
        told.value = t(':name can be chosen again.', { name: category.name });
    } else {
        listError.value = listMessage.value;
    }

    await readAgain();
    await nextTick();

    // The button is gone when the category is back, and lost the focus while it was waiting.
    (
        document.querySelector<HTMLElement>(
            `[data-bring-back="${category.id}"]`,
        ) ?? heading.value
    )?.focus();
}

// Renaming and removing

const renameOpen = ref(false);
const renaming = ref<CategoryResource | null>(null);

function rename(category: CategoryResource): void {
    forget();
    renaming.value = category;
    renameOpen.value = true;
}

function hasRenamed(from: string, to: string): void {
    told.value = t(':from is now called :to.', { from, to });
    void readAgain();
}

const removeOpen = ref(false);
const removing = ref<CategoryResource | null>(null);
const heading = ref<HTMLElement | null>(null);

function remove(category: CategoryResource): void {
    forget();
    removing.value = category;
    removeOpen.value = true;
}

function forget(): void {
    told.value = '';
    listError.value = null;
    clearList();
    clearAdd();
}

function hasRemoved(): void {
    told.value = t(':name can no longer be chosen.', {
        name: removing.value?.name ?? '',
    });
    void nextTick(() => heading.value?.focus());
}
</script>

<template>
    <Head :title="t('Categories')" />

    <h1 class="sr-only">{{ t('Categories') }}</h1>

    <section class="space-y-6">
        <Heading
            variant="small"
            :title="t('Categories')"
            :description="
                t(
                    'What money goes to. The whole household has the same list, and every manager can change it.',
                )
            "
        />
        <p class="text-sm">
            <Link :href="choose()" class="underline underline-offset-4">
                {{ t('Choose categories for payments and costs') }}
            </Link>
        </p>

        <form
            class="space-y-2"
            data-testid="add-category"
            @submit.prevent="add"
        >
            <Label for="category-name">{{ t('New category') }}</Label>
            <div class="flex gap-2">
                <Input
                    id="category-name"
                    v-model="addForm.name"
                    autocomplete="off"
                    :maxlength="nameLength"
                    :aria-invalid="
                        nameError || addForm.errors.name ? 'true' : undefined
                    "
                    aria-describedby="category-name-error"
                />
                <Button type="submit" :disabled="addForm.processing">
                    {{ t('Add') }}
                </Button>
            </div>
            <InputError
                id="category-name-error"
                role="alert"
                :message="nameError || addForm.errors.name"
            />
            <ApiActionAlert :message="addMessage" />
        </form>

        <p
            role="status"
            class="min-h-5 text-sm break-words text-muted-foreground"
            data-testid="told"
        >
            {{ told }}
        </p>

        <div class="space-y-2">
            <div class="flex flex-wrap items-baseline justify-between gap-x-3">
                <h2
                    ref="heading"
                    tabindex="-1"
                    class="text-base font-medium outline-none"
                >
                    {{ t('Can be chosen') }}
                </h2>
                <p class="text-sm text-muted-foreground" data-testid="count">
                    {{
                        t(':count of at most :limit', {
                            count: inUse.length,
                            limit,
                        })
                    }}
                </p>
            </div>
            <ApiActionAlert :message="listError" />
            <p v-if="inUse.length === 0" class="text-sm text-muted-foreground">
                {{ t('There are no categories. Add the first one above.') }}
            </p>
            <ol
                v-else
                class="divide-y rounded-lg border"
                data-testid="categories"
            >
                <li
                    v-for="(category, index) in shown"
                    :key="category.id"
                    class="flex items-center gap-1 py-1.5 pr-1.5 pl-3"
                    :data-category="category.name"
                >
                    <span class="min-w-0 flex-1 text-sm break-words">
                        {{ category.name }}
                    </span>
                    <Button
                        variant="ghost"
                        size="icon"
                        :disabled="index === 0"
                        :data-move="`${category.id}:-1`"
                        :aria-label="
                            t('Move :name up', { name: category.name })
                        "
                        @click="move(category, -1)"
                    >
                        <ArrowUp />
                    </Button>
                    <Button
                        variant="ghost"
                        size="icon"
                        :disabled="index === shown.length - 1"
                        :data-move="`${category.id}:1`"
                        :aria-label="
                            t('Move :name down', { name: category.name })
                        "
                        @click="move(category, 1)"
                    >
                        <ArrowDown />
                    </Button>
                    <Button
                        variant="ghost"
                        size="icon"
                        :aria-label="t('Rename :name', { name: category.name })"
                        data-testid="rename"
                        @click="rename(category)"
                    >
                        <Pencil />
                    </Button>
                    <Button
                        variant="ghost"
                        size="icon"
                        :aria-label="t('Remove :name', { name: category.name })"
                        data-testid="remove"
                        @click="remove(category)"
                    >
                        <Trash2 />
                    </Button>
                </li>
            </ol>
        </div>

        <div v-if="removed.length > 0" class="space-y-2">
            <h2 class="text-base font-medium">{{ t('Removed') }}</h2>
            <p class="text-sm text-muted-foreground">
                {{
                    t(
                        'Cannot be chosen any more. What already has the category keeps it.',
                    )
                }}
            </p>
            <ul class="divide-y rounded-lg border" data-testid="removed">
                <li
                    v-for="category in removed"
                    :key="category.id"
                    class="flex items-center gap-2 py-1.5 pr-1.5 pl-3"
                    :data-category="category.name"
                >
                    <span
                        class="min-w-0 flex-1 text-sm break-words text-muted-foreground"
                    >
                        {{ category.name }}
                    </span>
                    <Button
                        variant="outline"
                        size="sm"
                        :disabled="listForm.processing"
                        :data-bring-back="category.id"
                        :aria-label="
                            t('Bring back :name', { name: category.name })
                        "
                        @click="bringBack(category)"
                    >
                        {{ t('Bring back') }}
                    </Button>
                </li>
            </ul>
        </div>

        <RenameCategoryDialog
            v-model:open="renameOpen"
            :category="renaming"
            :name-length="nameLength"
            @renamed="hasRenamed"
        />
        <DeleteDialog
            v-model:open="removeOpen"
            :title="t('Remove :name?', { name: removing?.name ?? '' })"
            :description="
                t(
                    'Cannot be chosen any more. What already has the category keeps it.',
                )
            "
            :target="removing ? destroy({ category: removing.id }) : null"
            :confirm-label="t('Remove')"
            :read-again="readAgain"
            @deleted="hasRemoved"
        />
    </section>
</template>
