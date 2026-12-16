<script setup lang="ts">
import { useTranslate } from "@/composables/useTranslate"
import type { HTMLAttributes } from "vue"
import { Loader2Icon } from "@lucide/vue"
import { cn } from "@/lib/utils"

const props = defineProps<{
  class?: HTMLAttributes["class"]
}>()

const { t } = useTranslate()
</script>

<template>
  <Loader2Icon
    role="status"
    :aria-label="t('Loading')"
    :class="cn('size-4 animate-spin', props.class)"
  />
</template>
