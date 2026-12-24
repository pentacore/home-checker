<script setup lang="ts">
import { router, useForm, useHttp } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import ApiActionAlert from '@/components/ApiActionAlert.vue';
import InputError from '@/components/InputError.vue';
import ContributionFields from '@/components/members/ContributionFields.vue';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { useApiAction } from '@/composables/useApiAction';
import { useMemberLabels } from '@/composables/useMemberLabels';
import { useTranslate } from '@/composables/useTranslate';
import { mayLoseAccess, readContribution } from '@/lib/members';
import type { ContributionProblem, MemberRow } from '@/lib/members';
import { account, store } from '@/routes/member-settings';
import { update } from '@/routes/members';
import type { ContributionKind, MemberRole } from '@/typefinder/enums';

/**
 * Adds a member, or changes one. The email and the role are saved by the page's own routes, which ask for the password
 * when it was confirmed too long ago; the name and the language of someone who exists go through the API.
 */
const props = defineProps<{
    /** Who to change; null to add someone. */
    member: MemberRow | null;
    currency: string;
    startMonth: string;
}>();

const open = defineModel<boolean>('open', { required: true });

const { t } = useTranslate();
const { roleLabel } = useMemberLabels();
const { message, run, clear } = useApiAction();

const roles: MemberRole[] = ['manager', 'contributor'];

const form = useForm({
    name: '',
    email: '',
    locale: 'sv',
    role: 'contributor' as MemberRole,
    kind: 'fixed' as ContributionKind,
    month: '',
    amount: '',
    income: '',
});
const profile = useHttp({ name: '', locale: '' });
const problems = ref<ContributionProblem[]>([]);

/** An error of the server, also for a field the form has under another name. */
const errorOf = (field: string): string | undefined =>
    (form.errors as Record<string, string | undefined>)[field];

const contributionErrors = computed(() => ({
    kind: errorOf('kind'),
    month: problems.value.includes('month')
        ? t('Choose a month.')
        : errorOf('month'),
    amount: problems.value.includes('amount')
        ? t('Enter an amount above zero, like 100 or 50,50.')
        : errorOf('amount_minor'),
    income: problems.value.includes('income')
        ? t(
              'Enter an amount like 38 000 or 38000,50, with at most the decimals the currency has.',
          )
        : errorOf('income_minor'),
}));

/** Why the role of this manager cannot be changed; null when it can. */
const roleIsFixed = computed(() => {
    const member = props.member;

    if (member === null || member.role !== 'manager' || mayLoseAccess(member)) {
        return null;
    }

    return member.is_you
        ? t('Another manager has to change your role.')
        : t('The member who pays the bills is always a manager.');
});

watch(open, (isOpen) => {
    if (!isOpen) {
        return;
    }

    form.name = props.member?.name ?? '';
    form.email = props.member?.email ?? '';
    form.locale = props.member?.locale ?? 'sv';
    form.role = props.member?.role ?? 'contributor';
    form.kind = 'fixed';
    form.month = props.startMonth;
    form.amount = '';
    form.income = '';
    problems.value = [];
    form.clearErrors();
    profile.clearErrors();
    clear();
});

function add(): void {
    const contribution = readContribution(form, props.currency, null);
    problems.value = contribution.problems;

    if (!('amounts' in contribution)) {
        return;
    }

    form.transform((data) => ({
        name: data.name,
        email: data.email,
        locale: data.locale,
        role: data.role,
        kind: data.kind,
        month: data.month,
        ...contribution.amounts,
    })).submit(store(), {
        preserveScroll: true,
        onSuccess: () => {
            open.value = false;
        },
    });
}

/** The account first: when that is refused, or the password has to be confirmed again, nothing at all is saved. */
function change(member: MemberRow): void {
    if (form.email === member.email && form.role === member.role) {
        saveProfile(member);

        return;
    }

    form.transform((data) => ({ email: data.email, role: data.role })).submit(
        account(member),
        {
            preserveScroll: true,
            onSuccess: (page) => {
                // Not when the answer was the page that asks for the password.
                if (page.component === 'settings/Members') {
                    saveProfile(member);
                }
            },
        },
    );
}

function saveProfile(member: MemberRow): void {
    if (form.name === member.name && form.locale === member.locale) {
        open.value = false;

        return;
    }

    profile.name = form.name;
    profile.locale = form.locale;

    void run(() => profile.submit(update(member)), {
        fields: ['name', 'locale'],
        onSuccess: () => {
            open.value = false;
            router.reload();
        },
    });
}

function save(): void {
    clear();

    if (props.member === null) {
        add();
    } else {
        change(props.member);
    }
}
</script>

<template>
    <Dialog v-model:open="open">
        <DialogContent class="max-h-[calc(100dvh-2rem)] overflow-y-auto">
            <form class="space-y-5" @submit.prevent="save">
                <DialogHeader>
                    <DialogTitle class="px-4 break-words sm:px-0">
                        {{
                            member === null
                                ? t('Add member')
                                : t('Edit :name', { name: member.name })
                        }}
                    </DialogTitle>
                    <DialogDescription>
                        {{
                            member === null
                                ? t(
                                      'You then get a link to hand over, with which they choose their own password.',
                                  )
                                : member.is_you
                                  ? t('You log in with the email address.')
                                  : t(
                                        'They log in with the email address. They see a notice when you change it or the role.',
                                    )
                        }}
                    </DialogDescription>
                </DialogHeader>

                <ApiActionAlert
                    :message="message ?? errorOf('member') ?? null"
                />

                <div class="grid gap-2">
                    <Label for="member-name">{{ t('Name') }}</Label>
                    <Input
                        id="member-name"
                        v-model="form.name"
                        required
                        maxlength="255"
                        autocomplete="off"
                    />
                    <InputError
                        :message="form.errors.name ?? profile.errors.name"
                    />
                </div>

                <div class="grid gap-2">
                    <Label for="member-email">{{ t('Email address') }}</Label>
                    <Input
                        id="member-email"
                        v-model="form.email"
                        type="email"
                        required
                        maxlength="255"
                        autocomplete="off"
                    />
                    <InputError :message="form.errors.email" />
                </div>

                <div class="grid gap-2">
                    <Label for="member-locale">{{ t('Language') }}</Label>
                    <Select v-model="form.locale">
                        <SelectTrigger id="member-locale" class="w-full">
                            <SelectValue />
                        </SelectTrigger>
                        <SelectContent>
                            <SelectItem value="sv">
                                {{ t('Swedish') }}
                            </SelectItem>
                            <SelectItem value="en">
                                {{ t('English') }}
                            </SelectItem>
                        </SelectContent>
                    </Select>
                    <InputError
                        :message="form.errors.locale ?? profile.errors.locale"
                    />
                </div>

                <div class="grid gap-2">
                    <Label for="member-role">{{ t('Role') }}</Label>
                    <Select
                        v-model="form.role"
                        :disabled="roleIsFixed !== null"
                    >
                        <SelectTrigger id="member-role" class="w-full">
                            <SelectValue />
                        </SelectTrigger>
                        <SelectContent>
                            <SelectItem
                                v-for="role in roles"
                                :key="role"
                                :value="role"
                            >
                                {{ roleLabel(role) }}
                            </SelectItem>
                        </SelectContent>
                    </Select>
                    <p class="text-sm text-muted-foreground">
                        {{
                            roleIsFixed ??
                            (form.role === 'manager'
                                ? t(
                                      'Sees and changes everything in the household, the incomes of everyone too.',
                                  )
                                : t(
                                      'Sees only what they pay themselves and their own ledger entries.',
                                  ))
                        }}
                    </p>
                    <InputError :message="form.errors.role" />
                </div>

                <ContributionFields
                    v-if="member === null"
                    id="member"
                    v-model:kind="form.kind"
                    v-model:month="form.month"
                    v-model:amount="form.amount"
                    v-model:income="form.income"
                    :currency="currency"
                    :income-from="null"
                    :min-month="startMonth"
                    :errors="contributionErrors"
                />

                <DialogFooter>
                    <Button
                        type="submit"
                        :disabled="form.processing || profile.processing"
                        data-testid="save-member"
                    >
                        {{ member === null ? t('Add') : t('Save') }}
                    </Button>
                </DialogFooter>
            </form>
        </DialogContent>
    </Dialog>
</template>
