import { router, useHttp } from '@inertiajs/vue3';
import { ref } from 'vue';
import type { Ref } from 'vue';
import { useApiAction } from '@/composables/useApiAction';
import { index, update } from '@/routes/personal-shares';
import type { PersonalShareResource } from '@/typefinder/resources';

export type ExpensesAnswer = {
    busy: Ref<boolean>;
    message: Ref<string | null>;
    /** Whose answer the message is about. */
    about: Ref<number | null>;
    clear: () => void;
    /** Says whether someone who sees the whole page sees the expenses too, and reads the page again. */
    reply: (
        member: number,
        includes: boolean,
        options?: { onlyFirst?: boolean; onDone?: () => void },
    ) => Promise<void>;
};

/**
 * The owner's answer to whether the expenses go with a whole page they share.
 *
 * The API takes the answer together with the level of the sharing, so it is first read whether the whole page is still shared:
 * from a page that has been open for long, an answer must never turn on a sharing that was ended elsewhere. With `onlyFirst` an
 * answer that was given elsewhere stays too.
 */
export function useExpensesAnswer(): ExpensesAnswer {
    const { message, run, clear } = useApiAction();

    const reading = useHttp({});
    let includesExpenses = false;
    const form = useHttp({}).transform(() => ({
        level: 'all',
        includes_expenses: includesExpenses,
    }));

    /** Set at once: a second press must find it. */
    const busy = ref(false);
    const about = ref<number | null>(null);

    /** Whether the answer still has a sharing to be about; null when that could not be read. */
    async function isAsked(
        member: number,
        onlyFirst: boolean,
    ): Promise<boolean | null> {
        let shares: PersonalShareResource[] = [];

        const read = await run(async () => {
            const answer = (await reading.submit(index())) as
                | { data: PersonalShareResource[] }
                | undefined;

            shares = answer?.data ?? [];

            return answer;
        });

        return read
            ? shares.some(
                  (share) =>
                      share.member_id === member &&
                      share.level === 'all' &&
                      (!onlyFirst || share.includes_expenses === null),
              )
            : null;
    }

    async function reply(
        member: number,
        includes: boolean,
        options: { onlyFirst?: boolean; onDone?: () => void } = {},
    ): Promise<void> {
        if (busy.value) {
            return;
        }

        busy.value = true;
        about.value = member;

        try {
            const asked = await isAsked(member, options.onlyFirst ?? false);

            includesExpenses = includes;

            if (
                asked === false ||
                (asked === true &&
                    (await run(() => form.submit(update({ member })))))
            ) {
                router.reload({ onSuccess: () => options.onDone?.() });
            }
        } finally {
            busy.value = false;
        }
    }

    return { busy, message, about, clear, reply };
}
