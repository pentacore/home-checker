import type { CategoryChoice } from '@/composables/useCategoryChoices';
import { formatMonth } from '@/composables/useFormat';
import { update as updateItem } from '@/routes/cost-items';
import { update as updateMonthLine } from '@/routes/month-lines';
import { update as updateDebt } from '@/routes/personal-debts';
import { update as updateLine } from '@/routes/personal-month-lines';
import { update as updatePayment } from '@/routes/personal-payments';
import type { PageProps } from '@/typefinder/pages';

export type CategoriseProps = PageProps['personal/Categorise'];

/** What a category is chosen for, as the page shows it. `detail` tells it from others of the same name. */
export type ChoiceRow = CategoryChoice & { detail?: string };

export type ChoiceRows = {
    payments: ChoiceRow[];
    debts: ChoiceRow[];
    lines: ChoiceRow[];
    costs: ChoiceRow[];
    householdLines: ChoiceRow[];
};

type Listed = Pick<
    CategoriseProps,
    'payments' | 'debts' | 'lines' | 'household'
>;

export function choiceRows(props: Listed): ChoiceRows {
    return {
        payments: props.payments.map(({ id, name, category_id }) => ({
            key: `payments:${id}`,
            name,
            category: category_id,
            route: updatePayment({ payment: id }),
        })),
        debts: props.debts.map(({ id, name, category_id }) => ({
            key: `debts:${id}`,
            name,
            category: category_id,
            route: updateDebt({ debt: id }),
        })),
        lines: props.lines.map(({ id, name, month, category_id }) => ({
            key: `lines:${id}`,
            name,
            detail: formatMonth(month),
            category: category_id,
            route: updateLine({ month, personalLine: id }),
        })),
        costs: (props.household?.costs ?? []).map(
            ({ id, name, group, category_id }) => ({
                key: `costs:${id}`,
                name,
                detail: group,
                category: category_id,
                route: updateItem({ item: id }),
            }),
        ),
        householdLines: (props.household?.lines ?? []).map(
            ({ id, name, month, category_id }) => ({
                key: `householdLines:${id}`,
                name,
                detail: formatMonth(month),
                category: category_id,
                route: updateMonthLine({ month, line: id }),
            }),
        ),
    };
}

/** The props with one category changed: the name of the prop, and what it is then. */
export function withCategory(
    props: Listed,
    key: string,
    category: number | null,
): [string, unknown] {
    const [list = '', id] = key.split(':');
    const change = <Row extends { id: string | number }>(rows: Row[]) =>
        rows.map((row) =>
            String(row.id) === id ? { ...row, category_id: category } : row,
        );
    const { household } = props;

    if (list === 'costs' || list === 'householdLines') {
        return [
            'household',
            household && {
                costs:
                    list === 'costs'
                        ? change(household.costs)
                        : household.costs,
                lines:
                    list === 'householdLines'
                        ? change(household.lines)
                        : household.lines,
            },
        ];
    }

    return list === 'payments'
        ? [list, change(props.payments)]
        : list === 'debts'
          ? [list, change(props.debts)]
          : ['lines', change(props.lines)];
}

/** Rows in the order they were first shown in, so that none moves away from under the hand that changes it. New ones are last. */
export function inOrder(rows: ChoiceRow[], order: string[]): ChoiceRow[] {
    const placeOf = (key: string): number => {
        const place = order.indexOf(key);

        return place === -1 ? order.length : place;
    };

    return rows.toSorted((a, b) => placeOf(a.key) - placeOf(b.key));
}
