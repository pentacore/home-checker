import { router, useHttp, usePage } from '@inertiajs/vue3';
import { getCurrentScope, nextTick, onScopeDispose, reactive, ref } from 'vue';
import type { Ref } from 'vue';
import { toast } from 'vue-sonner';
import { useApiAction } from '@/composables/useApiAction';
import { useTranslate } from '@/composables/useTranslate';
import type { Translate } from '@/composables/useTranslate';
import { drawnMark, isOfAnother, whenPageMustGo } from '@/lib/signedOutPages';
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
    outdated: Ref<string | null>;
    t: Translate;
    /** Sends a choice when its turn comes. Like `read`, only while the sign-in is the same (`useApiAction`). */
    send: (row: CategoryChoice, category: number | null) => Promise<Answer>;
    /** Whether the page that is shown could be read again. */
    read: (queue: Queue, reading?: Reading) => Promise<boolean>;
};

type Answer = { isSaved: boolean; reason: string; wasLost: boolean };

type Failure = { name: string; wasLost: boolean };

/** What has been chosen in one sign-in. */
type Queue = {
    mark: unknown;
    /** Whether something was saved after the last visit began: the page it leads to may have been made before that. */
    savedSinceVisit: boolean;
    /** What failed while a visit was loading, and was told on the page that it leaves. */
    failedInVisit: Failure[];
    /** What failed while a page was shown that has no place to tell it. */
    untold: Failure[];
};

/*
 * What is chosen is kept here and not in the page: a visit is never held back, so a choice can still be on its way when the
 * page is left, and the page may be opened again before it is done.
 *
 * A sign-out and a sign-in are visits too, so it could still be on its way when somebody else has signed in. It belongs to
 * the sign-in it was made in: see `isOurs`.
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
/** Null until something is chosen. */
let current: Queue | null = null;
let isVisiting = false;
/** Whether the last visit was ended by another, which begins at once. */
let isInterrupted = false;

/** Forgets all that was chosen, without a word. */
function drop(): void {
    current = null;
    wanted.clear();
    taken.clear();
    unsure.clear();
    states.clear();
    window.removeEventListener('beforeunload', askFirst);
}

/**
 * Whether a queue is of the sign-in that this browser has now, or of the page that is still on the screen; what is left of
 * another is dropped. Ask after every wait, before anything is told or written: the next person must not hear of it. Nothing is
 * sent or read for a page that is only still on the screen (`useApiAction`), and what is chosen there is told as not saved.
 */
function isOurs(queue: Queue | null): queue is Queue {
    if (queue === null || queue !== current) {
        return false;
    }

    if (isOfAnother(queue.mark) && drawnMark() !== queue.mark) {
        drop();

        return false;
    }

    return true;
}

/** The queue of the sign-in that the page on the screen was made for. */
function queueNow(): Queue {
    const mark = drawnMark();

    if (current?.mark !== mark) {
        drop();
    }

    current ??= {
        mark,
        savedSinceVisit: false,
        failedInVisit: [],
        untold: [],
    };

    return current;
}

/** The browser asks before it closes the app while something is not saved. */
function askFirst(event: BeforeUnloadEvent): void {
    if (isOurs(current)) {
        event.preventDefault();
    }
}

whenPageMustGo(() => {
    // An entry from before the person's own sign-in is asked for again too, and what they chose is still theirs.
    if (current !== null && isOfAnother(current.mark)) {
        drop();
    }
});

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

function readOther(queue: Queue, page: ShownPage): void {
    const reading = readingOf();

    if (reading !== null) {
        void page.read(queue, reading);
    }
}

/** The layout of these pages (app.ts) has no Toaster. */
const canTell = (): boolean => !usePage().component.startsWith('auth/');

/** Tells on the page that is shown, or on the first one after it that can. */
async function tell(queue: Queue, t: Translate, failure: Failure) {
    if (!canTell()) {
        queue.untold.push(failure);

        if (queue.untold.length > 1) {
            return;
        }

        const stop = router.on('navigate', () => {
            if (!isOurs(queue)) {
                stop();
            } else if (canTell()) {
                stop();
                queue.untold
                    .splice(0)
                    .forEach((each) => void tell(queue, t, each));
            }
        });

        return;
    }

    // The page may be drawn only now, and its Toaster with it.
    await nextTick();

    if (!isOurs(queue)) {
        return;
    }

    const { name, wasLost } = failure;

    if (wasLost) {
        toast.warning(
            t('The category of :name may have been saved.', { name }),
        );
    } else {
        toast.error(t('The category of :name was not saved.', { name }));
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

/** The page that is shown is about to go, if a visit is loading: then it is told on the next one too. */
function tellAfterVisit(queue: Queue, failure: Failure): void {
    if (isVisiting) {
        queue.failedInVisit.push(failure);
    }
}

/** Reads the page for categories again. Opened anew meanwhile, it is that one that must be read. */
async function readShown(queue: Queue): Promise<boolean> {
    for (;;) {
        const page = shownPage;

        if (page === null || !isOurs(queue)) {
            return false;
        }

        const isRead = await page.read(queue);

        if (page === shownPage) {
            return isRead;
        }
    }
}

/** Saves what is wanted of a row until nothing more is. `started` is the page where it was chosen, which may be left. */
async function work(
    queue: Queue,
    row: CategoryChoice,
    started: ShownPage,
): Promise<void> {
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

        if (!isOurs(queue)) {
            return;
        }

        if (isSaved) {
            known = chosen;
            taken.set(row.key, chosen);
            unsure.delete(row.key);
            queue.savedSinceVisit = true;
            shownPage?.store(row, chosen);

            continue;
        }

        if (wasLost) {
            known = undefined;
            unsure.add(row.key);
            queue.savedSinceVisit = true;
        }

        if (isChanged()) {
            continue;
        }

        const isRead = await readShown(queue);

        if (!isOurs(queue)) {
            return;
        }

        const page = shownPage;
        const failure = { name: row.name, wasLost };

        if (page === null) {
            if (isChanged()) {
                continue;
            }

            await tell(queue, t, failure);

            return;
        }

        const now = page.rows.value.find(({ key }) => key === row.key);

        if (isRead && now === undefined) {
            tellAfterVisit(queue, failure);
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

        if (isOfAnother(queue.mark)) {
            page.outdated.value = reason;
        }

        tellAfterVisit(queue, failure);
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

async function save(
    queue: Queue,
    row: CategoryChoice,
    page: ShownPage,
): Promise<void> {
    window.addEventListener('beforeunload', askFirst);

    await work(queue, row, page);

    if (!isOurs(queue)) {
        return;
    }

    wanted.delete(row.key);

    if (states.get(row.key)?.status === 'saving') {
        states.delete(row.key);
    }

    if (wanted.size > 0) {
        return;
    }

    window.removeEventListener('beforeunload', askFirst);

    if (shownPage === null) {
        readOther(queue, page);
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
 * not saved, and is read again if it shows categories; and the page for categories is read again when it is opened anew. All
 * this ends with the sign-in: a request that has gone may be carried out, but nothing more is sent, and nothing told but on the
 * page where it was chosen, if that is still on the screen.
 */
export function useCategoryChoices(
    rows: ShownPage['rows'],
    nameOf: ShownPage['nameOf'],
    store: ShownPage['store'],
) {
    const { t } = useTranslate();
    const { run } = useApiAction();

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
        /** Why nothing more can be saved here before the page is loaded again: there has been another sign-in. */
        outdated: ref(null),
        t,
        send: async (row, category) => {
            // Of its own: the one behind it in the line can be refused at once, before the message of this one is read.
            const { message, lost, run: send } = useApiAction();
            const isSaved = await send(() => {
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
        read: (queue, reading = {}) =>
            run(
                () =>
                    new Promise((resolve) => {
                        let answer: true | undefined;

                        router.reload({
                            ...reading,
                            onSuccess: () => {
                                answer = true;

                                // Only the page for categories has what was taken in its props.
                                if (shownPage === page && isOurs(queue)) {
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
    isVisiting = false;
    isInterrupted = false;

    // What was chosen before may be of somebody else.
    const before = isOurs(current) ? current : null;

    for (const key of states.keys()) {
        if (!wanted.has(key)) {
            states.delete(key);
        }
    }

    const stopStart = router.on('start', ({ detail }) => {
        if (!detail.visit.async) {
            isVisiting = true;

            if (current !== null) {
                current.savedSinceVisit = false;

                // What failed during a visit that this one took the place of has not been told on the page that comes.
                if (!isInterrupted) {
                    current.failedInVisit = [];
                }
            }

            isInterrupted = false;
        }
    });
    const stopFinish = router.on('finish', ({ detail }) => {
        if (!detail.visit.async) {
            const { completed, interrupted } = detail.visit;

            isVisiting = false;
            isInterrupted = !completed && interrupted;

            // It leads to no other page, and this one has told it.
            if (!completed && !interrupted && current !== null) {
                current.failedInVisit = [];
            }
        }
    });

    // What the browser's history has of the page may be older than what was chosen.
    if (before !== null) {
        void page.read(before);
    }

    if (getCurrentScope()) {
        onScopeDispose(() => {
            stopStart();
            stopFinish();

            if (shownPage !== page) {
                return;
            }

            shownPage = null;
            isVisiting = false;

            const queue = current;

            if (!isOurs(queue)) {
                return;
            }

            queue.failedInVisit
                .splice(0)
                .forEach((failure) => void tell(queue, t, failure));

            if (queue.savedSinceVisit && wanted.size === 0) {
                readOther(queue, page);
            }
        });
    }

    const shown = (row: CategoryChoice): number | null =>
        wanted.has(row.key) ? (wanted.get(row.key) ?? null) : savedOf(row);

    const stateOf = (key: string): ChoiceState | undefined => states.get(key);

    function choose(row: CategoryChoice, category: number | null): void {
        // Before anything is asked of the state: what is left of somebody else goes here.
        const queue = queueNow();
        const isWorking = wanted.has(row.key);

        wanted.set(row.key, category);
        states.set(row.key, { status: 'saving', text: t('Saving …') });
        page.gone.value = null;

        if (!isWorking) {
            void save(queue, row, page);
        }
    }

    return {
        shown,
        savedOf,
        stateOf,
        choose,
        announcement: page.announcement,
        gone: page.gone,
        outdated: page.outdated,
    };
}
