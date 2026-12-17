<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { nextTick, onBeforeUnmount, ref, watch } from 'vue';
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

/** The range the person asked for with the button, until the visit that carries it has finished. */
const requested = ref<{ from: string; to: string } | null>(null);
/** Said when the server did not take the range that was asked for and fell back to another. */
const notice = ref('');

const showProps = (): void => {
    from.value = props.from ?? '';
    to.value = props.to ?? '';
    error.value = '';
};

// A visit (a tab, Back) brings its own range in.
watch(() => [props.from, props.to], showProps);

// The fields show what the page has after every visit that has finished, not only when the range in the props changed: the
// server drops a range it cannot read (a month that is none, more than 240 months) and the page it lands on may have the very
// range that was there before, so nothing would change and the fields would keep the dropped one. A partial reload (the
// deferred figures arriving) is no visit of the page and leaves what is being typed alone.
const stopListening = router.on('finish', (event) => {
    const visit = event.detail.visit;

    if (visit.cancelled || visit.interrupted || visit.only.length > 0) {
        return;
    }

    void nextTick(() => {
        showProps();

        const asked = requested.value;
        requested.value = null;
        notice.value =
            asked !== null &&
            !(
                props.explicit &&
                props.from === asked.from &&
                props.to === asked.to
            )
                ? t(
                      'The range you asked for could not be used, so another range is shown.',
                  )
                : '';
    });
});

onBeforeUnmount(stopListening);

const apply = (): void => {
    if (!rangeIsOrdered(from.value, to.value)) {
        error.value = t('The last month must not be before the first month.');

        return;
    }

    error.value = '';
    notice.value = '';
    requested.value = { from: from.value, to: to.value };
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
        <p
            v-if="notice"
            class="text-sm text-amber-700 min-[30rem]:col-span-2 dark:text-amber-300"
            role="status"
            data-testid="range-fallback"
        >
            {{ notice }}
        </p>
    </form>
</template>
