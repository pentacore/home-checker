import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vite-plus/test';
import { defineComponent, h, reactive } from 'vue';
import Show from '@/pages/months/Show.vue';
import type {
    MemberTransferResource,
    MoneyResource,
    MonthResource,
} from '@/typefinder/resources';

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
    shares: [
        { member_id: 1, part: money(466627) },
        { member_id: 2, part: money(317923) },
    ],
    basis: 'rule',
    actual_from_mortgage: false,
    used_month: null,
    category_id: null,
    invoice: null,
} satisfies NonNullable<MonthResource['lines']>[number];

const transferOf = (
    memberId: number,
    minor: number,
    overrides: Partial<MemberTransferResource> = {},
): MemberTransferResource => ({
    member_id: memberId,
    kind: 'share',
    parts: money(minor),
    reduction: money(0),
    calculated: money(minor),
    override: null,
    override_reason: null,
    effective: money(minor),
    received_at: null,
    ...overrides,
});

function monthPage(
    status: MonthResource['status'],
    lines: NonNullable<MonthResource['lines']> = [line],
    transfers: MemberTransferResource[] = [
        transferOf(2, 318000, { parts: money(317923) }),
    ],
    payerRemainder = 466550,
) {
    const month: MonthResource = {
        month: '2026-11',
        status,
        payer_id: 1,
        totals: {
            total: money(784550),
            from_savings: money(0),
            shared: money(784550),
            fixed_contributions: money(0),
            payer_remainder: money(payerRemainder),
            pending_conversions: 0,
        },
        transfers,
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
                { id: 3, name: 'Kim' },
                { id: 4, name: 'Robin' },
            ],
            categories: [],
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
    received: wrapper.find('[data-testid="transfer-received"]').exists(),
});

describe('the month a utility was used in', () => {
    it('is told only on a line of another month of use than the month itself', () => {
        const wrapper = monthPage('closed', [
            line,
            { ...line, id: 2, name: 'Vatten', used_month: '2026-11-01' },
            { ...line, id: 3, name: 'El', used_month: '2026-10-01' },
        ]);

        expect(
            wrapper
                .findAll('[data-testid="line-used-month"]')
                .map((used) => used.text()),
        ).toEqual(['Use in October']);
        expect(
            wrapper
                .get('[data-line="El"]')
                .find('[data-testid="line-used-month"]')
                .exists(),
        ).toBe(true);
    });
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

describe('the month page by who takes part', () => {
    const columns = (wrapper: ReturnType<typeof monthPage>): string[] =>
        wrapper
            .findAll('[data-testid="sharer-column"]')
            .map((column) => column.text());

    it('hides the transfer card and split columns when alone', () => {
        const alone = {
            ...line,
            shares: [{ member_id: 1, part: money(784550) }],
        };
        const wrapper = monthPage('open', [alone], [], 784550);

        expect(wrapper.find('[data-testid="transfer-card"]').exists()).toBe(
            false,
        );
        expect(columns(wrapper)).toEqual([]);
        // The cost, the planned, paid and shared amounts, and the edit button.
        expect(wrapper.findAll('thead th')).toHaveLength(5);
        expect(wrapper.find('tbody th').attributes('colspan')).toBe('5');
        expect(wrapper.find('[data-testid="payer-remainder"]').text()).toBe(
            'SEK\u00a07,845.50',
        );
    });

    it('has a row per person and a column per sharer, the payer first', () => {
        const shared = {
            ...line,
            shares: [
                { member_id: 1, part: money(300000) },
                { member_id: 2, part: money(200000) },
                { member_id: 3, part: money(284550) },
            ],
        };
        const wrapper = monthPage(
            'open',
            [shared],
            [
                transferOf(2, 180000, { received_at: '2026-12-01T08:00:00Z' }),
                transferOf(3, 260000, {
                    override: money(100000),
                    override_reason: 'Kim was away',
                    effective: money(100000),
                }),
                transferOf(4, 150000, { kind: 'fixed', parts: money(0) }),
            ],
        );
        const rows = wrapper.findAll('[data-testid="transfer-row"]');

        expect(rows.map((row) => row.find('h2').text())).toEqual([
            'Alex transfers to Sam',
            'Kim transfers to Sam',
            'Robin transfers to Sam',
        ]);
        expect(
            rows.map((row) =>
                row.find('[data-testid="override-banner"]').exists(),
            ),
        ).toEqual([false, true, false]);
        expect(
            rows.map((row) =>
                row
                    .find('[data-testid="transfer-received"]')
                    .attributes('aria-checked'),
            ),
        ).toEqual(['true', 'false', 'false']);
        expect(rows[2]?.text()).toContain('Fixed amount');
        expect(columns(wrapper)).toEqual(['Sam', 'Alex', 'Kim']);
        expect(
            wrapper
                .findAll('[data-line="Avgift"] td')
                .slice(4, 7)
                .map((cell) => cell.text()),
        ).toEqual([
            'SEK\u00a03,000.00',
            'SEK\u00a02,000.00',
            'SEK\u00a02,845.50',
        ]);
    });

    it('shows a surplus as a positive amount', () => {
        const wrapper = monthPage(
            'closed',
            [line],
            [transferOf(4, 900000, { kind: 'fixed', parts: money(0) })],
            -115450,
        );
        const remainder = wrapper.find('[data-testid="payer-remainder"]');

        expect(remainder.text()).toBe('SEK\u00a01,154.50');
        expect(remainder.element.parentElement?.textContent).toContain(
            'Surplus',
        );
        expect(wrapper.text()).not.toContain('The payer pays');
    });
});
