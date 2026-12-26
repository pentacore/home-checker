import { router, useHttp } from '@inertiajs/vue3';
import { getCurrentScope, onScopeDispose, reactive, ref } from 'vue';
import type { Ref } from 'vue';
import { useApiAction } from '@/composables/useApiAction';
import { useTranslate } from '@/composables/useTranslate';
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

/**
 * Saves each choice of a category as it is made. The rows are the page's own props: `store` puts what is saved there.
 *
 * The requests of all rows go one after the other (`useApiAction`), and those that read the page again too, so that nothing
 * older ever takes the place of something newer. A row that is changed again while it is being saved ends with the last
 * choice. When a choice is refused the page is read again, and the row shows what is saved.
 */
export function useCategoryChoices(
    rows: Readonly<Ref<CategoryChoice[]>>,
    nameOf: (category: number | null) => string,
    store: (row: CategoryChoice, category: number | null) => void,
) {
    const { t } = useTranslate();
    const { message, lost, run } = useApiAction();

    let body: { category_id: number | null } = { category_id: null };
    const form = useHttp({}).transform(() => body);

    /** What was chosen on the rows that are not done. */
    const wanted = reactive(new Map<string, number | null>());
    /** What the server took since the page was read: the props have it a moment later. */
    const taken = reactive(new Map<string, number | null>());
    /** The rows of which nobody knows what the server has: an answer was lost, and the page could not be read again. */
    const unsure = new Set<string>();
    const states = reactive(new Map<string, ChoiceState>());
    /** For a screen reader: what became of the last choice, with its name. */
    const announcement = ref('');
    /** What to say of a row that is not there any longer. */
    const gone = ref<string | null>(null);

    const rowOf = (key: string): CategoryChoice | undefined =>
        rows.value.find((row) => row.key === key);

    /** Whoever has left the page still gets the last choice saved, but the props are those of another page by then. */
    let hasLeft = false;

    if (getCurrentScope()) {
        onScopeDispose(() => {
            hasLeft = true;
        });
    }

    const savedOf = (row: CategoryChoice): number | null =>
        taken.has(row.key) ? (taken.get(row.key) ?? null) : row.category;

    const shown = (row: CategoryChoice): number | null =>
        wanted.has(row.key) ? (wanted.get(row.key) ?? null) : savedOf(row);

    const stateOf = (key: string): ChoiceState | undefined => states.get(key);

    function send(
        row: CategoryChoice,
        category: number | null,
    ): Promise<boolean> {
        return run(() => {
            // The form is one for all rows: it is filled in when it is this one's turn.
            body = { category_id: category };

            return form.submit(row.route);
        });
    }

    /** Whether the page could be read again. */
    const readAgain = (): Promise<boolean> =>
        run(
            () =>
                new Promise((resolve) => {
                    let answer: true | undefined;

                    router.reload({
                        onSuccess: () => {
                            taken.clear();
                            unsure.clear();
                            answer = true;
                        },
                        onFinish: () => resolve(answer),
                    });
                }),
        );

    function finish(row: CategoryChoice, state: ChoiceState): void {
        wanted.delete(row.key);
        states.set(row.key, state);
        announcement.value = `${row.name}: ${state.text}`;
    }

    const saved = (category: number | null): ChoiceState => ({
        status: 'saved',
        text: t('Saved: :what', { what: nameOf(category) }),
    });

    async function work(row: CategoryChoice): Promise<void> {
        /** Undefined while nobody knows what the server has. */
        let known: number | null | undefined = unsure.has(row.key)
            ? undefined
            : savedOf(row);

        for (;;) {
            const chosen = wanted.get(row.key) ?? null;

            if (chosen === known) {
                finish(row, saved(chosen));

                return;
            }

            if (await send(row, chosen)) {
                known = chosen;
                taken.set(row.key, chosen);
                unsure.delete(row.key);

                if (!hasLeft) {
                    store(row, chosen);
                }

                continue;
            }

            const reason = message.value;
            const wasLost = lost.value;

            if (wasLost) {
                known = undefined;
                unsure.add(row.key);
            }

            const isChanged = (): boolean =>
                (wanted.get(row.key) ?? null) !== chosen;

            if (isChanged()) {
                continue;
            }

            if (hasLeft) {
                return;
            }

            const isRead = await readAgain();
            const now = rowOf(row.key);

            if (isRead && now !== undefined) {
                known = savedOf(now);
            }

            if (isRead && now === undefined) {
                wanted.delete(row.key);
                states.delete(row.key);
                gone.value = t(':name is no longer there.', { name: row.name });
                announcement.value = '';

                return;
            }

            // Chosen again meanwhile, or saved after all.
            if (isChanged() || known === chosen) {
                continue;
            }

            finish(row, {
                status: 'failed',
                text: !wasLost
                    ? t('Not saved. :reason', { reason: reason ?? '' })
                    : isRead
                      ? t('Not saved. No answer came. Choose again.')
                      : t('It may have been saved. Reload the page to see.'),
            });

            return;
        }
    }

    function choose(row: CategoryChoice, category: number | null): void {
        const isWorking = wanted.has(row.key);

        wanted.set(row.key, category);
        states.set(row.key, { status: 'saving', text: t('Saving …') });
        gone.value = null;

        if (!isWorking) {
            void work(row);
        }
    }

    return { shown, savedOf, stateOf, choose, announcement, gone };
}
