import { usePage } from '@inertiajs/vue3';
import { TOKENS } from '@/components/charts/chartData';
import type { ChartSeries } from '@/components/charts/chartData';
import { formatMoney, formatMonthName } from '@/composables/useFormat';
import type { MoneyAmount } from '@/composables/useFormat';
import type { Translate } from '@/composables/useTranslate';
import { partyKey } from '@/lib/ledger';
import type { Missing, RowKind } from '@/typefinder/enums';
import type { PageProps } from '@/typefinder/pages';
import type {
    CategoryResource,
    PartyResource,
    PersonalOverviewResource,
} from '@/typefinder/resources';

export type MonthOverview = PersonalOverviewResource['months'][number];
export type OverviewRow = MonthOverview['rows'][number];
export type OverviewEntry = NonNullable<OverviewRow['entries']>[number];
export type Category = CategoryResource;
export type Card = PageProps['personal/Expenses']['cards'][number];
export type Suggestion = PageProps['personal/Expenses']['suggestions'][number];

/** The most characters of a text that is one's own: `App\Personal\PersonalLimits` has the same number. */
export const TEXT_LENGTH = 100;

const NEUTRAL = 'var(--muted-foreground)';

/**
 * What one part is of the total, in whole percent. A part is never written as nothing, nor as all as long as there is more.
 * Null where a share means nothing: without a total, below zero, or more than the total as something else is below zero.
 */
export function percentText(
    part: number,
    total: MoneyAmount | null,
): string | null {
    if (total === null || total.minor <= 0 || part < 0 || part > total.minor) {
        return null;
    }

    const write = (percent: number): string =>
        new Intl.NumberFormat(usePage().props.locale, {
            style: 'percent',
        }).format(percent / 100);

    if (part > 0 && part * 100 < total.minor) {
        return `< ${write(1)}`;
    }

    const percent = Math.floor((part * 200 + total.minor) / (2 * total.minor));

    return percent === 100 && part < total.minor
        ? `> ${write(99)}`
        : write(percent);
}

/** Whether a month is over and all of it is known, so that it can be compared with another. */
const isWhole = (month: MonthOverview, currentMonth: string): boolean =>
    month.total !== null &&
    !month.running &&
    !month.incomplete &&
    month.month < currentMonth;

export type Comparison = { difference: MoneyAmount; month: string };

/** How much more the last month is than the one before it; null unless both are whole. */
export function comparedWith(
    months: MonthOverview[],
    currentMonth: string,
): Comparison | null {
    const [before, last] = months.slice(-2);

    if (
        !before?.total ||
        !last?.total ||
        !isWhole(before, currentMonth) ||
        !isWhole(last, currentMonth)
    ) {
        return null;
    }

    return {
        difference: {
            minor: last.total.minor - before.total.minor,
            currency: last.total.currency,
        },
        month: before.month,
    };
}

export function differenceText(
    t: Translate,
    { difference, month }: Comparison,
): string {
    const { minor, currency } = difference;
    const values = {
        amount: formatMoney({ minor: Math.abs(minor), currency }),
        month: formatMonthName(month),
    };

    if (minor === 0) {
        return t('As much as in :month', { month: values.month });
    }

    return minor > 0
        ? t(':amount more than in :month', values)
        : t(':amount less than in :month', values);
}

type Explanation = NonNullable<MonthOverview['explanation']>;
export type ExplanationTerm = {
    key: keyof Explanation;
    label: string;
    /** As it counts: what is taken away is below zero, so that the terms add up to the total. */
    amount: MoneyAmount;
};

/** The way from what left one's money to the total, without the terms that are zero; empty when the two are the same. */
export function explanationTerms(
    t: Translate,
    explanation: Explanation | null | undefined,
): ExplanationTerm[] {
    if (!explanation) {
        return [];
    }

    const terms: [keyof Explanation, string, 1 | -1][] = [
        ['laid_out', t('Laid out for others'), -1],
        ['lent_and_repaid', t('Lent and paid back'), -1],
        ['share_of_others', t('Own share of what others paid'), 1],
        ['card_purchases', t('Bought by card'), 1],
        ['bills_left_out', t('Card bills for purchases already entered'), -1],
        ['changed', t('Changed since the month was closed'), 1],
    ];
    const differing = terms
        .filter(([key]) => explanation[key].minor !== 0)
        .map(([key, label, sign]) => ({
            key,
            label,
            amount: {
                minor: sign * explanation[key].minor,
                currency: explanation[key].currency,
            },
        }));

    return differing.length === 0
        ? []
        : [
              { key: 'out', label: t('Out of Left'), amount: explanation.out },
              ...differing,
          ];
}

export const missingText = (t: Translate, reason: Missing): string =>
    ({
        household: t("The household's part: the month is not ready yet."),
        rate: t('An exchange rate is missing right now.'),
        debt: t(
            'A debt is too large to work out what is paid on it this month.',
        ),
        before_start: t(
            'Only the expenses are shown: the rest is known from the first personal month.',
        ),
    })[reason];

/** All that has to be said beside a month so that it does not look more complete than it is. */
export function missingNotes(t: Translate, month: MonthOverview): string[] {
    const { missing, incomplete, without_figure: names } = month;

    return [
        ...missing.map((reason) => missingText(t, reason)),
        ...(!incomplete
            ? []
            : names.length > 0
              ? [
                    t('No figure yet, so it counts as zero: :names.', {
                        names: names.join(', '),
                    }),
                ]
              : [
                    t(
                        "A part of the household's costs has no figure yet and counts as zero.",
                    ),
                ]),
        ...(month.shares_unknown
            ? [
                  t(
                      "The household's costs cannot be divided by category yet, so they are one row.",
                  ),
              ]
            : []),
    ];
}

/** What names a row in the address and in the list: the id of its category, or its kind when it has none. */
export const rowKey = (row: Pick<OverviewRow, 'kind' | 'category_id'>) =>
    row.kind === 'category' ? String(row.category_id) : row.kind;

const OTHER_KINDS: RowKind[] = [
    'uncategorised',
    'household',
    'adjustment',
    'ledger',
];

export const kindOf = (key: string): RowKind =>
    OTHER_KINDS.find((kind) => kind === key) ?? 'category';

export const categoryName = (
    categories: Pick<Category, 'id' | 'name'>[],
    id: number | null,
): string => categories.find((category) => category.id === id)?.name ?? '';

export const rowName = (
    t: Translate,
    row: Pick<OverviewRow, 'kind' | 'category_id'>,
    categories: Pick<Category, 'id' | 'name'>[],
): string =>
    ({
        category: categoryName(categories, row.category_id),
        uncategorised: t('Without a category'),
        household: t('The household'),
        adjustment: t('Rounding and adjustment'),
        ledger: t('Ledger'),
    })[row.kind];

/** The row a key stands for, with nothing in it. */
export const emptyRow = (key: string, currency: string): OverviewRow => ({
    kind: kindOf(key),
    category_id: kindOf(key) === 'category' ? Number(key) : null,
    amount: { minor: 0, currency },
});

/** The row that is chosen in the address; null for none, or for one there is not. */
export function chosenKey(
    url: string,
    categories: Pick<Category, 'id'>[],
): string | null {
    const key = new URLSearchParams(url.split('?')[1] ?? '').get('category');

    return key !== null &&
        (kindOf(key) !== 'category' ||
            categories.some(({ id }) => String(id) === key))
        ? key
        : null;
}

/** How much of the theme's own colour is left in the second and third six: they lean to the colour of the text. */
const SHADES = [100, 55, 30];

/**
 * The colour of a category. It goes by when the category was made, so it is the same in every month, whatever is chosen and
 * however large it is. The name always stands beside it. What is no category is grey.
 */
export function categoryColor(
    categories: Pick<Category, 'id'>[],
    id: number | null,
): string {
    const index = categories
        .map((category) => category.id)
        .toSorted((a, b) => a - b)
        .indexOf(id ?? -1);

    if (index === -1) {
        return NEUTRAL;
    }

    const token = `var(--${TOKENS[index % TOKENS.length]})`;
    const shade = SHADES[Math.floor(index / TOKENS.length) % SHADES.length];

    return shade === 100
        ? token
        : `color-mix(in oklab, ${token} ${shade}%, var(--foreground))`;
}

const amountIn = (month: MonthOverview, key: string): number | null =>
    month.rows.find((row) => rowKey(row) === key)?.amount.minor ?? null;

/**
 * The months as columns: their totals, or what is chosen and the rest. A month without a total has no column of its own, and
 * only what is known of the choice. What is not a whole month is drawn lighter.
 */
export function monthSeries(
    t: Translate,
    months: MonthOverview[],
    chosen: string | null,
    categories: Category[],
    currentMonth: string,
): ChartSeries[] {
    const faded = (month: MonthOverview): boolean =>
        !isWhole(month, currentMonth);
    const known = months.flatMap((month) =>
        month.total === null ? [] : [{ month, total: month.total.minor }],
    );

    if (chosen === null) {
        return [
            {
                name: t('Total'),
                color: 'var(--primary)',
                points: known.map(({ month, total }) => ({
                    x: month.month,
                    y: total,
                    faded: faded(month),
                })),
            },
        ];
    }

    const row = emptyRow(chosen, '');

    return [
        {
            name: rowName(t, row, categories),
            color: categoryColor(categories, row.category_id),
            points: months.flatMap((month) => {
                const amount =
                    amountIn(month, chosen) ??
                    (month.total === null ? null : 0);

                return amount === null
                    ? []
                    : [{ x: month.month, y: amount, faded: faded(month) }];
            }),
        },
        {
            name: t('Everything else'),
            muted: true,
            points: known.map(({ month, total }) => ({
                x: month.month,
                y: total - (amountIn(month, chosen) ?? 0),
                faded: faded(month),
            })),
        },
    ];
}

export type ListedEntry = { row: OverviewRow; entry: OverviewEntry };

/** What a month is made of, or one row of it, the latest day first and what has no day last. */
export const allEntries = (
    month: MonthOverview,
    chosen: string | null,
): ListedEntry[] =>
    month.rows
        .filter((row) => chosen === null || rowKey(row) === chosen)
        .flatMap((row) => (row.entries ?? []).map((entry) => ({ row, entry })))
        .toSorted((a, b) =>
            (b.entry.day ?? '').localeCompare(a.entry.day ?? ''),
        );

/** The cards that are in use in the month of a day (`YYYY-MM-DD`), by the rule of `PersonalDebt::isCardInUseIn()`. */
export const usableCards = (cards: Card[], day: string): Card[] => {
    const month = day.slice(0, 7);

    return cards.filter(
        ({ from, until }) => month >= from && (until === null || month < until),
    );
};

const normal = (text: string): string => text.trim().toLocaleLowerCase();

/** The category that was last used for the same text, or null. */
export const suggestedCategory = (
    suggestions: Suggestion[],
    description: string,
): number | null =>
    suggestions.find(
        (suggestion) => normal(suggestion.description) === normal(description),
    )?.category_id ?? null;

/** The names of the others who will see an entry of the ledger: those who read all of it, and the members with a part in it. */
export const whoSees = (
    parties: PartyResource[],
    readers: number[],
    me: number,
    sharing: string[],
): string[] =>
    parties
        .filter(
            (party) =>
                party.type === 'member' &&
                party.id !== me &&
                (readers.includes(party.id) ||
                    sharing.includes(partyKey(party))),
        )
        .map(({ name }) => name);
