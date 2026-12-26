<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { Pencil, Plus } from '@lucide/vue';
import { computed, ref } from 'vue';
import DeleteDialog from '@/components/costs/DeleteDialog.vue';
import EndItemDialog from '@/components/costs/EndItemDialog.vue';
import GroupDialog from '@/components/costs/GroupDialog.vue';
import ItemCard from '@/components/costs/ItemCard.vue';
import ItemForm from '@/components/costs/ItemForm.vue';
import UtilitySettingsDialog from '@/components/costs/UtilitySettingsDialog.vue';
import VersionDialog from '@/components/costs/VersionDialog.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { formatMonth } from '@/composables/useFormat';
import { useTranslate } from '@/composables/useTranslate';
import { itemsByGroup } from '@/lib/costs';
import type { CostItemRow, CostVersion } from '@/lib/costs';
import { shiftMonth } from '@/lib/months';
import { destroy as destroyVersion } from '@/routes/cost-item-versions';
import { destroy as destroyItem } from '@/routes/cost-items';
import { index } from '@/routes/cost-pages';
import { categories as chooseCategories } from '@/routes/personal-pages';
import type { PageProps } from '@/typefinder/pages';
import type { CostGroupResource } from '@/typefinder/resources';
import type { RouteDefinition } from '@/wayfinder';

const { t } = useTranslate();

const props = defineProps<PageProps['costs/Index']>();

defineOptions({
    layout: {
        breadcrumbs: [
            {
                title: 'Costs',
                href: index(),
            },
        ],
    },
});

const sections = computed(() => itemsByGroup(props.groups, props.items));

const groupOpen = ref(false);
const editedGroup = ref<CostGroupResource | null>(null);

const itemOpen = ref(false);
const itemGroupId = ref<number | null>(null);

const versionOpen = ref(false);
const versionItem = ref<CostItemRow | null>(null);

const settingsOpen = ref(false);
const settingsItem = ref<CostItemRow | null>(null);

const endOpen = ref(false);
const endItem = ref<CostItemRow | null>(null);

const deleteOpen = ref(false);
const deleteTitle = ref('');
const deleteDescription = ref('');
const deleteTarget = ref<RouteDefinition<'delete'> | null>(null);

function addGroup(): void {
    editedGroup.value = null;
    groupOpen.value = true;
}

function renameGroup(group: CostGroupResource): void {
    editedGroup.value = group;
    groupOpen.value = true;
}

function addItem(groupId: number | null): void {
    itemGroupId.value = groupId;
    itemOpen.value = true;
}

function addVersion(item: CostItemRow): void {
    versionItem.value = item;
    versionOpen.value = true;
}

function changeSettings(item: CostItemRow): void {
    settingsItem.value = item;
    settingsOpen.value = true;
}

function end(item: CostItemRow): void {
    endItem.value = item;
    endOpen.value = true;
}

function confirmDeleteItem(item: CostItemRow): void {
    deleteTitle.value = t('Delete :name?', { name: item.name });
    deleteDescription.value = t(
        'The cost and all its versions are deleted. A cost that a month has a line of cannot be deleted: end it instead.',
    );
    deleteTarget.value = destroyItem({ item });
    deleteOpen.value = true;
}

function confirmDeleteVersion(item: CostItemRow, version: CostVersion): void {
    deleteTitle.value = t('Delete the version from :month?', {
        month: formatMonth(version.valid_from),
    });
    deleteDescription.value = t(
        'A version that a stored month rests on cannot be deleted. Only a version that starts after the latest stored month can.',
    );
    deleteTarget.value = destroyVersion({ item, version });
    deleteOpen.value = true;
}
</script>

<template>
    <Head :title="t('Costs')" />

    <div class="space-y-6 p-4">
        <header class="space-y-3">
            <div class="flex flex-wrap items-center justify-between gap-3">
                <h1 class="text-xl font-semibold tracking-tight">
                    {{ t('Costs') }}
                </h1>
                <div class="flex flex-wrap gap-2">
                    <Button
                        variant="outline"
                        size="sm"
                        data-testid="add-group"
                        @click="addGroup"
                    >
                        <Plus />
                        {{ t('Add a group') }}
                    </Button>
                    <Button
                        size="sm"
                        :disabled="groups.length === 0"
                        data-testid="add-item"
                        @click="addItem(null)"
                    >
                        <Plus />
                        {{ t('Add a cost') }}
                    </Button>
                </div>
            </div>
            <p class="max-w-prose text-sm text-muted-foreground">
                {{
                    t(
                        'History is kept. A new amount or split from a month on adds a version; the months before it keep the amounts they had, and a version is never edited.',
                    )
                }}
            </p>
            <p v-if="items.length > 0" class="text-sm">
                <Link
                    :href="chooseCategories()"
                    class="underline underline-offset-4"
                    data-testid="choose-categories"
                >
                    {{ t('Choose categories') }}
                </Link>
            </p>
        </header>

        <p v-if="groups.length === 0" class="text-sm text-muted-foreground">
            {{
                t(
                    'There are no groups yet. Add a group, then add the costs in it.',
                )
            }}
        </p>

        <section
            v-for="section in sections"
            :key="section.group.id"
            class="space-y-3"
            :data-group="section.group.name"
        >
            <div class="flex flex-wrap items-center justify-between gap-2">
                <div class="flex min-w-0 flex-wrap items-center gap-2">
                    <h2 class="text-base font-medium break-words">
                        {{ section.group.name }}
                    </h2>
                    <Badge variant="outline">
                        {{
                            section.group.default_split_rule === 'equal'
                                ? t('Equal shares')
                                : t('By income')
                        }}
                    </Badge>
                </div>
                <div class="flex gap-2">
                    <Button
                        variant="ghost"
                        size="sm"
                        :aria-label="
                            t('Rename :name', { name: section.group.name })
                        "
                        data-testid="rename-group"
                        @click="renameGroup(section.group)"
                    >
                        <Pencil />
                        {{ t('Rename') }}
                    </Button>
                    <Button
                        variant="ghost"
                        size="sm"
                        :aria-label="
                            t('Add a cost to :name', {
                                name: section.group.name,
                            })
                        "
                        @click="addItem(section.group.id)"
                    >
                        <Plus />
                        {{ t('Add a cost') }}
                    </Button>
                </div>
            </div>

            <p
                v-if="section.items.length === 0"
                class="text-sm text-muted-foreground"
            >
                {{ t('No costs in this group yet.') }}
            </p>
            <ul v-else class="space-y-2">
                <li v-for="item in section.items" :key="item.id">
                    <ItemCard
                        :item="item"
                        :categories="categories"
                        :current-month="currentMonth"
                        @add-version="addVersion"
                        @settings="changeSettings"
                        @end="end"
                        @delete-item="confirmDeleteItem"
                        @delete-version="confirmDeleteVersion"
                    />
                </li>
            </ul>
        </section>

        <GroupDialog
            v-model:open="groupOpen"
            :group="editedGroup"
            :split-rules="splitRules"
        />
        <ItemForm
            v-model:open="itemOpen"
            :groups="groups"
            :categories="categories"
            :split-rules="splitRules"
            :base-currency="baseCurrency"
            :current-month="currentMonth"
            :group-id="itemGroupId"
        />
        <VersionDialog
            v-model:open="versionOpen"
            :item="versionItem"
            :split-rules="splitRules"
            :start-month="shiftMonth(currentMonth, 1)"
        />
        <UtilitySettingsDialog
            v-model:open="settingsOpen"
            :item="settingsItem"
        />
        <EndItemDialog
            v-model:open="endOpen"
            :item="endItem"
            :current-month="currentMonth"
        />
        <DeleteDialog
            v-model:open="deleteOpen"
            :title="deleteTitle"
            :description="deleteDescription"
            :target="deleteTarget"
        />
    </div>
</template>
