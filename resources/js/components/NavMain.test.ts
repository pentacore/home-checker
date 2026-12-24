import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vite-plus/test';
import { defineComponent, h } from 'vue';
import NavMain from '@/components/NavMain.vue';
import { SidebarProvider } from '@/components/ui/sidebar';
import type { NavSection } from '@/types';

vi.mock('@inertiajs/vue3', () => ({
    Link: defineComponent({
        props: { href: { type: [String, Object], default: '' } },
        render() {
            return h('a', this.$slots.default?.());
        },
    }),
    usePage: () => ({
        url: '/dashboard',
        props: { locale: 'en', translations: {} },
    }),
}));

function mountSections(sections: NavSection[]) {
    return mount(SidebarProvider, {
        slots: { default: () => h(NavMain, { sections }) },
    });
}

/** Each group as its heading (null when it has none) and the names of its links. */
function groups(wrapper: ReturnType<typeof mountSections>) {
    return wrapper.findAll('[data-sidebar="group"]').map((group) => {
        const label = group.find('[data-sidebar="group-label"]');

        return {
            title: label.exists() ? label.text() : null,
            items: group.findAll('a').map((link) => link.text()),
        };
    });
}

const item = (title: string) => ({ title, href: `/${title.toLowerCase()}` });

describe('NavMain', () => {
    it('shows each section under its heading in order', () => {
        const wrapper = mountSections([
            { title: 'Household', items: [item('Months'), item('Costs')] },
            { title: 'Planning', items: [item('Forecast')] },
        ]);

        expect(groups(wrapper)).toEqual([
            { title: 'Household', items: ['Months', 'Costs'] },
            { title: 'Planning', items: ['Forecast'] },
        ]);
    });

    it('leaves out a section without items', () => {
        const wrapper = mountSections([
            { title: 'Household', items: [item('Months')] },
            { title: 'Planning', items: [] },
            { title: 'Follow-up', items: [item('History')] },
        ]);

        expect(groups(wrapper).map((group) => group.title)).toEqual([
            'Household',
            'Follow-up',
        ]);
        expect(wrapper.findAll('[data-sidebar="separator"]')).toHaveLength(1);
    });

    it('shows no heading for a section without a title', () => {
        const wrapper = mountSections([{ title: null, items: [item('Home')] }]);

        expect(groups(wrapper)).toEqual([{ title: null, items: ['Home'] }]);
    });
});
