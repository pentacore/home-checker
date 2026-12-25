import { describe, expect, it } from 'vite-plus/test';
import { groupLines, shiftMonth } from '@/lib/months';
import type { MonthLineResource } from '@/typefinder/resources';

const sek = (minor: number) => ({ minor, currency: 'SEK' });

const line = (
    name: string,
    group: string,
    base: number | null,
): MonthLineResource => ({
    id: 1,
    item_id: null,
    name,
    group,
    source: 'manual',
    split_rule: 'equal',
    planned: sek(base ?? 0),
    actual: null,
    original: sek(base ?? 0),
    base: base === null ? null : sek(base),
    rate: null,
    rate_date: null,
    rate_overridden: false,
    occurred_on: null,
    from_savings: sek(0),
    note: null,
    shared: sek(base ?? 0),
    shares: [{ member_id: 1, part: sek(0) }],
    basis: 'rule',
    actual_from_mortgage: false,
    used_month: null,
    category_id: null,
    invoice: null,
});

describe('shiftMonth', () => {
    it('moves across a year', () => {
        expect(shiftMonth('2026-12', 1)).toBe('2027-01');
        expect(shiftMonth('2027-01', -1)).toBe('2026-12');
        expect(shiftMonth('2026-08', 240)).toBe('2046-08');
    });
});

describe('groupLines', () => {
    it('groups lines in the order the groups appear and adds their base amounts', () => {
        const groups = groupLines(
            [
                line('Avgift', 'Boende', 784550),
                line('Netflix', 'Media', null),
                line('El', 'Boende', 45000),
            ],
            'SEK',
        );

        expect(groups.map((group) => group.name)).toEqual(['Boende', 'Media']);
        expect(groups[0]?.subtotal).toEqual(sek(829550));
        expect(groups[1]?.subtotal).toEqual(sek(0));
        expect(groups[0]?.lines.map((entry) => entry.name)).toEqual([
            'Avgift',
            'El',
        ]);
    });
});
