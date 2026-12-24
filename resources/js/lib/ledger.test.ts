import { describe, expect, it } from 'vite-plus/test';
import {
    checkShares,
    equalShares,
    formatPercent,
    inferSplit,
    inShareOrder,
    parsePartyKey,
    partiesFor,
    parsePercent,
    partyKey,
    PERCENT_TOTAL,
} from '@/lib/ledger';
import type { ShareRow } from '@/lib/ledger';
import type { PartyResource } from '@/typefinder/resources';

describe('partyKey', () => {
    it('joins the type and the id and reads them back', () => {
        expect(partyKey({ type: 'member', id: 3 })).toBe('member:3');
        expect(parsePartyKey('contact:12')).toEqual({
            type: 'contact',
            id: 12,
        });
    });

    it('refuses anything that is not a party key', () => {
        expect(parsePartyKey('')).toBeNull();
        expect(parsePartyKey('member:0')).toBeNull();
        expect(parsePartyKey('group:3')).toBeNull();
        expect(parsePartyKey('member:3x')).toBeNull();
    });
});

describe('equalShares', () => {
    it('gives the remainder to the earlier parties, as the recorder does', () => {
        expect(equalShares(100, 3)).toEqual([34, 33, 33]);
        expect(equalShares(101, 3)).toEqual([34, 34, 33]);
        expect(equalShares(1, 3)).toEqual([1, 0, 0]);
    });

    it('always adds up to the total', () => {
        for (const total of [1, 2, 99, 10001, 99999999999]) {
            for (const count of [1, 2, 3, 7]) {
                expect(
                    equalShares(total, count).reduce(
                        (sum, part) => sum + part,
                        0,
                    ),
                ).toBe(total);
            }
        }
    });

    it('has no shares for no parties', () => {
        expect(equalShares(100, 0)).toEqual([]);
    });
});

describe('parsePercent', () => {
    it('reads a percentage as millionths of a percent, never as a float', () => {
        expect(parsePercent('33.33')).toBe(33_330_000);
        expect(parsePercent('33,34')).toBe(33_340_000);
        expect(parsePercent('100')).toBe(PERCENT_TOTAL);
        expect(parsePercent('0.000001')).toBe(1);
        expect(parsePercent(' 12 ')).toBe(12_000_000);
    });

    it('refuses what the API would refuse', () => {
        expect(parsePercent('')).toBeNull();
        expect(parsePercent('abc')).toBeNull();
        expect(parsePercent('-5')).toBeNull();
        expect(parsePercent('1.2.3')).toBeNull();
        expect(parsePercent('33.1234567')).toBeNull();
        expect(parsePercent('1000')).toBeNull();
    });

    it('formats back to the string the API takes', () => {
        expect(formatPercent(33_330_000)).toBe('33.33');
        expect(formatPercent(PERCENT_TOTAL)).toBe('100');
        expect(formatPercent(1)).toBe('0.000001');
    });
});

const row = (key: string, over: Partial<ShareRow> = {}): ShareRow => ({
    key,
    included: false,
    text: '',
    ...over,
});

describe('checkShares', () => {
    it('needs someone besides the payer in an equal split', () => {
        const rows = [row('member:1', { included: true }), row('member:2')];

        expect(
            checkShares('equal', 10000, 'SEK', 'member:1', rows).status,
        ).toBe('no_other');
        expect(
            checkShares('equal', 10000, 'SEK', 'member:1', [
                row('member:1', { included: true }),
                row('member:2', { included: true }),
            ]).status,
        ).toBe('ok');
        expect(checkShares('equal', 10000, 'SEK', 'member:1', []).status).toBe(
            'no_other',
        );
    });

    it('adds fixed amounts up against the total', () => {
        const rows = [
            row('member:1', { text: '40' }),
            row('member:2', { text: '59,50' }),
        ];

        expect(checkShares('amounts', 10000, 'SEK', 'member:1', rows)).toEqual({
            status: 'short',
            placed: 9950,
            expected: 10000,
        });
        expect(
            checkShares('amounts', 9950, 'SEK', 'member:1', rows).status,
        ).toBe('ok');
        expect(
            checkShares('amounts', 9000, 'SEK', 'member:1', rows).status,
        ).toBe('over');
    });

    it('refuses an amount it cannot read, and an expense the payer holds alone', () => {
        expect(
            checkShares('amounts', 10000, 'SEK', 'member:1', [
                row('member:1', { text: '1,005' }),
            ]).status,
        ).toBe('invalid');
        expect(
            checkShares('amounts', 10000, 'SEK', 'member:1', [
                row('member:1', { text: '100' }),
                row('member:2', { text: '0' }),
            ]).status,
        ).toBe('no_other');
    });

    it('wants the percentages to make exactly 100', () => {
        const rows = [
            row('member:1', { text: '33.33' }),
            row('member:2', { text: '33.33' }),
            row('contact:1', { text: '33.34' }),
        ];

        expect(
            checkShares('percentages', 10000, 'SEK', 'member:1', rows).status,
        ).toBe('ok');
        expect(
            checkShares('percentages', 10000, 'SEK', 'member:1', [
                row('member:1', { text: '50' }),
                row('member:2', { text: '49' }),
            ]),
        ).toEqual({
            status: 'short',
            placed: 99_000_000,
            expected: PERCENT_TOTAL,
        });
        expect(
            checkShares('percentages', 10000, 'SEK', 'member:1', [
                row('member:1', { text: '50' }),
                row('member:2', { text: '51' }),
            ]).status,
        ).toBe('over');
    });

    it('says the total is missing before it checks the amounts', () => {
        expect(
            checkShares('amounts', null, 'SEK', 'member:1', [
                row('member:2', { text: '10' }),
            ]).status,
        ).toBe('no_total');
    });
});

describe('inferSplit', () => {
    const share = (key: string, minor: number) => ({ key, minor });

    it('recognises an equal split of the total', () => {
        expect(
            inferSplit(10000, [
                share('member:1', 5000),
                share('member:2', 5000),
            ]),
        ).toBe('equal');
        expect(
            inferSplit(100, [
                share('member:1', 34),
                share('member:2', 33),
                share('member:3', 33),
            ]),
        ).toBe('equal');
    });

    it('falls back to fixed amounts for anything else', () => {
        expect(
            inferSplit(10000, [
                share('member:1', 3000),
                share('member:2', 7000),
            ]),
        ).toBe('amounts');
        // The remainder goes to the earlier parties, not the later one.
        expect(
            inferSplit(100, [
                share('member:1', 33),
                share('member:2', 33),
                share('member:3', 34),
            ]),
        ).toBe('amounts');
    });
});

describe('inShareOrder', () => {
    it('puts the stored shares first in their stored order, then the rest', () => {
        const rows = [
            { key: 'member:1' },
            { key: 'member:2' },
            { key: 'contact:1' },
            { key: 'member:3' },
        ];

        expect(
            inShareOrder(rows, ['contact:1', 'member:2']).map((row) => row.key),
        ).toEqual(['contact:1', 'member:2', 'member:1', 'member:3']);
        expect(inShareOrder(rows, []).map((row) => row.key)).toEqual([
            'member:1',
            'member:2',
            'contact:1',
            'member:3',
        ]);
    });

    it('keeps an unchanged equal split on the same parts for the remainder', () => {
        // 100 öre over a contact, then two members: the contact holds the extra unit.
        const order = ['contact:1', 'member:1', 'member:2'];
        const ordered = inShareOrder(
            [{ key: 'member:1' }, { key: 'member:2' }, { key: 'contact:1' }],
            order,
        ).map((row) => row.key);
        const amounts = equalShares(100, ordered.length);

        expect(
            Object.fromEntries(ordered.map((key, i) => [key, amounts[i]])),
        ).toEqual({
            'contact:1': 34,
            'member:1': 33,
            'member:2': 33,
        });
    });
});

describe('partiesFor', () => {
    const party = (id: number, active: boolean): PartyResource => ({
        type: 'member',
        id,
        name: `Member ${id}`,
        active,
    });
    const sam = party(1, true);
    const alex = party(2, false);
    const kim = party(3, false);
    const all = [sam, alex, kim];

    it('offers a deactivated member for a payment only', () => {
        expect(partiesFor('payment', all, null)).toEqual(all);
        expect(partiesFor('expense', all, null)).toEqual([sam]);
        expect(partiesFor('debt', all, null)).toEqual([sam]);
    });

    it('keeps those an edited entry names already', () => {
        const money = { minor: 100, currency: 'SEK' };

        expect(
            partiesFor('expense', all, {
                payer: sam,
                shares: [{ party: alex, amount: money, base_amount: money }],
            }),
        ).toEqual([sam, alex]);
        expect(partiesFor('expense', all, { payer: kim, shares: [] })).toEqual([
            sam,
            kim,
        ]);
    });
});
