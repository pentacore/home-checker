<script setup lang="ts">
import { router, useHttp } from '@inertiajs/vue3';
import { Plus } from '@lucide/vue';
import { computed, ref, watch } from 'vue';
import ApiActionAlert from '@/components/ApiActionAlert.vue';
import AssumptionRowFields from '@/components/mortgage/AssumptionRowFields.vue';
import TextField from '@/components/mortgage/TextField.vue';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Badge } from '@/components/ui/badge';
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
import {
    assumptionErrorKeys,
    assumptionsFromRows,
    rowErrorsFrom,
    rowsFromAssumptions,
} from '@/lib/mortgage';
import type {
    AssumptionKind,
    AssumptionRow,
    RowProblems,
    StoredAssumption,
} from '@/lib/mortgage';
import { store, update } from '@/routes/mortgage-scenarios';
import type {
    MortgagePartResource,
    MortgageScenarioResource,
} from '@/typefinder/resources';

/**
 * Creates a scenario, or edits one: its name, its note and its what-ifs, one row for each, by type. The what-ifs are
 * replaced as a whole when it is saved. The baseline is the scenario the forecast follows, so its what-ifs change the
 * planned Loan line of the open months; it cannot be deleted.
 */
const props = defineProps<{
    /** The scenario to edit, or null to create one. */
    scenario: MortgageScenarioResource | null;
    parts: MortgagePartResource[];
    currency: string;
    currentMonth: string;
}>();

const open = defineModel<boolean>('open', { required: true });

const { t } = useTranslate();
const { message, run, clear } = useApiAction();

let nextKey = 1;

const name = ref('');
const note = ref('');
const rows = ref<AssumptionRow[]>([]);
const problems = ref<RowProblems>({});
const nameError = ref('');

const form = useHttp({});

watch(open, (isOpen) => {
    if (!isOpen) {
        return;
    }

    name.value = props.scenario?.name ?? '';
    note.value = props.scenario?.note ?? '';
    rows.value = rowsFromAssumptions(
        (props.scenario?.assumptions ?? []) as StoredAssumption[],
        props.currency,
        () => nextKey++,
    );
    problems.value = {};
    nameError.value = '';
    form.clearErrors();
    clear();
});

const firstPart = (): string =>
    props.parts[0] ? String(props.parts[0].id) : 'all';

function addRow(type: AssumptionKind): void {
    rows.value.push({
        key: nextKey++,
        type,
        part:
            type === 'rate_change' || type === 'valuation'
                ? 'all'
                : firstPart(),
        month: props.currentMonth,
        mode: type === 'rate_change' ? 'rate' : 'amount',
        value: '',
    });
}

function save(): void {
    nameError.value =
        name.value.trim() === '' ? t('Give the scenario a name.') : '';

    const result = assumptionsFromRows(rows.value, props.currency);

    problems.value = result.ok ? {} : result.problems;

    if (nameError.value !== '' || !result.ok) {
        return;
    }

    const assumptions = result.assumptions;

    void run(
        () =>
            form
                .transform(() => ({
                    name: name.value.trim(),
                    note: note.value.trim() === '' ? null : note.value.trim(),
                    assumptions,
                }))
                .submit(
                    props.scenario === null
                        ? store()
                        : update({ scenario: props.scenario }),
                ),
        {
            fields: [
                'name',
                'note',
                ...assumptionErrorKeys(assumptions.length),
            ],
            onSuccess: () => {
                open.value = false;
                router.reload();
            },
        },
    );
}

/** What the API refused about a what-if, on the row it belongs to, the field named in words. */
const serverRowErrors = computed(() =>
    rowErrorsFrom(form.errors as Record<string, string | undefined>, {
        part: t('Loan part'),
        month: t('Month'),
        value: t('Value'),
        other: t('What-if'),
    }),
);

const kinds: { type: AssumptionKind; label: () => string }[] = [
    { type: 'rate_change', label: () => t('A rate change') },
    { type: 'amortisation_change', label: () => t('An amortisation change') },
    { type: 'lump_sum', label: () => t('A lump sum') },
    { type: 'valuation', label: () => t('The value of the home') },
];
</script>

<template>
    <Dialog v-model:open="open">
        <DialogContent
            class="max-h-[calc(100dvh-2rem)] overflow-y-auto sm:max-w-2xl"
        >
            <form class="min-w-0 space-y-5" @submit.prevent="save">
                <DialogHeader>
                    <DialogTitle class="break-words">
                        {{
                            scenario === null
                                ? t('New scenario')
                                : t('Edit :name', { name: scenario.name })
                        }}
                    </DialogTitle>
                    <DialogDescription>
                        {{
                            t(
                                'A scenario is a what-if over the mortgage: a different rate, a different amortisation, a lump sum or another value of the home. Nothing is stored about the future; the months are calculated from the loan parts and these what-ifs.',
                            )
                        }}
                    </DialogDescription>
                </DialogHeader>

                <Alert v-if="scenario?.is_baseline" data-testid="baseline-note">
                    <AlertDescription>
                        <Badge variant="outline" class="mr-2">{{
                            t('Baseline')
                        }}</Badge>
                        {{
                            t(
                                'The baseline is the scenario the forecast follows. Its what-ifs change the planned Loan line of the open months; a month you have closed keeps its line.',
                            )
                        }}
                    </AlertDescription>
                </Alert>

                <ApiActionAlert :message="message" />

                <div class="grid gap-4 sm:grid-cols-2">
                    <TextField
                        id="scenario-name"
                        v-model="name"
                        :label="t('Name')"
                        :error="
                            nameError ||
                            (form.errors as Record<string, string | undefined>)
                                .name
                        "
                    />
                    <TextField
                        id="scenario-note"
                        v-model="note"
                        :label="t('Note')"
                        :error="
                            (form.errors as Record<string, string | undefined>)
                                .note
                        "
                    />
                </div>

                <fieldset class="min-w-0 space-y-3">
                    <legend class="text-sm font-medium">
                        {{ t('What-ifs') }}
                    </legend>
                    <p
                        v-if="rows.length === 0"
                        class="text-sm text-muted-foreground"
                        data-testid="no-assumptions"
                    >
                        {{
                            t(
                                'No what-ifs: this scenario is the same as the loan parts as they are.',
                            )
                        }}
                    </p>
                    <AssumptionRowFields
                        v-for="(row, index) in rows"
                        :key="row.key"
                        :model-value="row"
                        :parts="parts"
                        :currency="currency"
                        :index="index"
                        :problems="problems[row.key]"
                        :server-errors="serverRowErrors[index]"
                        @remove="rows.splice(index, 1)"
                    />
                    <div class="flex flex-wrap gap-2">
                        <Button
                            v-for="kind in kinds"
                            :key="kind.type"
                            type="button"
                            size="sm"
                            variant="outline"
                            :data-testid="`add-${kind.type}`"
                            @click="addRow(kind.type)"
                        >
                            <Plus />
                            {{ kind.label() }}
                        </Button>
                    </div>
                </fieldset>

                <DialogFooter>
                    <Button
                        type="submit"
                        :disabled="form.processing"
                        data-testid="save-scenario"
                    >
                        {{
                            scenario === null
                                ? t('Create the scenario')
                                : t('Save')
                        }}
                    </Button>
                </DialogFooter>
            </form>
        </DialogContent>
    </Dialog>
</template>
