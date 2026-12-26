<script setup lang="ts">
import { Ellipsis } from '@lucide/vue';
import { Button } from '@/components/ui/button';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { useTranslate } from '@/composables/useTranslate';

/** What can be changed of one loan, in a menu, as it is seldom done. */
defineProps<{
    name: string;
    /** Not for the only loan of a debt. */
    canRemove: boolean;
}>();

defineEmits<{ terms: []; rename: []; remove: [] }>();

const { t } = useTranslate();
</script>

<template>
    <DropdownMenu>
        <DropdownMenuTrigger as-child>
            <Button
                type="button"
                variant="ghost"
                size="icon-sm"
                :aria-label="t('More for :name', { name })"
                data-testid="loan-actions"
            >
                <Ellipsis />
            </Button>
        </DropdownMenuTrigger>
        <DropdownMenuContent align="end">
            <DropdownMenuItem data-testid="loan-terms" @select="$emit('terms')">
                {{ t('New interest or lowest amount') }}
            </DropdownMenuItem>
            <DropdownMenuItem
                data-testid="loan-rename"
                @select="$emit('rename')"
            >
                {{ t('Rename') }}
            </DropdownMenuItem>
            <DropdownMenuItem
                v-if="canRemove"
                variant="destructive"
                data-testid="loan-remove"
                @select="$emit('remove')"
            >
                {{ t('Delete') }}
            </DropdownMenuItem>
        </DropdownMenuContent>
    </DropdownMenu>
</template>
