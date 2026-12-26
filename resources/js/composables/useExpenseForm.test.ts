import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { nextTick, reactive, ref } from 'vue';
import { useApiAction } from '@/composables/useApiAction';
import { useExpenseForm } from '@/composables/useExpenseForm';
import type { ExpenseFormOptions } from '@/composables/useExpenseForm';
import type { SavedPurchase } from '@/lib/expenses';
import type {
    PartyResource,
    PersonalExpenseResource,
} from '@/typefinder/resources';

type Sent = { method: string; url: string; body: Record<string, unknown> };

/** What the server answers, request by request, and what it was sent. */
const server = vi.hoisted(() => ({
    sent: [] as unknown[],
    answers: [] as (() => Promise<unknown>)[],
    reloads: 0,
    /** The sign-in the page on the screen was made for. */
    mark: 'sam',
}));

vi.mock('@inertiajs/vue3', async (importOriginal) => ({
    ...(await importOriginal<Record<string, unknown>>()),
    usePage: () => ({
        props: {
            locale: 'en',
            translations: {},
            auth: { user: { id: 1 } },
            signInMark: server.mark,
        },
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
            errors: {},
            clearErrors: () => undefined,
            transform: (made: () => unknown) => {
                body = made;

                return form;
            },
            submit: ({ method, url }: { method: string; url: string }) => {
                server.sent.push({ method, url, body: body() });

                return (
                    server.answers.shift() ?? (() => Promise.resolve({}))
                )();
            },
        };

        return form;
    },
}));

const sent = () => server.sent as Sent[];
const answersWith = (...answers: (() => Promise<unknown>)[]): void => {
    server.answers = answers;
};
const lost = () => Promise.reject(new Error('Network error'));
const refused = () => Promise.resolve(undefined);
const made = (id: unknown) => () => Promise.resolve({ data: { id } });

const party = (id: number, name: string): PartyResource => ({
    type: 'member',
    id,
    name,
    active: true,
});

const cards = [
    { id: 'card', name: 'Kortet', from: '2026-01', until: null },
    { id: 'old', name: 'Gamla kortet', from: '2026-01', until: '2026-06' },
];

const expense = (
    changes: Partial<PersonalExpenseResource> = {},
): PersonalExpenseResource => ({
    id: 'one',
    spent_on: '2026-12-05',
    description: 'Bio',
    category_id: 3,
    total: { minor: 20000, currency: 'SEK' },
    base: { minor: 20000, currency: 'SEK' },
    rate: null,
    rate_date: null,
    rate_overridden: false,
    card: null,
    upcoming: false,
    ...changes,
});

const inEuro = (changes: Partial<PersonalExpenseResource> = {}) =>
    expense({
        total: { minor: 1000, currency: 'EUR' },
        rate: '11.48000000',
        rate_overridden: true,
        ...changes,
    });

function opened(options: Partial<ExpenseFormOptions> = {}) {
    const props = reactive<ExpenseFormOptions>({
        expense: null,
        cards,
        parties: [party(1, 'Sam'), party(2, 'Alex')],
        ledgerReaders: [2],
        uncountedMonths: ['2026-12'],
        suggestions: [],
        baseCurrency: 'SEK',
        today: '2026-12-17',
        ...options,
    });
    const open = ref(true);
    const saved: SavedPurchase[][] = [];
    const form = useExpenseForm(props, open, (purchases) =>
        saved.push(purchases),
    );

    return { props, open, saved, form };
}

function typed(options: Partial<ExpenseFormOptions> = {}) {
    const all = opened(options);

    all.form.amountText.value = '600';
    all.form.description.value = 'Middag';

    return all;
}

beforeEach(() => {
    server.sent = [];
    server.answers = [];
    server.reloads = 0;
    server.mark = 'sam';
    document.cookie = 'sign_in_mark=sam';
});

describe('a month where the ledger does not count', () => {
    it('is told of when the expense is shared, by its day', () => {
        const { form } = typed();

        expect(form.uncountedMonth.value).toBeNull();
        form.isShared.value = true;
        expect(form.uncountedMonth.value).toBe('2026-12');
        form.day.value = '2027-01-02';
        expect(form.uncountedMonth.value).toBeNull();
    });

    it('raises what is left only when an own expense is in it', () => {
        const raises = (one: PersonalExpenseResource | null): boolean => {
            const { form } = opened({ expense: one });

            form.isShared.value = true;

            return form.raisesLeft.value;
        };

        expect(raises(null)).toBe(false);
        expect(raises(expense())).toBe(true);
        // What a card paid is not in it.
        expect(raises(expense({ card: { id: 'card', name: 'Kortet' } }))).toBe(
            false,
        );
    });
});

describe('the card', () => {
    it('is there again when the day is typed anew', async () => {
        const { form } = typed();
        form.card.value = 'card';

        form.day.value = '';
        await nextTick();
        expect(form.card.value).toBeNull();

        form.day.value = '2026-12-16';
        await nextTick();
        expect(form.card.value).toBe('card');

        await form.save(false);
        expect(sent()[0]?.body).toMatchObject({ debt_id: 'card' });
    });

    it('is there again when the payer is changed back', async () => {
        const { form } = typed();
        form.card.value = 'card';
        form.isShared.value = true;
        form.payerKey.value = 'member:2';
        await nextTick();
        expect(form.card.value).toBeNull();

        form.payerKey.value = 'member:1';
        await nextTick();
        expect(form.card.value).toBe('card');
    });

    it('is not sent when someone else paid', async () => {
        const { form } = typed();
        form.card.value = 'card';
        form.isShared.value = true;
        form.payerKey.value = 'member:2';
        answersWith(made(8));

        expect(await form.save(false)).toBe('closed');
        expect(sent()).toHaveLength(1);
        expect(sent()[0]?.body.payer).toEqual({ type: 'member', id: 2 });
    });

    it('stays with an expense whose day is typed anew', async () => {
        const { form } = opened({
            expense: expense({ card: { id: 'card', name: 'Kortet' } }),
        });
        form.day.value = '';
        await nextTick();
        form.day.value = '2026-12-06';
        await nextTick();

        await form.save(false);
        expect(sent()[0]?.body).toEqual({ spent_on: '2026-12-06' });
    });

    it('goes with what is shown when the day is moved to where it was not in use', async () => {
        const { form } = opened({
            expense: expense({
                spent_on: '2026-05-05',
                card: { id: 'old', name: 'Gamla kortet' },
            }),
        });
        form.day.value = '2026-07-05';

        await form.save(false);
        expect(form.card.value).toBeNull();
        expect(sent()[0]?.body).toEqual({
            spent_on: '2026-07-05',
            debt_id: null,
        });
    });
});

describe('own and shared', () => {
    it('keeps what is chosen, back and forth', async () => {
        const { form } = typed();
        form.isShared.value = true;
        form.split.included.value = { 'member:1': false, 'member:2': true };
        form.isShared.value = false;
        await nextTick();
        form.isShared.value = true;
        answersWith(made(8));

        // A share of nothing for the one who paid.
        expect(await form.save(false)).toBe('closed');
        expect(sent()).toEqual([
            {
                method: 'post',
                url: '/api/v1/ledger/entries',
                body: {
                    kind: 'expense',
                    occurred_on: '2026-12-17',
                    description: 'Middag',
                    payer: { type: 'member', id: 1 },
                    total_minor: 60000,
                    currency: 'SEK',
                    rate: null,
                    split: 'equal',
                    parts: [{ party: { type: 'member', id: 2 } }],
                    category_id: null,
                },
            },
        ]);
    });

    it('sends nothing of the ledger for an own one', async () => {
        const { form, saved } = typed();
        form.isShared.value = true;
        form.payerKey.value = 'member:2';
        form.isShared.value = false;
        form.card.value = 'card';

        expect(await form.save(false)).toBe('closed');
        expect(sent()).toEqual([
            {
                method: 'post',
                url: '/api/v1/me/personal/expenses',
                body: {
                    spent_on: '2026-12-17',
                    description: 'Middag',
                    total_minor: 60000,
                    currency: 'SEK',
                    category_id: null,
                    debt_id: 'card',
                },
            },
        ]);
        expect(saved).toHaveLength(1);
        expect(saved[0]?.[0]?.day).toBe('2026-12-17');
    });
});

describe('the currency and its rate', () => {
    it('sends the rate that is shown with another currency', async () => {
        const { form } = opened({ expense: inEuro() });
        expect(form.rateText.value).toBe('11.48');
        form.currencyText.value = 'usd';

        await form.save(false);
        expect(sent()[0]?.body).toEqual({
            total_minor: 1000,
            currency: 'USD',
            rate: '11.48',
        });
    });

    it('sends no rate that is as it was, nor one for the base currency', async () => {
        const same = opened({ expense: inEuro() });
        same.form.amountText.value = '20';
        await same.form.save(false);
        expect(sent()[0]?.body).toEqual({ total_minor: 2000, currency: 'EUR' });

        const base = opened({ expense: inEuro() });
        base.form.currencyText.value = 'SEK';
        await base.form.save(false);
        expect(sent()[1]?.body).toEqual({ total_minor: 1000, currency: 'SEK' });
    });

    it('takes a rate away that was emptied', async () => {
        const { form } = opened({ expense: inEuro() });
        form.rateText.value = '';

        await form.save(false);
        expect(sent()[0]?.body).toEqual({ rate: null });
    });

    it('sends the rate of a new one', async () => {
        const { form } = typed();
        form.currencyText.value = 'EUR';
        form.rateText.value = '11,5';

        await form.save(false);
        expect(sent()[0]?.body).toMatchObject({
            currency: 'EUR',
            rate: '11.5',
        });
    });
});

describe('an answer that never came', () => {
    it.each([false, true])(
        'says that it may have been saved, shared: %s',
        async (isShared) => {
            const { form, open, saved } = typed();
            form.isShared.value = isShared;
            answersWith(lost);

            expect(await form.save(false)).toBe('refused');
            expect(form.message.value).toBe(
                'It may have been saved. Look in the list before you save again.',
            );
            expect(server.reloads).toBe(1);
            expect(open.value).toBe(true);
            expect(form.description.value).toBe('Middag');
            expect(form.busy.value).toBe(false);
            expect(saved).toEqual([]);
        },
    );

    it('says what the server said when it refused', async () => {
        const { form } = typed();
        answersWith(refused);

        await form.save(false);
        expect(form.message.value).not.toContain('may have been saved');
        expect(server.reloads).toBe(0);
    });
});

describe('the card of a shared one', () => {
    function withCard() {
        const all = typed();
        all.form.isShared.value = true;
        all.form.card.value = 'card';

        return all;
    }

    it('is saved after the entry', async () => {
        const { form } = withCard();
        answersWith(made(8));

        expect(await form.save(false)).toBe('closed');
        expect(sent()[1]).toMatchObject({ body: { debt_id: 'card' } });
        expect(sent()[1]?.url).toContain('/8/');
    });

    it('is all that is left when it was not saved', async () => {
        const { form, open, saved, props } = withCard();
        answersWith(made(8), lost);

        expect(await form.save(true)).toBe('card');
        expect(await form.save(false)).toBe('nothing');
        // The page is read again meanwhile, and the card can be gone from the list.
        props.cards = [];
        expect(await form.retryCard()).toBe('closed');

        expect(sent().map(({ method }) => method)).toEqual([
            'post',
            'put',
            'put',
        ]);
        expect(sent()[2]?.body).toEqual({ debt_id: 'card' });
        expect(open.value).toBe(false);
        expect(saved).toHaveLength(1);
        expect(saved[0]).toHaveLength(1);
    });

    it.each([
        ['2026-05-06', 'old'],
        ['2026-07-05', null],
    ])(
        'is said with an own one that becomes shared on %s',
        async (day, card) => {
            const { form } = opened({
                expense: expense({
                    spent_on: '2026-05-05',
                    card: { id: 'old', name: 'Gamla kortet' },
                }),
            });
            form.isShared.value = true;
            form.day.value = day;
            answersWith(made(8));

            // One request: the entry and its card, both or neither.
            expect(await form.save(false)).toBe('closed');
            expect(sent()).toHaveLength(1);
            expect(sent()[0]?.url).toContain('/one/share');
            expect(sent()[0]?.body).toMatchObject({
                occurred_on: day,
                debt_id: card,
            });
        },
    );

    it('is said not to be saved when the answer has no id', async () => {
        const { form, open } = withCard();
        answersWith(made(undefined));

        expect(await form.save(false)).toBe('card');
        expect(form.pending.value).toMatchObject({ entry: null });
        expect(open.value).toBe(true);
        expect(sent()).toHaveLength(1);
    });

    it('cannot be left while it is being saved', async () => {
        const { form, open, saved } = withCard();
        answersWith(made(8), refused, () => Promise.resolve({}));
        await form.save(false);

        const retry = form.retryCard();
        form.setOpen(false);
        expect(open.value).toBe(true);
        await retry;
        expect(open.value).toBe(false);
        expect(saved).toHaveLength(1);
    });

    it('tells of the entry when it is left without the card', async () => {
        const { form, open, saved } = withCard();
        answersWith(made(8), refused);
        await form.save(false);

        form.setOpen(false);
        expect(open.value).toBe(false);
        expect(saved[0]?.[0]?.day).toBe('2026-12-17');
    });
});

describe('one press at a time', () => {
    it('saves once however often it is pressed', async () => {
        const { form } = typed();

        const results = await Promise.all([
            form.save(true),
            form.save(true),
            form.save(false),
        ]);

        expect(results).toEqual(['more', 'nothing', 'nothing']);
        expect(sent()).toHaveLength(1);
    });

    it('tells of all that was saved once it is closed', async () => {
        const { form, saved } = typed();
        form.day.value = '2027-01-05';
        await form.save(true);
        expect(form.day.value).toBe('2027-01-05');
        expect(form.description.value).toBe('');
        expect(saved).toEqual([]);

        form.setOpen(false);
        expect(saved).toHaveLength(1);
        expect(saved[0]?.map(({ day }) => day)).toEqual(['2027-01-05']);
    });

    it('never closes a form that was opened after it', async () => {
        const { form, open } = typed();
        let answer: (value: unknown) => void = () => undefined;
        answersWith(
            () =>
                new Promise((resolve) => {
                    answer = resolve;
                }),
        );

        const first = form.save(false);
        await vi.waitFor(() => expect(sent()).toHaveLength(1));
        // The page closed it itself, and it was opened for something else.
        open.value = false;
        await nextTick();
        open.value = true;
        await nextTick();
        form.description.value = 'Nytt';
        answer({ data: { id: 'x' } });

        expect(await first).toBe('nothing');
        expect(open.value).toBe(true);
        expect(form.description.value).toBe('Nytt');
        expect(server.reloads).toBe(1);
    });
});

describe('when somebody else has signed in before the answer comes', () => {
    /** The answer, with a sign-out and a sign-in before it. */
    const afterSignIn = (answer: () => Promise<unknown>) => () => {
        document.cookie = 'sign_in_mark=alex';
        server.mark = 'alex';

        return answer();
    };

    it.each([
        ['saved', made(41)],
        ['refused', refused],
        ['lost', lost],
    ])('sends and reads nothing more when it was %s', async (_, answer) => {
        const { form, saved } = typed();
        form.isShared.value = true;
        form.card.value = 'card';
        answersWith(afterSignIn(answer));

        await form.save(false);

        // Not the card, which would be sent as the next person.
        expect(sent()).toHaveLength(1);
        expect(server.reloads).toBe(0);
        expect(saved).toEqual([]);
        expect(form.message.value).toBeNull();
        expect(form.pending.value).toBeNull();
        expect(form.busy.value).toBe(false);
    });

    it('does not read the page again when it was the card that was on its way', async () => {
        const { form } = typed();
        form.isShared.value = true;
        form.card.value = 'card';
        answersWith(made(41), afterSignIn(refused));

        await form.save(false);

        expect(sent()).toHaveLength(2);
        expect(server.reloads).toBe(0);
        expect(form.pending.value).toBeNull();
    });
});

describe('when the same person has signed in again in another window', () => {
    const signInElsewhere = (): void => {
        document.cookie = 'sign_in_mark=again';
    };
    const afterSignIn = (answer: () => Promise<unknown>) => () => {
        signInElsewhere();

        return answer();
    };
    const again = 'You have signed in again. Reload the page and try again.';

    it('sends nothing, says so and keeps what was typed', async () => {
        const { form, open } = typed();
        signInElsewhere();

        expect(await form.save(false)).toBe('refused');
        expect(sent()).toEqual([]);
        expect(form.message.value).toBe(again);
        expect(open.value).toBe(true);
        expect(form.amountText.value).toBe('600');
        expect(form.description.value).toBe('Middag');
        expect(form.busy.value).toBe(false);
        expect(server.reloads).toBe(0);
    });

    it.each([
        ['saved', made(41)],
        ['lost', lost],
    ])('says that it may be saved when it was %s', async (_, answer) => {
        const { form, open } = typed();
        answersWith(afterSignIn(answer));

        expect(await form.save(false)).toBe('refused');
        expect(form.message.value).toBe(
            'It may have been saved. Reload the page to see.',
        );
        expect(form.description.value).toBe('Middag');
        expect(open.value).toBe(true);
        expect(server.reloads).toBe(0);
    });

    it('never lets an entry be made twice when only its card is left', async () => {
        const { form } = typed();
        form.isShared.value = true;
        form.card.value = 'card';
        answersWith(made(41));
        const saving = form.save(false);
        // Between the entry and its card in the line.
        void useApiAction().run(() => {
            signInElsewhere();

            return Promise.resolve({});
        });

        expect(await saving).toBe('card');
        expect(sent()).toHaveLength(1);
        // Without the entry the card can only be chosen in the list, on a page that is of this sign-in.
        expect(form.pending.value).toMatchObject({ entry: null });
        expect(form.message.value).toBe(again);
        expect(server.reloads).toBe(0);
    });

    it('says that the card may be saved when its answer came after', async () => {
        const { form } = typed();
        form.isShared.value = true;
        form.card.value = 'card';
        answersWith(made(41), afterSignIn(made(41)));

        expect(await form.save(false)).toBe('card');
        expect(form.pending.value).toMatchObject({ entry: null });
        expect(form.message.value).toBe(
            'It may have been saved. Reload the page to see.',
        );
    });
});
