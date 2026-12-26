import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { useExpensesAnswer } from '@/composables/useExpensesAnswer';

const server = vi.hoisted(() => ({
    sent: [] as { method: string; url: string; body: unknown }[],
    answer: (): Promise<unknown> => Promise.resolve({}),
    reloads: 0,
    mark: 'sam',
}));

vi.mock('@inertiajs/vue3', async (importOriginal) => ({
    ...(await importOriginal<Record<string, unknown>>()),
    usePage: () => ({
        props: { locale: 'en', translations: {}, signInMark: server.mark },
    }),
    router: {
        reload: ({ onSuccess }: { onSuccess?: () => void } = {}) => {
            server.reloads++;
            onSuccess?.();
        },
    },
    useHttp: () => {
        let body: () => unknown = () => ({});
        const form = {
            transform: (made: () => unknown) => {
                body = made;

                return form;
            },
            submit: (route: { method: string; url: string }) => {
                server.sent.push({ ...route, body: body() });

                return server.answer();
            },
        };

        return form;
    },
}));

describe('useExpensesAnswer', () => {
    beforeEach(() => {
        server.sent = [];
        server.reloads = 0;
        server.answer = () => Promise.resolve({});
        document.cookie = 'sign_in_mark=sam';
        server.mark = 'sam';
    });

    it('sends the answer alone, in one request', async () => {
        const { reply } = useExpensesAnswer();
        const done = vi.fn();

        await reply(7, true, done);

        expect(server.sent).toEqual([
            {
                method: 'put',
                url: '/api/v1/me/personal/shares/7',
                body: { includes_expenses: true },
            },
        ]);
        expect(done).toHaveBeenCalledOnce();
    });

    it('is busy at once, and takes one answer at a time', async () => {
        const { reply, busy } = useExpensesAnswer();

        const first = reply(7, true);
        expect(busy.value).toBe(true);
        await reply(7, false);
        await first;

        expect(server.sent).toHaveLength(1);
        expect(busy.value).toBe(false);
    });

    it('reads the page again when it was refused, and keeps the reason', async () => {
        const { reply, message, about } = useExpensesAnswer();
        server.answer = () => Promise.resolve(undefined);

        await reply(7, true);

        expect(server.reloads).toBe(1);
        expect(about.value).toBe(7);
        expect(message.value).not.toBeNull();
    });

    it.each([
        ['taken', {}],
        ['refused', undefined],
    ])('does nothing for the next person when it was %s', async (_, answer) => {
        const { reply, message, busy } = useExpensesAnswer();
        const done = vi.fn();
        server.answer = () => {
            document.cookie = 'sign_in_mark=alex';
            server.mark = 'alex';

            return Promise.resolve(answer);
        };

        await reply(7, true, done);

        expect(server.reloads).toBe(0);
        expect(done).not.toHaveBeenCalled();
        expect(message.value).toBeNull();
        expect(busy.value).toBe(false);
    });
    it('says that nothing was sent when the person has signed in again elsewhere', async () => {
        const { reply, message, about } = useExpensesAnswer();
        document.cookie = 'sign_in_mark=again';

        await reply(7, true);

        expect(server.sent).toEqual([]);
        expect(server.reloads).toBe(0);
        expect(about.value).toBe(7);
        expect(message.value).toBe(
            'You have signed in again. Reload the page and try again.',
        );
    });
});
