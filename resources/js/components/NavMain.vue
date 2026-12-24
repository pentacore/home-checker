<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { computed } from 'vue';
import {
    SidebarGroup,
    SidebarGroupLabel,
    SidebarMenu,
    SidebarMenuButton,
    SidebarMenuItem,
    SidebarSeparator,
} from '@/components/ui/sidebar';
import { useCurrentUrl } from '@/composables/useCurrentUrl';
import { useTranslate } from '@/composables/useTranslate';
import type { NavItem, NavSection } from '@/types';

const { t } = useTranslate();

const props = defineProps<{
    sections: NavSection[];
}>();

const shownSections = computed(() =>
    props.sections.filter((section) => section.items.length > 0),
);

const { isCurrentUrl, isCurrentOrParentUrl } = useCurrentUrl();

const isActive = (item: NavItem): boolean =>
    item.matchPrefix
        ? isCurrentOrParentUrl(item.matchPrefix)
        : isCurrentUrl(item.href);
</script>

<template>
    <template v-for="(section, index) in shownSections" :key="index">
        <!-- Collapsed to icons the headings are gone, so a line parts the sections. -->
        <SidebarSeparator
            v-if="index > 0"
            class="hidden group-data-[collapsible=icon]:block data-[orientation=horizontal]:w-auto"
        />
        <SidebarGroup class="px-2 py-0">
            <!-- The hidden heading is pulled up over the icon above it, so it must not take the pointer. -->
            <SidebarGroupLabel
                v-if="section.title"
                class="group-data-[collapsible=icon]:pointer-events-none"
            >
                {{ t(section.title) }}
            </SidebarGroupLabel>
            <SidebarMenu>
                <SidebarMenuItem
                    v-for="item in section.items"
                    :key="item.title"
                >
                    <SidebarMenuButton
                        as-child
                        :is-active="isActive(item)"
                        :tooltip="t(item.title)"
                    >
                        <Link :href="item.href">
                            <component :is="item.icon" />
                            <span>{{ t(item.title) }}</span>
                        </Link>
                    </SidebarMenuButton>
                </SidebarMenuItem>
            </SidebarMenu>
        </SidebarGroup>
    </template>
</template>
