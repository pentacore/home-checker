import { http } from '@inertiajs/vue3';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { useApiAction } from '@/composables/useApiAction';

vi.mock('@inertiajs/vue3', async (importOriginal) => ({
    ...(await importOriginal<Record<string, unknown>>()),
    usePage: () => ({ props: { locale: 'en', translations: {} } }),
}));

type Reply = { status: number; message: string };

/**
 * What the XHR client of Inertia does with a request: runs the request
 * handlers, then hands a failed response to the error handlers. The action
 * resolves with undefined for a 422, as useHttp's submit does, and throws for
 * any other status.
 */
function request(url: string, reply: Reply, gate: Promise<void>) {
    return async (): Promise<unknown> => {
        await http.processRequest({ method: 'post', url });
        await gate;

        const error = Object.assign(new Error(reply.message), {
            url,
            response: {
                status: reply.status,
                data: JSON.stringify({ message: reply.message }),
                headers: {},
            },
        });

        await http.processError(error as never);

        if (reply.status === 422) {
            return undefined;
        }

        throw error;
    };
}

const opened = (): { gate: Promise<void>; open: () => void } => {
    let open: () => void = () => undefined;
    const gate = new Promise<void>((resolve) => {
        open = resolve;
    });

    return { gate, open };
};

describe('useApiAction', () => {
    beforeEach(() => {
        vi.spyOn(console, 'error').mockImplementation(() => undefined);
    });

    it('shows the message of a 422 that names no field', async () => {
        const { message, run } = useApiAction();

        const ok = await run(
            request(
                '/api/v1/months/2026-11/close',
                { status: 422, message: 'Spotify has no rate.' },
                Promise.resolve(),
            ),
        );

        expect(ok).toBe(false);
        expect(message.value).toBe('Spotify has no rate.');
    });

    it('gives two overlapping calls to different URLs each their own message', async () => {
        const first = useApiAction();
        const second = useApiAction();
        const slow = opened();

        const one = first.run(
            request(
                '/api/v1/months/2026-10/close',
                { status: 422, message: 'October is refused.' },
                slow.gate,
            ),
        );
        const two = second.run(
            request(
                '/api/v1/months/2026-11/close',
                { status: 422, message: 'November is refused.' },
                Promise.resolve(),
            ),
        );

        slow.open();
        await Promise.all([one, two]);

        expect(first.message.value).toBe('October is refused.');
        expect(second.message.value).toBe('November is refused.');
    });

    it('ignores an error for a URL the call did not send', async () => {
        const { message, run } = useApiAction();
        const blocked = opened();
        const sent = opened();

        const call = run(async () => {
            await http.processRequest({ method: 'post', url: '/api/own' });
            sent.open();
            await blocked.gate;

            return undefined;
        });

        await sent.gate;
        await http.processError(
            Object.assign(new Error('other'), {
                url: '/api/other',
                response: {
                    status: 422,
                    data: JSON.stringify({ message: 'Not yours.' }),
                    headers: {},
                },
            }) as never,
        );
        blocked.open();
        await call;

        expect(message.value).toBe(
            'Something went wrong. Reload the page and try again.',
        );
    });

    it.each([
        [409, false],
        [422, false],
        [500, false],
        [503, false],
        [502, true],
        [504, true],
    ])('tells whether a %i was an answer at all', async (status, expected) => {
        const { lost, run } = useApiAction();

        await run(
            request('/api/x', { status, message: 'No.' }, Promise.resolve()),
        );

        expect(lost.value).toBe(expected);
    });

    it('tells that there was no answer, until the next call', async () => {
        const { lost, message, run } = useApiAction();

        await run(() => Promise.reject(new Error('Network error')));
        expect(lost.value).toBe(true);
        expect(message.value).not.toBeNull();

        await run(() => Promise.resolve({}));
        expect(lost.value).toBe(false);
    });

    it('shows the API message of a 409', async () => {
        const { message, run } = useApiAction();

        await run(
            request(
                '/api/v1/cost-items/1',
                {
                    status: 409,
                    message: 'A cost with month lines cannot be deleted.',
                },
                Promise.resolve(),
            ),
        );

        expect(message.value).toBe(
            'A cost with month lines cannot be deleted.',
        );
    });
});
