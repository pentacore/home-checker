<script setup lang="ts">
import NoticeBanner from '@/components/members/NoticeBanner.vue';
import AppLayout from '@/layouts/app/AppSidebarLayout.vue';
import type { BreadcrumbItem } from '@/types';

const { breadcrumbs = [] } = defineProps<{
    breadcrumbs?: BreadcrumbItem[];
}>();
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <NoticeBanner />
        <slot />
    </AppLayout>
</template>
