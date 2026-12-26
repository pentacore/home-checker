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
    /** The sign-in the page was made for; the browser has its own in a cookie. */
    mark: 'sam',
    listeners: [] as [string, (event: unknown) => void][],
    tell: (name: string, visit: object = {}): void => {
        server.listeners
            .filter(([event]) => event === name)
            .forEach(([, listen]) =>
                listen({ detail: { visit: { async: false, ...visit } } }),
            );
    },
    /** A visit begins. */
    visit: (): void => server.tell('start'),
}));

/** Signs the one out who was signed in, and somebody else in, or nobody. */
function signIn(mark: string): void {
    document.cookie = `sign_in_mark=${mark}`;
    server.mark = mark;
}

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
        props: {
            locale: 'en',
            translations: {},
            tab: server.tab,
            signInMark: server.mark,
        },
    }),
    router: {
        on: (event: string, listen: (event: unknown) => void) => {
            const listener: (typeof server.listeners)[number] = [event, listen];
            server.listeners.push(listener);

            return () => {
                server.listeners = server.listeners.filter(
                    (each) => each !== listener,
                );
            };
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
    server.listeners = [];
    server.visit = () => server.tell('start');
    signIn('sam');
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

    it.each([
        ['refused', undefined, 'error: The category of Gym was not saved.'],
        ['lost', lost, 'warning: The category of Gym may have been saved.'],
    ])(
        'tells on the page that comes when it is %s while that is loading',
        async (_, how, told) => {
            const { row, choose, leave, first } = leaving();

            if (how) {
                server.answers = [() => first.answer().then(how)];
                server.reload = () => false;
            }

            choose(row('Gym'), 2);
            await settled();
            server.visit();
            first.come(undefined);
            await settled();
            expect(server.toasts).toEqual([]);
            server.tell('finish', { completed: true });
            server.component = 'personal/Expenses';
            server.visit = () => undefined;
            leave();
            await settled();

            expect(server.toasts).toEqual([told]);
        },
    );

    it('tells on the page that comes also when what was to have it is gone', async () => {
        const all = leaving();
        all.choose(all.row('Gym'), 2);
        await settled();
        server.visit();
        server.reload = () => {
            all.rows.value = all.rows.value.filter(({ key }) => key !== 'Gym');

            return true;
        };
        all.first.come(undefined);
        await settled();
        server.tell('finish', { completed: true });
        server.visit = () => undefined;
        all.leave();
        await settled();

        expect(server.toasts).toEqual([
            'error: The category of Gym was not saved.',
        ]);
    });

    it('does not tell again of what was refused before the visit, or during one that was stopped', async () => {
        const { row, choose, leave, first } = leaving();
        choose(row('Gym'), 2);
        await settled();
        server.visit();
        first.come(undefined);
        await settled();
        server.tell('finish', { completed: false, cancelled: true });
        leave();
        await settled();

        expect(server.toasts).toEqual([]);
    });

    it('tells on the page that finally comes when one visit takes the place of another', async () => {
        const { row, choose, leave, first } = leaving();
        choose(row('Gym'), 2);
        await settled();
        server.visit();
        first.come(undefined);
        await settled();
        // Another link was clicked: Inertia ends the first visit before it starts the next.
        server.tell('finish', { completed: false, interrupted: true });
        server.visit();
        server.tell('finish', { completed: true });
        server.visit = () => undefined;
        leave();
        await settled();

        expect(server.toasts).toEqual([
            'error: The category of Gym was not saved.',
        ]);
    });

    it('waits with it while the page has no place for it', async () => {
        const { row, choose, leave, first } = leaving('auth/ConfirmPassword');
        choose(row('Gym'), 2);
        await settled();
        leave();
        first.come(undefined);
        await settled();
        expect(server.toasts).toEqual([]);

        server.component = 'settings/ApiTokens';
        server.tell('navigate');
        await settled();
        server.tell('navigate');
        await settled();
        expect(server.toasts).toEqual([
            'error: The category of Gym was not saved.',
        ]);
    });
});

describe('a choice of someone who has signed out', () => {
    function sam() {
        const first = later();
        server.answers = [first.answer];
        const scope = effectScope();
        const all = scope.run(page) as ReturnType<typeof page>;

        return { ...all, first, scope };
    }

    it('is not sent when its turn comes after the sign-in has changed', async () => {
        const { row, choose, first, scope } = sam();
        choose(row('Gym'), 2);
        choose(row('Loan'), 3);
        await settled();
        choose(row('Gym'), 4);
        server.component = 'Dashboard';
        scope.stop();
        signIn('alex');
        expect(asks()).toBe(false);
        first.come({});
        await settled();

        expect(server.sent).toEqual([['/Gym', 2]]);
        expect(server.toasts).toEqual([]);
        expect(server.reloads).toBe(0);
    });

    it('is sent when the browser has only lost the mark', async () => {
        const { row, choose, stateOf } = page();
        document.cookie = 'sign_in_mark=; max-age=0';
        choose(row('Gym'), 2);
        await settled();

        expect(server.sent).toEqual([['/Gym', 2]]);
        expect(stateOf('Gym')?.status).toBe('saved');
    });

    it('is not sent when it waited in line for something else', async () => {
        const { useApiAction } = await import('@/composables/useApiAction');
        const other = later();
        void useApiAction().run(other.answer);
        const { row, choose } = sam();
        choose(row('Gym'), 2);
        await settled();
        signIn('alex');
        other.come({});
        await settled();

        expect(server.sent).toEqual([]);
    });

    it.each([
        ['refused', undefined],
        ['lost', lost],
    ])('tells the next person nothing when it is %s', async (_, how) => {
        const { row, choose, first, scope } = sam();

        if (how) {
            server.answers = [() => first.answer().then(how)];
        }

        choose(row('Gym'), 2);
        await settled();
        server.component = 'personal/Expenses';
        scope.stop();
        signIn('alex');
        first.come(undefined);
        await settled();

        expect(server.toasts).toEqual([]);
        expect(server.reloads).toBe(0);
        server.tell('navigate');
        await settled();
        expect(server.toasts).toEqual([]);
    });

    it('tells nothing that waited for a page to be told on', async () => {
        const { row, choose, first, scope } = sam();
        choose(row('Gym'), 2);
        await settled();
        server.component = 'auth/ConfirmPassword';
        scope.stop();
        first.come(undefined);
        await settled();
        signIn('alex');
        server.component = 'Dashboard';
        server.tell('navigate');
        await settled();

        expect(server.toasts).toEqual([]);
    });

    it('reads no page again for the next person when its reading waited', async () => {
        const { useApiAction } = await import('@/composables/useApiAction');
        const other = later();
        const { row, choose, first, scope } = sam();
        choose(row('Gym'), 2);
        await settled();
        server.component = 'personal/Expenses';
        scope.stop();
        void useApiAction().run(other.answer);
        first.come({});
        await settled();
        signIn('alex');
        other.come({});
        await settled();

        expect(server.reloads).toBe(0);
    });

    it('writes nothing to the rows of the next person, who begins anew', async () => {
        const { row, choose, first, scope } = sam();
        choose(row('Gym'), 2);
        await settled();
        choose(row('Gym'), 3);
        scope.stop();
        signIn('alex');
        const alex = page();
        expect(alex.shown(alex.row('Gym'))).toBe(1);
        expect(alex.stateOf('Gym')).toBeUndefined();
        expect(asks()).toBe(false);

        // The choice of the next person waits for the answer to the first, and is their own alone.
        alex.choose(alex.row('Gym'), 5);
        expect(asks()).toBe(true);
        first.come({});
        await settled();

        expect(server.sent).toEqual([
            ['/Gym', 2],
            ['/Gym', 5],
        ]);
        expect(alex.row('Gym').category).toBe(5);
        expect(alex.announcement.value).toContain('category 5');
        expect(server.reloads).toBe(0);
        expect(asks()).toBe(false);
    });

    it('is kept when a session has run out and the same sign-in goes on', async () => {
        const { row, choose, first, scope } = sam();
        choose(row('Gym'), 2);
        await settled();
        choose(row('Gym'), 3);
        server.component = 'Dashboard';
        scope.stop();
        signIn('sam');
        first.come({});
        await settled();

        expect(server.sent.at(-1)).toEqual(['/Gym', 3]);
    });
});

describe('a choice when the same person has signed in again in another window', () => {
    const again = 'You have signed in again. Reload the page and try again.';
    const signInElsewhere = (): void => {
        document.cookie = 'sign_in_mark=again';
    };

    it('is not sent, and the row and the page say so', async () => {
        const { row, choose, shown, stateOf, outdated, announcement } = page();
        signInElsewhere();
        choose(row('Gym'), 2);
        await settled();

        expect(server.sent).toEqual([]);
        expect(server.reloads).toBe(0);
        expect(stateOf('Gym')).toEqual({
            status: 'failed',
            text: `Not saved. ${again}`,
        });
        expect(shown(row('Gym'))).toBe(1);
        expect(announcement.value).toContain('Not saved.');
        expect(outdated.value).toBe(again);
        expect(asks()).toBe(false);
    });

    it('says it of all that waited, and of the sent one that it may be saved', async () => {
        const first = later();
        server.answers = [first.answer];
        const { row, choose, stateOf } = page();
        choose(row('Gym'), 2);
        choose(row('Loan'), 3);
        await settled();
        signInElsewhere();
        first.come({});
        await settled();

        expect(server.sent).toEqual([['/Gym', 2]]);
        expect(stateOf('Gym')?.text).toBe(
            'It may have been saved. Reload the page to see.',
        );
        expect(stateOf('Loan')?.text).toBe(`Not saved. ${again}`);
        expect(server.reloads).toBe(0);
        expect(asks()).toBe(false);
    });
});
