import type {
    ChartMark,
    ChartPoint,
    ChartSeries,
} from '@/components/charts/chartData';
import { formatList, formatMoney, formatMonth } from '@/composables/useFormat';
import type { MoneyAmount } from '@/composables/useFormat';
import type { Translate } from '@/composables/useTranslate';
import { monthBeside } from '@/lib/debts';
import type { DebtSummary } from '@/lib/debts';
import { shiftMonth } from '@/lib/months';
import { plural } from '@/lib/plural';
import type {
    PersonalDebtHistoryResource,
    PersonalHistoryMonthResource,
    PersonalHistoryPointResource,
} from '@/typefinder/resources';

/*
 * How the history of debts is told. Every figure is the server's: nothing here works out interest, a payment or a total. What is
 * above or below the plan is never read from the totals of a month, which would set the debts off against each other.
 */

/** One debt in a month of them all. */
export type HistoryDebtMonth = PersonalHistoryMonthResource & {
    id: string;
    name: string;
};

/** A month of one debt or loan, or of all debts, with those in it. */
export type HistoryMonth = PersonalHistoryMonthResource & {
    debts?: HistoryDebtMonth[];
};

export type HistoryPoint = PersonalHistoryPointResource;
export type OlderBalance = NonNullable<
    PersonalDebtHistoryResource['older']
>[number];

/** The history of one debt, a loan or all debts: only that of all can lack its months or its line. */
export type DebtHistory = Omit<
    PersonalDebtHistoryResource,
    'months' | 'line' | 'joins'
> & {
    months: HistoryMonth[] | null;
    line: HistoryPoint[] | null;
    joins: PersonalDebtHistoryResource['joins'] | null;
};

/** What the texts need to know of the debts a history is about. */
export type HistoryDebt = Pick<
    DebtSummary,
    'id' | 'name' | 'currency' | 'is_new'
>;

export type HistoryPeriod = '12' | 'all';

/** An amount with a plus when it went up; the minus is there by itself. */
export const formatChange = (amount: MoneyAmount): string =>
    `${amount.minor > 0 ? '+' : ''}${formatMoney(amount)}`;

/** The parts of a history in a period. The line starts with what was owed before the first month. */
export function inPeriod(
    history: DebtHistory,
    period: HistoryPeriod,
    currentMonth: string,
): {
    months: HistoryMonth[];
    older: OlderBalance[];
    line: HistoryPoint[] | null;
} {
    const first = period === 'all' ? '' : shiftMonth(currentMonth, -11);
    const before = period === 'all' ? '' : shiftMonth(currentMonth, -12);

    return {
        months: (history.months ?? []).filter(({ month }) => month >= first),
        older: (history.older ?? []).filter(({ month }) => month >= first),
        line: history.line?.filter(({ month }) => month >= before) ?? null,
    };
}

/** What is owed after the present month: 0 when it is not listed, as nothing is owed then. Null when it is not known. */
export function owedNow(
    { months, periods, currency }: DebtHistory,
    currentMonth: string,
): MoneyAmount | null {
    const last = months?.at(-1);

    if (last === undefined || periods.all === null) {
        return null;
    }

    return last.month === currentMonth
        ? last.owed_after
        : { minor: 0, currency };
}

/** Why a figure is not known: null when all of them are. */
export function unknownReason(
    t: Translate,
    { line, currency, costs_this_year }: DebtHistory,
    debts: HistoryDebt[],
    isAll: boolean,
): string | null {
    // Only a rate that is missing takes the line away.
    if (line === null) {
        const foreign = [...new Set(debts.map((debt) => debt.currency))].filter(
            (code) => code !== currency,
        );
        const names = foreign.join(', ');

        return foreign.length > 1
            ? t(
                  'An exchange rate is missing for at least one of these currencies: :names.',
                  { names },
              )
            : t('An exchange rate is missing for :names.', { names });
    }

    if (costs_this_year !== null) {
        return null;
    }

    return isAll
        ? t('A debt has grown so much that it can no longer be counted.')
        : t('The debt has grown so much that it can no longer be counted.');
}

/**
 * The names of what is owed but not counted in the present month, such as a debt that is followed from the next one. Without a
 * line it is the debts that are in no month.
 */
export function missingNow(
    { line, months }: DebtHistory,
    currentMonth: string,
    debts: HistoryDebt[],
): string[] {
    if (line !== null) {
        return line.find(({ month }) => month === currentMonth)?.missing ?? [];
    }

    const listed = new Set(
        (months ?? []).flatMap((month) =>
            (month.debts ?? []).map(({ id }) => id),
        ),
    );

    return debts
        .filter(({ id, is_new }) => is_new !== true && !listed.has(id))
        .map(({ name }) => name);
}

const hasPayment = ({
    planned,
    paid,
    overpaid,
}: PersonalHistoryMonthResource): boolean =>
    planned.minor > 0 || paid.minor > 0 || overpaid.minor > 0;

/** Whether what is paid in a month is only planned, for all of its debts or some of them; null when it is really paid. */
export function planWord(t: Translate, month: HistoryMonth): string | null {
    if (!month.by_plan) {
        return null;
    }

    const isPartly = (month.debts ?? []).some(
        (debt) => !debt.by_plan && hasPayment(debt),
    );

    return isPartly ? t('partly by plan') : t('by plan');
}

/** Whether what is new in a month is only expected on its cards, all of it or some; null when it is what was entered. */
export function expectedWord(t: Translate, month: HistoryMonth): string | null {
    if (!month.expected) {
        return null;
    }

    const isPartly = (month.debts ?? []).some(
        (debt) => !debt.expected && debt.new.minor > 0,
    );

    return isPartly ? t('partly expected') : t('expected');
}

/**
 * What is owed after the present month, and how that differs from the start of the period. It is told that a payment is counted,
 * as what is left to pay at the top of the page is before it. Null when it is not known.
 */
export function headline(
    t: Translate,
    history: DebtHistory,
    period: HistoryPeriod,
    currentMonth: string,
    ownerName: string | null,
): string | null {
    const owed = owedNow(history, currentMonth);
    const compared = history.periods[period];

    if (owed === null || compared === null) {
        return null;
    }

    const amount = formatMoney(owed);
    const last = history.months?.at(-1);
    const present = last?.month === currentMonth ? last : undefined;
    const month = monthBeside(currentMonth, currentMonth);
    const parts = [
        ownerName === null
            ? t('You owe :amount', { amount })
            : t(':name owes :amount', { name: ownerName, amount }),
    ];

    if (present !== undefined) {
        parts[0] += ` ${
            hasPayment(present)
                ? t('after the payment in :month', { month })
                : t('at the end of :month', { month })
        }`;
        parts.push(
            ...[
                planWord(t, present),
                present.expected ? t('with expected purchases') : null,
            ].filter((word) => word !== null),
        );
    }

    const { minor, currency } = compared.change;
    const difference = {
        amount: formatMoney({ minor: Math.abs(minor), currency }),
        month: monthBeside(compared.from, currentMonth),
    };

    parts.push(
        minor === 0
            ? t('the same as in :month', difference)
            : minor < 0
              ? t(':amount less than in :month', difference)
              : t(':amount more than in :month', difference),
    );

    return `${parts.join(', ')}.`;
}

/** What the difference in the headline leaves out in these months; null when it is all there. */
export function differenceNote(
    t: Translate,
    months: HistoryMonth[],
    from: string,
    currentMonth: string,
): string | null {
    const values = { month: monthBeside(from, currentMonth) };

    if (months.some(({ moved }) => moved.minor !== 0)) {
        return t(
            'What moved or began to be followed after :month is not in the difference.',
            values,
        );
    }

    return months.some(({ started }) => started.minor !== 0)
        ? t(
              'What began to be followed after :month is not in the difference.',
              values,
          )
        : null;
}

/** How many sets of missing debts have a line of their own. */
const MAX_WITHOUT = 3;

/**
 * The line as one series for each way it is drawn: full where all is known, dashed for the forecast, and dotted where debts are
 * missing, one for each set of them with their names. With many sets they are one, which names all of them. Between two older
 * balances a debt by itself is dotted, while among all debts that counts as known. Where one way takes over from another they
 * share a point, so that the line does not break.
 */
export function lineSeries(
    t: Translate,
    points: HistoryPoint[],
    isAll: boolean,
): ChartSeries[] {
    const partial = points.filter(({ kind }) => kind === 'partial');
    const keyOf = (missing: string[]): string => JSON.stringify(missing);
    const sets = new Map(
        partial.map(({ missing }) => [keyOf(missing), missing]),
    );
    const isOne = sets.size > MAX_WITHOUT;
    const without = (names: string[]): Omit<ChartSeries, 'points'> => ({
        name: t('Without :names', { names: formatList(names) }),
        dotted: true,
    });

    /** What each way is called and looks like, in the order of the legend. */
    const looks = new Map<string, Omit<ChartSeries, 'points'>>([
        ['known', { name: t('Owed after') }],
        ['between', { name: t('Between two balances'), dotted: true }],
        ...(isOne
            ? [
                  [
                      'partial',
                      without([
                          ...new Set(partial.flatMap(({ missing }) => missing)),
                      ]),
                  ] as const,
              ]
            : [...sets].map(
                  ([key, missing]) => [key, without(missing)] as const,
              )),
        ['coming', { name: t('Forecast'), dashed: true }],
    ]);
    const wayOf = ({ kind, missing }: HistoryPoint): string => {
        if (kind === 'partial' && !isOne) {
            return keyOf(missing);
        }

        return isAll && kind === 'between' ? 'known' : kind;
    };
    const drawn = new Map<string, ChartPoint[]>(
        [...looks.keys()].map((way) => [way, []]),
    );

    points.forEach((point, index) => {
        const way = wayOf(point);
        const before = points[index - 1];
        const at = { x: point.month, y: point.owed.minor };

        if (before !== undefined && wayOf(before) !== way) {
            // The full line is only drawn where all is known.
            if (way === 'known') {
                drawn.get(wayOf(before))?.push({ ...at, isJoint: true });
            } else {
                drawn.get(way)?.push({
                    x: before.month,
                    y: before.owed.minor,
                    isJoint: true,
                });
            }
        }

        drawn.get(way)?.push({
            ...at,
            ...(point.missing.length === 0
                ? {}
                : {
                      note: t('not counting :names', {
                          names: formatList(point.missing),
                      }),
                  }),
        });
    });

    return [...looks]
        .map(([way, look]) => ({
            ...look,
            color: 'chart-1',
            points: drawn.get(way) ?? [],
        }))
        .filter((series) => series.points.length > 0);
}

/**
 * Where the line rises only because something that was owed before gets its first figure. It began to be followed then when the
 * month has it; a debt whose older balances begin there, or one that is still to come, only joins.
 */
export function joinMarks(
    t: Translate,
    { months, joins }: DebtHistory,
    currentMonth: string,
    debts: HistoryDebt[],
    isAll: boolean,
): ChartMark[] {
    return (joins ?? []).map(({ month, name }) => {
        const isDebt = isAll && debts.some((debt) => debt.name === name);
        const isListed = months
            ?.find((one) => one.month === month)
            ?.debts?.some((debt) => debt.name === name);
        const isFollowed =
            month <= currentMonth && (!isDebt || isListed === true);

        return {
            x: month,
            text: isFollowed
                ? t(':name began to be followed', { name })
                : t(':name is included from here', { name }),
        };
    });
}

/**
 * What made the debts smaller and larger month by month: what was paid below the line, what is new and what it cost above it. A
 * month that is not listed had nothing.
 */
export function barSeries(
    t: Translate,
    months: HistoryMonth[],
    until: string,
): ChartSeries[] {
    const [first] = months;

    if (first === undefined) {
        return [];
    }

    const byMonth = new Map(months.map((month) => [month.month, month]));
    const all: string[] = [];

    for (
        let month = first.month;
        month <= until;
        month = shiftMonth(month, 1)
    ) {
        all.push(month);
    }

    const points = (
        figure: 'paid' | 'new' | 'costs',
        noteOf: (month: HistoryMonth) => string | null,
    ): ChartPoint[] =>
        all.map((x) => {
            const month = byMonth.get(x);
            const note = month === undefined ? null : noteOf(month);

            return {
                x,
                y: month?.[figure].minor ?? 0,
                ...(note === null ? {} : { faded: true, note }),
            };
        });

    return [
        {
            name: t('New debt'),
            color: 'chart-1',
            points: points('new', (month) => expectedWord(t, month)),
        },
        {
            name: t('Interest'),
            color: 'chart-3',
            points: points('costs', () => null),
        },
        {
            name: t('Amount paid'),
            color: 'chart-2',
            below: true,
            points: points('paid', (month) => planWord(t, month)),
        },
    ];
}

export type HistoryColumn = {
    key:
        | 'owed_after'
        | 'paid'
        | 'costs'
        | 'new'
        | 'corrections'
        | 'started'
        | 'moved'
        | 'change';
    label: string;
    /** Whether it is a difference, with its sign. */
    isChange: boolean;
};

/** The columns of the table: some of them only when there is something in them. */
export function historyColumns(
    t: Translate,
    months: HistoryMonth[],
): HistoryColumn[] {
    const isUsed = (key: 'corrections' | 'started' | 'moved'): boolean =>
        months.some((month) =>
            [month, ...(month.debts ?? [])].some((one) => one[key].minor !== 0),
        );
    const column = (
        key: HistoryColumn['key'],
        label: string,
        isChange = false,
    ): HistoryColumn => ({ key, label, isChange });

    return [
        column('owed_after', t('Owed after')),
        column('paid', t('Amount paid')),
        column('costs', t('Interest')),
        column('new', t('New debt')),
        ...(isUsed('corrections')
            ? [column('corrections', t('Correction'), true)]
            : []),
        ...(isUsed('started')
            ? [column('started', t('Began to be followed'))]
            : []),
        ...(isUsed('moved') ? [column('moved', t('Moved'), true)] : []),
        column('change', t('Net change'), true),
    ];
}

/** What to say of a month in which less was paid than planned, by the debts it is about; null for any other. */
export function belowPlanText(
    t: Translate,
    month: HistoryMonth,
    belowPlan: string[],
): string | null {
    if (!belowPlan.includes(month.month)) {
        return null;
    }

    const names = (month.debts ?? [])
        .filter(
            ({ by_plan, paid, overpaid, planned }) =>
                !by_plan && paid.minor + overpaid.minor < planned.minor,
        )
        .map(({ name }) => name);

    return names.length === 0
        ? t('Less than planned')
        : t('Less than planned: :names', { names: names.join(', ') });
}

/** What was paid beyond what was owed in a month, with the debts it is about among all of them; null when nothing was. */
export function overpaidText(
    t: Translate,
    { overpaid, debts = [] }: HistoryMonth,
): string | null {
    if (overpaid.minor === 0) {
        return null;
    }

    const named = debts
        .filter((debt) => debt.overpaid.minor > 0)
        .map((debt) => `${debt.name} ${formatMoney(debt.overpaid)}`);

    return t('Paid too much: :amount', {
        amount: named.length > 0 ? named.join(', ') : formatMoney(overpaid),
    });
}

/** How many months are named before the rest are only counted. */
const NAMED_MONTHS = 6;

/** The months in which less was paid than planned, the latest first; null when there are none. */
export function belowPlanSum(
    t: Translate,
    belowPlan: string[],
    currentMonth: string,
): string | null {
    if (belowPlan.length === 0) {
        return null;
    }

    const names = belowPlan
        .toReversed()
        .slice(0, NAMED_MONTHS)
        .map((month) => monthBeside(month, currentMonth))
        .join(', ');
    const more = belowPlan.length - NAMED_MONTHS;

    return `${plural(t, belowPlan.length, '1 month', ':count months')} (${
        more > 0 ? t(':names and :count more', { names, count: more }) : names
    })`;
}

/** What to say when there is no history: when it begins, if that is still to come. Not read from the line, where older balances come first. */
export const beginsText = (
    t: Translate,
    firstMonth: string | null,
    currentMonth: string,
): string =>
    firstMonth === null || firstMonth <= currentMonth
        ? t('There is no history yet.')
        : t('There is no history yet. It begins in :month.', {
              month: formatMonth(firstMonth),
          });
