<script setup lang="ts">
import { router, useHttp } from '@inertiajs/vue3';
import { Plus, X } from '@lucide/vue';
import { ref, watch } from 'vue';
import ApiActionAlert from '@/components/ApiActionAlert.vue';
import TextField from '@/components/mortgage/TextField.vue';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { useApiAction } from '@/composables/useApiAction';
import { useTranslate } from '@/composables/useTranslate';
import { parseDecimalInput } from '@/lib/decimalInput';
import { hundredths, postBands, trimDecimal } from '@/lib/mortgage';
import type { Generation } from '@/lib/mortgage';
import { rememberSignIn } from '@/lib/signedOutPages';
import { store } from '@/routes/amortisation-rules';

/**
 * Adds a whole set of bands from a day on. The API takes one band at a time and the rules in force on a day are every
 * band of its latest day, so this takes the day, where the rules come from and the list of bands, and posts them one
 * after the other. The band from 0 % goes last: if one is refused half-way, the bands saved so far are kept and the
 * set stays flagged as incomplete (nothing is silently required at 0 %) until the rest are added.
 */
const props = defineProps<{
    generations: Generation[];
    today: string;
}>();

const open = defineModel<boolean>('open', { required: true });

const { t } = useTranslate();
const { message, run, clear } = useApiAction();

type Row = { key: number; edge: string; percent: string };

let nextKey = 1;

const day = ref('');
const source = ref('');
const rows = ref<Row[]>([]);
const errors = ref<Record<string, string>>({});
const saving = ref(false);
const partial = ref<string | null>(null);

const form = useHttp({});

const row = (edge = '', percent = ''): Row => ({
    key: nextKey++,
    edge,
    percent,
});

// The form starts from the set in force, which is what a change in the law is usually a small edit of.
watch(open, (isOpen) => {
    if (!isOpen) {
        return;
    }

    const base = props.generations.find(
        (generation) => generation.state === 'in_force',
    );

    day.value = props.today;
    source.value = '';
    rows.value = base
        ? base.bands.map((band) =>
              row(
                  trimDecimal(band.ltv_over_percent),
                  trimDecimal(band.required_percent),
              ),
          )
        : [row('0', '0')];
    errors.value = {};
    partial.value = null;
    form.clearErrors();
    clear();
});

const limits = { whole: 3, decimals: 2 };

const inRange = (value: string): boolean => hundredths(value) <= 10000;

function save(): void {
    const found: Record<string, string> = {};
    const bands: {
        key: number;
        ltv_over_percent: string;
        required_percent: string;
    }[] = [];
    const percentError = t(
        'Enter a percent like 70 or 1,5, from 0 to 100 with at most 2 decimals.',
    );

    if (!/^\d{4}-\d{2}-\d{2}$/.test(day.value)) {
        found.day = t('Choose a date.');
    }

    if (source.value.trim() === '') {
        found.source = t('Say where the rules come from.');
    }

    for (const entry of rows.value) {
        const edge = parseDecimalInput(entry.edge, limits);
        const percent = parseDecimalInput(entry.percent, limits);

        if (edge === null || !inRange(edge)) {
            found[`edge-${entry.key}`] = percentError;
        }

        if (percent === null || !inRange(percent)) {
            found[`percent-${entry.key}`] = percentError;
        }

        if (edge !== null && percent !== null) {
            bands.push({
                key: entry.key,
                ltv_over_percent: edge,
                required_percent: percent,
            });
        }
    }

    if (rows.value.length === 0) {
        found.bands = t('Add at least one band.');
    } else if (Object.keys(found).length === 0) {
        const edges = bands.map((band) => hundredths(band.ltv_over_percent));

        if (new Set(edges).size !== edges.length) {
            found.bands = t('Each band needs its own edge.');
        } else if (!edges.includes(0)) {
            found.bands = t(
                'Add a band that starts at 0 %: it covers every loan to value that no higher band covers.',
            );
        }
    }

    errors.value = found;

    if (Object.keys(found).length > 0) {
        return;
    }

    void send(bands);
}

async function send(
    bands: {
        key: number;
        ltv_over_percent: string;
        required_percent: string;
    }[],
): Promise<void> {
    const total = bands.length;
    const savedKeys = new Set<number>();
    const signIn = rememberSignIn();

    saving.value = true;
    partial.value = null;

    try {
        const result = await postBands(bands, (band) =>
            run(
                () =>
                    form
                        .transform(() => ({
                            valid_from: day.value,
                            ltv_over_percent: band.ltv_over_percent,
                            required_percent: band.required_percent,
                            source: source.value.trim(),
                        }))
                        .submit(store()),
                {
                    fields: ['valid_from', 'source'],
                    onSuccess: () => savedKeys.add(band.key),
                },
            ),
        );

        if (!signIn.isDrawn()) {
            return;
        }

        if (!result.failed) {
            open.value = false;
            router.reload();

            return;
        }

        // What was saved stays saved; a second try posts only what is left.
        rows.value = rows.value.filter((entry) => !savedKeys.has(entry.key));

        if (result.saved > 0) {
            partial.value = t(
                ':saved of :total bands were saved and the rest were not. The rules from this day are incomplete until the rest are added, and the requirement flags it. Fix what is refused and save again to add the rest.',
                { saved: result.saved, total },
            );

            // After another sign-in the message says to load the page again.
            if (signIn.isSame()) {
                router.reload({ only: ['rules', 'amortisation'] });
            }
        }
    } finally {
        saving.value = false;
    }
}

const fieldError = (name: string): string | undefined =>
    errors.value[name] ||
    (name === 'day'
        ? (form.errors as Record<string, string | undefined>).valid_from
        : undefined) ||
    (name === 'source'
        ? (form.errors as Record<string, string | undefined>).source
        : undefined);
</script>

<template>
    <Dialog v-model:open="open">
        <DialogContent class="max-h-[calc(100dvh-2rem)] overflow-y-auto">
            <form class="space-y-5" @submit.prevent="save">
                <DialogHeader>
                    <DialogTitle>{{ t('Add new rules') }}</DialogTitle>
                    <DialogDescription>
                        {{
                            t(
                                'A change in the rules is a whole set of bands from a day on. List every band, including the one from 0 %: the set replaces the one before it from that day.',
                            )
                        }}
                    </DialogDescription>
                </DialogHeader>

                <Alert>
                    <AlertDescription>
                        {{
                            t(
                                'The bands are saved one at a time. If one is refused, the ones before it are kept and the set is flagged as incomplete until you add the rest.',
                            )
                        }}
                    </AlertDescription>
                </Alert>

                <ApiActionAlert :message="message" />
                <Alert
                    v-if="partial"
                    variant="destructive"
                    role="alert"
                    data-testid="partial-generation"
                >
                    <AlertDescription class="break-words">{{
                        partial
                    }}</AlertDescription>
                </Alert>

                <div class="grid gap-4 sm:grid-cols-2">
                    <TextField
                        id="generation-day"
                        v-model="day"
                        type="date"
                        :label="t('Valid from')"
                        :error="fieldError('day')"
                    />
                    <TextField
                        id="generation-source"
                        v-model="source"
                        :label="t('Where the rules come from')"
                        :error="fieldError('source')"
                    />
                </div>

                <fieldset class="space-y-3">
                    <legend class="text-sm font-medium">
                        {{ t('Bands') }}
                    </legend>
                    <div
                        v-for="(entry, index) in rows"
                        :key="entry.key"
                        class="grid grid-cols-[1fr_1fr_auto] items-start gap-2"
                        data-testid="band-row"
                    >
                        <TextField
                            :id="`band-edge-${entry.key}`"
                            v-model="entry.edge"
                            inputmode="decimal"
                            :label="t('Above loan to value (%)')"
                            :error="fieldError(`edge-${entry.key}`)"
                        />
                        <TextField
                            :id="`band-percent-${entry.key}`"
                            v-model="entry.percent"
                            inputmode="decimal"
                            :label="t('Amortise each year (%)')"
                            :error="fieldError(`percent-${entry.key}`)"
                        />
                        <Button
                            type="button"
                            size="icon"
                            variant="ghost"
                            class="mt-6"
                            :aria-label="
                                t('Remove band :number', { number: index + 1 })
                            "
                            @click="
                                rows = rows.filter(
                                    (other) => other.key !== entry.key,
                                )
                            "
                        >
                            <X />
                        </Button>
                    </div>
                    <p
                        v-if="errors.bands"
                        class="text-sm text-red-600 dark:text-red-500"
                        role="alert"
                    >
                        {{ errors.bands }}
                    </p>
                    <Button
                        type="button"
                        size="sm"
                        variant="outline"
                        data-testid="add-band"
                        @click="rows.push(row())"
                    >
                        <Plus />
                        {{ t('Add a band') }}
                    </Button>
                </fieldset>

                <DialogFooter>
                    <Button
                        type="submit"
                        :disabled="saving || form.processing"
                        data-testid="save-generation"
                    >
                        {{ t('Save the rules') }}
                    </Button>
                </DialogFooter>
            </form>
        </DialogContent>
    </Dialog>
</template>
