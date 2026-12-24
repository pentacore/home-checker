<script setup lang="ts">
import { Form, Head, Link, router, useHttp, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';
import ProfileController from '@/actions/App/Http/Controllers/Settings/ProfileController';
import ApiActionAlert from '@/components/ApiActionAlert.vue';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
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
import { useTranslate } from '@/composables/useTranslate';
import { update as updateMe } from '@/routes/me';
import { edit } from '@/routes/profile';
import { send } from '@/routes/verification';

const { t } = useTranslate();

defineOptions({
    layout: {
        breadcrumbs: [
            {
                title: 'Profile settings',
                href: edit(),
            },
        ],
    },
});

const page = usePage();
const user = computed(() => page.props.auth.user);

const languages = computed(() => [
    { value: 'sv', label: t('Swedish') },
    { value: 'en', label: t('English') },
]);

const { message, run } = useApiAction();
const localeForm = useHttp({ locale: user.value.locale });

function changeLocale(value: unknown): void {
    if (typeof value !== 'string' || value === user.value.locale) {
        return;
    }

    localeForm.locale = value;

    // The new language applies to the page props, so reload them (and the translations that come with them).
    void run(() => localeForm.submit(updateMe()), {
        fields: ['locale'],
        onSuccess: () => router.reload(),
    });
}
</script>

<template>
    <Head :title="t('Profile settings')" />

    <h1 class="sr-only">{{ t('Profile settings') }}</h1>

    <div class="flex flex-col space-y-6">
        <Heading
            variant="small"
            :title="t('Profile')"
            :description="t('Update your name and email address')"
        />

        <Form
            v-bind="ProfileController.update.form()"
            class="space-y-6"
            v-slot="{ errors, processing }"
        >
            <div class="grid gap-2">
                <Label for="name">{{ t('Name') }}</Label>
                <Input
                    id="name"
                    class="mt-1 block w-full"
                    name="name"
                    :default-value="user.name"
                    required
                    autocomplete="name"
                    :placeholder="t('Full name')"
                />
                <InputError class="mt-2" :message="errors.name" />
            </div>

            <div class="grid gap-2">
                <Label for="email">{{ t('Email address') }}</Label>
                <Input
                    id="email"
                    type="email"
                    class="mt-1 block w-full"
                    name="email"
                    :default-value="user.email"
                    required
                    autocomplete="username"
                    :placeholder="t('Email address')"
                />
                <InputError class="mt-2" :message="errors.email" />
            </div>

            <div v-if="page.props.mustVerifyEmail && !user.email_verified_at">
                <p class="-mt-4 text-sm text-muted-foreground">
                    {{ t('Your email address is unverified.') }}
                    <Link
                        :href="send()"
                        as="button"
                        class="text-foreground underline decoration-neutral-300 underline-offset-4 transition-colors duration-300 ease-out hover:decoration-current! dark:decoration-neutral-500"
                    >
                        {{ t('Click here to re-send the verification email.') }}
                    </Link>
                </p>

                <div
                    v-if="page.props.status === 'verification-link-sent'"
                    class="mt-2 text-sm font-medium text-green-600"
                >
                    {{
                        t(
                            'A new verification link has been sent to your email address.',
                        )
                    }}
                </div>
            </div>

            <div class="flex items-center gap-4">
                <Button
                    :disabled="processing"
                    data-test="update-profile-button"
                    >{{ t('Save') }}</Button
                >
            </div>
        </Form>
    </div>

    <section class="space-y-4">
        <Heading
            variant="small"
            :title="t('Language')"
            :description="
                t(
                    'The language of the app for you. Each member chooses their own.',
                )
            "
        />

        <ApiActionAlert :message="message" />

        <div class="grid gap-2">
            <Label for="locale">{{ t('Language') }}</Label>
            <Select
                :model-value="user.locale"
                :disabled="localeForm.processing"
                @update:model-value="changeLocale"
            >
                <SelectTrigger id="locale" class="w-full sm:w-64">
                    <SelectValue />
                </SelectTrigger>
                <SelectContent>
                    <SelectItem
                        v-for="language in languages"
                        :key="language.value"
                        :value="language.value"
                    >
                        {{ language.label }}
                    </SelectItem>
                </SelectContent>
            </Select>
            <InputError :message="localeForm.errors.locale" />
        </div>
    </section>
</template>
