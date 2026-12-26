import { router, useHttp } from '@inertiajs/vue3';
import { ref } from 'vue';
import type { Ref } from 'vue';
import { useApiAction } from '@/composables/useApiAction';
import { rememberSignIn } from '@/lib/signedOutPages';
import { update } from '@/routes/personal-shares';

export type ExpensesAnswer = {
    /** Whether an answer is being sent. Set at once, before any request. */
    busy: Ref<boolean>;
    message: Ref<string | null>;
    /** Whose answer the message is about. */
    about: Ref<number | null>;
    clear: () => void;
    /** Says whether someone who sees the whole page sees the expenses too, and reads the page again. */
    reply: (
        member: number,
        includes: boolean,
        onDone?: () => void,
    ) => Promise<void>;
};

/**
 * The owner's answer to whether the expenses go with a whole page they share. It is sent without the level of the sharing: the
 * API then changes nothing else, and refuses when the page is not shared any longer. An answer must never share it again.
 */
export function useExpensesAnswer(): ExpensesAnswer {
    const { message, lost, run, clear } = useApiAction();

    let includesExpenses = false;
    const form = useHttp({}).transform(() => ({
        includes_expenses: includesExpenses,
    }));

    const busy = ref(false);
    const about = ref<number | null>(null);

    async function reply(
        member: number,
        includes: boolean,
        onDone?: () => void,
    ): Promise<void> {
        if (busy.value) {
            return;
        }

        const isSameSignIn = rememberSignIn();

        busy.value = true;
        about.value = member;
        includesExpenses = includes;

        try {
            const saved = await run(() => form.submit(update({ member })));

            // What was refused is shown as it has become elsewhere.
            if (isSameSignIn() && (saved || !lost.value)) {
                router.reload({ onSuccess: () => onDone?.() });
            }
        } finally {
            busy.value = false;
        }
    }

    return { busy, message, about, clear, reply };
}
