import { onScopeDispose, getCurrentScope, ref, shallowRef } from 'vue';
import type { Ref, ShallowRef } from 'vue';

export type LatestAnswer<Question, Answer> = {
    /** The answer to the latest question that has one; it stays while the next is worked out. */
    answer: ShallowRef<Answer | null>;
    /** From a question is given until it is answered, the pause included. */
    isAsking: Ref<boolean>;
    request: (question: Question) => void;
    /** Forgets the answer and whatever is under way. */
    clear: () => void;
};

/**
 * Asks something as a person types: only once they have paused, and only the answer to what they typed last is ever kept, in
 * whatever order the answers come. `ask` gives null for a refusal, which it shows itself, and can tell by `isLatest` whether
 * the question still matters.
 */
export function useLatestAnswer<Question, Answer>(
    ask: (
        question: Question,
        isLatest: () => boolean,
    ) => Promise<Answer | null>,
    pause = 300,
): LatestAnswer<Question, Answer> {
    const answer = shallowRef<Answer | null>(null);
    const isAsking = ref(false);
    let latest = 0;
    let timer: ReturnType<typeof setTimeout> | undefined;

    function request(question: Question): void {
        const number = ++latest;
        const isLatest = (): boolean => number === latest;

        isAsking.value = true;
        clearTimeout(timer);
        timer = setTimeout(() => {
            void ask(question, isLatest).then((given) => {
                if (isLatest()) {
                    answer.value = given;
                    isAsking.value = false;
                }
            });
        }, pause);
    }

    function clear(): void {
        latest++;
        clearTimeout(timer);
        answer.value = null;
        isAsking.value = false;
    }

    if (getCurrentScope() !== undefined) {
        onScopeDispose(clear);
    }

    return { answer, isAsking, request, clear };
}
