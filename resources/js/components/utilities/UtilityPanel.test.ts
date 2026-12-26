import { mount } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { defineComponent, h, reactive } from 'vue';
import UtilityPanel from '@/components/utilities/UtilityPanel.vue';
import type {
    CostItemResource,
    UtilityReadingResource,
} from '@/typefinder/resources';

const { submit } = vi.hoisted(() => ({
    submit: vi.fn(() => Promise.resolve()),
}));

vi.mock('@inertiajs/vue3', async (importOriginal) => ({
    ...(await importOriginal<Record<string, unknown>>()),
    Link: defineComponent({
        render() {
            return h('a', this.$slots.default?.());
        },
    }),
    router: { reload: vi.fn() },
    usePage: () => ({
        props: { locale: 'en', translations: {}, signInMark: 'sam' },
    }),
    useHttp: (data: Record<string, unknown>) =>
        reactive({
            ...data,
            errors: {},
            processing: false,
            submit,
            clearErrors: vi.fn(),
        }),
}));

const water = (paidMonthAfter: boolean): CostItemResource => ({
    id: 7,
    name: 'Vatten',
    cost_group_id: 1,
    currency: 'SEK',
    utility_kind: 'metered',
    utility_unit: 'm³',
    paid_month_after: paidMonthAfter,
    last_month: null,
    mortgage_id: null,
    category_id: null,
});

const reading = (
    id: number,
    month: string,
    used: string,
): UtilityReadingResource => ({
    id,
    cost_item_id: 7,
    month: `${month}-01`,
    used_month: `${used}-01`,
    inputs: { unit_price_minor: 10960, quantity: '12.5' },
    total: { minor: 137000, currency: 'SEK' },
    electricity_total: null,
    paid_ore_per_kwh: null,
});

const panel = (
    paidMonthAfter: boolean,
    readings: UtilityReadingResource[],
    estimate: { month: string; used_month: string },
    closedMonths: string[] = [],
) =>
    mount(UtilityPanel, {
        props: {
            item: water(paidMonthAfter),
            readings,
            estimate: { ...estimate, amount: { minor: 1000, currency: 'SEK' } },
            closedMonths,
            currentMonth: '2026-12',
        },
    });

const monthOfForm = (wrapper: ReturnType<typeof panel>) =>
    wrapper.get<HTMLInputElement>('#reading-month-7');

async function save(wrapper: ReturnType<typeof panel>): Promise<void> {
    await wrapper.get('#reading-7-unit_price_minor').setValue('45,50');
    await wrapper.get('#reading-7-quantity').setValue('12,5');
    await wrapper.get('form').trigger('submit');
}

/** The address the reading was saved at. */
const savedAt = (): string =>
    (submit.mock.calls as unknown as [{ url: string }][])[0]?.[0].url ?? '';

beforeEach(() => {
    submit.mockClear();
    document.cookie = 'sign_in_mark=sam';
});

describe('a utility that is paid the month after it is used', () => {
    const next = { month: '2026-12', used_month: '2026-11' };

    it('asks for the month of use and saves under the month it is paid in', async () => {
        const wrapper = panel(true, [], next);

        expect(monthOfForm(wrapper).element.value).toBe('2026-11');
        expect(wrapper.get('[data-testid="reading-paid-in"]').text()).toBe(
            'Use in November, paid in December',
        );
        expect(wrapper.get('[data-testid="utility-estimate"]').text()).toMatch(
            /^The use in November 2026, paid in December 2026, has no reading yet/,
        );

        await save(wrapper);

        expect(savedAt()).toMatch(/\/readings\/2026-12$/);
    });

    it("takes this month's use, which counts next year, and no later one", async () => {
        const wrapper = panel(true, [], next);

        await monthOfForm(wrapper).setValue('2027-01');
        await save(wrapper);

        expect(submit).not.toHaveBeenCalled();
        expect(wrapper.text()).toContain('Choose a month that has begun.');

        await monthOfForm(wrapper).setValue('2026-12');
        await save(wrapper);

        expect(savedAt()).toMatch(/\/readings\/2027-01$/);
    });

    it('starts at the current month when even the use of that month is read', () => {
        const wrapper = panel(
            true,
            [
                reading(1, '2027-01', '2026-12'),
                reading(2, '2026-12', '2026-11'),
            ],
            { month: '2027-02', used_month: '2027-01' },
        );

        expect(monthOfForm(wrapper).element.value).toBe('2026-12');
        // The month that is open in the form is one that has a reading: it is replaced.
        expect(wrapper.get('[data-testid="save-reading"]').text()).toBe(
            'Replace the reading',
        );
    });

    it('lists the month of use with the month it is paid, and opens it from there', async () => {
        const wrapper = panel(true, [reading(1, '2026-10', '2026-09')], next, [
            '2026-10',
        ]);
        const row = wrapper.get('[data-reading="2026-10"]');

        expect(row.get('th').text()).toContain('September 2026');
        expect(row.get('th').text()).toContain('Paid in October 2026');
        expect(row.get('th').text()).toContain('Closed');

        await row.get('[data-testid="edit-reading"]').trigger('click');

        expect(monthOfForm(wrapper).element.value).toBe('2026-09');
        // The month that is closed is the one it is paid in.
        expect(wrapper.get('[data-testid="reading-closed"]').text()).toContain(
            'The use in September 2026 is paid in October 2026, which is closed',
        );
        expect(
            wrapper.get('[data-testid="save-reading"]').attributes(),
        ).toHaveProperty('disabled');
    });

    it('says nothing of when it is paid while the month is half typed', async () => {
        const wrapper = panel(true, [], next);

        await monthOfForm(wrapper).setValue('');

        expect(wrapper.find('[data-testid="reading-paid-in"]').exists()).toBe(
            false,
        );

        await save(wrapper);

        expect(submit).not.toHaveBeenCalled();
    });
});

describe('a utility that is paid in the month it is used', () => {
    it('knows one month only', async () => {
        const wrapper = panel(false, [reading(1, '2026-10', '2026-10')], {
            month: '2026-12',
            used_month: '2026-12',
        });

        expect(monthOfForm(wrapper).element.value).toBe('2026-12');
        expect(wrapper.text()).not.toMatch(/paid in|month of use/i);
        expect(wrapper.get('[data-testid="utility-estimate"]').text()).toMatch(
            /^December 2026 has no reading yet/,
        );

        await save(wrapper);

        expect(savedAt()).toMatch(/\/readings\/2026-12$/);
    });
});
