import { flushPromises, mount } from '@vue/test-utils';
import type { VueWrapper } from '@vue/test-utils';
import {
    afterEach,
    beforeEach,
    describe,
    expect,
    it,
    vi,
} from 'vite-plus/test';
import { defineComponent, h, nextTick, reactive } from 'vue';
import CategorySelect from '@/components/CategorySelect.vue';
import type { CategoryResource } from '@/typefinder/resources';

type Sent = { method: string; url: string; name: unknown };

/** What the server answers, request by request, and what it was sent; and the page on the screen. */
const app = vi.hoisted(() => ({
    sent: [] as unknown[],
    answers: [] as (() => Promise<unknown>)[],
    page: {} as { props: Record<string, unknown> },
}));

vi.mock('@inertiajs/vue3', async (importOriginal) => ({
    ...(await importOriginal<Record<string, unknown>>()),
    usePage: () => app.page,
    router: {
        replaceProp: (name: string, change: (value: unknown) => unknown) => {
            app.page.props[name] = change(app.page.props[name]);
        },
    },
    useHttp: (data: { name?: string }) => {
        const form = reactive({
            name: data.name,
            errors: {} as Record<string, string>,
            processing: false,
            clearErrors: () => {
                form.errors = {};
            },
            submit: async ({ method, url }: Sent) => {
                app.sent.push({ method, url, name: form.name });

                const answer = await app.answers.shift()?.();

                if (answer !== undefined && 'refused' in (answer as object)) {
                    form.errors = (
                        answer as { refused: typeof form.errors }
                    ).refused;

                    return undefined;
                }

                return answer;
            },
        });

        return form;
    },
}));

const food = { id: 1, name: 'Mat', removed: false };
const garden = { id: 2, name: 'Trädgård', removed: true };
const travel = { id: 3, name: 'Resor', removed: false };

const answersWith = (...answers: (() => Promise<unknown>)[]): void => {
    app.answers = answers;
};
const made = (data: unknown) => () => Promise.resolve({ data });
const refused = (errors: Record<string, string>) => () =>
    Promise.resolve({ refused: errors });
const lost = () => Promise.reject(new Error('Network error'));

const submitted = vi.fn();
let wrapper: VueWrapper;

/** The select in a form, on a page that has the list. */
function shown(id = 'expense-category', chosen: number | null = 1) {
    const state = reactive({ chosen, open: true });

    wrapper = mount(
        defineComponent({
            setup: () => () =>
                h(
                    'form',
                    {
                        onSubmit: (event: Event) => {
                            event.preventDefault();
                            submitted();
                        },
                    },
                    state.open
                        ? h(CategorySelect, {
                              id,
                              categories: app.page.props
                                  .categories as CategoryResource[],
                              modelValue: state.chosen,
                              'onUpdate:modelValue': (value: number | null) => {
                                  state.chosen = value;
                              },
                          })
                        : undefined,
                ),
        }),
        { attachTo: document.body },
    );

    return state;
}

const options = (): string[] =>
    [...document.querySelectorAll('[role="option"]')].map(
        (option) => option.textContent?.trim() ?? '',
    );

const nameField = () =>
    document.querySelector<HTMLInputElement>('#expense-category-new');

async function openList(): Promise<void> {
    await wrapper.get('#expense-category').trigger('keydown', { key: 'Enter' });
    await flushPromises();
}

async function askForNew(): Promise<void> {
    await openList();
    const last = [...document.querySelectorAll('[role="option"]')].at(-1);

    last?.dispatchEvent(
        new KeyboardEvent('keydown', { key: 'Enter', bubbles: true }),
    );
    await flushPromises();
}

async function add(name: string): Promise<void> {
    await wrapper.get('#expense-category-new').setValue(name);
    await wrapper
        .get('#expense-category-new')
        .trigger('keydown', { key: 'Enter' });
    await flushPromises();
}

beforeEach(() => {
    vi.stubGlobal(
        'ResizeObserver',
        class {
            observe = (): void => undefined;
            unobserve = (): void => undefined;
            disconnect = (): void => undefined;
        },
    );
    Element.prototype.scrollIntoView = () => undefined;
    app.sent = [];
    app.answers = [];
    app.page = reactive({
        props: {
            locale: 'en',
            translations: {},
            signInMark: 'sam',
            auth: { user: { id: 1, role: 'manager' } },
            categories: [food, garden],
        },
    });
    submitted.mockReset();
});

afterEach(() => {
    wrapper.unmount();
    document.cookie = 'sign_in_mark=; max-age=0';
});

describe('a new category where one is chosen', () => {
    it('is the last choice', async () => {
        shown();
        await openList();

        expect(options()).toEqual([
            'Without a category',
            'Mat',
            'New category…',
        ]);
    });

    it('is not offered to a contributor', async () => {
        app.page.props.auth = { user: { id: 2, role: 'contributor' } };
        shown();
        await openList();

        expect(options()).toEqual(['Without a category', 'Mat']);
    });

    it('is asked for without changing what is chosen', async () => {
        const state = shown();
        await askForNew();

        expect(nameField()).not.toBeNull();
        expect(state.chosen).toBe(1);
    });

    it('is saved, listed and chosen, and the form is not sent', async () => {
        answersWith(made(travel));
        const state = shown();
        await askForNew();
        await add('  Resor ');

        expect(app.sent).toEqual([
            { method: 'post', url: '/api/v1/categories', name: 'Resor' },
        ]);
        expect(app.page.props.categories).toEqual([food, travel, garden]);
        expect(state.chosen).toBe(3);
        expect(nameField()).toBeNull();
        expect(submitted).not.toHaveBeenCalled();
    });

    it('is the one there is when the name is in use', async () => {
        const state = shown('expense-category', null);
        await askForNew();
        await add('mAT');

        expect(app.sent).toEqual([]);
        expect(state.chosen).toBe(1);
        expect(nameField()).toBeNull();
    });

    it('is the one somebody else has added meanwhile', async () => {
        answersWith(
            refused({ name: 'There is already a category with this name.' }),
            made([food, travel, garden]),
        );
        const state = shown();
        await askForNew();
        await add('resor');

        expect((app.sent as Sent[]).map(({ method }) => method)).toEqual([
            'post',
            'get',
        ]);
        expect(app.page.props.categories).toEqual([food, travel, garden]);
        expect(state.chosen).toBe(3);
        expect(nameField()).toBeNull();
    });

    it('is a removed one that is back', async () => {
        const back = { ...garden, removed: false };

        answersWith(made(back));
        const state = shown();
        await askForNew();
        await add('trädgård');

        expect(app.page.props.categories).toEqual([food, back]);
        expect(state.chosen).toBe(2);
    });

    it('needs a name', async () => {
        shown();
        await askForNew();
        await add('  ');

        expect(app.sent).toEqual([]);
        expect(wrapper.text()).toContain('Give the category a name.');
    });

    it('keeps the name when it is refused', async () => {
        answersWith(
            refused({ name: 'The name is too long.' }),
            made([food, garden]),
        );
        const state = shown();
        await askForNew();
        await add('Resor');

        expect(wrapper.text()).toContain('The name is too long.');
        expect(nameField()?.value).toBe('Resor');
        expect(nameField()?.getAttribute('aria-invalid')).toBe('true');
        expect(state.chosen).toBe(1);
    });

    it('keeps the name when no answer comes, and can be sent again', async () => {
        answersWith(lost, made(travel));
        const state = shown();
        await askForNew();
        await add('Resor');

        expect(wrapper.text()).toContain('Something went wrong.');
        expect(nameField()?.value).toBe('Resor');

        await add('Resor');

        expect(state.chosen).toBe(3);
    });

    it('is given up with Escape, which goes no further', async () => {
        const heard = vi.fn();
        document.body.addEventListener('keydown', heard);
        const state = shown();
        await askForNew();
        heard.mockReset();
        await wrapper
            .get('#expense-category-new')
            .trigger('keydown', { key: 'Escape' });
        document.body.removeEventListener('keydown', heard);

        expect(nameField()).toBeNull();
        expect(heard).not.toHaveBeenCalled();
        expect(state.chosen).toBe(1);
    });

    it('holds the form back while a name is typed that is not added', async () => {
        shown();
        await askForNew();
        const form = wrapper.get('form').element as HTMLFormElement;

        expect(form.checkValidity()).toBe(true);

        await wrapper.get('#expense-category-new').setValue('Resor');
        await nextTick();

        expect(form.checkValidity()).toBe(false);
        expect(nameField()?.validationMessage).toBe(
            'Add the category or cancel it first.',
        );
    });

    it('stays in the list when the form is closed before the answer', async () => {
        let answer: (value: unknown) => void = () => undefined;

        answersWith(
            () =>
                new Promise((resolve) => {
                    answer = resolve;
                }),
        );
        const state = shown();
        await askForNew();
        await add('Resor');
        state.open = false;
        await nextTick();
        answer({ data: travel });
        await flushPromises();

        expect(app.page.props.categories).toEqual([food, travel, garden]);
        expect(state.chosen).toBe(1);
    });

    it('is never sent as the next to sign in', async () => {
        document.cookie = 'sign_in_mark=alex';
        shown();
        await askForNew();
        await add('Resor');

        expect(app.sent).toEqual([]);
        expect(nameField()?.value).toBe('Resor');
        expect(wrapper.text()).toContain('You have signed in again.');
    });
});
