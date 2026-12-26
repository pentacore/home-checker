import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { effectScope, ref } from 'vue';
import { useCategoryChoices } from '@/composables/useCategoryChoices';
import type { CategoryChoice } from '@/composables/useCategoryChoices';

type Answer = () => Promise<unknown>;

/** What the server has, answers and was sent, in turn. */
const server = vi.hoisted(() => ({
    sent: [] as unknown[],
    answers: [] as unknown[],
    reload: (() => true) as () => boolean,
    reloads: 0,
}));

vi.mock('@inertiajs/vue3', async (importOriginal) => ({
    ...(await importOriginal<Record<string, unknown>>()),
    usePage: () => ({ props: { locale: 'en', translations: {} } }),
    router: {
        reload: ({
            onSuccess,
            onFinish,
        }: {
            onSuccess?: () => void;
            onFinish?: () => void;
        }) => {
            server.reloads++;

            if (server.reload()) {
                onSuccess?.();
            }

            onFinish?.();
        },
    },
    useHttp: () => {
        let body: () => unknown = () => ({});
        const form = {
            errors: {},
            transform: (made: () => unknown) => {
                body = made;

                return form;
            },
            submit: ({ url }: { url: string }) => {
                server.sent.push([
                    url,
                    (body() as { category_id: unknown }).category_id,
                ]);

                return (
                    (server.answers.shift() as Answer | undefined) ??
                    (() => Promise.resolve({}))
                )();
            },
        };

        return form;
    },
}));

const lost: Answer = () => Promise.reject(new Error('Network error'));
const refused: Answer = () => Promise.resolve(undefined);

/** An answer that comes when it is told to. */
function later() {
    let come: (value: unknown) => void = () => undefined;
    const answer: Answer = () =>
        new Promise((resolve) => {
            come = resolve;
        });

    return { answer, come: (value: unknown) => come(value) };
}

function page() {
    const rows = ref<CategoryChoice[]>(
        ['Gym', 'Loan'].map((name) => ({
            key: name,
            name,
            category: 1,
            route: { url: `/${name}`, method: 'patch' },
        })),
    );
    const put = (key: string, category: number | null): void => {
        rows.value = rows.value.map((row) =>
            row.key === key ? { ...row, category } : row,
        );
    };
    const choices = useCategoryChoices(
        rows,
        (id) => `category ${id}`,
        (row, category) => put(row.key, category),
    );
    const row = (key: string): CategoryChoice =>
        rows.value.find((each) => each.key === key) as CategoryChoice;

    return { rows, put, row, ...choices };
}

const settled = (): Promise<unknown> =>
    new Promise((resolve) => {
        setTimeout(resolve, 5);
    });

beforeEach(() => {
    server.sent = [];
    server.answers = [];
    server.reload = () => true;
    server.reloads = 0;
});

describe('a choice', () => {
    it('is shown and saved at once, and told', async () => {
        const { row, choose, shown, stateOf, announcement } = page();
        choose(row('Gym'), 2);

        expect(shown(row('Gym'))).toBe(2);
        expect(stateOf('Gym')?.status).toBe('saving');
        await settled();
        expect(server.sent).toEqual([['/Gym', 2]]);
        expect(row('Gym').category).toBe(2);
        expect(stateOf('Gym')?.status).toBe('saved');
        expect(announcement.value).toContain('Gym');
        expect(announcement.value).toContain('category 2');
        expect(server.reloads).toBe(0);
    });

    it('ends with the last of several quick ones, in order', async () => {
        const first = later();
        server.answers = [first.answer];
        const { row, choose, shown } = page();
        choose(row('Gym'), 2);
        await settled();
        choose(row('Gym'), 3);
        choose(row('Gym'), 4);
        expect(shown(row('Gym'))).toBe(4);
        first.come({});
        await settled();

        // What was passed over is never sent.
        expect(server.sent).toEqual([
            ['/Gym', 2],
            ['/Gym', 4],
        ]);
        expect(shown(row('Gym'))).toBe(4);
        expect(row('Gym').category).toBe(4);
    });

    it('goes back to the first one also when that is chosen while another is on its way', async () => {
        const first = later();
        server.answers = [first.answer];
        const { row, choose } = page();
        choose(row('Gym'), 2);
        await settled();
        choose(row('Gym'), 1);
        first.come({});
        await settled();

        expect(server.sent).toEqual([
            ['/Gym', 2],
            ['/Gym', 1],
        ]);
        expect(row('Gym').category).toBe(1);
    });

    it('keeps the rows apart', async () => {
        server.answers = [refused];
        const { row, choose, shown, stateOf } = page();
        choose(row('Gym'), 2);
        choose(row('Loan'), null);
        await settled();

        expect(shown(row('Gym'))).toBe(1);
        expect(stateOf('Gym')?.status).toBe('failed');
        expect(shown(row('Loan'))).toBeNull();
        expect(stateOf('Loan')?.status).toBe('saved');
    });
});

describe('a choice that is not saved', () => {
    it('puts back what is saved, and says so', async () => {
        server.answers = [refused];
        const { row, choose, shown, stateOf, announcement } = page();
        choose(row('Gym'), 2);
        await settled();

        expect(shown(row('Gym'))).toBe(1);
        expect(stateOf('Gym')?.status).toBe('failed');
        expect(stateOf('Gym')?.text).toContain('Not saved');
        expect(announcement.value).toContain('Gym');
        expect(announcement.value).toContain('Not saved');
    });

    it('shows what somebody else has saved meanwhile', async () => {
        server.answers = [refused];
        const all = page();
        server.reload = () => {
            all.put('Gym', 5);

            return true;
        };
        all.choose(all.row('Gym'), 2);
        await settled();

        expect(all.shown(all.row('Gym'))).toBe(5);
        expect(all.stateOf('Gym')?.status).toBe('failed');
    });

    it('counts as saved when only the answer was lost', async () => {
        server.answers = [lost];
        const all = page();
        server.reload = () => {
            all.put('Gym', 2);

            return true;
        };
        all.choose(all.row('Gym'), 2);
        await settled();

        expect(all.stateOf('Gym')?.status).toBe('saved');
        expect(all.shown(all.row('Gym'))).toBe(2);
    });

    it('does not say what is saved when nobody knows', async () => {
        server.answers = [lost];
        server.reload = () => false;
        const { row, choose, shown, stateOf } = page();
        choose(row('Gym'), 2);
        await settled();

        expect(shown(row('Gym'))).toBe(1);
        expect(stateOf('Gym')?.status).toBe('failed');
        expect(stateOf('Gym')?.text).toContain('may have been saved');
    });

    it('takes nothing for saved until it is known again', async () => {
        server.answers = [lost];
        server.reload = () => false;
        const { row, choose } = page();
        choose(row('Gym'), 2);
        await settled();
        choose(row('Gym'), 1);
        await settled();

        expect(server.sent).toEqual([
            ['/Gym', 2],
            ['/Gym', 1],
        ]);
    });

    it('sends the first one again after a lost answer, as it may have been saved', async () => {
        const first = later();
        server.answers = [() => first.answer().then(lost)];
        const { row, choose } = page();
        choose(row('Gym'), 2);
        await settled();
        choose(row('Gym'), 1);
        first.come({});
        await settled();

        expect(server.sent).toEqual([
            ['/Gym', 2],
            ['/Gym', 1],
        ]);
    });

    it('still saves what was chosen after it', async () => {
        const first = later();
        server.answers = [first.answer];
        const { row, choose, stateOf } = page();
        choose(row('Gym'), 2);
        await settled();
        choose(row('Gym'), 3);
        first.come(undefined);
        await settled();

        expect(server.sent.at(-1)).toEqual(['/Gym', 3]);
        expect(row('Gym').category).toBe(3);
        expect(stateOf('Gym')?.status).toBe('saved');
    });

    it('leaves the props of another page alone when the page is left', async () => {
        const first = later();
        server.answers = [first.answer];
        const scope = effectScope();
        const all = scope.run(page) as ReturnType<typeof page>;
        all.choose(all.row('Gym'), 2);
        await settled();
        all.choose(all.row('Gym'), 3);
        scope.stop();
        first.come({});
        await settled();

        // The last choice is saved all the same.
        expect(server.sent.at(-1)).toEqual(['/Gym', 3]);
        expect(all.row('Gym').category).toBe(1);
    });

    it('tells of a row that is gone', async () => {
        server.answers = [refused];
        const all = page();
        server.reload = () => {
            all.rows.value = all.rows.value.filter(({ key }) => key !== 'Gym');

            return true;
        };
        all.choose(all.row('Gym'), 2);
        await settled();

        expect(all.gone.value).toContain('Gym');
    });
});
