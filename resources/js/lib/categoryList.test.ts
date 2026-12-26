import { describe, expect, it } from 'vite-plus/test';
import { moved, namesake, withMade } from '@/lib/categoryList';

describe('a place in the list', () => {
    it('is changed with the one beside it', () => {
        expect(moved([1, 2, 3], 3, -1)).toEqual([1, 3, 2]);
        expect(moved([1, 2, 3], 1, 1)).toEqual([2, 1, 3]);
    });

    it('stays at the ends', () => {
        expect(moved([1, 2, 3], 1, -1)).toBeNull();
        expect(moved([1, 2, 3], 3, 1)).toBeNull();
        expect(moved([1, 2, 3], 9, 1)).toBeNull();
    });
});

const food = { id: 1, name: 'Mat', removed: false };
const health = { id: 2, name: 'Hälsa', removed: false };
const garden = { id: 3, name: 'Trädgård', removed: true };

describe('a category with a name', () => {
    it('is found whatever the case', () => {
        expect(namesake([food, health], 'HÄLSA')).toEqual(health);
        expect(namesake([food, health], 'Resor')).toBeUndefined();
    });

    it('is not a removed one', () => {
        expect(namesake([food, garden], 'Trädgård')).toBeUndefined();
    });
});

describe('a category that was made', () => {
    it('is last of those that can be chosen', () => {
        const travel = { id: 4, name: 'Resor', removed: false };

        expect(withMade([food, garden], travel)).toEqual([
            food,
            travel,
            garden,
        ]);
    });

    it('is not there twice when it was removed', () => {
        const back = { ...garden, removed: false };

        expect(withMade([food, garden], back)).toEqual([food, back]);
    });
});
