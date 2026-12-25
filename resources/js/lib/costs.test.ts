import { describe, expect, it } from 'vite-plus/test';
import {
    firstOfMonth,
    hasEnded,
    isMonthKey,
    itemsByGroup,
    monthOf,
    versionState,
} from '@/lib/costs';
import type { CostItemRow, CostVersion } from '@/lib/costs';

const version = (id: number, validFrom: string): CostVersion => ({
    id,
    cost_item_id: 1,
    amount: { minor: 100, currency: 'SEK' },
    split_rule: 'equal',
    valid_from: validFrom,
});

const item = (id: number, groupId: number, name: string): CostItemRow => ({
    id,
    name,
    cost_group_id: groupId,
    currency: 'SEK',
    utility_kind: null,
    utility_unit: null,
    paid_month_after: false,
    last_month: null,
    mortgage_id: null,
    category_id: null,
    current: null,
    versions: [],
});

describe('month keys', () => {
    it('knows a month key from other text', () => {
        expect(isMonthKey('2026-12')).toBe(true);
        expect(isMonthKey('2026-13')).toBe(false);
        expect(isMonthKey('2026-12-01')).toBe(false);
        expect(isMonthKey('')).toBe(false);
    });

    it('turns a key into the first day and back', () => {
        expect(firstOfMonth('2026-12')).toBe('2026-12-01');
        expect(monthOf('2026-12-01')).toBe('2026-12');
    });
});

describe('itemsByGroup', () => {
    it('lists the items of each group in the order of the groups', () => {
        const groups = [
            {
                id: 2,
                name: 'Media',
                sort_order: 1,
                default_split_rule: 'equal',
            },
            {
                id: 1,
                name: 'Boende',
                sort_order: 2,
                default_split_rule: 'equal',
            },
        ] as const;
        const rows = itemsByGroup(
            [...groups],
            [item(1, 1, 'Avgift'), item(2, 2, 'Bredband'), item(3, 1, 'Värme')],
        );

        expect(rows.map((row) => row.group.name)).toEqual(['Media', 'Boende']);
        expect(rows[1]?.items.map((row) => row.name)).toEqual([
            'Avgift',
            'Värme',
        ]);
        expect(rows[0]?.items).toHaveLength(1);
    });
});

describe('versionState', () => {
    const current = version(2, '2026-11-01');
    const row = { current };

    it('names the version in force, the ones before it and the ones after', () => {
        expect(versionState(current, row, '2026-12')).toBe('current');
        expect(versionState(version(1, '2026-08-01'), row, '2026-12')).toBe(
            'past',
        );
        expect(versionState(version(3, '2027-03-01'), row, '2026-12')).toBe(
            'upcoming',
        );
    });

    it('has no current version for an ended item', () => {
        expect(
            versionState(
                version(1, '2026-08-01'),
                { current: null },
                '2026-12',
            ),
        ).toBe('past');
    });
});

describe('hasEnded', () => {
    it('is true only when the last month is before the current month', () => {
        expect(hasEnded({ last_month: null }, '2026-12')).toBe(false);
        expect(hasEnded({ last_month: '2026-10-01' }, '2026-12')).toBe(true);
        expect(hasEnded({ last_month: '2026-12-01' }, '2026-12')).toBe(false);
    });
});
