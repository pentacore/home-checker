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

    it.each([
        ['member_added', 'Member added', 'Medlem tillagd'],
        ['account_changed', 'Account changed', 'Konto ändrat'],
        [
            'two_factor_removed',
            'Two-factor login removed',
            'Tvåfaktorsinloggning borttagen',
        ],
        ['deactivated', 'Deactivated', 'Inaktiverad'],
        ['reactivated', 'Reactivated', 'Återaktiverad'],
        ['link_created', 'Password link created', 'Lösenordslänk skapad'],
        ['link_used', 'Password link used', 'Lösenordslänk använd'],
    ])('names the event %s in both languages', (event, english, swedish) => {
        const label = useAuditLabels().eventLabel(event);

        expect((en as Record<string, string>)[label]).toBe(english);
        expect((sv as Record<string, string>)[label]).toBe(swedish);
    });

    it('reads an unknown type as words', () => {
        expect(useAuditLabels().typeLabel('some_new_record')).toBe(
            'Some new record',
        );
    });
});
