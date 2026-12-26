<script setup lang="ts">
import ApiActionAlert from '@/components/ApiActionAlert.vue';
import { Button } from '@/components/ui/button';
import { useExpensesAnswer } from '@/composables/useExpensesAnswer';
import { useTranslate } from '@/composables/useTranslate';

/**
 * Asks the owner whether the expenses go with a whole page that was shared before there were any. Nothing of them is shown to
 * the one it is about until the answer is yes.
 */
defineProps<{ people: { member_id: number; name: string }[] }>();

const emit = defineEmits<{ answered: [] }>();

const { t } = useTranslate();
const { busy, message, about, reply } = useExpensesAnswer();

const answer = (member: number, includes: boolean): void =>
    void reply(member, includes, {
        onlyFirst: true,
        onDone: () => emit('answered'),
    });
</script>

<template>
    <div class="space-y-3">
        <section
            v-for="person in people"
            :key="person.member_id"
            class="max-w-prose space-y-3 rounded-xl border p-4 text-sm"
            :data-ask="person.name"
        >
            <div class="space-y-1">
                <h3 class="text-base font-medium break-words">
                    {{
                        t('Should :name see your expenses too?', {
                            name: person.name,
                        })
                    }}
                </h3>
                <p class="break-words">
                    {{
                        t(
                            ':name sees your whole page since before. Your expenses, where your money goes and which card you paid with are not shown until you say yes.',
                            { name: person.name },
                        )
                    }}
                </p>
            </div>
            <ApiActionAlert
                v-if="about === person.member_id"
                :message="message"
            />
            <div class="flex flex-wrap gap-2">
                <Button
                    size="sm"
                    :disabled="busy"
                    :aria-label="
                        t('Yes, show my expenses to :name', {
                            name: person.name,
                        })
                    "
                    data-testid="answer-yes"
                    @click="answer(person.member_id, true)"
                >
                    {{ t('Yes') }}
                </Button>
                <Button
                    size="sm"
                    variant="outline"
                    :disabled="busy"
                    :aria-label="
                        t('No, do not show my expenses to :name', {
                            name: person.name,
                        })
                    "
                    data-testid="answer-no"
                    @click="answer(person.member_id, false)"
                >
                    {{ t('No') }}
                </Button>
            </div>
        </section>
    </div>
</template>
