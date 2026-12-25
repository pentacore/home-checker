<script setup lang="ts">
import { Head, router, useForm, usePage } from '@inertiajs/vue3';
import { Check, Copy } from '@lucide/vue';
import { computed, ref, watch } from 'vue';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { formatDate } from '@/composables/useFormat';
import { useTranslate } from '@/composables/useTranslate';
import { copyText } from '@/lib/copyText';
import { destroy, index, store } from '@/routes/api-tokens';
import type { TokenAbility, TokenLifetime } from '@/typefinder/enums';

const { t } = useTranslate();
const page = usePage();

type Token = {
    id: number;
    name: string;
    abilities: string[];
    created_at: string;
    last_used_at: string | null;
    expires_at: string | null;
    expired: boolean;
};

type NewToken = { name: string; token: string };

const props = defineProps<{
    tokens: Token[];
    abilities: TokenAbility[];
    lifetimes: TokenLifetime[];
}>();

defineOptions({
    layout: {
        breadcrumbs: [
            {
                title: 'API tokens',
                href: index(),
            },
        ],
    },
});

const abilityLabels: Record<TokenAbility, () => string> = {
    read: () => t('Read'),
    create: () => t('Create'),
    update: () => t('Update'),
    delete: () => t('Delete'),
    personal: () => t('Personal'),
};

/** The one ability that opens nothing by itself, and that nothing personal is reached without. */
const personalHelp = computed(() =>
    t(
        'Let the permissions above cover your personal page too, with your debts, and what others share with you of theirs. Without it the token never sees it.',
    ),
);

/** A token can do no more than its owner, so a contributor is not promised what only managers may do. */
const abilityHelp = computed((): Record<TokenAbility, string> =>
    page.props.auth.user.role === 'manager'
        ? {
              read: t('See your profile, the household and its incomes.'),
              create: t('Add new entries, such as an income.'),
              update: t('Change settings, such as your language or the payer.'),
              delete: t('Remove entries.'),
              personal: personalHelp.value,
          }
        : {
              read: t(
                  'See your profile, what you pay and your own ledger entries.',
              ),
              create: t('Add to your personal page.'),
              update: t('Change your language and your personal page.'),
              delete: t('Remove from your personal page.'),
              personal: personalHelp.value,
          },
);

const abilityLabel = (ability: string): string =>
    abilityLabels[ability as TokenAbility]?.() ?? ability;

const lifetimeLabels: Record<TokenLifetime, () => string> = {
    '30_days': () => t('30 days'),
    '90_days': () => t('90 days'),
    '1_year': () => t('1 year'),
    never: () => t('Never expires'),
};

// The lifetime a new token gets unless the person picks another (TokenLifetime::DEFAULT on the server).
const defaultLifetime: TokenLifetime = '90_days';

const form = useForm<{
    name: string;
    abilities: TokenAbility[];
    expires_in: TokenLifetime;
}>({
    name: '',
    abilities: [],
    expires_in: defaultLifetime,
});

function chooseLifetime(value: unknown): void {
    if (props.lifetimes.includes(value as TokenLifetime)) {
        form.expires_in = value as TokenLifetime;
    }
}

const abilitiesError = computed(
    () =>
        form.errors.abilities ??
        Object.entries(form.errors).find(([key]) =>
            key.startsWith('abilities.'),
        )?.[1],
);

function toggleAbility(
    ability: TokenAbility,
    checked: boolean | 'indeterminate',
): void {
    const without = form.abilities.filter((chosen) => chosen !== ability);

    form.abilities = checked === true ? [...without, ability] : without;
}

// The plain token comes with the one response that follows its creation and is kept here, in memory, until it is
// dismissed or the page is left. The server cannot show it again, and it is never put in the page props.
const shownToken = ref<NewToken | null>(null);
const copied = ref<'yes' | 'no' | null>(null);
const shown = ref<HTMLElement | null>(null);

watch(
    () => page.flash.newToken as NewToken | undefined,
    (value) => {
        if (value) {
            shownToken.value = value;
            copied.value = null;
        }
    },
    { immediate: true },
);

async function copyToken(): Promise<void> {
    if (!shownToken.value) {
        return;
    }

    copied.value = (await copyText(shownToken.value.token, shown.value))
        ? 'yes'
        : 'no';
}

function createToken(): void {
    shownToken.value = null;

    form.submit(store(), {
        preserveScroll: true,
        onSuccess: () => form.reset(),
    });
}

const confirmingId = ref<number | null>(null);

function revoke(token: Token): void {
    shownToken.value = null;

    router.delete(destroy.url(token.id), {
        preserveScroll: true,
        onFinish: () => {
            confirmingId.value = null;
        },
    });
}
</script>

<template>
    <Head :title="t('API tokens')" />

    <h1 class="sr-only">{{ t('API tokens') }}</h1>

    <div class="space-y-12">
        <section
            v-if="shownToken"
            class="space-y-3 rounded-lg border border-green-600/40 bg-green-50 p-4 dark:bg-green-950/30"
            aria-live="polite"
        >
            <h2 class="text-sm font-medium break-words">
                {{ t('Your new token ":name"', { name: shownToken.name }) }}
            </h2>
            <p class="text-sm text-muted-foreground">
                {{
                    t(
                        'Copy it now. It is shown only once and cannot be shown again.',
                    )
                }}
            </p>
            <code
                ref="shown"
                class="block rounded-md border bg-background p-3 text-xs break-all"
                data-testid="new-token"
            >
                {{ shownToken.token }}
            </code>
            <p v-if="copied === 'no'" class="text-sm">
                {{ t('The token could not be copied. It is marked: copy it.') }}
            </p>
            <div class="flex flex-wrap gap-2">
                <Button
                    type="button"
                    variant="outline"
                    data-testid="copy-token"
                    @click="copyToken"
                >
                    <component :is="copied === 'yes' ? Check : Copy" />
                    {{ copied === 'yes' ? t('Copied') : t('Copy token') }}
                </Button>
                <Button
                    type="button"
                    variant="ghost"
                    @click="shownToken = null"
                >
                    {{ t('Done') }}
                </Button>
            </div>
        </section>

        <section class="space-y-4">
            <Heading
                variant="small"
                :title="t('Create a token')"
                :description="
                    t(
                        'A token lets another program, such as an AI assistant, use HomeChecker as you.',
                    )
                "
            />

            <form class="space-y-6" @submit.prevent="createToken">
                <div class="grid gap-2">
                    <Label for="token-name">{{ t('Name') }}</Label>
                    <Input
                        id="token-name"
                        v-model="form.name"
                        maxlength="100"
                        autocomplete="off"
                        :placeholder="t('What will use this token?')"
                    />
                    <InputError :message="form.errors.name" />
                </div>

                <fieldset class="grid gap-3">
                    <legend class="mb-1 text-sm font-medium">
                        {{ t('What the token may do') }}
                    </legend>
                    <p class="text-sm text-muted-foreground">
                        {{
                            t(
                                'Each permission stands on its own: a token that may update cannot read unless you also tick Read.',
                            )
                        }}
                    </p>

                    <div
                        v-for="ability in props.abilities"
                        :key="ability"
                        class="flex items-start gap-3"
                    >
                        <Checkbox
                            :id="`ability-${ability}`"
                            class="mt-0.5"
                            :model-value="form.abilities.includes(ability)"
                            @update:model-value="
                                (checked) => toggleAbility(ability, checked)
                            "
                        />
                        <Label
                            :for="`ability-${ability}`"
                            class="grid min-w-0 gap-0.5 font-normal"
                        >
                            <span class="font-medium">
                                {{ abilityLabels[ability]() }}
                            </span>
                            <span class="text-muted-foreground">
                                {{ abilityHelp[ability] }}
                            </span>
                        </Label>
                    </div>

                    <InputError :message="abilitiesError" />
                </fieldset>

                <div class="grid gap-2">
                    <Label for="token-lifetime">{{ t('Expires after') }}</Label>
                    <Select
                        :model-value="form.expires_in"
                        @update:model-value="chooseLifetime"
                    >
                        <SelectTrigger
                            id="token-lifetime"
                            class="w-full sm:w-64"
                            data-testid="token-lifetime"
                        >
                            <SelectValue />
                        </SelectTrigger>
                        <SelectContent>
                            <SelectItem
                                v-for="lifetime in props.lifetimes"
                                :key="lifetime"
                                :value="lifetime"
                            >
                                {{ lifetimeLabels[lifetime]() }}
                            </SelectItem>
                        </SelectContent>
                    </Select>
                    <p class="text-sm text-muted-foreground">
                        {{
                            t(
                                'An expired token stops working. Make a new one when it does.',
                            )
                        }}
                    </p>
                    <InputError :message="form.errors.expires_in" />
                </div>

                <Button type="submit" :disabled="form.processing">
                    {{ t('Create token') }}
                </Button>
            </form>
        </section>

        <section class="space-y-4">
            <Heading
                variant="small"
                :title="t('Your tokens')"
                :description="
                    t('Revoke a token to cut off whatever uses it, at once.')
                "
            />

            <p
                v-if="props.tokens.length === 0"
                class="text-sm text-muted-foreground"
            >
                {{ t('You have no tokens yet.') }}
            </p>

            <ul v-else class="space-y-3">
                <li
                    v-for="token in props.tokens"
                    :key="token.id"
                    class="flex flex-col gap-3 rounded-lg border p-4 sm:flex-row sm:items-start sm:justify-between"
                >
                    <div class="min-w-0 space-y-2">
                        <p class="font-medium break-words">
                            {{ token.name }}
                            <Badge
                                v-if="token.expired"
                                variant="destructive"
                                class="ml-1 align-middle"
                                data-testid="token-expired"
                            >
                                {{ t('Expired') }}
                            </Badge>
                        </p>
                        <div class="flex flex-wrap gap-1">
                            <Badge
                                v-for="ability in token.abilities"
                                :key="ability"
                                variant="secondary"
                            >
                                {{ abilityLabel(ability) }}
                            </Badge>
                        </div>
                        <p class="text-xs text-muted-foreground">
                            {{
                                t('Created :date', {
                                    date: formatDate(token.created_at),
                                })
                            }}
                            ·
                            {{
                                token.last_used_at
                                    ? t('Last used :date', {
                                          date: formatDate(token.last_used_at),
                                      })
                                    : t('Never used')
                            }}
                            ·
                            <span data-testid="token-expiry">{{
                                token.expires_at === null
                                    ? t('Never expires')
                                    : token.expired
                                      ? t('Expired :date', {
                                            date: formatDate(token.expires_at),
                                        })
                                      : t('Expires :date', {
                                            date: formatDate(token.expires_at),
                                        })
                            }}</span>
                        </p>
                    </div>

                    <div class="flex shrink-0 flex-wrap gap-2">
                        <template v-if="confirmingId === token.id">
                            <Button
                                type="button"
                                variant="destructive"
                                size="sm"
                                @click="revoke(token)"
                            >
                                {{ t('Yes, revoke') }}
                            </Button>
                            <Button
                                type="button"
                                variant="ghost"
                                size="sm"
                                @click="confirmingId = null"
                            >
                                {{ t('Cancel') }}
                            </Button>
                        </template>
                        <Button
                            v-else
                            type="button"
                            variant="outline"
                            size="sm"
                            @click="confirmingId = token.id"
                        >
                            {{ t('Revoke') }}
                        </Button>
                    </div>
                </li>
            </ul>
        </section>
    </div>
</template>
