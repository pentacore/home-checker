import { router, useHttp, usePage } from '@inertiajs/vue3';
import { getCurrentScope, onScopeDispose, reactive, ref } from 'vue';
import type { Ref } from 'vue';
import { toast } from 'vue-sonner';
import { useApiAction } from '@/composables/useApiAction';
import { useTranslate } from '@/composables/useTranslate';
import type { Translate } from '@/composables/useTranslate';
import type { RouteDefinition } from '@/wayfinder';

/** Something that has a category, or none, and the request that changes it. */
export type CategoryChoice = {
    key: string;
    name: string;
    /** What is saved, as far as the page knows. */
    category: number | null;
    route: RouteDefinition<'patch'>;
};

export type ChoiceState = {
    status: 'saving' | 'saved' | 'failed';
    text: string;
};

type Reading = { only?: string[] };

/** The page for categories while it is shown. */
type ShownPage = {
    rows: Readonly<Ref<CategoryChoice[]>>;
    nameOf: (category: number | null) => string;
    store: (row: CategoryChoice, category: number | null) => void;
    announcement: Ref<string>;
    gone: Ref<string | null>;
    t: Translate;
    /** Sends a choice when its turn comes. */
    send: (row: CategoryChoice, category: number | null) => Promise<Answer>;
    /** Whether the page that is shown could be read again. */
    read: (reading?: Reading) => Promise<boolean>;
};

type Answer = { isSaved: boolean; reason: string; wasLost: boolean };

/*
 * What is chosen is kept here and not in the page: a visit is never held back, so a choice can still be on its way when the
 * page is left, and the page may be opened again before it is done.
 */

/** What was chosen on the rows that are not done. */
const wanted = reactive(new Map<string, number | null>());
/** What the server took since the page was read: the props have it a moment later. */
const taken = reactive(new Map<string, number | null>());
/** The rows of which nobody knows what the server has: an answer was lost, and the page could not be read again. */
const unsure = new Set<string>();
const states = reactive(new Map<string, ChoiceState>());

/** Null while another page is shown. */
let shownPage: ShownPage | null = null;
/** Whether anything has been chosen: what the browser's history has of the page may be older than that. */
let hasChosen = false;
/** Whether something was saved after the last visit began: the page it leads to may have been made before that. */
let savedSinceVisit = false;

/** The browser asks before it closes the app while something is not saved. */
const askFirst = (event: BeforeUnloadEvent): void => event.preventDefault();

const savedOf = (row: CategoryChoice): number | null =>
    taken.has(row.key) ? (taken.get(row.key) ?? null) : row.category;

/** The pages that show categories, or sums by them. */
const SHOWS_CATEGORIES = [
    'personal/Expenses',
    'personal/Categorise',
    'ledger/Index',
    'costs/Index',
];

/** How the page that is shown is read again; null when it has nothing of categories. */
function readingOf(): Reading | null {
    const { component, props } = usePage();

    // The part alone, so that a range that is being typed there is left as it is.
    if (component === 'statistics/Index') {
        return props.tab === 'categories'
            ? { only: ['categories', 'categoryNames'] }
            : null;
    }

    return SHOWS_CATEGORIES.includes(component) ? {} : null;
}

function readOther(page: ShownPage): void {
    const reading = readingOf();

    if (reading !== null) {
        void page.read(reading);
    }
}

function finish(
    page: ShownPage,
    row: CategoryChoice,
    status: 'saved' | 'failed',
    text: string,
): void {
    states.set(row.key, { status, text });
    page.announcement.value = `${row.name}: ${text}`;
}

/** Reads the page for categories again. Opened anew meanwhile, it is that one that must be read. */
async function readShown(): Promise<boolean> {
    for (;;) {
        const page = shownPage;

        if (page === null) {
            return false;
        }

        const isRead = await page.read();

        if (page === shownPage) {
            return isRead;
        }
    }
}

/** Saves what is wanted of a row until nothing more is. `started` is the page where it was chosen, which may be left. */
async function work(row: CategoryChoice, started: ShownPage): Promise<void> {
    const { t } = started;
    /** Undefined while nobody knows what the server has. */
    let known: number | null | undefined = unsure.has(row.key)
        ? undefined
        : savedOf(row);

    for (;;) {
        const chosen = wanted.get(row.key) ?? null;
        const isChanged = (): boolean =>
            (wanted.get(row.key) ?? null) !== chosen;

        if (chosen === known) {
            if (shownPage !== null) {
                finish(
                    shownPage,
                    row,
                    'saved',
                    t('Saved: :what', { what: shownPage.nameOf(chosen) }),
                );
            }

            return;
        }

        const { isSaved, reason, wasLost } = await started.send(row, chosen);

        if (isSaved) {
            known = chosen;
            taken.set(row.key, chosen);
            unsure.delete(row.key);
            savedSinceVisit = true;
            shownPage?.store(row, chosen);

            continue;
        }

        if (wasLost) {
            known = undefined;
            unsure.add(row.key);
            savedSinceVisit = true;
        }

        if (isChanged()) {
            continue;
        }

        const isRead = await readShown();
        const page = shownPage;

        if (page === null) {
            if (isChanged()) {
                continue;
            }

            if (wasLost) {
                toast.warning(
                    t('The category of :name may have been saved.', {
                        name: row.name,
                    }),
                );
            } else {
                toast.error(
                    t('The category of :name was not saved.', {
                        name: row.name,
                    }),
                );
            }

            return;
        }

        const now = page.rows.value.find(({ key }) => key === row.key);

        if (isRead && now === undefined) {
            page.gone.value = t(':name is no longer there.', {
                name: row.name,
            });
            page.announcement.value = '';

            return;
        }

        if (isRead && now !== undefined) {
            known = savedOf(now);
        }

        // Chosen again meanwhile, or saved after all.
        if (isChanged() || known === chosen) {
            continue;
        }

        finish(
            page,
            row,
            'failed',
            !wasLost
                ? t('Not saved. :reason', { reason })
                : isRead
                  ? t('Not saved. No answer came. Choose again.')
                  : t('It may have been saved. Reload the page to see.'),
        );

        return;
    }
}

async function save(row: CategoryChoice, page: ShownPage): Promise<void> {
    window.addEventListener('beforeunload', askFirst);

    await work(row, page);

    wanted.delete(row.key);

    if (states.get(row.key)?.status === 'saving') {
        states.delete(row.key);
    }

    if (wanted.size > 0) {
        return;
    }

    window.removeEventListener('beforeunload', askFirst);

    if (shownPage === null) {
        readOther(page);
    }
}

/**
 * Saves each choice of a category as it is made. The rows are the page's own props: `store` puts what is saved there.
 *
 * The requests of all rows go one after the other (`useApiAction`), and those that read the page again too, so that nothing
 * older ever takes the place of something newer. A row that is changed again while it is being saved ends with the last
 * choice. When a choice is refused the page is read again, and the row shows what is saved.
 *
 * What is on its way when the page is left is finished all the same. Then the page that is shown instead is told of what was
 * not saved, and is read again if it shows categories; and the page for categories is read again when it is opened anew.
 */
export function useCategoryChoices(
    rows: ShownPage['rows'],
    nameOf: ShownPage['nameOf'],
    store: ShownPage['store'],
) {
    const { t } = useTranslate();
    const { message, lost, run } = useApiAction();

    let body: { category_id: number | null } = { category_id: null };
    const form = useHttp({}).transform(() => body);

    const page: ShownPage = {
        rows,
        nameOf,
        store,
        /** For a screen reader: what became of the last choice, with its name. */
        announcement: ref(''),
        /** What to say of a row that is not there any longer. */
        gone: ref(null),
        t,
        send: async (row, category) => {
            const isSaved = await run(() => {
                // The form is one for all rows: it is filled in when it is this one's turn.
                body = { category_id: category };

                return form.submit(row.route);
            });

            return {
                isSaved,
                reason: message.value ?? '',
                wasLost: lost.value,
            };
        },
        read: (reading = {}) =>
            run(
                () =>
                    new Promise((resolve) => {
                        let answer: true | undefined;

                        router.reload({
                            ...reading,
                            onSuccess: () => {
                                answer = true;

                                // Only the page for categories has what was taken in its props.
                                if (shownPage === page) {
                                    taken.clear();
                                    unsure.clear();
                                }
                            },
                            onFinish: () => resolve(answer),
                        });
                    }),
            ),
    };

    shownPage = page;

    for (const key of states.keys()) {
        if (!wanted.has(key)) {
            states.delete(key);
        }
    }

    const stopListening = router.on('start', ({ detail }) => {
        if (!detail.visit.async) {
            savedSinceVisit = false;
        }
    });

    if (hasChosen) {
        void page.read();
    }

    if (getCurrentScope()) {
        onScopeDispose(() => {
            stopListening();

            if (shownPage !== page) {
                return;
            }

            shownPage = null;

            if (savedSinceVisit && wanted.size === 0) {
                readOther(page);
            }
        });
    }

    const shown = (row: CategoryChoice): number | null =>
        wanted.has(row.key) ? (wanted.get(row.key) ?? null) : savedOf(row);

    const stateOf = (key: string): ChoiceState | undefined => states.get(key);

    function choose(row: CategoryChoice, category: number | null): void {
        const isWorking = wanted.has(row.key);

        hasChosen = true;
        wanted.set(row.key, category);
        states.set(row.key, { status: 'saving', text: t('Saving …') });
        page.gone.value = null;

        if (!isWorking) {
            void save(row, page);
        }
    }

    return {
        shown,
        savedOf,
        stateOf,
        choose,
        announcement: page.announcement,
        gone: page.gone,
    };
}
