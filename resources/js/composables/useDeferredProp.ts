import { router, usePage } from '@inertiajs/vue3';
import {
    computed,
    nextTick,
    onScopeDispose,
    ref,
    shallowRef,
    watch,
} from 'vue';
import type { ComputedRef, Ref, ShallowRef } from 'vue';

export type DeferredProp<Value> = {
    /** The latest there is: it stays while the page reads itself again. */
    shown: ShallowRef<Value | undefined>;
    /** Whether it could not be read, by the server or because nothing answered. */
    failed: Ref<boolean>;
    isLoading: ComputedRef<boolean>;
    retry: () => void;
};

/**
 * A prop that comes after the page itself. Inertia's `Deferred` empties its place each time the page is read again, and waits
 * for ever when the connection is lost; this keeps what was there until the new is, and tells when it does not come.
 */
export function useDeferredProp<Value>(
    name: string,
    read: () => Value | undefined,
): DeferredProp<Value> {
    const page = usePage();
    const shown = shallowRef<Value | undefined>(read());
    const failed = ref(false);

    watch(read, (value) => {
        if (value !== undefined) {
            shown.value = value;
            failed.value = false;
        }
    });

    const stop = router.on('finish', ({ detail: { visit } }) => {
        if (
            visit.only.includes(name) &&
            !visit.cancelled &&
            !visit.interrupted
        ) {
            // The page has the answer once it is drawn.
            void nextTick(() => {
                failed.value =
                    read() === undefined ||
                    (page.rescuedProps ?? []).includes(name);
            });
        }
    });

    onScopeDispose(stop);

    return {
        shown,
        failed,
        isLoading: computed(() => read() === undefined && !failed.value),
        retry: () => {
            failed.value = false;
            router.reload({ only: [name] });
        },
    };
}
