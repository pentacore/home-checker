import { nextTick } from 'vue';
import type { Ref } from 'vue';

/**
 * Moves the focus to the heading of the page when the button that was used is gone after a change, so that the keyboard does not
 * start over from the top. A button that is still there keeps it.
 */
export function useFocusIfLost(heading: Ref<HTMLElement | null>): () => void {
    return () =>
        void nextTick(() => {
            if (document.activeElement === document.body) {
                heading.value?.focus();
            }
        });
}
