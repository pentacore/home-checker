import { describe, expect, it, vi } from 'vite-plus/test';
import {
    addMonths,
    assumptionErrorKeys,
    assumptionsFromRows,
    bindingState,
    crossingLowers,
    formatMoneyCompact,
    generationsOf,
    hundredths,
    isPercentInRange,
    fingerprint,
    lastOfEachYear,
    postBands,
    postingOrder,
    rowErrorsFrom,
    scenarioColor,
    rowsFromAssumptions,
    trimDecimal,
} from '@/lib/mortgage';
import type { AmortisationRuleResource } from '@/typefinder/resources';

const rule = (
    valid_from: string,
    ltv_over_percent: string,
    required_percent: string,
    id = 0,
    source = 'Law',
): AmortisationRuleResource => ({
    id,
    valid_from,
    ltv_over_percent,
    required_percent,
    source,
});

describe('addMonths', () => {
    it('moves a date by whole months and cuts the day back to a shorter month', () => {
        expect(addMonths('2026-12-17', 6)).toBe('2027-06-17');
        expect(addMonths('2026-08-31', 6)).toBe('2027-02-28');
        expect(addMonths('2027-08-31', 6)).toBe('2028-02-29');
        expect(addMonths('2026-01-31', 1)).toBe('2026-02-28');
        expect(addMonths('2026-03-15', -4)).toBe('2025-11-15');
    });
});

describe('bindingState', () => {
    it('has no state for a rate with no end', () => {
        expect(bindingState(null, '2026-12-17')).toBe('none');
    });

    it('warns within six months, the end day included, and again once it has passed', () => {
        expect(bindingState('2027-06-17', '2026-12-17')).toBe('soon');
        expect(bindingState('2027-06-18', '2026-12-17')).toBe('later');
        expect(bindingState('2026-12-17', '2026-12-17')).toBe('soon');
        expect(bindingState('2026-12-16', '2026-12-17')).toBe('ended');
        expect(bindingState('2031-01-01', '2026-12-17')).toBe('later');
    });
});

describe('hundredths and trimDecimal', () => {
    it('reads a percent as an integer of hundredths, never as a float', () => {
        expect(hundredths('70')).toBe(7000);
        expect(hundredths('70.00')).toBe(7000);
        expect(hundredths('1.5')).toBe(150);
        expect(hundredths('0.05')).toBe(5);
        expect(hundredths('0')).toBe(0);
    });

    it('drops the trailing zeros of a decimal string', () => {
        expect(trimDecimal('1.0700')).toBe('1.07');
        expect(trimDecimal('2.0000')).toBe('2');
        expect(trimDecimal('100')).toBe('100');
        expect(trimDecimal('0.1000')).toBe('0.1');
    });
});

describe('isPercentInRange', () => {
    it('accepts 0 to 100 and nothing above, on the text', () => {
        for (const good of ['0', '2.95', '99.9999', '100', '100.0000', '07']) {
            expect(isPercentInRange(good)).toBe(true);
        }

        for (const bad of ['100.0001', '101', '1000', '-1', '', '1e2']) {
            expect(isPercentInRange(bad)).toBe(false);
        }
    });
});

describe('generationsOf', () => {
    const rules = [
        rule('2016-06-01', '0.00', '0.00', 1, 'FFFS 2016:16'),
        rule('2026-04-01', '70.00', '2.00', 5, 'Lag (2026:226) 7 §'),
        rule('2016-06-01', '70.00', '2.00', 2, 'FFFS 2016:16'),
        rule('2016-06-01', '50.00', '1.00', 3, 'FFFS 2016:16'),
        rule('2026-04-01', '0.00', '0.00', 4, 'Lag (2026:226) 7 §'),
        rule('2026-04-01', '50.00', '1.00', 6, 'Lag (2026:226) 7 §'),
        rule('2028-01-01', '0.00', '0.00', 7, 'Own change'),
    ];

    it('groups the rows by day, the latest day first and the lowest edge first inside it', () => {
        const generations = generationsOf(rules, '2026-12-17');

        expect(generations.map((generation) => generation.validFrom)).toEqual([
            '2028-01-01',
            '2026-04-01',
            '2016-06-01',
        ]);
        expect(
            generations[1]?.bands.map((band) => band.ltv_over_percent),
        ).toEqual(['0.00', '50.00', '70.00']);
        expect(generations[1]?.source).toBe('Lag (2026:226) 7 §');
    });

    it('says which generation is in force today, which is coming and which was replaced', () => {
        expect(
            generationsOf(rules, '2026-12-17').map(
                (generation) => generation.state,
            ),
        ).toEqual(['upcoming', 'in_force', 'replaced']);
        // The day a generation starts is the first day it is in force.
        expect(
            generationsOf(rules, '2026-04-01').map(
                (generation) => generation.state,
            ),
        ).toEqual(['upcoming', 'in_force', 'replaced']);
        expect(
            generationsOf(rules, '2026-03-31').map(
                (generation) => generation.state,
            ),
        ).toEqual(['upcoming', 'upcoming', 'in_force']);
    });

    it('flags a generation with no band from zero as incomplete', () => {
        const partial = [rule('2029-01-01', '70.00', '2.00', 9), ...rules];
        const generations = generationsOf(partial, '2026-12-17');

        expect(generations[0]?.validFrom).toBe('2029-01-01');
        expect(generations[0]?.complete).toBe(false);
        expect(generations[1]?.complete).toBe(true);
    });

    it('is empty for no rules', () => {
        expect(generationsOf([], '2026-12-17')).toEqual([]);
    });
});

describe('postingOrder and postBands', () => {
    const bands = [
        { ltv_over_percent: '0', required_percent: '0' },
        { ltv_over_percent: '70', required_percent: '2' },
        { ltv_over_percent: '50.5', required_percent: '1' },
    ];

    it('posts the highest edge first and the band from zero last', () => {
        expect(
            postingOrder(bands).map((band) => band.ltv_over_percent),
        ).toEqual(['70', '50.5', '0']);
    });

    it('does not change the list it was given', () => {
        postingOrder(bands);

        expect(bands[0]?.ltv_over_percent).toBe('0');
    });

    it('posts every band one after the other and says how many were saved', async () => {
        const order: string[] = [];
        const post = vi.fn(async (band: { ltv_over_percent: string }) => {
            order.push(band.ltv_over_percent);

            return true;
        });

        expect(await postBands(bands, post)).toEqual({
            saved: 3,
            failed: false,
        });
        expect(order).toEqual(['70', '50.5', '0']);
    });

    it('stops at the first band that is refused and leaves the rest unposted', async () => {
        const post = vi.fn(
            async (band: { ltv_over_percent: string }) =>
                band.ltv_over_percent !== '50.5',
        );

        expect(await postBands(bands, post)).toEqual({
            saved: 1,
            failed: true,
        });
        // The band from zero was not posted, so the half-made generation stays flagged as incomplete.
        expect(post).toHaveBeenCalledTimes(2);
    });

    it('waits for each band before it posts the next', async () => {
        let running = 0;
        let most = 0;

        await postBands(bands, async () => {
            running++;
            most = Math.max(most, running);
            await Promise.resolve();
            running--;

            return true;
        });

        expect(most).toBe(1);
    });
});

describe('lastOfEachYear', () => {
    it('keeps the last month of every year', () => {
        const rows = [
            { month: '2026-11', n: 1 },
            { month: '2026-12', n: 2 },
            { month: '2027-01', n: 3 },
            { month: '2027-02', n: 4 },
        ];

        expect(lastOfEachYear(rows).map((row) => row.n)).toEqual([2, 4]);
    });
});

describe('formatMoneyCompact', () => {
    it('writes a short figure in the currency, for an axis', () => {
        const text = formatMoneyCompact(
            { minor: 280000000, currency: 'SEK' },
            'en',
        );

        expect(text).toContain('2.8M');
        expect(text).toContain('SEK');
    });
});

describe('rowsFromAssumptions and assumptionsFromRows', () => {
    const stored = [
        {
            type: 'rate_change',
            part_id: null,
            from_month: '2027-01-01',
            rate: null,
            delta: '1.5000',
        },
        {
            type: 'rate_change',
            part_id: 7,
            from_month: '2027-03-01',
            rate: '2.9500',
            delta: null,
        },
        {
            type: 'amortisation_change',
            part_id: 7,
            from_month: '2027-02-01',
            monthly_amortisation_minor: 500000,
        },
        {
            type: 'lump_sum',
            part_id: 7,
            month: '2028-06-01',
            amount_minor: 10000050,
        },
        {
            type: 'valuation',
            from_month: '2027-01-01',
            amount_minor: 480000000,
            annual_growth_percent: null,
        },
        {
            type: 'valuation',
            from_month: '2028-01-01',
            amount_minor: null,
            annual_growth_percent: '-2.5000',
        },
    ];

    const counter = () => {
        let n = 0;

        return () => ++n;
    };

    it('turns what the API shows into rows of text', () => {
        const rows = rowsFromAssumptions(stored, 'SEK', counter());

        expect(
            rows.map((row) => [
                row.type,
                row.part,
                row.month,
                row.mode,
                row.value,
            ]),
        ).toEqual([
            ['rate_change', 'all', '2027-01', 'delta', '1.5'],
            ['rate_change', '7', '2027-03', 'rate', '2.95'],
            ['amortisation_change', '7', '2027-02', 'amount', '5000.00'],
            ['lump_sum', '7', '2028-06', 'amount', '100000.50'],
            ['valuation', 'all', '2027-01', 'amount', '4800000.00'],
            ['valuation', 'all', '2028-01', 'growth', '-2.5'],
        ]);
    });

    it('turns the rows back into the shapes the API takes, rates as strings and money as minor units', () => {
        const rows = rowsFromAssumptions(stored, 'SEK', counter());
        const result = assumptionsFromRows(rows, 'SEK');

        expect(result).toEqual({
            ok: true,
            assumptions: [
                {
                    type: 'rate_change',
                    part_id: null,
                    from_month: '2027-01-01',
                    rate: null,
                    delta: '1.5',
                },
                {
                    type: 'rate_change',
                    part_id: 7,
                    from_month: '2027-03-01',
                    rate: '2.95',
                    delta: null,
                },
                {
                    type: 'amortisation_change',
                    part_id: 7,
                    from_month: '2027-02-01',
                    monthly_amortisation_minor: 500000,
                },
                {
                    type: 'lump_sum',
                    part_id: 7,
                    month: '2028-06-01',
                    amount_minor: 10000050,
                },
                {
                    type: 'valuation',
                    from_month: '2027-01-01',
                    amount_minor: 480000000,
                },
                {
                    type: 'valuation',
                    from_month: '2028-01-01',
                    annual_growth_percent: '-2.5',
                },
            ],
        });
    });

    it('names the row and field that is wrong, and posts nothing of a list with a wrong row', () => {
        const result = assumptionsFromRows(
            [
                {
                    key: 1,
                    type: 'lump_sum',
                    part: 'all',
                    month: '2027-13',
                    mode: 'amount',
                    value: '0',
                },
                {
                    key: 2,
                    type: 'rate_change',
                    part: 'all',
                    month: '2027-01',
                    mode: 'rate',
                    value: '101',
                },
                {
                    key: 3,
                    type: 'rate_change',
                    part: 'all',
                    month: '2027-01',
                    mode: 'delta',
                    value: '-1,5',
                },
                {
                    key: 4,
                    type: 'amortisation_change',
                    part: '7',
                    month: '2027-01',
                    mode: 'amount',
                    value: '0',
                },
                {
                    key: 5,
                    type: 'valuation',
                    part: 'all',
                    month: '2027-01',
                    mode: 'growth',
                    value: 'abc',
                },
            ],
            'SEK',
        );

        expect(result).toEqual({
            ok: false,
            problems: {
                1: { month: true, part: true, value: true },
                2: { value: true },
                5: { value: true },
            },
        });
    });

    it('accepts an empty list', () => {
        expect(assumptionsFromRows([], 'SEK')).toEqual({
            ok: true,
            assumptions: [],
        });
    });
});

describe('rowErrorsFrom and assumptionErrorKeys', () => {
    const labels = {
        part: 'Loan part',
        month: 'Month',
        value: 'Value',
        other: 'What-if',
    };

    it('puts an error on the row and field it is about, with the field named in words', () => {
        expect(
            rowErrorsFrom(
                {
                    name: 'Name is wrong.',
                    'assumptions.1.rate':
                        'The assumptions.1.rate field must not be greater than 100.',
                    'assumptions.1.from_month':
                        'The assumptions.1.from_month field is required.',
                    'assumptions.0.part_id':
                        'The selected assumptions.0.part_id is invalid.',
                    'assumptions.0.delta': 'Give exactly one of rate, delta.',
                    'assumptions.2.unknown': 'Ignored.',
                },
                labels,
            ),
        ).toEqual({
            0: {
                part: 'The selected loan part is invalid.',
                value: 'Give exactly one of rate, delta.',
            },
            1: {
                value: 'The value field must not be greater than 100.',
                month: 'The month field is required.',
            },
        });
    });

    it('lists every key a row can be refused on, for each row', () => {
        const keys = assumptionErrorKeys(2);

        expect(keys).toContain('assumptions.0.rate');
        expect(keys).toContain('assumptions.1.part_id');
        expect(keys).not.toContain('assumptions.2.rate');
        expect(assumptionErrorKeys(0)).toEqual([]);
    });
});

describe('scenarioColor', () => {
    it('gives each of six compared scenarios a colour of its own, and starts over after them', () => {
        const colors = [0, 1, 2, 3, 4, 5].map(scenarioColor);

        expect(new Set(colors).size).toBe(6);
        expect(colors[5]).toBe('chart-6');
        expect(scenarioColor(6)).toBe('chart-1');
    });
});

describe('fingerprint', () => {
    it('is the same for the same figures and differs when one of them changes', () => {
        const before = {
            parts: [{ id: 1, rate: '2.9500' }],
            years: [{ year: 2026, balance: 100 }],
        };
        const same = JSON.parse(JSON.stringify(before));
        const changed = { ...before, years: [{ year: 2026, balance: 101 }] };

        expect(fingerprint(same)).toBe(fingerprint(before));
        expect(fingerprint(changed)).not.toBe(fingerprint(before));
        expect(fingerprint(undefined)).toBe(fingerprint(undefined));
    });
});

describe('crossingLowers', () => {
    it('is true only when the band entered requires less than the band before it', () => {
        expect(crossingLowers('2.00', '1.00')).toBe(true);
        expect(crossingLowers('1.00', '0.00')).toBe(true);
        expect(crossingLowers('1.00', '2.00')).toBe(false);
        expect(crossingLowers('1.00', '1.00')).toBe(false);
        expect(crossingLowers('1.5', '1.50')).toBe(false);
    });
});
