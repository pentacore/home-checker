import { describe, expect, it } from 'vite-plus/test';
import {
    anyPending,
    canDiscard,
    confirmBody,
    flagMessage,
    isFutureMonth,
    isMonthKey,
    NO_GROUP,
    statusVariant,
    uploadProblems,
} from '@/lib/invoices';
import type { ConfirmState } from '@/lib/invoices';

const t = (key: string): string => key;

const state = (overrides: Partial<ConfirmState> = {}): ConfirmState => ({
    month: '2026-11',
    amountText: '1 234,50',
    currency: 'sek',
    occurredOn: '',
    targetType: 'item',
    itemId: '7',
    lineId: '',
    name: '',
    groupId: NO_GROUP,
    splitRule: 'equal',
    reopen: false,
    closeAgain: false,
    allowDuplicate: false,
    rememberSupplier: true,
    ...overrides,
});

describe('months', () => {
    it('reads a month key and nothing else', () => {
        expect(isMonthKey('2026-11')).toBe(true);
        expect(isMonthKey('2026-13')).toBe(false);
        expect(isMonthKey('2026-1')).toBe(false);
        expect(isMonthKey('0999-01')).toBe(false);
        expect(isMonthKey('')).toBe(false);
    });

    it('knows a month that has not begun', () => {
        expect(isFutureMonth('2027-01', '2026-12')).toBe(true);
        expect(isFutureMonth('2026-12', '2026-12')).toBe(false);
        expect(isFutureMonth('2026-11', '2026-12')).toBe(false);
        expect(isFutureMonth('soon', '2026-12')).toBe(false);
    });
});

describe('the state of an import', () => {
    it('is pending only while queued', () => {
        expect(
            anyPending([{ status: 'extracted' }, { status: 'failed' }]),
        ).toBe(false);
        expect(
            anyPending([{ status: 'extracted' }, { status: 'queued' }]),
        ).toBe(true);
        expect(anyPending([])).toBe(false);
    });

    it('can be discarded until it is confirmed or discarded', () => {
        expect(canDiscard({ status: 'queued' })).toBe(true);
        expect(canDiscard({ status: 'extracted' })).toBe(true);
        expect(canDiscard({ status: 'failed' })).toBe(true);
        expect(canDiscard({ status: 'confirmed' })).toBe(false);
        expect(canDiscard({ status: 'discarded' })).toBe(false);
    });

    it('has a variant for each status', () => {
        expect(statusVariant('failed')).toBe('destructive');
        expect(statusVariant('extracted')).toBe('default');
        expect(statusVariant('queued')).toBe('outline');
    });

    it('explains the flags of the AI answer and shows an unknown one as it is', () => {
        expect(flagMessage('total_missing', t)).toBe(
            'No total could be read. Enter the amount.',
        );
        expect(flagMessage('something_new', t)).toBe('something_new');
    });
});

describe('uploadProblems', () => {
    const limits = { maxFiles: 2, maxFileKb: 1024 };
    const pdf = { name: 'a.pdf', size: 100, type: 'application/pdf' };
    const t = (
        key: string,
        replacements: Record<string, string | number> = {},
    ) =>
        Object.entries(replacements).reduce(
            (text, [name, value]) => text.replace(`:${name}`, String(value)),
            key,
        );

    it('accepts PDFs inside the limits', () => {
        expect(
            uploadProblems(
                [pdf, { ...pdf, name: 'B.PDF', type: '' }],
                limits,
                t,
            ),
        ).toEqual([]);
    });

    it('names each file that is refused, and too many files', () => {
        expect(
            uploadProblems(
                [
                    { name: 'x.png', size: 10, type: 'image/png' },
                    { name: 'e.pdf', size: 0, type: 'application/pdf' },
                    {
                        name: 'big.pdf',
                        size: 2 * 1024 * 1024,
                        type: 'application/pdf',
                    },
                ],
                { maxFiles: 5, maxFileKb: 1024 },
                t,
            ),
        ).toEqual([
            '":file" is not a PDF.'.replace(':file', 'x.png'),
            '":file" is empty.'.replace(':file', 'e.pdf'),
            '":file" is larger than :size.'
                .replace(':file', 'big.pdf')
                .replace(':size', '1 MB'),
        ]);
        expect(uploadProblems([pdf, pdf, pdf], limits, t)).toEqual([
            'At most 2 invoices can be uploaded at a time.',
        ]);
    });
});

describe('confirmBody', () => {
    it('builds the body for a cost of the household without floats', () => {
        expect(confirmBody(state(), t)).toEqual({
            body: {
                month: '2026-11',
                amount_minor: 123450,
                currency: 'SEK',
                target: { type: 'item', item_id: 7 },
                reopen: false,
                close_again: false,
                allow_duplicate: false,
                remember_supplier: true,
            },
        });
    });

    it('sends the day only when there is one, and close_again only with reopen', () => {
        const body = confirmBody(
            state({ occurredOn: '2026-11-05', closeAgain: true }),
            t,
        );

        expect(body).toMatchObject({
            body: { occurred_on: '2026-11-05', close_again: false },
        });
        expect(
            confirmBody(state({ reopen: true, closeAgain: true }), t),
        ).toMatchObject({ body: { reopen: true, close_again: true } });
    });

    it('builds a new cost and a one-off line', () => {
        expect(
            confirmBody(
                state({
                    targetType: 'new_item',
                    name: ' Bredband ',
                    groupId: '3',
                    splitRule: 'income_share',
                }),
                t,
            ),
        ).toMatchObject({
            body: {
                target: {
                    type: 'new_item',
                    name: 'Bredband',
                    cost_group_id: 3,
                    split_rule: 'income_share',
                },
            },
        });

        // A one-off line may name no group.
        const oneOff = confirmBody(
            state({ targetType: 'one_off', name: 'Present' }),
            t,
        );

        expect(oneOff).toMatchObject({
            body: { target: { type: 'one_off', name: 'Present' } },
        });
        expect('body' in oneOff && oneOff.body.target).not.toHaveProperty(
            'cost_group_id',
        );
    });

    it('names the mistakes that can be seen without the API', () => {
        const result = confirmBody(
            state({
                month: '2026-1',
                amountText: '12,345',
                targetType: 'item',
                itemId: '',
            }),
            t,
        );

        expect(result).toEqual({
            errors: {
                month: 'Enter the month as year and month, like 2026-11.',
                amount_minor:
                    'Enter an amount like 1 234,50, with at most the decimals the currency has.',
                target: 'Choose the cost the invoice belongs to.',
            },
        });

        expect(
            confirmBody(state({ targetType: 'new_item', name: '' }), t),
        ).toEqual({
            errors: {
                'target.name': 'Enter a name.',
                'target.cost_group_id': 'Choose a group.',
            },
        });
        expect(confirmBody(state({ currency: 'SE' }), t)).toMatchObject({
            errors: { currency: 'Enter a three-letter currency code.' },
        });
    });

    it('says an unknown currency is unknown, not that the decimals are wrong', () => {
        const result = confirmBody(state({ currency: 'zzz' }), t);

        expect(result).toEqual({
            errors: { currency: '":currency" is not a currency code.' },
        });
    });
});
