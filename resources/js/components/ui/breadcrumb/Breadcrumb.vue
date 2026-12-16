<script lang="ts" setup>
import { useTranslate } from "@/composables/useTranslate"
import type { HTMLAttributes } from "vue"

const props = defineProps<{
  class?: HTMLAttributes["class"]
}>()

const { t } = useTranslate()
</script>

<template>
  <nav
    :aria-label="t('Breadcrumb')"
    data-slot="breadcrumb"
    :class="props.class"
  >
    <slot />
  </nav>
</template>
