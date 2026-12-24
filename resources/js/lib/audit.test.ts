import { describe, expect, it } from 'vite-plus/test';
import { changeRows, humanizeColumn } from '@/lib/audit';

describe('humanizeColumn', () => {
    it('reads a column name as words without dropping any', () => {
        expect(humanizeColumn('from_savings_minor')).toBe('From savings minor');
        expect(humanizeColumn('name')).toBe('Name');
    });

    it('names a replaced column by what it is called today', () => {
        expect(humanizeColumn('partner_rounding_minor')).toBe(
            'Transfer rounding minor',
        );
        expect(humanizeColumn('partner_id')).toBe('Member id');
    });
});

describe('changeRows', () => {
    it('shows an amount as money when the entry names its currency', () => {
        const rows = changeRows(
            { amount_minor: 784550, currency: 'SEK' },
            { amount_minor: 810000, currency: 'EUR' },
            'SEK',
        );

        expect(rows[0]).toEqual({
            column: 'amount_minor',
            label: 'Amount minor',
            before: {
                kind: 'money',
                money: { minor: 784550, currency: 'SEK' },
            },
            after: { kind: 'money', money: { minor: 810000, currency: 'EUR' } },
        });
    });

    it('takes the currency of the other side when only one carries it', () => {
        const [row] = changeRows(
            { amount_minor: 100 },
            { amount_minor: 200, currency: 'SEK' },
            'USD',
        );

        expect(row?.before).toEqual({
            kind: 'money',
            money: { minor: 100, currency: 'SEK' },
        });
    });

    it('shows a column that is always in the base currency as money', () => {
        const [row] = changeRows({}, { partner_rounding_minor: 10000 }, 'SEK');

        expect(row?.before).toBeNull();
        expect(row?.after).toEqual({
            kind: 'money',
            money: { minor: 10000, currency: 'SEK' },
        });
    });

    it('shows each side in its own currency when the currency changed', () => {
        const rows = changeRows(
            { amount_minor: 100, currency: 'SEK' },
            { amount_minor: 9, currency: 'EUR' },
            'SEK',
        );

        expect(rows[0]?.after).toEqual({
            kind: 'money',
            money: { minor: 9, currency: 'EUR' },
        });
    });

    it('keeps the base columns of a foreign-currency line in the base currency', () => {
        const rows = changeRows(
            {},
            {
                currency: 'EUR',
                planned_minor: 1299,
                actual_minor: 1300,
                base_minor: 14937,
                from_savings_minor: 100,
                partner_part_minor: 7468,
            },
            'SEK',
        );
        const currencyOfColumn = (column: string) => {
            const value = rows.find((row) => row.column === column)?.after;

            return value?.kind === 'money' ? value.money.currency : null;
        };

        expect(currencyOfColumn('planned_minor')).toBe('EUR');
        expect(currencyOfColumn('actual_minor')).toBe('EUR');
        expect(currencyOfColumn('base_minor')).toBe('SEK');
        expect(currencyOfColumn('from_savings_minor')).toBe('SEK');
        expect(currencyOfColumn('partner_part_minor')).toBe('SEK');
    });

    it('keeps an amount of unknown currency as a plain number', () => {
        const [row] = changeRows(
            { planned_minor: 100 },
            { planned_minor: 200 },
            'SEK',
        );

        expect(row?.before).toEqual({ kind: 'text', text: '100' });
        expect(row?.after).toEqual({ kind: 'text', text: '200' });
    });

    it('never makes money of a column that is not an amount in minor units', () => {
        const rows = changeRows(
            { name: 'Avgift', kwh: 12 },
            { name: 'Hyra', currency: 'SEK', kwh: 13 },
            'SEK',
        );

        expect(rows.find((row) => row.column === 'kwh')?.after).toEqual({
            kind: 'text',
            text: '13',
        });
        expect(rows.find((row) => row.column === 'name')?.after).toEqual({
            kind: 'text',
            text: 'Hyra',
        });
    });

    it('keeps a fractional or non-number amount as text', () => {
        const [fraction, text] = changeRows(
            {},
            { base_minor: 1.5, transfer_override_minor: 'many' },
            'SEK',
        );

        expect(fraction?.after).toEqual({ kind: 'text', text: '1.5' });
        expect(text?.after).toEqual({ kind: 'text', text: 'many' });
    });

    it('lists the columns of the old side first, then those only the new side has', () => {
        const rows = changeRows({ b: 1 }, { a: 2, b: 3 }, 'SEK');

        expect(rows.map((row) => row.column)).toEqual(['b', 'a']);
        expect(rows[1]?.before).toBeNull();
    });

    it('shows null, booleans, lists and objects readably', () => {
        const rows = changeRows(
            { note: null, active: true },
            { note: 'x', active: false, inputs: { kwh: '12.5' }, list: [1, 2] },
            'SEK',
        );

        expect(rows.map((row) => [row.before, row.after])).toEqual([
            [{ kind: 'null' }, { kind: 'text', text: 'x' }],
            [
                { kind: 'bool', value: true },
                { kind: 'bool', value: false },
            ],
            [null, { kind: 'text', text: '{"kwh":"12.5"}' }],
            [null, { kind: 'text', text: '[1,2]' }],
        ]);
    });

    it('treats the empty array PHP sends for an empty side as no columns', () => {
        expect(changeRows([], [], 'SEK')).toEqual([]);
        expect(changeRows([], { name: 'a' }, 'SEK')).toHaveLength(1);
    });
});
