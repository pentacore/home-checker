<script setup lang="ts">
import { Form, Head, router, setLayoutProps } from '@inertiajs/vue3';
import { computed, onUnmounted, watchEffect } from 'vue';
import InputError from '@/components/InputError.vue';
import PasswordInput from '@/components/PasswordInput.vue';
import TextLink from '@/components/TextLink.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { useTranslate } from '@/composables/useTranslate';
import { login } from '@/routes';
import { store } from '@/routes/member-links';
import type { PageProps } from '@/typefinder/pages';

/**
 * Where a one-time link leads: a member chooses their password. Without a link in the props the one that was opened does
 * not work, and the page says so without telling why or whose it was.
 */
const props = defineProps<PageProps['auth/MemberLink']>();

const { t } = useTranslate();

const title = computed(() =>
    props.link === null ? 'This link does not work' : 'Choose your password',
);

watchEffect(() => {
    setLayoutProps({
        title: title.value,
        description:
            props.link === null
                ? 'It may have been used already, been replaced by a newer one or expired. Ask the person who gave it to you for a new one.'
                : 'You log in with it and the email address below',
    });
});

/*
 * This document sends no referrer, so that the link does not leak. That would last as long as the document, and forms
 * need the referrer to find back to their page after an error, so every way out of here is a full page load.
 */
const stopListening = router.on('before', (event) => {
    const { url, method } = event.detail.visit;

    if (method === 'get' && url.pathname !== window.location.pathname) {
        event.preventDefault();
        window.location.assign(url.href);
    }
});

onUnmounted(stopListening);
</script>

<template>
    <Head :title="t(title)" />

    <Form
        v-if="link !== null"
        v-bind="store.form(link.token)"
        :reset-on-success="['password', 'password_confirmation']"
        v-slot="{ errors, processing }"
    >
        <div class="grid gap-6">
            <div class="grid gap-2">
                <Label for="email">{{ t('Email address') }}</Label>
                <Input
                    id="email"
                    type="email"
                    autocomplete="username"
                    :model-value="link.email"
                    readonly
                />
            </div>

            <div class="grid gap-2">
                <Label for="password">{{ t('Password') }}</Label>
                <PasswordInput
                    id="password"
                    name="password"
                    required
                    v-focus
                    autocomplete="new-password"
                    :placeholder="t('Password')"
                    :passwordrules="link.passwordRules"
                />
                <InputError :message="errors.password" />
            </div>

            <div class="grid gap-2">
                <Label for="password_confirmation">{{
                    t('Confirm password')
                }}</Label>
                <PasswordInput
                    id="password_confirmation"
                    name="password_confirmation"
                    required
                    autocomplete="new-password"
                    :placeholder="t('Confirm password')"
                    :passwordrules="link.passwordRules"
                />
            </div>

            <Button
                type="submit"
                class="mt-4 w-full"
                :disabled="processing"
                data-test="member-link-button"
            >
                <Spinner v-if="processing" />
                {{ t('Save password') }}
            </Button>
        </div>
    </Form>

    <p v-else class="text-center text-sm">
        <TextLink :href="login()">{{ t('Log in') }}</TextLink>
    </p>
</template>
