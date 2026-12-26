import { beforeEach, expect, it, vi } from 'vite-plus/test';
import { ref } from 'vue';
import { useCategoryChoices } from '@/composables/useCategoryChoices';
import { keepSignedOutPagesAway } from '@/lib/signedOutPages';

vi.mock('vue-sonner', () => ({ toast: { error: vi.fn(), warning: vi.fn() } }));

vi.mock('@inertiajs/vue3', async (importOriginal) => ({
    ...(await importOriginal<Record<string, unknown>>()),
    usePage: () => ({
        component: 'personal/Categorise',
        props: { locale: 'en', translations: {}, signInMark: 'sam' },
    }),
    router: { on: () => () => undefined, reload: vi.fn(), flushAll: vi.fn() },
    useHttp: () => ({
        // It never answers.
        transform: () => ({ submit: () => new Promise(() => undefined) }),
    }),
}));

/** Whether the browser asks before the page goes. */
function asks(): boolean {
    const event = new Event('beforeunload', { cancelable: true });
    window.dispatchEvent(event);

    return event.defaultPrevented;
}

beforeEach(() => {
    document.cookie = 'sign_in_mark=sam';
    document.head.innerHTML = '<meta name="sign-in-mark" content="sam">';
    vi.spyOn(performance, 'getEntriesByType').mockReturnValue([]);
    vi.spyOn(document, 'visibilityState', 'get').mockReturnValue('visible');
});

const row = {
    key: 'gym',
    name: 'Gym',
    category: 1,
    route: { url: '/gym', method: 'patch' as const },
};

it('lets a page go that must, although a category is not saved', async () => {
    // The browser of the tests cannot load a page, which it says as an error.
    vi.spyOn(console, 'error').mockImplementation(() => undefined);
    await keepSignedOutPagesAway();
    const { choose, shown, stateOf } = useCategoryChoices(
        ref([row]),
        String,
        vi.fn(),
    );
    choose(row, 2);
    expect(asks()).toBe(true);
    document.dispatchEvent(new Event('visibilitychange'));
    expect(asks()).toBe(true);

    document.cookie = 'sign_in_mark=alex';
    document.dispatchEvent(new Event('visibilitychange'));

    expect(document.body.inert).toBe(true);
    // Dropped already when the page was asked for, not only when the browser would ask.
    expect(stateOf('gym')).toBeUndefined();
    expect(shown(row)).toBe(1);
    expect(asks()).toBe(false);
});

it('keeps what the person has chosen when an entry from before their sign-in is asked for', async () => {
    // The browser of the tests cannot load a page, which it says as an error.
    vi.spyOn(console, 'error').mockImplementation(() => undefined);
    await keepSignedOutPagesAway();
    const { choose, shown } = useCategoryChoices(ref([row]), String, vi.fn());
    choose(row, 2);
    window.dispatchEvent(
        new PopStateEvent('popstate', {
            state: { page: { props: { signInMark: 'guest' } } },
        }),
    );

    // It is asked for again, and the browser asks the person first, since the choice is on its way.
    expect(document.body.inert).toBe(true);
    expect(shown(row)).toBe(2);
    expect(asks()).toBe(true);
});
