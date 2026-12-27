import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vite-plus/test';
import PartsPanel from '@/components/mortgage/PartsPanel.vue';
import type {
    MortgagePartResource,
    MoneyResource,
} from '@/typefinder/resources';

vi.mock('@inertiajs/vue3', async (importOriginal) => ({
    ...(await importOriginal<Record<string, unknown>>()),
    usePage: () => ({ props: { locale: 'en', translations: {} } }),
}));

const money = (minor: number): MoneyResource => ({ minor, currency: 'SEK' });

const part = (id: number, name: string): MortgagePartResource => {
    const term = {
        id,
        mortgage_part_id: id,
        valid_from: '2026-09-01',
        rate: '3.0500',
        monthly_amortisation: money(200000),
    };

    return {
        id,
        mortgage_id: 1,
        name,
        opening_month: '2026-09-01',
        opening_balance: money(115000000),
        rate_type: 'variable',
        rate_binding_ends_on: null,
        sort_order: id,
        current_term: term,
        terms: [term],
    };
};

const panel = (
    remaining: { part_id: number; balance: MoneyResource }[],
    total = 0,
) =>
    mount(PartsPanel, {
        props: {
            parts: [part(1, 'One')],
            remaining: { total: money(total), parts: remaining },
            currency: 'SEK',
            today: '2026-12-27',
            currentMonth: '2026-12',
        },
        global: {
            stubs: {
                PartDialog: true,
                TermDialog: true,
                ActualsDialog: true,
                DeleteDialog: true,
            },
        },
    });

describe('PartsPanel', () => {
    it('shows what is left on a part, what is paid off and the total', () => {
        const wrapper = panel(
            [{ part_id: 1, balance: money(114400000) }],
            228800000,
        );

        expect(wrapper.find('[data-testid="total-left"]').text()).toContain(
            '2,288,000',
        );
        expect(wrapper.find('[data-testid="part-left"]').text()).toContain(
            '1,144,000',
        );
        expect(wrapper.find('[data-testid="part-paid-off"]').text()).toContain(
            '6,000',
        );
    });

    it('shows zero for a part that is paid off', () => {
        const wrapper = panel([{ part_id: 1, balance: money(0) }]);

        expect(wrapper.find('[data-testid="part-left"]').text()).toMatch(
            /\b0\b/,
        );
    });

    it('shows a dash for a part that has not opened', () => {
        const wrapper = panel([]);

        expect(wrapper.find('[data-testid="part-left"]').text()).toBe('–');
        expect(wrapper.find('[data-testid="part-paid-off"]').exists()).toBe(
            false,
        );
    });
});
