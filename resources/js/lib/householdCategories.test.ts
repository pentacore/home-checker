import { describe, expect, it, vi } from 'vite-plus/test';
import { comparedWith } from '@/lib/expenses';
import { householdMonths, monthToShow } from '@/lib/householdCategories';
import type { HouseholdMonth } from '@/lib/householdCategories';

vi.mock('@inertiajs/vue3', async (importOriginal) => ({
    ...(await importOriginal<Record<string, unknown>>()),
    usePage: () => ({ props: { locale: 'en', translations: {} } }),
}));

const sek = (minor: number) => ({ minor, currency: 'SEK' });

const month = (
    key: string,
    rows: [number | null, number][],
    more: Partial<HouseholdMonth> = {},
): HouseholdMonth => ({
    month: key,
    closed: true,
    total: sek(rows.reduce((sum, [, minor]) => sum + minor, 0)),
    from_savings: sek(0),
    incomplete: false,
    rows: rows.map(([category_id, minor]) => ({
        category_id,
        amount: sek(minor),
    })),
    ...more,
});

describe("the household's months", () => {
    it('are drawn as ones own, with those that were never opened as unknown', () => {
        const drawn = householdMonths(
            [
                month('2026-09', [
                    [4, 700],
                    [null, 300],
                ]),
                month('2026-12', [[4, 500]], { closed: false }),
            ],
            '2026-12',
        );

        expect(
            drawn.map(({ month: key, total, running }) => [
                key,
                total?.minor ?? null,
                running,
            ]),
        ).toEqual([
            ['2026-09', 1000, false],
            ['2026-10', null, false],
            ['2026-11', null, false],
            ['2026-12', 500, true],
        ]);
        expect(drawn[0]?.rows.map(({ kind }) => kind)).toEqual([
            'category',
            'uncategorised',
        ]);
    });

    it('are compared when both are whole, and never when one lacks a figure', () => {
        const both = (more: Partial<HouseholdMonth> = {}) =>
            comparedWith(
                householdMonths(
                    [
                        month('2026-10', [[4, 700]], more),
                        month('2026-11', [[4, 900]]),
                    ],
                    '2026-12',
                ),
                '2026-12',
            );

        expect(both()?.difference).toEqual(sek(200));
        expect(both({ incomplete: true })).toBeNull();
    });
});

describe('the month that is shown', () => {
    const months = ['2026-10', '2026-12', '2027-01'].map((key) =>
        month(key, []),
    );

    it('is the present one or the last before it, until another is chosen', () => {
        expect(monthToShow(months, null, '2026-12')).toBe('2026-12');
        expect(monthToShow(months, null, '2026-11')).toBe('2026-10');
        expect(monthToShow(months, '2026-10', '2026-12')).toBe('2026-10');
        expect(monthToShow(months, '2026-01', '2026-12')).toBe('2026-12');
        expect(monthToShow(months.slice(2), null, '2026-12')).toBe('2027-01');
        expect(monthToShow([], null, '2026-12')).toBeNull();
    });
});
