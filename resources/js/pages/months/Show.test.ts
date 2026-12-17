import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vite-plus/test';
import { defineComponent, h, reactive } from 'vue';
import Show from '@/pages/months/Show.vue';
import type { MoneyResource, MonthResource } from '@/typefinder/resources';

vi.mock('@inertiajs/vue3', async (importOriginal) => ({
    ...(await importOriginal<Record<string, unknown>>()),
    Head: defineComponent({ render: () => null }),
    Link: defineComponent({
        props: { href: { type: [String, Object], default: '' } },
        render() {
            return h('a', this.$slots.default?.());
        },
    }),
    router: { reload: vi.fn() },
    usePage: () => ({ props: { locale: 'en', translations: {} } }),
    useHttp: (data: Record<string, unknown>) => {
        const form = reactive({
            ...data,
            errors: {},
            processing: false,
            submit: vi.fn(),
            reset: vi.fn(),
            clearErrors: vi.fn(),
            transform: () => form,
        });

        return form;
    },
}));

const money = (minor: number): MoneyResource => ({ minor, currency: 'SEK' });

const line = {
    id: 1,
    item_id: 1,
    name: 'Avgift',
    group: 'Boende',
    source: 'rule',
    split_rule: 'income_share',
    planned: money(784550),
    actual: null,
    original: money(784550),
    base: money(784550),
    rate: null,
    rate_date: null,
    rate_overridden: false,
    occurred_on: null,
    from_savings: money(0),
    note: null,
    shared: money(784550),
    partner_part: money(279248),
    payer_part: money(505302),
    basis: 'rule',
    actual_from_mortgage: false,
    invoice: null,
} satisfies NonNullable<MonthResource['lines']>[number];

function monthPage(
    status: MonthResource['status'],
    lines: NonNullable<MonthResource['lines']> = [line],
) {
    const month: MonthResource = {
        month: '2026-11',
        status,
        payer_id: 1,
        partner_id: 2,
        totals: {
            total: money(784550),
            from_savings: money(0),
            shared: money(784550),
            partner_parts: money(279300),
            payer_remainder: money(505250),
            pending_conversions: 0,
        },
        transfer: {
            calculated: money(279300),
            override: null,
            override_reason: null,
            effective: money(279300),
            received_at: null,
        },
        lines,
    };

    return mount(Show, {
        props: {
            monthKey: '2026-11',
            month: { data: month },
            groups: [{ id: 1, name: 'Boende' }],
            members: [
                { id: 1, name: 'Sam' },
                { id: 2, name: 'Alex' },
            ],
            currentMonth: '2026-12',
            problem: null,
        },
    });
}

const controls = (wrapper: ReturnType<typeof monthPage>) => ({
    editColumn: wrapper.find('[data-testid="edit-line"]').exists(),
    addOneOff: wrapper.find('[data-testid="add-one-off"]').exists(),
    override: wrapper.find('[data-testid="set-override"]').exists(),
    open: wrapper.find('[data-testid="open-month"]').exists(),
    close: wrapper.find('[data-testid="close-month"]').exists(),
    reopen: wrapper.find('[data-testid="reopen-month"]').exists(),
    received: wrapper.find('#transfer-received').exists(),
});

describe('the marker for a line the bank figures set', () => {
    it('shows only on a line whose actual is the bank figures', () => {
        const marker = '[data-testid="line-bank-figures"]';
        const bank = {
            ...line,
            id: 2,
            name: 'Lån',
            actual: money(990000),
            actual_from_mortgage: true,
        };
        const wrapper = monthPage('open', [line, bank]);

        expect(wrapper.findAll(marker)).toHaveLength(1);
        expect(wrapper.find('[data-line="Lån"]').find(marker).text()).toBe(
            'From the bank figures',
        );
        expect(wrapper.find('[data-line="Avgift"]').find(marker).exists()).toBe(
            false,
        );
    });
});

describe('the month page by status', () => {
    it('offers a closed month only Reopen and the received toggle', () => {
        const wrapper = monthPage('closed');

        expect(controls(wrapper)).toEqual({
            editColumn: false,
            addOneOff: false,
            override: false,
            open: false,
            close: false,
            reopen: true,
            received: true,
        });
        expect(wrapper.find('thead th .sr-only').exists()).toBe(false);
    });

    it('offers a planned month only Open', () => {
        expect(controls(monthPage('planned'))).toEqual({
            editColumn: false,
            addOneOff: false,
            override: false,
            open: true,
            close: false,
            reopen: false,
            received: false,
        });
    });

    it('offers an open month its edits, and Close', () => {
        expect(controls(monthPage('open'))).toEqual({
            editColumn: true,
            addOneOff: true,
            override: true,
            open: false,
            close: true,
            reopen: false,
            received: true,
        });
    });
});
