<script setup lang="ts">
import { computed } from 'vue';
import { Badge } from '@/components/ui/badge';
import { useTranslate } from '@/composables/useTranslate';
import type { MonthResource } from '@/typefinder/resources';

const props = defineProps<{
    status: MonthResource['status'];
}>();

const { t } = useTranslate();

const label = computed(
    () =>
        ({
            planned: t('Planned'),
            open: t('Open'),
            closed: t('Closed'),
        })[props.status],
);
</script>

<template>
    <Badge
        :variant="
            status === 'open'
                ? 'default'
                : status === 'closed'
                  ? 'secondary'
                  : 'outline'
        "
        data-testid="month-status"
    >
        {{ label }}
    </Badge>
</template>
