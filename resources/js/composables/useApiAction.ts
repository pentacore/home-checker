import { http } from '@inertiajs/vue3';
import { ref } from 'vue';
import type { Ref } from 'vue';
import { useTranslate } from '@/composables/useTranslate';

type FailedResponse = { status: number; data: string };

type ErrorBody = {
    message?: unknown;
    errors?: Record<string, unknown>;
};

export type ApiActionOptions = {
    /** The fields whose 422 errors the form shows next to the field (useHttp puts them on `form.errors`). */
    fields?: string[];
    /** Runs when the API accepted the change. */
    onSuccess?: () => void;
};

export type ApiAction = {
    /** A message for the alert above the form; null when there is none. */
    message: Ref<string | null>;
    /** The names of the lines the API named in `errors.lines`, such as those that wait for a rate on close. */
    lines: Ref<string[]>;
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
 */
export function useApiAction(): ApiAction {
    const { t } = useTranslate();
    const message = ref<string | null>(null);
    const lines = ref<string[]>([]);
    const general = (): string =>
        t('Something went wrong. Reload the page and try again.');

    const clear = (): void => {
        message.value = null;
        lines.value = [];
    };

    async function run(
        action: () => Promise<unknown>,
        options: ApiActionOptions = {},
    ): Promise<boolean> {
        clear();

        // useHttp keeps only the field errors of a 422, so its body is read here on its way past.
        let failed: FailedResponse | null = null;
        const stop = http.onError((error) => {
            failed = responseOf(error) ?? failed;
        });

        try {
            const result = await action();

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
            const body = parseBody(response);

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
        }
    }

    return { message, lines, run, clear };
}
