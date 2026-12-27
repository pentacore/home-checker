<script setup lang="ts">
import { CalendarClock, Landmark, Pencil, Plus, Trash2 } from '@lucide/vue';
import { computed, ref } from 'vue';
import DeleteDialog from '@/components/costs/DeleteDialog.vue';
import ActualsDialog from '@/components/mortgage/ActualsDialog.vue';
import PartDialog from '@/components/mortgage/PartDialog.vue';
import TermDialog from '@/components/mortgage/TermDialog.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    formatDate,
    formatDecimal,
    formatMoney,
    formatMonth,
} from '@/composables/useFormat';
import { useTranslate } from '@/composables/useTranslate';
import { monthOf } from '@/lib/costs';
import { bindingState } from '@/lib/mortgage';
import type { MortgagePageProps } from '@/lib/mortgage';
import { destroy as destroyTerm } from '@/routes/mortgage-part-terms';
import { destroy } from '@/routes/mortgage-parts';
import type {
    MortgagePartResource,
    MortgagePartTermResource,
} from '@/typefinder/resources';

/**
 * The loan parts of the mortgage, with what is left to pay in all: each with what is left on it at the start of this
 * month (a dash before it opens) and what is paid off so far, its balance at the start, the rate and amortisation in force, the end of
 * its rate binding (flagged within six months) and its term history. Terms and bank figures are added, never edited;
 * a part is changed by adding a term, and deleted only before the bank has reported figures for it.
 */
const props = defineProps<{
    parts: MortgagePartResource[];
    remaining: MortgagePageProps['remaining'];
    currency: string;
    today: string;
    currentMonth: string;
}>();

const { t } = useTranslate();

const editing = ref<MortgagePartResource | null>(null);
const partOpen = ref(false);
const termPart = ref<MortgagePartResource | null>(null);
const termOpen = ref(false);
const actualsPart = ref<MortgagePartResource | null>(null);
const actualsOpen = ref(false);
const deletePart = ref<MortgagePartResource | null>(null);
const deletePartOpen = ref(false);
const deleteTerm = ref<MortgagePartTermResource | null>(null);
const deleteTermOpen = ref(false);

const states = computed(() =>
    Object.fromEntries(
        props.parts.map((part) => [
            part.id,
            bindingState(part.rate_binding_ends_on, props.today),
        ]),
    ),
);

/** What is left on each part that has opened, and what is paid off of what it opened with. */
const balances = computed(() => {
    const left = new Map(
        props.remaining?.parts.map((row) => [row.part_id, row.balance]),
    );

    return Object.fromEntries(
        props.parts.flatMap((part) => {
            const balance = left.get(part.id);

            return balance
                ? [
                      [
                          part.id,
                          {
                              left: balance,
                              paidOff: {
                                  ...balance,
                                  minor:
                                      part.opening_balance.minor -
                                      balance.minor,
                              },
                          },
                      ],
                  ]
                : [];
        }),
    );
});

function addPart(): void {
    editing.value = null;
    partOpen.value = true;
}

function editPart(part: MortgagePartResource): void {
    editing.value = part;
    partOpen.value = true;
}

function addTerm(part: MortgagePartResource): void {
    termPart.value = part;
    termOpen.value = true;
}

function bankFigures(part: MortgagePartResource): void {
    actualsPart.value = part;
    actualsOpen.value = true;
}

function askDeletePart(part: MortgagePartResource): void {
    deletePart.value = part;
    deletePartOpen.value = true;
}

function askDeleteTerm(term: MortgagePartTermResource): void {
    deleteTerm.value = term;
    deleteTermOpen.value = true;
}

/** A term that starts after this month cannot have been used by a stored month, so it can be taken away. */
const isFuture = (term: MortgagePartTermResource): boolean =>
    monthOf(term.valid_from) > props.currentMonth;

/** The first term of a part is what the part was opened with: the API refuses to delete it, so it has no button. */
const canDeleteTerm = (
    part: MortgagePartResource,
    term: MortgagePartTermResource,
): boolean =>
    isFuture(term) &&
    part.terms.some((other) => other.valid_from < term.valid_from);
</script>

<template>
    <section class="space-y-4 rounded-xl border p-4" data-testid="parts-panel">
        <header class="flex flex-wrap items-center justify-between gap-3">
            <div class="space-y-1">
                <h2 class="text-base font-medium">{{ t('Loan parts') }}</h2>
                <p
                    v-if="remaining && parts.length > 0"
                    class="text-sm text-muted-foreground"
                    data-testid="total-left"
                >
                    {{ t('Left to pay') }}:
                    <span class="font-medium text-foreground tabular-nums">{{
                        formatMoney(remaining.total)
                    }}</span>
                </p>
            </div>
            <Button
                type="button"
                size="sm"
                data-testid="add-part"
                @click="addPart"
            >
                <Plus />
                {{ t('Add a loan part') }}
            </Button>
        </header>

        <p
            v-if="parts.length === 0"
            class="max-w-prose text-sm text-muted-foreground"
            data-testid="no-parts"
        >
            {{
                t(
                    'The mortgage has no loan parts yet. Add one for each loan, with its balance, its rate and what you amortise each month.',
                )
            }}
        </p>

        <div class="grid gap-4 lg:grid-cols-2">
            <article
                v-for="part in parts"
                :key="part.id"
                class="min-w-0 space-y-3 rounded-lg border p-3"
                :data-part="part.name"
            >
                <header class="space-y-2">
                    <div class="flex flex-wrap items-center gap-2">
                        <Landmark
                            class="size-4 text-muted-foreground"
                            aria-hidden="true"
                        />
                        <h3 class="font-medium break-words">{{ part.name }}</h3>
                        <Badge variant="outline">
                            {{
                                part.rate_type === 'fixed'
                                    ? t('Fixed rate')
                                    : t('Variable rate')
                            }}
                        </Badge>
                        <Badge
                            v-if="states[part.id] === 'soon'"
                            variant="outline"
                            class="border-amber-500 text-amber-700 dark:text-amber-400"
                            data-testid="binding-warning"
                        >
                            <CalendarClock />
                            {{
                                t('Binding ends :date', {
                                    date: formatDate(
                                        part.rate_binding_ends_on ?? '',
                                    ),
                                })
                            }}
                        </Badge>
                        <Badge
                            v-else-if="states[part.id] === 'ended'"
                            variant="outline"
                            class="border-amber-500 text-amber-700 dark:text-amber-400"
                            data-testid="binding-warning"
                        >
                            <CalendarClock />
                            {{
                                t('Binding ended :date', {
                                    date: formatDate(
                                        part.rate_binding_ends_on ?? '',
                                    ),
                                })
                            }}
                        </Badge>
                    </div>
                </header>

                <dl class="grid grid-cols-2 gap-x-4 gap-y-2 text-sm">
                    <div>
                        <dt class="text-muted-foreground">
                            {{ t('Left to pay') }}
                        </dt>
                        <dd
                            class="font-medium tabular-nums"
                            data-testid="part-left"
                        >
                            <template v-if="balances[part.id]">
                                {{ formatMoney(balances[part.id].left) }}
                            </template>
                            <template v-else>–</template>
                        </dd>
                        <dd
                            v-if="balances[part.id]?.paidOff.minor > 0"
                            class="text-xs text-muted-foreground tabular-nums"
                            data-testid="part-paid-off"
                        >
                            {{
                                t(':amount paid off', {
                                    amount: formatMoney(
                                        balances[part.id].paidOff,
                                    ),
                                })
                            }}
                        </dd>
                    </div>
                    <div>
                        <dt class="text-muted-foreground">
                            {{ t('Balance at the start') }}
                        </dt>
                        <dd class="tabular-nums">
                            {{ formatMoney(part.opening_balance) }}
                        </dd>
                        <dd class="text-xs text-muted-foreground">
                            {{ formatMonth(part.opening_month) }}
                        </dd>
                    </div>
                    <div>
                        <dt class="text-muted-foreground">
                            {{ t('Rate now') }}
                        </dt>
                        <dd data-testid="part-rate">
                            <template v-if="part.current_term">
                                {{ formatDecimal(part.current_term.rate) }} %
                            </template>
                            <template v-else>–</template>
                        </dd>
                    </div>
                    <div>
                        <dt class="text-muted-foreground">
                            {{ t('Amortisation each month') }}
                        </dt>
                        <dd class="tabular-nums">
                            <template v-if="part.current_term">
                                {{
                                    formatMoney(
                                        part.current_term.monthly_amortisation,
                                    )
                                }}
                            </template>
                            <template v-else>–</template>
                        </dd>
                    </div>
                    <div v-if="part.rate_binding_ends_on" class="col-span-2">
                        <dt class="text-muted-foreground">
                            {{ t('Rate bound until') }}
                        </dt>
                        <dd>{{ formatDate(part.rate_binding_ends_on) }}</dd>
                    </div>
                </dl>

                <div class="flex flex-wrap gap-2">
                    <Button
                        type="button"
                        size="sm"
                        variant="outline"
                        data-testid="add-term"
                        @click="addTerm(part)"
                    >
                        {{ t('Add a term') }}
                    </Button>
                    <Button
                        type="button"
                        size="sm"
                        variant="outline"
                        data-testid="bank-figures"
                        @click="bankFigures(part)"
                    >
                        {{ t('Bank figures') }}
                    </Button>
                    <Button
                        type="button"
                        size="icon-sm"
                        variant="ghost"
                        :aria-label="t('Edit :name', { name: part.name })"
                        @click="editPart(part)"
                    >
                        <Pencil />
                    </Button>
                    <Button
                        type="button"
                        size="icon-sm"
                        variant="ghost"
                        :aria-label="t('Delete :name', { name: part.name })"
                        @click="askDeletePart(part)"
                    >
                        <Trash2 />
                    </Button>
                </div>

                <details class="rounded-lg border text-sm">
                    <summary class="cursor-pointer px-3 py-2 font-medium">
                        {{ t('Term history') }}
                    </summary>
                    <div
                        class="overflow-x-auto border-t"
                        tabindex="0"
                        :aria-label="t('Term history')"
                    >
                        <table class="w-full min-w-[22rem] text-sm">
                            <thead class="text-left">
                                <tr>
                                    <th class="px-3 py-2 font-medium">
                                        {{ t('From') }}
                                    </th>
                                    <th
                                        class="px-3 py-2 text-right font-medium"
                                    >
                                        {{ t('Rate') }}
                                    </th>
                                    <th
                                        class="px-3 py-2 text-right font-medium"
                                    >
                                        {{ t('Amortisation') }}
                                    </th>
                                    <th class="px-3 py-2">
                                        <span class="sr-only">{{
                                            t('Actions')
                                        }}</span>
                                    </th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr
                                    v-for="term in part.terms"
                                    :key="term.id"
                                    class="border-t"
                                >
                                    <td class="px-3 py-1.5 whitespace-nowrap">
                                        {{ formatMonth(term.valid_from) }}
                                    </td>
                                    <td
                                        class="px-3 py-1.5 text-right whitespace-nowrap tabular-nums"
                                    >
                                        {{ formatDecimal(term.rate) }} %
                                    </td>
                                    <td
                                        class="px-3 py-1.5 text-right whitespace-nowrap tabular-nums"
                                    >
                                        {{
                                            formatMoney(
                                                term.monthly_amortisation,
                                            )
                                        }}
                                    </td>
                                    <td class="px-3 py-1 text-right">
                                        <Button
                                            v-if="canDeleteTerm(part, term)"
                                            type="button"
                                            size="icon-sm"
                                            variant="ghost"
                                            :aria-label="
                                                t(
                                                    'Delete the term from :month',
                                                    {
                                                        month: formatMonth(
                                                            term.valid_from,
                                                        ),
                                                    },
                                                )
                                            "
                                            @click="askDeleteTerm(term)"
                                        >
                                            <Trash2 />
                                        </Button>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                        <p
                            class="border-t px-3 py-2 text-xs text-muted-foreground"
                        >
                            {{
                                t(
                                    'A term is never edited: history is kept. One that has not started yet can be deleted.',
                                )
                            }}
                        </p>
                    </div>
                </details>
            </article>
        </div>

        <PartDialog
            v-model:open="partOpen"
            :part="editing"
            :currency="currency"
            :current-month="currentMonth"
        />
        <TermDialog
            v-model:open="termOpen"
            :part="termPart"
            :currency="currency"
            :current-month="currentMonth"
        />
        <ActualsDialog
            v-model:open="actualsOpen"
            :part="actualsPart"
            :currency="currency"
            :current-month="currentMonth"
        />
        <DeleteDialog
            v-model:open="deletePartOpen"
            :title="
                deletePart ? t('Delete :name?', { name: deletePart.name }) : ''
            "
            :description="
                t(
                    'The loan part and its terms are removed from the mortgage and the calculation. A part the bank has reported figures for cannot be deleted. The change stays in the history.',
                )
            "
            :target="deletePart ? destroy({ part: deletePart }) : null"
        />
        <DeleteDialog
            v-model:open="deleteTermOpen"
            :title="t('Delete this term?')"
            :description="
                t(
                    'The term that has not started yet is removed. Months before it are not affected.',
                )
            "
            :target="
                deleteTerm
                    ? destroyTerm({
                          part: deleteTerm.mortgage_part_id,
                          term: deleteTerm,
                      })
                    : null
            "
        />
    </section>
</template>
