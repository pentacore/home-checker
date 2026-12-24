<script setup lang="ts">
import { computed } from 'vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { formatMonth } from '@/composables/useFormat';
import { useMemberLabels } from '@/composables/useMemberLabels';
import { useTranslate } from '@/composables/useTranslate';
import {
    contributesUntil,
    contributionLines,
    mayLoseAccess,
} from '@/lib/members';
import type { MemberRow } from '@/lib/members';

/**
 * A member with their role and what they contribute, and a button for each change that the server would let through.
 */
const props = defineProps<{ member: MemberRow; disabled: boolean }>();

defineEmits<{
    edit: [];
    contribution: [];
    link: [];
    twoFactor: [];
    deactivate: [];
    reactivate: [];
}>();

const { t } = useTranslate();
const { roleLabel, lineText } = useMemberLabels();

/** The first part stands beside the role, and each change ahead of it on a line of its own. */
const lines = computed(() => {
    const { member } = props;

    if (member.is_payer) {
        // A contribution of theirs is dormant while they pay the bills.
        return [t('Pays the bills')];
    }

    return contributionLines(member).map(lineText);
});

const until = computed(() => contributesUntil(props.member));
</script>

<template>
    <li
        class="flex flex-col gap-3 rounded-lg border p-4 sm:flex-row sm:items-start sm:justify-between"
        :data-testid="`member-${member.id}`"
    >
        <div class="min-w-0 space-y-1">
            <p
                class="font-medium break-words"
                :class="{ 'text-muted-foreground': !member.active }"
            >
                {{ member.name }}
                <Badge
                    v-if="member.is_you"
                    variant="secondary"
                    class="ml-1 align-middle"
                >
                    {{ t('You') }}
                </Badge>
            </p>
            <template v-if="!member.active">
                <p class="text-sm break-words text-muted-foreground">
                    {{
                        t('Inactive since :month', {
                            month: formatMonth(member.deactivated_at ?? ''),
                        })
                    }}
                </p>
                <p
                    v-if="until"
                    class="text-sm break-words text-muted-foreground"
                >
                    {{
                        t('Contributes up to and including :month', {
                            month: formatMonth(until),
                        })
                    }}
                </p>
            </template>
            <template v-else>
                <p class="text-sm break-words text-muted-foreground">
                    {{ roleLabel(member.role) }} · {{ lines[0] }}
                </p>
                <p
                    v-for="line in lines.slice(1)"
                    :key="line"
                    class="text-sm break-words text-muted-foreground"
                >
                    {{ line }}
                </p>
            </template>
        </div>

        <div class="flex shrink-0 flex-wrap gap-2">
            <Button
                v-if="!member.active"
                type="button"
                variant="outline"
                size="sm"
                :disabled="disabled"
                @click="$emit('reactivate')"
            >
                {{ t('Reactivate') }}
            </Button>
            <template v-else>
                <Button
                    type="button"
                    variant="outline"
                    size="sm"
                    @click="$emit('edit')"
                >
                    {{ t('Edit') }}
                </Button>
                <Button
                    v-if="!member.is_payer"
                    type="button"
                    variant="outline"
                    size="sm"
                    @click="$emit('contribution')"
                >
                    {{ t('Contribution') }}
                </Button>
                <DropdownMenu v-if="!member.is_you">
                    <DropdownMenuTrigger as-child>
                        <Button
                            type="button"
                            variant="outline"
                            size="sm"
                            :disabled="disabled"
                            :aria-label="
                                t('More for :name', { name: member.name })
                            "
                        >
                            {{ t('More') }}
                        </Button>
                    </DropdownMenuTrigger>
                    <DropdownMenuContent align="end">
                        <DropdownMenuItem @select="$emit('link')">
                            {{ t('New password link') }}
                        </DropdownMenuItem>
                        <DropdownMenuItem
                            v-if="member.has_two_factor"
                            @select="$emit('twoFactor')"
                        >
                            {{ t('Remove two-factor login') }}
                        </DropdownMenuItem>
                        <DropdownMenuItem
                            v-if="mayLoseAccess(member)"
                            variant="destructive"
                            @select="$emit('deactivate')"
                        >
                            {{ t('Deactivate') }}
                        </DropdownMenuItem>
                    </DropdownMenuContent>
                </DropdownMenu>
            </template>
        </div>
    </li>
</template>
