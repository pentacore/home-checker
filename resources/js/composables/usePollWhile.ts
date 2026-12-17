import { onBeforeUnmount, watch } from 'vue';

/** How often a page asks again while something is still being worked on, in milliseconds. */
export const POLL_INTERVAL_MS = 3000;

/**
 * Calls `tick` every few seconds for as long as `active()` is true, and stops when it turns false and when the
 * component goes away. `tick` may return a promise: the next call waits for it, so a slow server is not asked again
 * before it has answered.
 */
export function usePollWhile(
    active: () => boolean,
    tick: () => void | Promise<void>,
    intervalMs: number = POLL_INTERVAL_MS,
): void {
    let timer: ReturnType<typeof setInterval> | null = null;
    let running = false;

    const stop = (): void => {
        if (timer !== null) {
            clearInterval(timer);
            timer = null;
        }
    };

    const run = async (): Promise<void> => {
        if (running) {
            return;
        }

        running = true;

        try {
            await tick();
        } finally {
            running = false;
        }
    };

    watch(
        active,
        (isActive) => {
            if (isActive && timer === null) {
                timer = setInterval(() => void run(), intervalMs);
            }

            if (!isActive) {
                stop();
            }
        },
        { immediate: true },
    );

    onBeforeUnmount(stop);
}
