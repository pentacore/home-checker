import { describe, expect, it, vi } from 'vite-plus/test';
import { useAuditLabels } from '@/composables/useAuditLabels';
import en from '../../../lang/en.json';
import sv from '../../../lang/sv.json';

vi.mock('@/composables/useTranslate', () => ({
    useTranslate: () => ({ t: (key: string) => key }),
}));

describe('useAuditLabels', () => {
    it.each([
        ['cost_month_member', 'Person in a month', 'Person i en månad'],
        ['member_contribution', 'Contribution', 'Bidrag'],
    ])('names %s in both languages', (type, english, swedish) => {
        const label = useAuditLabels().typeLabel(type);

        expect((en as Record<string, string>)[label]).toBe(english);
        expect((sv as Record<string, string>)[label]).toBe(swedish);
    });

    it('reads an unknown type as words', () => {
        expect(useAuditLabels().typeLabel('some_new_record')).toBe(
            'Some new record',
        );
    });
});
