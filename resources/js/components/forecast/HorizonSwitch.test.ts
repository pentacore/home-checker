import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vite-plus/test';
import HorizonSwitch from '@/components/forecast/HorizonSwitch.vue';

vi.mock('@inertiajs/vue3', () => ({
    router: { get: vi.fn() },
    usePage: () => ({ props: { locale: 'en', translations: {} } }),
}));

describe('HorizonSwitch', () => {
    it('words one year in the singular and the other horizons in the plural', () => {
        const wrapper = mount(HorizonSwitch, {
            props: { horizons: [12, 24, 60, 168], count: 12 },
        });

        const labels = wrapper.findAll('button').map((button) => button.text());

        expect(labels).toEqual(['1 year', '2 years', '5 years', '14 years']);
    });

    it('words a horizon that is not whole years in months', () => {
        const wrapper = mount(HorizonSwitch, {
            props: { horizons: [6, 18], count: 6 },
        });

        expect(
            wrapper.findAll('button').map((button) => button.text()),
        ).toEqual(['6 months', '18 months']);
    });
});
