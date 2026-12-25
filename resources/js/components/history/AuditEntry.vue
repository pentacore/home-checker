<script setup lang="ts">
import { ArrowRight } from '@lucide/vue';
import { computed } from 'vue';
import ChangeValueText from '@/components/history/ChangeValueText.vue';
import ChannelBadge from '@/components/history/ChannelBadge.vue';
import { Badge } from '@/components/ui/badge';
import { useAuditLabels } from '@/composables/useAuditLabels';
import { formatDateTime, formatMonth } from '@/composables/useFormat';
import { useTranslate } from '@/composables/useTranslate';
import { changeRows } from '@/lib/audit';
import type { PageProps } from '@/typefinder/pages';
import type { AuditResource } from '@/typefinder/resources';

/**
 * One entry of the audit trail: when, what happened to which record, who did it and through which channel, and the
 * changed columns before and after. It only shows; an entry has no action, since the trail is never edited.
 */
const props = defineProps<{
    audit: AuditResource;
    subjects: PageProps['history/Index']['subjects'];
    members: PageProps['history/Index']['members'];
    tokens: PageProps['history/Index']['tokens'];
    baseCurrency: string;
}>();

const { t } = useTranslate();
const { typeLabel, eventLabel, columnLabel } = useAuditLabels();

/** The month of a contribution that has always been in force. */
const FROM_THE_START = '1000-01';

const nameOf = (id: number): string =>
    props.members.find((member) => member.id === id)?.name ??
    t('Member #:id', { id });

const who = computed(() => {
    if (props.audit.user_id === null) {
        return t('No member');
    }

    return nameOf(props.audit.user_id);
});

/**
 * What the record is about: a member themselves, whose transfer or contribution it is and for which month, or the name of a
 * category.
 */
const about = computed(() => {
    if (props.audit.auditable_type === 'user') {
        return nameOf(props.audit.auditable_id);
    }

    const subject = props.subjects.find(
        (entry) =>
            entry.type === props.audit.auditable_type &&
            entry.id === props.audit.auditable_id,
    );

    if (subject === undefined) {
        return null;
    }

    return 'name' in subject
        ? subject.name
        : `${nameOf(subject.member_id)}, ${
              subject.month === FROM_THE_START
                  ? t('from the start')
                  : formatMonth(subject.month)
          }`;
});

const token = computed(() => {
    if (props.audit.token_id === null) {
        return null;
    }

    return (
        props.tokens.find((entry) => entry.id === props.audit.token_id)?.name ??
        t('Token #:id', { id: props.audit.token_id })
    );
});

const rows = computed(() =>
    changeRows(
        props.audit.old_values,
        props.audit.new_values,
        props.baseCurrency,
    ),
);
</script>

<template>
    <article
        class="space-y-3 rounded-lg border p-3"
        :data-audit="audit.id"
        :data-channel="audit.channel"
        :data-event="audit.event"
    >
        <header class="flex flex-wrap items-center gap-2">
            <time
                :datetime="audit.created_at"
                class="text-sm font-medium"
                data-testid="audit-time"
            >
                {{ formatDateTime(audit.created_at) }}
            </time>
            <Badge variant="outline" data-testid="audit-event">
                {{ eventLabel(audit.event) }}
            </Badge>
            <span class="min-w-0 text-sm [overflow-wrap:anywhere]">
                {{ typeLabel(audit.auditable_type) }} #{{ audit.auditable_id }}
                <span
                    v-if="about !== null"
                    class="font-medium"
                    data-testid="audit-about"
                >
                    {{ about }}
                </span>
            </span>
            <ChannelBadge :channel="audit.channel" class="ml-auto" />
        </header>

        <dl
            class="flex flex-wrap gap-x-4 gap-y-1 text-xs text-muted-foreground"
        >
            <div class="flex gap-1">
                <dt>{{ t('By') }}</dt>
                <dd class="text-foreground" data-testid="audit-user">
                    {{ who }}
                </dd>
            </div>
            <div v-if="token !== null" class="flex min-w-0 gap-1">
                <dt>{{ t('Token') }}</dt>
                <dd
                    class="[overflow-wrap:anywhere] text-foreground"
                    data-testid="audit-token"
                >
                    {{ token }}
                </dd>
            </div>
            <div v-if="audit.tool !== null" class="flex min-w-0 gap-1">
                <dt>{{ t('Tool') }}</dt>
                <dd
                    class="font-mono [overflow-wrap:anywhere] text-foreground"
                    data-testid="audit-tool"
                >
                    {{ audit.tool }}
                </dd>
            </div>
            <div v-if="audit.call_id !== null" class="flex min-w-0 gap-1">
                <dt>{{ t('Call') }}</dt>
                <dd class="font-mono [overflow-wrap:anywhere] text-foreground">
                    {{ audit.call_id }}
                </dd>
            </div>
        </dl>

        <p
            v-if="rows.length === 0"
            class="text-sm text-muted-foreground"
            data-testid="audit-no-values"
        >
            {{ t('No column values were recorded for this change.') }}
        </p>
        <dl v-else class="space-y-2 text-sm" data-testid="audit-changes">
            <div
                v-for="row in rows"
                :key="row.column"
                class="grid gap-0.5 sm:grid-cols-[minmax(8rem,14rem)_1fr] sm:gap-3"
                :data-column="row.column"
            >
                <dt
                    class="[overflow-wrap:anywhere] text-muted-foreground"
                    :title="row.column"
                >
                    {{ columnLabel(row.column) }}
                </dt>
                <dd
                    class="flex min-w-0 flex-wrap items-baseline gap-x-2 gap-y-1"
                >
                    <span
                        v-if="row.before"
                        class="min-w-0 text-muted-foreground"
                    >
                        <span class="sr-only">{{ t('Before') }}</span>
                        <ChangeValueText :value="row.before" />
                    </span>
                    <ArrowRight
                        v-if="row.before && row.after"
                        class="size-3.5 shrink-0 self-center text-muted-foreground"
                        aria-hidden="true"
                    />
                    <span v-if="row.after" class="min-w-0 font-medium">
                        <span class="sr-only">{{ t('After') }}</span>
                        <ChangeValueText :value="row.after" />
                    </span>
                </dd>
            </div>
        </dl>
    </article>
</template>
