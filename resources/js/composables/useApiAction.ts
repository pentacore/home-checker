import { http } from '@inertiajs/vue3';
import { ref } from 'vue';
import type { Ref } from 'vue';
import { useTranslate } from '@/composables/useTranslate';
import { rememberSignIn } from '@/lib/signedOutPages';
import type { RememberedSignIn } from '@/lib/signedOutPages';

type FailedResponse = { status: number; data: string };

/**
 * One call at a time: `run` waits for the call before it, so the temporary
 * `http.onError` handler of a call can only ever see the error of its own
 * request. A call that is in flight holds the line for every component that
 * uses `useApiAction`, not only the one that started it.
 */
let line: Promise<void> = Promise.resolve();

type ErrorBody = {
    message?: unknown;
    errors?: Record<string, unknown>;
};

export type ApiActionOptions = {
    /** The fields whose 422 errors the form shows next to the field (useHttp puts them on `form.errors`). */
    fields?: string[];
    /** Runs when the API accepted the change. */
    onSuccess?: () => void;
    /** Whether it changes nothing, so that an answer that comes too late has saved nothing. */
    isReading?: boolean;
};

export type ApiAction = {
    /** A message for the alert above the form; null when there is none. */
    message: Ref<string | null>;
    /** The names of the lines the API named in `errors.lines`, such as those that wait for a rate on close. */
    lines: Ref<string[]>;
    /** Whether nobody can say if the change was made: the app gave no answer, or gave it after another sign-in. */
    lost: Ref<boolean>;
    /**
     * Whether the API accepted the change. Also false when somebody has signed in or out before it was done, with nothing in
     * `message`, `lines` and `lost` once the page is that of the next sign-in: see `useApiAction`.
     */
    run: (
        action: () => Promise<unknown>,
        options?: ApiActionOptions,
    ) => Promise<boolean>;
    clear: () => void;
};

const parseBody = (response: FailedResponse | null): ErrorBody => {
    if (response === null) {
        return {};
    }

    try {
        const body: unknown = JSON.parse(response.data);

        return typeof body === 'object' && body !== null
            ? (body as ErrorBody)
            : {};
    } catch {
        return {};
    }
};

const responseOf = (error: unknown): FailedResponse | null =>
    typeof error === 'object' &&
    error !== null &&
    'response' in error &&
    typeof error.response === 'object' &&
    error.response !== null &&
    'status' in error.response
        ? (error.response as FailedResponse)
        : null;

/**
 * Runs a change through the API (a `useHttp` submit) and turns a refusal into
 * something to show. A 422 leaves its field errors on the form, as useHttp
 * does; its message goes to `message` when it names no field the form shows,
 * such as a month that cannot be closed. A 403, 404, 409 or 503 shows the
 * API's own message, which is in the member's language. Anything else (a 500,
 * a lost connection) shows one general message.
 *
 * useHttp keeps only the field errors of a 422, so the body is read through a
 * temporary global `http.onError` handler. A global handler hears every
 * request, so two safeguards keep a message from crossing to another call:
 * calls run one after the other (see `line`), and the handler ignores an
 * error whose `url` is not the URL of the request the call sent, which it
 * learns from `http.onRequest`. The limitation: a call waits for the calls
 * started before it, and a request that is not one of this call's, started
 * in the very same moment as it, can be mistaken for it. Copy this pattern
 * for any new place that needs the body of a 422; do not register a bare
 * `http.onError` handler in a component.
 *
 * A call belongs to the sign-in it was made in. When its turn comes after that
 * has changed, nothing is sent, as it would be in the name of the next person;
 * and what was sent before is not acted on when its answer comes. `run` gives
 * false then and `onSuccess` does not run. While the page it was made on is
 * still on the screen `message` says so, as it may well be the same person who
 * has signed in again in another window; on the page of the next sign-in
 * nothing is said. A caller that does something of its own after a refusal,
 * such as reading the page again, asks `rememberSignIn` first.
 */
export function useApiAction(): ApiAction {
    const { t } = useTranslate();
    const message = ref<string | null>(null);
    const lines = ref<string[]>([]);
    const lost = ref(false);
    const general = (): string =>
        t('Something went wrong. Reload the page and try again.');

    const clear = (): void => {
        message.value = null;
        lines.value = [];
        lost.value = false;
    };

    /** Says that there has been another sign-in, to whoever still has the page of the one before in front of them. */
    function tellOfSignIn(signIn: RememberedSignIn, mayBeSaved: boolean): void {
        if (signIn.isDrawn()) {
            lost.value = mayBeSaved;
            message.value = mayBeSaved
                ? t('It may have been saved. Reload the page to see.')
                : t('You have signed in again. Reload the page and try again.');
        }
    }

    async function run(
        action: () => Promise<unknown>,
        options: ApiActionOptions = {},
    ): Promise<boolean> {
        clear();

        const isReading = options.isReading === true;

        const signIn = rememberSignIn();
        const previous = line;
        let release: () => void = () => undefined;

        line = new Promise<void>((resolve) => {
            release = resolve;
        });

        await previous;

        // Directly before the request goes: it may have waited for long.
        if (!signIn.isSame()) {
            release();
            tellOfSignIn(signIn, false);

            return false;
        }

        // The call's own URL is the first request that starts once it has its turn.
        let ownUrl: string | null = null;
        let failed: FailedResponse | null = null;
        const stopRequest = http.onRequest((config) => {
            ownUrl ??= config.url;

            return config;
        });
        const stop = http.onError((error) => {
            const url = (error as { url?: string }).url;

            if (ownUrl !== null && url !== undefined && url !== ownUrl) {
                return;
            }

            failed = responseOf(error) ?? failed;
        });

        try {
            const result = await action();

            if (!signIn.isSame()) {
                tellOfSignIn(signIn, result !== undefined && !isReading);

                return false;
            }

            if (result !== undefined) {
                options.onSuccess?.();

                return true;
            }

            const body = parseBody(failed);
            const errors = body.errors ?? {};
            const shown = options.fields ?? [];
            const unshown = Object.keys(errors).filter(
                (field) => !shown.includes(field),
            );

            if (Object.keys(errors).length === 0 || unshown.length > 0) {
                message.value =
                    typeof body.message === 'string' ? body.message : general();
            }

            lines.value = Array.isArray(errors.lines)
                ? errors.lines.filter(
                      (name): name is string => typeof name === 'string',
                  )
                : [];

            return false;
        } catch (error) {
            const response = responseOf(error) ?? failed;
            // 502 and 504 are what a proxy says when it heard nothing.
            const isLost =
                response === null || [502, 504].includes(response.status);

            if (!signIn.isSame()) {
                tellOfSignIn(signIn, isLost && !isReading);

                return false;
            }

            const body = parseBody(response);

            lost.value = isLost;

            // A 5xx other than a missing exchange rate (503) carries nothing for a person to act on.
            const explained =
                response !== null &&
                (response.status < 500 || response.status === 503);

            message.value =
                explained && typeof body.message === 'string'
                    ? body.message
                    : general();

            return false;
        } finally {
            stop();
            stopRequest();
            release();
        }
    }

    return { message, lines, lost, run, clear };
}
