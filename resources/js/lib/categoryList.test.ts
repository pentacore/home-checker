import { describe, expect, it } from 'vite-plus/test';
import { moved } from '@/lib/categoryList';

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
