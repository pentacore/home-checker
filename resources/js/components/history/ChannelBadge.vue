<script setup lang="ts">
import { Badge } from '@/components/ui/badge';
import { useAuditLabels } from '@/composables/useAuditLabels';

/**
 * Where a change came from: a signed-in browser session, an API call with a token, an MCP tool call, or the console.
 */
defineProps<{
    channel: string;
}>();

const { channelLabel } = useAuditLabels();
</script>

<template>
    <Badge
        :variant="channel === 'web' ? 'secondary' : 'outline'"
        :data-channel="channel"
        data-testid="audit-channel"
    >
        {{ channelLabel(channel) }}
    </Badge>
</template>
