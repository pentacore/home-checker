<script setup lang="ts">
import { Head, useForm, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import Heading from '@/components/Heading.vue';
import ContributionDialog from '@/components/members/ContributionDialog.vue';
import DeactivateDialog from '@/components/members/DeactivateDialog.vue';
import LinkDialog from '@/components/members/LinkDialog.vue';
import MemberDialog from '@/components/members/MemberDialog.vue';
import MemberRow from '@/components/members/MemberRow.vue';
import RefusalAlert from '@/components/members/RefusalAlert.vue';
import TwoFactorDialog from '@/components/members/TwoFactorDialog.vue';
import TextLink from '@/components/TextLink.vue';
import { Button } from '@/components/ui/button';
import { useTranslate } from '@/composables/useTranslate';
import { earliestStart, firstOpenMonth } from '@/lib/members';
import type { MemberRow as Member } from '@/lib/members';
import { edit as editHousehold } from '@/routes/household-settings';
import { index, link, reactivate } from '@/routes/member-settings';
import type { PageProps } from '@/typefinder/pages';

const props = defineProps<PageProps['settings/Members']>();

defineOptions({
    layout: {
        breadcrumbs: [
            {
                title: 'Members',
                href: index(),
            },
        ],
    },
});

const { t } = useTranslate();

type DialogName = 'add' | 'edit' | 'contribution' | 'deactivate' | 'two-factor';

/** By id, so that an open dialog follows the member when the props are read again. */
const memberId = ref<number | null>(null);
const member = computed(
    () => props.members.find(({ id }) => id === memberId.value) ?? null,
);
const dialog = ref<DialogName | null>(null);

function show(name: DialogName, of: Member | null): void {
    memberId.value = of?.id ?? null;
    dialog.value = name;
}

const setOpen = (isOpen: boolean): void => {
    if (!isOpen) {
        dialog.value = null;
    }
};

const startMonth = computed(() =>
    firstOpenMonth(props.currentMonth, props.latestClosedMonth),
);

const minMonth = computed(() => earliestStart(props.latestClosedMonth));

// What needs no dialog of its own; a refusal is shown above the list. So is a change that led to the page that asks for
// the password, and that was not made: the server says so once, on the way back.
const action = useForm({});
const page = usePage();
const refusal = computed(
    () =>
        (action.errors as Record<string, string | undefined>).member ??
        (page.flash.notSaved === true
            ? t(
                  'The change was not saved, since the password had to be confirmed first. Make it again.',
              )
            : null),
);

function submit(route: ReturnType<typeof link | typeof reactivate>): void {
    action.clearErrors();
    action.submit(route, { preserveScroll: true });
}
</script>

<template>
    <Head :title="t('Members')" />

    <h1 class="sr-only">{{ t('Members') }}</h1>

    <section class="space-y-4">
        <div
            class="flex flex-col gap-4 sm:flex-row sm:items-start sm:justify-between"
        >
            <Heading
                variant="small"
                :title="t('Members')"
                :description="
                    t('Who can log in, and what each of them contributes.')
                "
            />
            <Button
                type="button"
                class="shrink-0 self-start"
                data-testid="add-member"
                @click="show('add', null)"
            >
                {{ t('Add member') }}
            </Button>
        </div>

        <RefusalAlert :message="refusal" />

        <ul class="space-y-3">
            <MemberRow
                v-for="row in members"
                :key="row.id"
                :member="row"
                :disabled="action.processing"
                @edit="show('edit', row)"
                @contribution="show('contribution', row)"
                @link="submit(link(row))"
                @two-factor="show('two-factor', row)"
                @deactivate="show('deactivate', row)"
                @reactivate="submit(reactivate(row))"
            />
        </ul>

        <p class="text-sm text-muted-foreground">
            {{ t('Who pays the bills is chosen in') }}
            <TextLink :href="editHousehold()">
                {{ t('Household settings') }}</TextLink
            >.
        </p>

        <MemberDialog
            :open="dialog === 'add' || dialog === 'edit'"
            :member="member"
            :currency="baseCurrency"
            :start-month="startMonth"
            :min-month="minMonth"
            @update:open="setOpen"
        />
        <ContributionDialog
            :open="dialog === 'contribution'"
            :member="member"
            :currency="baseCurrency"
            :start-month="startMonth"
            :min-month="minMonth"
            @update:open="setOpen"
        />
        <DeactivateDialog
            :open="dialog === 'deactivate'"
            :member="member"
            :current-month="currentMonth"
            :latest-closed-month="latestClosedMonth"
            :latest-last-month="latestLastMonth"
            @update:open="setOpen"
        />
        <TwoFactorDialog
            :open="dialog === 'two-factor'"
            :member="member"
            @update:open="setOpen"
        />
        <LinkDialog />
    </section>
</template>
