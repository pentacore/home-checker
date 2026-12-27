import { describe, expect, it } from 'vite-plus/test';
import { tickIndexes } from '@/components/charts/chartData';

describe('tickIndexes', () => {
    const ticks = (count: number) =>
        tickIndexes(
            Array.from({ length: count }, (_value, index) => String(index)),
            () => 'aug. 2026',
        );

    it('labels all of a few, and at most four of many', () => {
        expect(ticks(4)).toEqual([0, 1, 2, 3]);
        expect(ticks(12)).toEqual([0, 4, 7, 11]);
        expect(ticks(17)).toHaveLength(4);
    });

    it('has the same distance between them where that can be', () => {
        expect(ticks(5)).toEqual([0, 2, 4]);
        expect(ticks(7)).toEqual([0, 2, 4, 6]);
    });
});
