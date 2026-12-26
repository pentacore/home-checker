<script setup lang="ts">
import InputError from '@/components/InputError.vue';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import type { ShareSplit } from '@/composables/useShareSplit';
import { useTranslate } from '@/composables/useTranslate';
import { partyKey } from '@/lib/ledger';

/** How an expense is split, and what each holds, with a line that says whether the shares add up. */
const props = defineProps<{
    /** The start of the ids. */
    id: string;
    split: ShareSplit;
    errors: { split?: string; shares?: string };
}>();

const { t } = useTranslate();

// The refs of the split are the form's own: taken out here, the template reads and writes them as such.
const { mode, included, texts, choices, check, checkText, equalTexts } =
    props.split;
</script>

<template>
    <div class="grid grid-cols-1 gap-2">
        <Label :for="`${id}-split`">{{ t('Split') }}</Label>
        <Select v-model="mode">
            <SelectTrigger
                :id="`${id}-split`"
                class="w-full *:data-[slot=select-value]:min-w-0 *:data-[slot=select-value]:overflow-hidden"
                :aria-invalid="errors.split ? 'true' : undefined"
                :aria-describedby="
                    errors.split ? `${id}-split-error` : undefined
                "
            >
                <SelectValue />
            </SelectTrigger>
            <SelectContent>
                <SelectItem value="equal">
                    {{ t('Equally') }}
                </SelectItem>
                <SelectItem value="amounts">
                    {{ t('By amount') }}
                </SelectItem>
                <SelectItem value="percentages">
                    {{ t('By percentage') }}
                </SelectItem>
            </SelectContent>
        </Select>
        <InputError :id="`${id}-split-error`" :message="errors.split" />
    </div>

    <fieldset
        class="grid grid-cols-1 gap-2"
        :aria-describedby="errors.shares ? `${id}-shares-error` : undefined"
        data-testid="shares"
    >
        <legend class="mb-2 text-sm font-medium">
            {{
                mode === 'equal'
                    ? t('Who shares it')
                    : mode === 'amounts'
                      ? t('Amount for each')
                      : t('Percentage for each')
            }}
        </legend>
        <div
            v-for="(party, index) in choices"
            :key="partyKey(party)"
            class="flex items-center gap-3"
            :data-share="party.name"
        >
            <template v-if="mode === 'equal'">
                <Checkbox
                    :id="`${id}-share-${index}`"
                    :model-value="included[partyKey(party)] === true"
                    @update:model-value="
                        included[partyKey(party)] = $event === true
                    "
                />
                <Label
                    :for="`${id}-share-${index}`"
                    class="min-w-0 flex-1 font-normal break-words"
                >
                    {{ party.name }}
                </Label>
                <span
                    v-if="equalTexts[partyKey(party)] !== undefined"
                    class="text-sm whitespace-nowrap text-muted-foreground"
                >
                    {{ equalTexts[partyKey(party)] }}
                </span>
            </template>
            <template v-else>
                <Label
                    :for="`${id}-share-${index}`"
                    class="min-w-0 flex-1 font-normal break-words"
                >
                    {{ party.name }}
                </Label>
                <Input
                    :id="`${id}-share-${index}`"
                    v-model="texts[partyKey(party)]"
                    inputmode="decimal"
                    autocomplete="off"
                    class="w-28 text-right"
                    :placeholder="mode === 'amounts' ? '0' : '0 %'"
                />
            </template>
        </div>
        <p
            class="text-sm"
            :class="
                check.status === 'ok'
                    ? 'text-emerald-700 dark:text-emerald-300'
                    : 'text-muted-foreground'
            "
            role="status"
            :data-status="check.status"
            data-testid="share-check"
        >
            {{ checkText }}
        </p>
        <InputError :id="`${id}-shares-error`" :message="errors.shares" />
    </fieldset>
</template>
