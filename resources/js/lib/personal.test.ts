import { describe, expect, it, vi } from 'vite-plus/test';
import {
    UNKNOWN,
    figure,
    householdCanChange,
    inOtherMonths,
    intervalLabel,
    isOneOff,
    monthsBeside,
    movesSchedule,
    neverUsed,
    priceEffect,
    spendingOf,
    suggestedPriceMonth,
    unknownReasons,
    unknownSpreadReasons,
} from '@/lib/personal';
import type { PersonalLine, PersonalMonth, Payment } from '@/lib/personal';

vi.mock('@inertiajs/vue3', () => ({
    usePage: () => ({ props: { locale: 'sv', translations: {} } }),
}));

const sek = (minor: number) => ({ minor, currency: 'SEK' });

const line = (changes: Partial<PersonalLine> = {}): PersonalLine => ({
    id: 'line',
    payment_id: 'gym',
    name: 'Gym',
    comment: null,
    note: null,
    direction: 'out',
    interval: 'month',
    planned: sek(30000),
    actual: null,
    due: true,
    counts: true,
    base: sek(30000),
    rate: null,
    rate_date: null,
    last_payment: null,
    debt_id: null,
    debt_left: null,
    asks_for_bill: false,
    ...changes,
});

const month = (changes: Partial<PersonalMonth> = {}): PersonalMonth => ({
    month: '2026-12',
    status: 'open',
    base_currency: 'SEK',
    pay: { planned: sek(3000000), actual: null, source: 'own' },
    household: {
        state: 'amount',
        amount: sek(1095830),
        incomplete: false,
        stored: true,
        closed: false,
    },
    left: sek(1874170),
    spread: sek(1874170),
    household_changed: false,
    lines: [line()],
    cards_without_purchases: [],
    ...changes,
});

const payment = (
    prices: [string, Payment['interval']][],
    changes: Partial<Payment> = {},
): Payment => ({
    id: 'insurance',
    name: 'Bilförsäkring',
    direction: 'out',
    comment: null,
    shared: false,
    amount: sek(240000),
    interval: 'year',
    next_month: '2027-03',
    last_month: null,
    last_payment: null,
    prices: prices.map(([from, interval], index) => ({
        id: String(index),
        from,
        interval,
        amount: sek(240000),
    })),
    ...changes,
});

/** Intl writes narrow and hard spaces, which a reader of the test cannot tell apart. */
const plain = (text: string) => text.replace(/\s/g, ' ');

describe('figure', () => {
    it('writes an unknown figure as a dash and never as zero', () => {
        expect(figure(null)).toEqual({ text: UNKNOWN, shortfall: false });
        expect(plain(figure(sek(0)).text)).toBe('0,00 kr');
    });

    it('marks a figure below zero as a shortfall and keeps its sign', () => {
        const short = figure(sek(-120050));

        expect(short.shortfall).toBe(true);
        expect(plain(short.text)).toBe('−1 200,50 kr');
        expect(figure(sek(1)).shortfall).toBe(false);
    });
});

describe('unknownReasons', () => {
    it('gives none for a month whose figure is known', () => {
        expect(unknownReasons(month())).toEqual([]);
    });

    it('tells a missing pay, household part and rate apart', () => {
        const none = { planned: null, actual: null, source: 'none' as const };
        const notReady = {
            state: 'not_ready' as const,
            amount: null,
            incomplete: false,
            stored: false,
            closed: false,
        };
        const noRate = line({ base: null });

        expect(unknownReasons(month({ left: null, pay: none }))).toEqual([
            'pay',
        ]);
        expect(
            unknownReasons(month({ left: null, household: notReady })),
        ).toEqual(['household']);
        expect(unknownReasons(month({ left: null, lines: [noRate] }))).toEqual([
            'rate',
        ]);
        expect(
            unknownReasons(
                month({
                    left: null,
                    pay: none,
                    household: notReady,
                    lines: [noRate],
                }),
            ),
        ).toEqual(['pay', 'household', 'rate']);
    });

    it('takes a line that does not count for no missing rate', () => {
        const kept = line({ due: false, counts: false, base: null });

        expect(
            unknownReasons(
                month({ left: null, lines: [kept, line({ base: null })] }),
            ),
        ).toEqual(['rate']);
        expect(
            unknownReasons(
                month({
                    left: null,
                    pay: { planned: null, actual: null, source: 'none' },
                    lines: [kept],
                }),
            ),
        ).toEqual(['pay']);
    });

    it('asks for no pay when other money comes in', () => {
        const none = { planned: null, actual: null, source: 'none' as const };
        const benefit = line({ direction: 'in', base: null });

        expect(
            unknownReasons(month({ left: null, pay: none, lines: [benefit] })),
        ).toEqual(['rate']);
        expect(
            unknownReasons(
                month({
                    left: null,
                    pay: none,
                    lines: [line({ direction: 'in', actual: sek(0) })],
                }),
            ),
        ).toEqual(['pay']);
    });
});

describe('unknownSpreadReasons', () => {
    it('names a rate that only the spread figure lacks', () => {
        expect(unknownSpreadReasons(month({ spread: null }))).toEqual([
            'spread-rate',
        ]);
        expect(unknownSpreadReasons(month())).toEqual([]);
    });

    it('does not repeat what is said of the first figure', () => {
        expect(
            unknownSpreadReasons(month({ left: null, spread: null })),
        ).toEqual([]);
    });
});

describe('suggestedPriceMonth', () => {
    it('is the next month the payment is due', () => {
        expect(suggestedPriceMonth(payment([['2026-03', 'year']]))).toBe(
            '2027-03',
        );
    });

    it('is the last payment when nothing more is due', () => {
        const ended = payment([['2025-03', 'year']], {
            next_month: null,
            last_month: '2026-10',
            last_payment: '2026-03',
        });

        expect(suggestedPriceMonth(ended)).toBe('2026-03');
    });

    it('is the only month of a payment made once', () => {
        const once = payment([['2026-05', 'once']], { next_month: null });

        expect(suggestedPriceMonth(once)).toBe('2026-05');
    });
});

describe('movesSchedule', () => {
    const yearly = payment([['2026-03', 'year']]);

    it('says nothing for a month the payment is due anyway', () => {
        expect(movesSchedule(yearly, '2027-03')).toBe(false);
        expect(movesSchedule(yearly, '2030-03')).toBe(false);
        expect(movesSchedule(payment([['2026-01', 'month']]), '2027-02')).toBe(
            false,
        );
    });

    it('sees that another month moves the coming payments', () => {
        expect(movesSchedule(yearly, '2027-01')).toBe(true);
        expect(
            movesSchedule(payment([['2026-11', 'quarter']]), '2027-01'),
        ).toBe(true);
        expect(
            movesSchedule(payment([['2026-09', 'half_year']]), '2027-03'),
        ).toBe(false);
    });

    it('goes by the price in force that month', () => {
        const changed = payment([
            ['2026-03', 'year'],
            ['2027-05', 'quarter'],
        ]);

        expect(movesSchedule(changed, '2027-08')).toBe(false);
        expect(movesSchedule(changed, '2028-03')).toBe(true);
        // The month another price starts is replaced, not moved.
        expect(movesSchedule(changed, '2027-05')).toBe(false);
    });

    it('says nothing about a month that is not typed yet or before the payment', () => {
        expect(movesSchedule(yearly, '')).toBe(false);
        expect(movesSchedule(yearly, '2025-01')).toBe(false);
    });
});

describe('priceEffect', () => {
    const yearly = payment([['2026-03', 'year']]);

    it('says that a price made once is the last payment, in a due month or not', () => {
        expect(priceEffect(yearly, '2027-03', 'once')).toBe('last');
        expect(priceEffect(yearly, '2027-05', 'once')).toBe('last');
    });

    it('says when the later payments move', () => {
        expect(priceEffect(yearly, '2027-05', 'year')).toBe('moves');
        expect(priceEffect(yearly, '2027-03', 'year')).toBeNull();
    });

    it('says nothing without a month or before the payment', () => {
        expect(priceEffect(yearly, '', 'once')).toBeNull();
        expect(priceEffect(yearly, '2025-03', 'once')).toBeNull();
    });
});

it('takes a payment for a one-off only when it is made once from the start', () => {
    expect(isOneOff(payment([['2026-05', 'once']]))).toBe(true);
    expect(isOneOff(payment([['2026-05', 'month']]))).toBe(false);
    // One that ends with a payment made once has had others.
    expect(
        isOneOff(
            payment(
                [
                    ['2026-05', 'month'],
                    ['2026-09', 'once'],
                ],
                { interval: 'once' },
            ),
        ),
    ).toBe(false);
});

it('finds the prices that start after the last month', () => {
    const prices: [string, Payment['interval']][] = [
        ['2026-03', 'month'],
        ['2026-11', 'month'],
    ];

    expect(neverUsed(payment(prices))).toEqual([]);
    expect(neverUsed(payment(prices, { last_month: '2026-11' }))).toEqual([]);
    expect(
        neverUsed(payment(prices, { last_month: '2026-10' })).map(
            ({ from }) => from,
        ),
    ).toEqual(['2026-11']);
});

it('names what is not paid every month', () => {
    const lines = [
        line(),
        line({ name: 'Bilförsäkring', interval: 'year' }),
        line({ name: 'Present', interval: 'once' }),
    ];

    expect(inOtherMonths(month({ lines })).map(({ name }) => name)).toEqual([
        'Bilförsäkring',
        'Present',
    ]);
});

it('finds the months beside one, and none past the ends', () => {
    const months = ['2026-12', '2026-11', '2026-10'].map((key) => ({
        month: key,
        status: 'open' as const,
    }));

    expect(monthsBeside(months, '2026-11')).toEqual({
        previous: '2026-10',
        next: '2026-12',
    });
    expect(monthsBeside(months, '2026-12').next).toBeNull();
    expect(monthsBeside(months, '2026-10').previous).toBeNull();
});

it('has a name for every interval', () => {
    const names = (
        ['month', 'quarter', 'half_year', 'year', 'once'] as const
    ).map((interval) => intervalLabel((key) => key, interval));

    expect(new Set(names).size).toBe(5);
});

describe('spendingOf', () => {
    const spent = {
        expenses: sek(405000),
        upcoming: sek(120000),
        on_card: sek(500000),
        moves: sek(-12345),
        moves_out: sek(20000),
        ledger_change: null,
    };

    it('tells what came in through the ledger from what went out', () => {
        expect(spendingOf({ ...month(), ...spent })).toEqual({
            expenses: sek(405000),
            upcoming: sek(120000),
            onCard: sek(500000),
            movesIn: sek(7655),
            movesOut: sek(20000),
            ledger: null,
        });
    });

    it('has nothing of what a reader is not shown', () => {
        expect(Object.values(spendingOf(month()))).toEqual(
            Array.from({ length: 6 }, () => null),
        );
        expect(spendingOf({ ...month(), ledger: sek(-30000) }).ledger).toEqual(
            sek(-30000),
        );
    });
});

describe('householdCanChange', () => {
    it('is so until the household has closed the month', () => {
        const part = month().household;

        expect(householdCanChange(month())).toBe(true);
        expect(
            householdCanChange(month({ household: { ...part, closed: true } })),
        ).toBe(false);
        expect(
            householdCanChange(
                month({
                    household: { ...part, state: 'no_part', amount: null },
                }),
            ),
        ).toBe(false);
    });
});
