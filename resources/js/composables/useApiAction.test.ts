import { http } from '@inertiajs/vue3';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { useApiAction } from '@/composables/useApiAction';

vi.mock('@inertiajs/vue3', async (importOriginal) => ({
    ...(await importOriginal<Record<string, unknown>>()),
    usePage: () => ({
        props: { locale: 'en', translations: {}, signInMark: browser.mark },
    }),
}));

/** The sign-in the page on the screen was made for. */
const browser = vi.hoisted(() => ({ mark: 'sam' }));

/** Signs the one out who was signed in, and somebody else in. The page follows the cookie. */
function signIn(mark: string): void {
    document.cookie = `sign_in_mark=${mark}`;
    browser.mark = mark;
}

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
        signIn('sam');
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

    describe('when somebody else has signed in', () => {
        const refusal: Reply = { status: 409, message: 'Of Sam alone.' };

        it('sends nothing that waited in the line, and says nothing of it', async () => {
            const slow = opened();
            const first = useApiAction();
            const second = useApiAction();
            const send = vi.fn(() => Promise.resolve({}));
            const onSuccess = vi.fn();
            const one = first.run(() => slow.gate.then(() => ({})));
            const two = second.run(send, { onSuccess });
            signIn('alex');
            slow.open();

            expect(await two).toBe(false);
            await one;
            expect(send).not.toHaveBeenCalled();
            expect(onSuccess).not.toHaveBeenCalled();
            expect(second.message.value).toBeNull();
            expect(second.lines.value).toEqual([]);
            expect(second.lost.value).toBe(false);
        });

        it('does nothing more with the answer to what was sent before', async () => {
            const slow = opened();
            const { run, message } = useApiAction();
            const onSuccess = vi.fn();
            const call = run(() => slow.gate.then(() => ({})), { onSuccess });
            await Promise.resolve();
            signIn('alex');
            slow.open();

            expect(await call).toBe(false);
            expect(onSuccess).not.toHaveBeenCalled();
            expect(message.value).toBeNull();
        });

        it.each([
            ['refused', 409],
            ['refused for a field', 422],
            ['lost', 502],
        ])('tells nobody that it was %s', async (_, status) => {
            const slow = opened();
            const { run, message, lost } = useApiAction();
            const call = run(
                request('/api/x', { ...refusal, status }, slow.gate),
            );
            await Promise.resolve();
            signIn('alex');
            slow.open();

            expect(await call).toBe(false);
            expect(message.value).toBeNull();
            expect(lost.value).toBe(false);
        });

        describe('while the page of the one before is still on the screen', () => {
            // Another window signed in, perhaps the same person: only the cookie knows.
            const signInElsewhere = (): void => {
                document.cookie = 'sign_in_mark=again';
            };
            const again =
                'You have signed in again. Reload the page and try again.';
            const perhaps = 'It may have been saved. Reload the page to see.';

            it('sends nothing, and says so', async () => {
                const send = vi.fn(() => Promise.resolve({}));
                const { run, message, lost } = useApiAction();
                signInElsewhere();

                expect(await run(send)).toBe(false);
                expect(send).not.toHaveBeenCalled();
                expect(message.value).toBe(again);
                expect(lost.value).toBe(false);
            });

            it('says the same of what waited in the line', async () => {
                const slow = opened();
                const send = vi.fn(() => Promise.resolve({}));
                const { run, message } = useApiAction();
                const one = useApiAction().run(() =>
                    slow.gate.then(() => ({})),
                );
                const two = run(send);
                signInElsewhere();
                slow.open();
                await one;

                expect(await two).toBe(false);
                expect(send).not.toHaveBeenCalled();
                expect(message.value).toBe(again);
            });

            it('says that it may have been saved when the answer comes after', async () => {
                const slow = opened();
                const { run, message, lost } = useApiAction();
                const onSuccess = vi.fn();
                const call = run(() => slow.gate.then(() => ({})), {
                    onSuccess,
                });
                await Promise.resolve();
                signInElsewhere();
                slow.open();

                expect(await call).toBe(false);
                expect(onSuccess).not.toHaveBeenCalled();
                expect(message.value).toBe(perhaps);
                expect(lost.value).toBe(true);
            });

            it.each([
                ['refused', 409, again, false],
                ['refused for a field', 422, again, false],
                ['lost', 502, perhaps, true],
            ])(
                'says what is known when it was %s',
                async (_, status, text, isLost) => {
                    const slow = opened();
                    const { run, message, lost } = useApiAction();
                    const call = run(
                        request('/api/x', { ...refusal, status }, slow.gate),
                    );
                    await Promise.resolve();
                    signInElsewhere();
                    slow.open();

                    expect(await call).toBe(false);
                    expect(message.value).toBe(text);
                    expect(lost.value).toBe(isLost);
                },
            );

            it('does not say that what only reads may have been saved', async () => {
                const slow = opened();
                const { run, message, lost } = useApiAction();
                const call = run(() => slow.gate.then(() => ({})), {
                    isReading: true,
                });
                await Promise.resolve();
                signInElsewhere();
                slow.open();

                expect(await call).toBe(false);
                expect(message.value).toBe(again);
                expect(lost.value).toBe(false);
            });
        });

        it('sends what waited, and tells it, when the browser has only lost the mark', async () => {
            const slow = opened();
            const send = vi.fn(() => Promise.resolve({}));
            const onSuccess = vi.fn();
            const one = useApiAction().run(() => slow.gate.then(() => ({})));
            const two = useApiAction().run(send, { onSuccess });
            document.cookie = 'sign_in_mark=; max-age=0';
            slow.open();

            expect(await Promise.all([one, two])).toEqual([true, true]);
            expect(send).toHaveBeenCalledOnce();
            expect(onSuccess).toHaveBeenCalledOnce();
        });

        it('lets the next person go on after it', async () => {
            const slow = opened();
            const send = vi.fn(() => Promise.resolve({}));
            const one = useApiAction().run(() => slow.gate.then(() => ({})));
            const two = useApiAction().run(() => Promise.resolve({}));
            signIn('alex');
            const three = useApiAction().run(send);
            slow.open();

            expect(await Promise.all([one, two, three])).toEqual([
                false,
                false,
                true,
            ]);
            expect(send).toHaveBeenCalledOnce();
        });
    });

    it('sends several in a row, in order, while the sign-in is the same', async () => {
        const sent: number[] = [];
        const { run } = useApiAction();
        const calls = [1, 2, 3].map((number) =>
            run(() => {
                sent.push(number);

                return Promise.resolve({});
            }),
        );

        expect(await Promise.all(calls)).toEqual([true, true, true]);
        expect(sent).toEqual([1, 2, 3]);
    });
});
