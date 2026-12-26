<script setup lang="ts">
import { Link, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';
import Heading from '@/components/Heading.vue';
import { Button } from '@/components/ui/button';
import { Separator } from '@/components/ui/separator';
import { useCurrentUrl } from '@/composables/useCurrentUrl';
import { useTranslate } from '@/composables/useTranslate';
import { toUrl } from '@/lib/utils';
import { index as apiTokens } from '@/routes/api-tokens';
import { edit as editAppearance } from '@/routes/appearance';
import { edit as editCategories } from '@/routes/category-settings';
import { edit as editHousehold } from '@/routes/household-settings';
import { index as members } from '@/routes/member-settings';
import { edit as editProfile } from '@/routes/profile';
import { edit as editSecurity } from '@/routes/security';
import type { NavItem } from '@/types';

const { t } = useTranslate();

const page = usePage();

/** The household, its categories and its members are for managers; a contributor's request for them is refused. */
const managerNavItems: NavItem[] = [
    {
        title: 'Household',
        href: editHousehold(),
    },
    {
        title: 'Categories',
        href: editCategories(),
    },
    {
        title: 'Members',
        href: members(),
    },
];

const sidebarNavItems = computed((): NavItem[] => [
    {
        title: 'Profile',
        href: editProfile(),
    },
    ...(page.props.auth.user.role === 'manager' ? managerNavItems : []),
    {
        title: 'Security',
        href: editSecurity(),
    },
    {
        title: 'API tokens',
        href: apiTokens(),
    },
    {
        title: 'Appearance',
        href: editAppearance(),
    },
]);

const { isCurrentOrParentUrl } = useCurrentUrl();
</script>

<template>
    <div class="px-4 py-6">
        <Heading
            :title="t('Settings')"
            :description="t('Manage your profile and account settings')"
        />

        <div class="flex flex-col lg:flex-row lg:space-x-12">
            <aside class="w-full max-w-xl lg:w-48">
                <nav
                    class="flex flex-col space-y-1 space-x-0"
                    :aria-label="t('Settings')"
                >
                    <Button
                        v-for="item in sidebarNavItems"
                        :key="toUrl(item.href)"
                        variant="ghost"
                        :class="[
                            'w-full justify-start',
                            { 'bg-muted': isCurrentOrParentUrl(item.href) },
                        ]"
                        as-child
                    >
                        <Link :href="item.href">
                            <component :is="item.icon" class="h-4 w-4" />
                            {{ t(item.title) }}
                        </Link>
                    </Button>
                </nav>
            </aside>

            <Separator class="my-6 lg:hidden" />

            <div class="flex-1 md:max-w-2xl">
                <section class="max-w-xl space-y-12">
                    <slot />
                </section>
            </div>
        </div>
    </div>
</template>
