<script setup lang="ts">
import { usePage } from '@inertiajs/vue3';
import { computed } from 'vue';

/** The running release, from the `version` prop; "dev" outside a released image. */
const page = usePage();
const label = computed(() => `${page.props.name} ${page.props.version}`);
</script>

<template>
    <!-- The sidebar cuts a long version (an image of a branch); the title reads it in full. -->
    <p
        v-if="page.props.version"
        data-test="app-version"
        :title="label"
        class="truncate px-2 text-center text-xs text-muted-foreground group-data-[collapsible=icon]:hidden"
    >
        {{ label }}
    </p>
</template>
