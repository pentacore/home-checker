<script setup lang="ts">
import { router, useHttp } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import ApiActionAlert from '@/components/ApiActionAlert.vue';
import AskAboutExpenses from '@/components/personal/AskAboutExpenses.vue';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { useApiAction } from '@/composables/useApiAction';
import { useExpensesAnswer } from '@/composables/useExpensesAnswer';
import { useTranslate } from '@/composables/useTranslate';
import { update } from '@/routes/personal-shares';
import type { PersonalShareResource } from '@/typefinder/resources';

/**
 * How much each of the others may see. A choice counts at once, but for the whole page, which first says what it includes. With
 * those who have seen the whole page since before there were expenses, it asks whether these go with it.
 */
const props = defineProps<{
    shares: PersonalShareResource[];
    /** The payer's own part of the household is shown with the whole page too. */
    isPayer: boolean;
    /** Whether any payment, also of a debt, has "Show to others" on. */
    hasPicked: boolean;
}>();

type Level = PersonalShareResource['level'];

const { t } = useTranslate();
const { message, run, clear } = useApiAction();

const levels = computed<{ value: Level; label: string }[]>(() => [
    { value: 'none', label: t('Nothing') },
    { value: 'picked', label: t('Picked payments') },
    { value: 'all', label: t('The whole page') },
]);

const included = computed(() => [
    t('Every month with what is left, and the coming ones.'),
    t('Your pay, also when it comes from your income in the household.'),
    t('Every payment and extra income, also those not shown to others.'),
    t('Every debt, with what you owe, the interest and the payments.'),
    t(
        'Every expense you enter, your share of the ledger, and where your money goes by category.',
    ),
    t('Which card you paid with.'),
    t('All comments.'),
    props.isPayer
        ? t(
              "Your own part of the household's costs: what is left for you to pay when the others have transferred theirs.",
          )
        : t("Your part of the household's costs."),
]);

/** The whole page says before it is shared that the expenses go with it, so that is what is sent. */
const form = useHttp({ level: 'none' as Level }).transform(({ level }) => ({
    level,
    ...(level === 'all' ? { includes_expenses: true } : {}),
}));

const unanswered = computed(() =>
    props.shares.filter(
        (share) => share.level === 'all' && share.includes_expenses === null,
    ),
);
const expenses = useExpensesAnswer();
const heading = ref<HTMLElement | null>(null);

const asking = ref<PersonalShareResource | null>(null);
const askOpen = ref(false);

/** Which refusal belongs where: in the dialog, or above the list. */
const inDialog = ref(false);

function choose(share: PersonalShareResource, level: Level): void {
    if (level === share.level) {
        return;
    }

    clear();

    if (level === 'all') {
        asking.value = share;
        inDialog.value = true;
        askOpen.value = true;

        return;
    }

    inDialog.value = false;
    save(share, level);
}

function save(share: PersonalShareResource, level: Level): void {
    form.level = level;

    void run(() => form.submit(update({ member: share.member_id })), {
        onSuccess: () => {
            askOpen.value = false;
            router.reload();
        },
    });
}
</script>

<template>
    <section class="space-y-3" data-testid="sharing">
        <div class="space-y-1">
            <h2
                ref="heading"
                tabindex="-1"
                class="text-base font-medium outline-none"
            >
                {{ t('Sharing') }}
            </h2>
            <p class="max-w-prose text-sm text-muted-foreground">
                {{
                    shares.length === 0
                        ? t(
                              'There is nobody else in the household to share with.',
                          )
                        : t(
                              'Your pages are private until you share them. Those you share with can look and change nothing.',
                          )
                }}
            </p>
        </div>

        <ApiActionAlert v-if="!inDialog" :message="message" />

        <AskAboutExpenses
            v-if="unanswered.length > 0"
            :people="unanswered"
            @answered="heading?.focus()"
        />
        <ApiActionAlert :message="expenses.message.value" />

        <ul v-if="shares.length > 0" class="divide-y rounded-lg border">
            <li
                v-for="share in shares"
                :key="share.member_id"
                class="flex flex-wrap items-center justify-between gap-x-4 gap-y-2 p-3"
                :data-share="share.name"
            >
                <Label
                    :for="`share-${share.member_id}`"
                    class="min-w-0 leading-snug break-words"
                >
                    {{ share.name }}
                </Label>
                <div class="w-full space-y-1 sm:w-60">
                    <Select
                        :model-value="share.level"
                        :disabled="form.processing"
                        @update:model-value="choose(share, $event as Level)"
                    >
                        <SelectTrigger
                            :id="`share-${share.member_id}`"
                            class="w-full"
                        >
                            <SelectValue />
                        </SelectTrigger>
                        <SelectContent>
                            <SelectItem
                                v-for="level in levels"
                                :key="level.value"
                                :value="level.value"
                            >
                                {{ level.label }}
                            </SelectItem>
                        </SelectContent>
                    </Select>
                    <p
                        v-if="share.level === 'picked' && !hasPicked"
                        class="text-xs text-muted-foreground"
                    >
                        {{ t('No payment is shown to others yet.') }}
                    </p>
                    <div
                        v-if="
                            share.level === 'all' &&
                            share.includes_expenses !== null
                        "
                        class="flex min-h-9 items-center gap-2"
                    >
                        <Checkbox
                            :id="`share-expenses-${share.member_id}`"
                            :model-value="share.includes_expenses"
                            :disabled="expenses.busy.value"
                            @update:model-value="
                                expenses.reply(share.member_id, $event === true)
                            "
                        />
                        <Label
                            :for="`share-expenses-${share.member_id}`"
                            class="font-normal"
                        >
                            {{
                                t('Expenses too, and which card you paid with')
                            }}
                            <span class="sr-only">({{ share.name }})</span>
                        </Label>
                    </div>
                </div>
            </li>
        </ul>

        <Dialog v-model:open="askOpen">
            <DialogContent class="max-h-[calc(100dvh-2rem)] overflow-y-auto">
                <DialogHeader>
                    <DialogTitle class="px-4 break-words sm:px-0">
                        {{
                            t('Share the whole page with :name?', {
                                name: asking?.name ?? '',
                            })
                        }}
                    </DialogTitle>
                    <DialogDescription class="break-words">
                        {{
                            t(':name then sees, until you change it:', {
                                name: asking?.name ?? '',
                            })
                        }}
                    </DialogDescription>
                </DialogHeader>

                <ul
                    class="list-disc space-y-1 pl-5 text-sm"
                    data-testid="whole-page"
                >
                    <li v-for="text in included" :key="text">{{ text }}</li>
                </ul>

                <ApiActionAlert v-if="inDialog" :message="message" reveal />

                <DialogFooter class="gap-2">
                    <Button
                        type="button"
                        variant="outline"
                        @click="askOpen = false"
                    >
                        {{ t('Cancel') }}
                    </Button>
                    <Button
                        type="button"
                        :disabled="form.processing"
                        data-testid="confirm-share"
                        @click="asking && save(asking, 'all')"
                    >
                        {{ t('Share the whole page') }}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    </section>
</template>
