import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import {
    direction,
    formatMonthShort,
    formatSignedMoney,
    groupSeries,
    monthName,
    overriddenTransfers,
    rangeIsOrdered,
    signedPercent,
    statisticsQuery,
    utilityMonths,
    visitStatistics,
} from '@/lib/statistics';

const { cancelAll, get } = vi.hoisted(() => ({
    cancelAll: vi.fn(),
    get: vi.fn(),
}));

vi.mock('@inertiajs/vue3', () => ({
    router: { cancelAll, get },
    usePage: () => ({ props: { locale: 'en' } }),
}));

describe('utilityMonths', () => {
    it('has a row for each month something was used, read or paid in', () => {
        expect(
            utilityMonths({
                months: ['2026-01', '2026-02'],
                readings: [
                    { used_month: '2025-12' },
                    { used_month: '2026-01' },
                ],
            }),
        ).toEqual(['2025-12', '2026-01', '2026-02']);
        expect(
            utilityMonths({
                months: ['2026-01', '2026-02'],
                readings: [{ used_month: '2026-01' }],
            }),
        ).toEqual(['2026-01', '2026-02']);
    });
});

describe('statisticsQuery', () => {
    it('keeps what is set and leaves the default tab and the empty values out', () => {
        expect(
            statisticsQuery({
                tab: 'overview',
                from: '2026-01',
                to: '',
                since: null,
                year: undefined,
                group: null,
            }),
        ).toEqual({ from: '2026-01' });
        expect(statisticsQuery({ tab: 'year-over-year', year: 2025 })).toEqual({
            tab: 'year-over-year',
            year: 2025,
        });
    });
});

/** Intl puts a no-break space between a code and the number. */
const plain = (text: string): string => text.replaceAll('\u00a0', ' ');

describe('formatSignedMoney', () => {
    it('writes the sign of every amount but zero', () => {
        expect(
            plain(formatSignedMoney({ minor: 120000, currency: 'SEK' }, 'en')),
        ).toBe('+SEK 1,200.00');
        expect(
            plain(formatSignedMoney({ minor: -30000, currency: 'SEK' }, 'en')),
        ).toBe('-SEK 300.00');
        expect(
            plain(formatSignedMoney({ minor: 0, currency: 'SEK' }, 'en')),
        ).toBe('SEK 0.00');
    });

    it('takes the fraction digits from the currency', () => {
        expect(formatSignedMoney({ minor: 5000, currency: 'JPY' }, 'en')).toBe(
            '+¥5,000',
        );
    });
});

describe('signedPercent', () => {
    it('writes the string as it is with its sign, and a dash for none', () => {
        expect(signedPercent('12.50', 'en')).toBe('+12.5 %');
        expect(signedPercent('-3.00', 'en')).toBe('−3 %');
        expect(signedPercent('0.00', 'en')).toBe('0 %');
        expect(signedPercent(null, 'en')).toBe('–');
        expect(signedPercent('12.50', 'sv')).toBe('+12,5 %');
    });

    it('never rounds through a float', () => {
        expect(signedPercent('33.33', 'en')).toBe('+33.33 %');
        expect(signedPercent('0.01', 'en')).toBe('+0.01 %');
    });
});

describe('direction', () => {
    it('says which way an amount moved', () => {
        expect([direction(5), direction(-5), direction(0)]).toEqual([
            'up',
            'down',
            'flat',
        ]);
    });
});

describe('months', () => {
    it('writes a month for an axis and by its number', () => {
        expect(formatMonthShort('2026-12', 'en')).toBe('Dec 26');
        expect(monthName('03', 'en')).toBe('Mar');
        expect(rangeIsOrdered('2026-01', '2026-01')).toBe(true);
        expect(rangeIsOrdered('2026-02', '2026-01')).toBe(false);
        expect(rangeIsOrdered('', '2026-01')).toBe(true);
    });
});

describe('groupSeries', () => {
    it('makes a series of each group with a point for the months it has', () => {
        const months = [
            {
                month: '2026-10',
                groups: [
                    { name: 'Boende', total: { minor: 100 } },
                    { name: 'Mat', total: { minor: 50 } },
                ],
            },
            {
                month: '2026-11',
                groups: [{ name: 'Boende', total: { minor: 110 } }],
            },
        ];

        expect(
            groupSeries(months, [{ name: 'Boende' }, { name: 'Mat' }]),
        ).toEqual([
            {
                name: 'Boende',
                points: [
                    { x: '2026-10', y: 100 },
                    { x: '2026-11', y: 110 },
                ],
            },
            { name: 'Mat', points: [{ x: '2026-10', y: 50 }] },
        ]);
    });
});

describe('visitStatistics', () => {
    beforeEach(() => {
        cancelAll.mockClear();
        get.mockClear();
    });

    it('cancels what is in flight, but not the prefetches, before every visit', () => {
        visitStatistics({ tab: 'items' });
        visitStatistics({ from: '2026-01', to: '2026-02' });

        const cancels = cancelAll.mock;
        const visits = get.mock;

        expect(cancels.calls).toEqual([
            [{ prefetch: false }],
            [{ prefetch: false }],
        ]);
        expect(visits.calls).toHaveLength(2);
        // Each cancel happens before the visit it belongs to, and the second visit's cancel is after the first visit.
        expect(cancels.invocationCallOrder[0]).toBeLessThan(
            visits.invocationCallOrder[0],
        );
        expect(cancels.invocationCallOrder[1]).toBeGreaterThan(
            visits.invocationCallOrder[0],
        );
        expect(cancels.invocationCallOrder[1]).toBeLessThan(
            visits.invocationCallOrder[1],
        );
    });
});

describe('overriddenTransfers', () => {
    it('lists each transfer set by hand with its month, by month and person', () => {
        const member = (member_id: number, overridden: boolean) => ({
            member_id,
            overridden,
        });

        expect(
            overriddenTransfers([
                {
                    month: '2026-09',
                    members: [member(1, false), member(2, true)],
                },
                { month: '2026-10', members: [member(2, false)] },
                {
                    month: '2026-11',
                    members: [member(2, true), member(3, true)],
                },
            ]),
        ).toEqual([
            { month: '2026-09', member: member(2, true) },
            { month: '2026-11', member: member(2, true) },
            { month: '2026-11', member: member(3, true) },
        ]);
    });
});
