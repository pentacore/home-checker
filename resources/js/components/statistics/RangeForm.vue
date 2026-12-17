<script setup lang="ts">
import { ref, watch } from 'vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useTranslate } from '@/composables/useTranslate';
import { rangeIsOrdered } from '@/lib/statistics';

/**
 * The months a statistic reads, as two month fields and a button. The range is applied when the person asks for it
 * (not on every keystroke, since a half-typed month is no month), and only when it does not run backwards. A browser
 * without a month picker shows a text field, where `YYYY-MM` is typed.
 */
const props = defineProps<{
    from: string | null;
    to: string | null;
    /** Whether the range in force was asked for (it is in the address) and so can be cleared. */
    explicit: boolean;
}>();

const emit = defineEmits<{
    apply: [from: string, to: string];
    reset: [];
}>();

const { t } = useTranslate();

const from = ref(props.from ?? '');
const to = ref(props.to ?? '');
const error = ref('');

// A visit (a tab, Back) brings its own range in.
watch(
    () => [props.from, props.to],
    () => {
        from.value = props.from ?? '';
        to.value = props.to ?? '';
        error.value = '';
    },
);

const apply = (): void => {
    if (!rangeIsOrdered(from.value, to.value)) {
        error.value = t('The last month must not be before the first month.');

        return;
    }

    error.value = '';
    emit('apply', from.value, to.value);
};
</script>

<template>
    <form
        class="grid grid-cols-1 gap-3 min-[30rem]:grid-cols-2 sm:flex sm:flex-wrap sm:items-end"
        data-testid="range-form"
        novalidate
        @submit.prevent="apply"
    >
        <div class="grid min-w-0 gap-2">
            <Label for="statistics-from">{{ t('From month') }}</Label>
            <Input
                id="statistics-from"
                v-model="from"
                type="month"
                placeholder="2026-01"
                autocomplete="off"
                :max="to || undefined"
            />
        </div>
        <div class="grid min-w-0 gap-2">
            <Label for="statistics-to">{{ t('To month') }}</Label>
            <Input
                id="statistics-to"
                v-model="to"
                type="month"
                placeholder="2026-12"
                autocomplete="off"
                :min="from || undefined"
            />
        </div>
        <div class="flex flex-wrap gap-2 min-[30rem]:col-span-2 sm:col-span-1">
            <Button type="submit" size="sm" data-testid="apply-range">
                {{ t('Show') }}
            </Button>
            <Button
                v-if="explicit"
                type="button"
                variant="outline"
                size="sm"
                data-testid="reset-range"
                @click="emit('reset')"
            >
                {{ t('Default range') }}
            </Button>
        </div>
        <InputError class="min-[30rem]:col-span-2" :message="error" />
    </form>
</template>
