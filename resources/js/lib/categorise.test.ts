import { describe, expect, it, vi } from 'vite-plus/test';
import { choiceRows, inOrder, withCategory } from '@/lib/categorise';

vi.mock('@inertiajs/vue3', async (importOriginal) => ({
    ...(await importOriginal<Record<string, unknown>>()),
    usePage: () => ({ props: { locale: 'en', translations: {} } }),
}));

const props = {
    payments: [{ id: 'a', name: 'Gym', category_id: null }],
    debts: [{ id: 'a', name: 'Card', category_id: 3 }],
    lines: [{ id: 'c', name: 'Gift', month: '2026-11', category_id: null }],
    household: {
        costs: [{ id: 7, name: 'Rent', group: 'Home', category_id: null }],
        lines: [{ id: 7, name: 'Paint', month: '2026-10', category_id: null }],
    },
};

describe('the rows of the page', () => {
    it('are each saved where the thing itself is, in their month', () => {
        const rows = choiceRows(props);

        expect(
            Object.values(rows)
                .flat()
                .map(({ key, route }) => [key, route.method, route.url]),
        ).toEqual([
            ['payments:a', 'patch', '/api/v1/me/personal/payments/a'],
            ['debts:a', 'patch', '/api/v1/me/personal/debts/a'],
            ['lines:c', 'patch', '/api/v1/me/personal/months/2026-11/lines/c'],
            ['costs:7', 'patch', '/api/v1/cost-items/7'],
            ['householdLines:7', 'patch', '/api/v1/months/2026-10/lines/7'],
        ]);
        expect(rows.costs[0]?.detail).toBe('Home');
        expect(rows.householdLines[0]?.detail).toBe('October 2026');
    });

    it('have nothing of the household for a contributor', () => {
        const rows = choiceRows({ ...props, household: null });

        expect([rows.costs, rows.householdLines]).toEqual([[], []]);
    });

    it('stay in their places when what they have is changed', () => {
        const { payments, debts } = choiceRows(props);

        expect(
            inOrder([...payments, ...debts], ['debts:a']).map(({ key }) => key),
        ).toEqual(['debts:a', 'payments:a']);
    });
});

describe('a saved category', () => {
    it('changes that thing alone, also when another has its id', () => {
        expect(withCategory(props, 'payments:a', 5)).toEqual([
            'payments',
            [{ id: 'a', name: 'Gym', category_id: 5 }],
        ]);
        expect(withCategory(props, 'householdLines:7', 5)).toEqual([
            'household',
            {
                costs: props.household.costs,
                lines: [{ ...props.household.lines[0], category_id: 5 }],
            },
        ]);
    });
});
