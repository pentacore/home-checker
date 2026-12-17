<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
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
import type { NavItem } from '@/types';

const mainNavItems: NavItem[] = [
    {
        title: 'Home',
        href: dashboard(),
        icon: House,
    },
    {
        title: 'Months',
        href: monthPages(),
        icon: CalendarDays,
        matchPrefix: '/months',
    },
    {
        title: 'Ledger',
        href: ledgerPages(),
        icon: HandCoins,
        matchPrefix: '/ledger',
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
    {
        title: 'History',
        href: historyPages(),
        icon: History,
        matchPrefix: '/history',
    },
    {
        title: 'Statistics',
        href: statisticsPages(),
        icon: ChartColumn,
        matchPrefix: '/statistics',
    },
    {
        title: 'Settings',
        href: editProfile(),
        icon: Settings,
        matchPrefix: '/settings',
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

        <SidebarContent>
            <NavMain :items="mainNavItems" />
        </SidebarContent>

        <SidebarFooter>
            <NavUser />
        </SidebarFooter>
    </Sidebar>
    <slot />
</template>
