<script setup lang="ts">
import { Link, usePage } from '@inertiajs/vue3';
import {
    CalendarDays,
    ChartColumn,
    FileText,
    HandCoins,
    History,
    House,
    Landmark,
    Receipt,
    Settings,
    TrendingUp,
    Zap,
} from '@lucide/vue';
import { computed } from 'vue';
import AppLogo from '@/components/AppLogo.vue';
import NavMain from '@/components/NavMain.vue';
import NavUser from '@/components/NavUser.vue';
import {
    Sidebar,
    SidebarContent,
    SidebarFooter,
    SidebarHeader,
    SidebarMenu,
    SidebarMenuButton,
    SidebarMenuItem,
    SidebarSeparator,
} from '@/components/ui/sidebar';
import { dashboard } from '@/routes';
import { index as costPages } from '@/routes/cost-pages';
import { index as forecastPages } from '@/routes/forecast-pages';
import { index as historyPages } from '@/routes/history-pages';
import { index as invoicePages } from '@/routes/invoice-pages';
import { index as ledgerPages } from '@/routes/ledger-pages';
import { index as monthPages } from '@/routes/month-pages';
import { index as mortgagePages } from '@/routes/mortgage-pages';
import { edit as editProfile } from '@/routes/profile';
import { index as statisticsPages } from '@/routes/statistics-pages';
import { index as utilityPages } from '@/routes/utility-pages';
import type { NavItem, NavSection } from '@/types';

const page = usePage();

const home: NavItem = {
    title: 'Home',
    href: dashboard(),
    icon: House,
};

const ledger: NavItem = {
    title: 'Ledger',
    href: ledgerPages(),
    icon: HandCoins,
    matchPrefix: '/ledger',
};

const managerSections: NavSection[] = [
    { title: null, items: [home] },
    {
        title: 'Household',
        items: [
            {
                title: 'Months',
                href: monthPages(),
                icon: CalendarDays,
                matchPrefix: '/months',
            },
            {
                title: 'Costs',
                href: costPages(),
                icon: Receipt,
                matchPrefix: '/costs',
            },
            {
                title: 'Utilities',
                href: utilityPages(),
                icon: Zap,
                matchPrefix: '/utilities',
            },
            {
                title: 'Invoices',
                href: invoicePages(),
                icon: FileText,
                matchPrefix: '/invoices',
            },
            ledger,
        ],
    },
    {
        title: 'Planning',
        items: [
            {
                title: 'Forecast',
                href: forecastPages(),
                icon: TrendingUp,
                matchPrefix: '/forecast',
            },
            {
                title: 'Mortgage',
                href: mortgagePages(),
                icon: Landmark,
                matchPrefix: '/mortgage',
            },
        ],
    },
    {
        title: 'Follow-up',
        items: [
            {
                title: 'Statistics',
                href: statisticsPages(),
                icon: ChartColumn,
                matchPrefix: '/statistics',
            },
            {
                title: 'History',
                href: historyPages(),
                icon: History,
                matchPrefix: '/history',
            },
        ],
    },
];

/** The pages a contributor may open; the server refuses every other one. */
const contributorSections: NavSection[] = [
    { title: null, items: [home, ledger] },
];

const mainSections = computed(() =>
    page.props.auth.user.role === 'manager'
        ? managerSections
        : contributorSections,
);

// Apart from the others: it sits at the bottom of the sidebar.
const bottomSections: NavSection[] = [
    {
        title: null,
        items: [
            {
                title: 'Settings',
                href: editProfile(),
                icon: Settings,
                matchPrefix: '/settings',
            },
        ],
    },
];
</script>

<template>
    <Sidebar collapsible="icon" variant="inset">
        <SidebarHeader>
            <SidebarMenu>
                <SidebarMenuItem>
                    <SidebarMenuButton size="lg" as-child>
                        <Link :href="dashboard()">
                            <AppLogo />
                        </Link>
                    </SidebarMenuButton>
                </SidebarMenuItem>
            </SidebarMenu>
        </SidebarHeader>

        <!-- Collapsed too it scrolls when the window is too short, without a bar, which would take half of the width. -->
        <SidebarContent
            class="group-data-[collapsible=icon]:[scrollbar-width:none] group-data-[collapsible=icon]:overflow-y-auto"
        >
            <NavMain :sections="mainSections" />
            <div class="mt-auto flex flex-col gap-2">
                <SidebarSeparator
                    class="hidden group-data-[collapsible=icon]:block data-[orientation=horizontal]:w-auto"
                />
                <NavMain :sections="bottomSections" />
            </div>
        </SidebarContent>

        <SidebarFooter>
            <NavUser />
        </SidebarFooter>
    </Sidebar>
    <slot />
</template>
