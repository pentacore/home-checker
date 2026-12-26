import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { effectScope, ref } from 'vue';
import type {
    CategoryChoice,
    useCategoryChoices as UseCategoryChoices,
} from '@/composables/useCategoryChoices';

type Answer = () => Promise<unknown>;

/** What the server has, answers and was sent, in turn. */
const server = vi.hoisted(() => ({
    sent: [] as unknown[],
    answers: [] as unknown[],
    reload: (() => true) as () => boolean,
    reloads: 0,
    /** The page shown, what was read again of it, and what was told there. */
    component: 'personal/Categorise',
    tab: 'overview',
    only: [] as unknown[],
    toasts: [] as string[],
    /** Tells that a visit begins. */
    visit: (() => undefined) as () => void,
}));

vi.mock('vue-sonner', () => ({
    toast: {
        error: (text: string) => server.toasts.push(`error: ${text}`),
        warning: (text: string) => server.toasts.push(`warning: ${text}`),
    },
}));

vi.mock('@inertiajs/vue3', async (importOriginal) => ({
    ...(await importOriginal<Record<string, unknown>>()),
    usePage: () => ({
        component: server.component,
        props: { locale: 'en', translations: {}, tab: server.tab },
    }),
    router: {
        on: (_event: string, listen: (event: unknown) => void) => {
            server.visit = () =>
                listen({ detail: { visit: { async: false } } });

            return () => undefined;
        },
        reload: ({
            only,
            onSuccess,
            onFinish,
        }: {
            only?: string[];
            onSuccess?: () => void;
            onFinish?: () => void;
        }) => {
            server.reloads++;
            server.only.push(only);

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

/** What is chosen outlives the page, so each test starts from a module of its own. */
let useCategoryChoices: typeof UseCategoryChoices;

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

beforeEach(async () => {
    vi.resetModules();
    ({ useCategoryChoices } = await import('@/composables/useCategoryChoices'));
    server.component = 'personal/Categorise';
    server.tab = 'overview';
    server.only = [];
    server.toasts = [];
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

/** Whether the browser asks before the app is closed. */
function asks(): boolean {
    const event = new Event('beforeunload', { cancelable: true });
    window.dispatchEvent(event);

    return event.defaultPrevented;
}

describe('a page that is left while a choice is being saved', () => {
    function leaving(component = 'personal/Expenses') {
        const first = later();
        server.answers = [first.answer];
        const scope = effectScope();
        const all = scope.run(page) as ReturnType<typeof page>;

        return {
            ...all,
            first,
            leave: () => {
                server.visit();
                server.component = component;
                scope.stop();
            },
        };
    }

    it('saves the last choice, and reads the page that is shown again', async () => {
        const { row, choose, leave, first } = leaving();
        choose(row('Gym'), 2);
        await settled();
        choose(row('Gym'), 3);
        leave();
        expect(server.reloads).toBe(0);
        first.come({});
        await settled();

        expect(server.sent.at(-1)).toEqual(['/Gym', 3]);
        // The props are those of another page by then.
        expect(row('Gym').category).toBe(1);
        expect(server.toasts).toEqual([]);
        expect(server.reloads).toBe(1);
    });

    it('reads no page again that shows nothing of it, and of the statistics only the categories', async () => {
        const dashboard = leaving('Dashboard');
        dashboard.choose(dashboard.row('Gym'), 2);
        await settled();
        dashboard.leave();
        dashboard.first.come({});
        await settled();
        expect(server.reloads).toBe(0);

        server.component = 'personal/Categorise';
        const statistics = leaving('statistics/Index');
        await settled();
        server.only = [];
        server.tab = 'categories';
        statistics.choose(statistics.row('Gym'), 3);
        await settled();
        statistics.leave();
        statistics.first.come({});
        await settled();
        expect(server.only).toEqual([['categories', 'categoryNames']]);
    });

    it.each([
        ['refused', undefined, 'error: The category of Gym was not saved.'],
        ['lost', 'lost', 'warning: The category of Gym may have been saved.'],
    ])(
        'tells on the page that is shown when it is %s',
        async (_, how, told) => {
            const { row, choose, leave, first } = leaving();

            if (how === 'lost') {
                server.answers = [() => first.answer().then(lost)];
            }

            choose(row('Gym'), 2);
            await settled();
            leave();
            first.come(undefined);
            await settled();

            expect(server.toasts).toEqual([told]);
            expect(server.reloads).toBe(1);
            expect(asks()).toBe(false);
        },
    );

    it('goes on with it when the page is opened again', async () => {
        const { row, choose, leave, first } = leaving();
        choose(row('Gym'), 2);
        await settled();
        leave();
        const back = page();
        expect(back.shown(back.row('Gym'))).toBe(2);
        expect(back.stateOf('Gym')?.status).toBe('saving');

        // Chosen again there: the one that was on its way must not come after it.
        back.choose(back.row('Gym'), 4);
        first.come({});
        await settled();

        expect(server.sent).toEqual([
            ['/Gym', 2],
            ['/Gym', 4],
        ]);
        expect(back.row('Gym').category).toBe(4);
        expect(back.stateOf('Gym')?.status).toBe('saved');
        expect(server.toasts).toEqual([]);
    });

    it('reads the page again when it is opened after a choice, as history has what was there before', async () => {
        const { row, choose, leave, first } = leaving('Dashboard');
        choose(row('Gym'), 2);
        await settled();
        leave();
        first.come({});
        await settled();
        const back = page();
        // What the server took is shown before the page has been read.
        expect(back.shown(back.row('Gym'))).toBe(2);
        await settled();
        expect(server.reloads).toBe(1);
    });

    it('reads the next page again when it may be older than what was saved', async () => {
        const { row, choose, first } = leaving();
        const scope = effectScope();
        const all = scope.run(page) as ReturnType<typeof page>;
        choose(row('Gym'), 2);
        await settled();
        server.visit();
        // Saved after the visit began, before the page was left.
        first.come({});
        await settled();
        expect(all.shown(all.row('Gym'))).toBe(2);
        const before = server.reloads;
        server.component = 'ledger/Index';
        scope.stop();
        await settled();
        expect(server.reloads).toBe(before + 1);
    });

    it('asks before the app is closed while something is not saved, and only then', async () => {
        const { row, choose, leave, first } = leaving();
        expect(asks()).toBe(false);
        choose(row('Gym'), 2);
        await settled();
        expect(asks()).toBe(true);
        leave();
        expect(asks()).toBe(true);
        first.come({});
        await settled();
        expect(asks()).toBe(false);
    });
});
