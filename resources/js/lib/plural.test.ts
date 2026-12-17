import { describe, expect, it } from 'vite-plus/test';
import type { Translate } from '@/composables/useTranslate';
import { plural } from '@/lib/plural';

const t: Translate = (key, replacements) =>
    key.replace(':count', String(replacements?.count));

describe('plural', () => {
    it('uses the key for one only for exactly 1', () => {
        expect(plural(t, 1, ':count item', ':count items')).toBe('1 item');
        expect(plural(t, 0, ':count item', ':count items')).toBe('0 items');
        expect(plural(t, 2, ':count item', ':count items')).toBe('2 items');
        expect(plural(t, 11, ':count item', ':count items')).toBe('11 items');
    });
});
