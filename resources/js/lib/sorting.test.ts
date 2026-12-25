import { describe, expect, it, vi } from 'vite-plus/test';
import type { Payment, PersonalLine } from '@/lib/personal';
import {
    DEFAULT_SORTING,
    parseSorting,
    sortLines,
    sortPayments,
    writeSorting,
} from '@/lib/sorting';
import type { Sorting } from '@/lib/sorting';

vi.mock('@inertiajs/vue3', () => ({
    usePage: () => ({ props: { locale: 'sv', translations: {} } }),
}));

const payment = (
    name: string,
    minor: number,
    changes: Partial<Payment> = {},
): Payment => ({
    id: name,
    name,
    direction: 'out',
    comment: null,
    amount: { minor, currency: 'SEK' },
    interval: 'month',
    next_month: '2027-01',
    last_month: null,
    last_payment: null,
    prices: [],
    ...changes,
});

const line = (
    name: string,
    minor: number | null,
    changes: Partial<PersonalLine> = {},
): PersonalLine => ({
    id: name,
    payment_id: name,
    name,
    comment: null,
    note: null,
    direction: 'out',
    interval: 'month',
    planned: { minor: 100, currency: 'SEK' },
    actual: null,
    due: true,
    counts: true,
    base: minor === null ? null : { minor, currency: 'SEK' },
    rate: null,
    rate_date: null,
    last_payment: null,
    debt_id: null,
    debt_left: null,
    asks_for_bill: false,
    ...changes,
});

const debtLine = (
    name: string,
    minor: number | null,
    changes: Partial<PersonalLine> = {},
): PersonalLine =>
    line(name, minor, { payment_id: null, debt_id: name, ...changes });

const names = (rows: { name: string }[]) => rows.map(({ name }) => name);

const payments = (rows: Payment[], sorting: Sorting) =>
    names(sortPayments(rows, sorting, 'SEK', 'sv'));

describe('sortPayments', () => {
    it('keeps or turns round the order things were added in, and leaves the list itself alone', () => {
        const rows = [payment('Gym', 1), payment('Bil', 2)];

        expect(payments(rows, DEFAULT_SORTING)).toEqual(['Gym', 'Bil']);
        expect(payments(rows, { key: 'added', direction: 'desc' })).toEqual([
            'Bil',
            'Gym',
        ]);
        expect(names(rows)).toEqual(['Gym', 'Bil']);
    });

    it('sorts names as the language does', () => {
        const rows = [
            payment('Öl', 1),
            payment('Zoo', 1),
            payment('ål', 1),
            payment('bil', 1),
        ];

        expect(payments(rows, { key: 'name', direction: 'asc' })).toEqual([
            'bil',
            'Zoo',
            'ål',
            'Öl',
        ]);
    });

    it('sorts by the next month, with what is never due again last either way', () => {
        const rows = [
            payment('Ended', 1, { next_month: null }),
            payment('March', 1, { next_month: '2027-03' }),
            payment('January', 1),
        ];

        expect(payments(rows, { key: 'date', direction: 'asc' })).toEqual([
            'January',
            'March',
            'Ended',
        ]);
        expect(payments(rows, { key: 'date', direction: 'desc' })).toEqual([
            'March',
            'January',
            'Ended',
        ]);
    });

    it('compares amounts by the month', () => {
        const rows = [
            payment('Insurance', 240000, { interval: 'year' }),
            payment('Phone', 29900),
            payment('Magazine', 30000, { interval: 'quarter' }),
        ];

        expect(payments(rows, { key: 'amount', direction: 'desc' })).toEqual([
            'Phone',
            'Insurance',
            'Magazine',
        ]);
    });

    it('keeps currencies apart by amount, the one of the household first', () => {
        const eur = (name: string, minor: number) =>
            payment(name, minor, { amount: { minor, currency: 'EUR' } });
        const rows = [
            eur('Small', 500),
            payment('Gym', 300),
            eur('Large', 900),
            payment('Phone', 400),
        ];

        expect(payments(rows, { key: 'amount', direction: 'desc' })).toEqual([
            'Phone',
            'Gym',
            'Large',
            'Small',
        ]);
    });
});

describe('sortLines', () => {
    it('sorts by the amount a line counts, with an unknown one last either way', () => {
        const rows = [line('Unknown', null), line('Gym', 300), line('Tv', 900)];

        expect(
            names(
                sortLines(
                    rows,
                    { key: 'amount', direction: 'desc' },
                    'sv',
                    false,
                ),
            ),
        ).toEqual(['Tv', 'Gym', 'Unknown']);
        expect(
            names(
                sortLines(
                    rows,
                    { key: 'amount', direction: 'asc' },
                    'sv',
                    false,
                ),
            ),
        ).toEqual(['Gym', 'Tv', 'Unknown']);
    });

    const sorted = (rows: PersonalLine[], sorting: Sorting, isClosed = false) =>
        names(sortLines(rows, sorting, 'sv', isClosed));

    it('sorts a debt among the other lines', () => {
        const rows = [
            line('Tv', 900),
            debtLine('Without a rate', null),
            debtLine('Loan', 500),
            line('Gym', 300),
        ];

        expect(sorted(rows, { key: 'amount', direction: 'desc' })).toEqual([
            'Tv',
            'Loan',
            'Gym',
            'Without a rate',
        ]);
        expect(sorted(rows, { key: 'amount', direction: 'asc' })).toEqual([
            'Gym',
            'Loan',
            'Tv',
            'Without a rate',
        ]);
        expect(sorted(rows, { key: 'name', direction: 'asc' })).toEqual([
            'Gym',
            'Loan',
            'Tv',
            'Without a rate',
        ]);
        expect(sorted(rows, { key: 'added', direction: 'desc' })).toEqual([
            'Gym',
            'Loan',
            'Without a rate',
            'Tv',
        ]);
    });

    it('has a card without its bill last either way, until something is paid on it', () => {
        const asks = { asks_for_bill: true };
        const paid = { ...asks, actual: { minor: 500, currency: 'SEK' } };
        const rows = [
            debtLine('Card', 500, asks),
            line('Gym', 300),
            debtLine('Paid card', 500, paid),
            line('Tv', 900),
        ];

        expect(sorted(rows, { key: 'amount', direction: 'desc' })).toEqual([
            'Tv',
            'Paid card',
            'Gym',
            'Card',
        ]);
        expect(sorted(rows, { key: 'amount', direction: 'asc' })).toEqual([
            'Gym',
            'Paid card',
            'Tv',
            'Card',
        ]);
    });

    it('goes by what a card came to once the month is closed', () => {
        const rows = [
            debtLine('Card', 500, { asks_for_bill: true }),
            line('Gym', 300),
            line('Tv', 900),
        ];
        const down: Sorting = { key: 'amount', direction: 'desc' };
        const up: Sorting = { key: 'amount', direction: 'asc' };

        expect(sorted(rows, down, true)).toEqual(['Tv', 'Card', 'Gym']);
        expect(sorted(rows, up, true)).toEqual(['Gym', 'Card', 'Tv']);
        expect(sorted(rows, down, false)).toEqual(['Tv', 'Gym', 'Card']);
        expect(sorted(rows, up, false)).toEqual(['Gym', 'Tv', 'Card']);
    });
});

describe('parseSorting', () => {
    it('reads back what was written', () => {
        const sorting: Sorting = { key: 'amount', direction: 'desc' };

        expect(parseSorting(writeSorting(sorting), ['amount'])).toEqual(
            sorting,
        );
    });

    it.each(['', 'nonsense', 'name:up', 'date:asc'])(
        'takes %j as no choice',
        (text) => {
            expect(parseSorting(text, ['added', 'name'])).toEqual(
                DEFAULT_SORTING,
            );
        },
    );
});
