import { afterEach, describe, expect, it, vi } from 'vite-plus/test';
import {
    formatDate,
    formatDateMinute,
    formatDateTime,
    formatDayShort,
    formatMonth,
    formatList,
    formatMonthShort,
    formatMoney,
    formatMoneyLoose,
    formatRate,
} from '@/composables/useFormat';

const plainSpaces = (value: string): string => value.replace(/[  ]/g, ' ');

describe('formatMoney', () => {
    it('formats Swedish kronor the Swedish way', () => {
        expect(
            plainSpaces(formatMoney({ minor: 123450, currency: 'SEK' }, 'sv')),
        ).toBe('1 234,50 kr');
    });

    it('formats Swedish kronor the English way', () => {
        expect(formatMoney({ minor: 123450, currency: 'SEK' }, 'en')).toContain(
            '1,234.50',
        );
    });

    it('shows no decimals for a currency without minor units', () => {
        const formatted = plainSpaces(
            formatMoney({ minor: 1234, currency: 'JPY' }, 'en'),
        );

        expect(formatted).toContain('1,234');
        expect(formatted).not.toContain('.');
    });

    it('formats a negative amount', () => {
        expect(formatMoney({ minor: -50, currency: 'SEK' }, 'en')).toContain(
            '0.50',
        );
    });
});

describe('formatDayShort', () => {
    it('leaves the year out, in the way of each language', () => {
        expect(formatDayShort('2026-12-05', 'sv')).toBe('5 dec.');
        expect(formatDayShort('2026-12-05', 'en')).toBe('Dec 5');
        expect(formatDayShort('later', 'en')).toBe('later');
    });
});

describe('formatDate', () => {
    it('formats a date in Swedish', () => {
        expect(formatDate('2026-12-16', 'sv')).toBe('16 december 2026');
    });

    it('formats a date in English', () => {
        expect(formatDate('2026-12-16', 'en')).toBe('December 16, 2026');
    });

    afterEach(() => {
        vi.unstubAllEnvs();
    });

    it('does not shift a date-only string by the timezone', () => {
        // UTC+14 and UTC-11: the local calendar day differs from UTC's here.
        for (const zone of ['Pacific/Kiritimati', 'Pacific/Pago_Pago']) {
            vi.stubEnv('TZ', zone);

            expect(formatDate('2026-01-01', 'en')).toBe('January 1, 2026');
            expect(formatDate('2026-12-31', 'en')).toBe('December 31, 2026');
        }
    });
});

describe('formatDateTime', () => {
    afterEach(() => {
        vi.unstubAllEnvs();
    });

    it('shows the moment in Stockholm time, winter and summer', () => {
        expect(formatDateTime('2026-12-17T09:04:05+00:00', 'sv')).toContain(
            '10:04:05',
        );
        expect(formatDateTime('2026-07-01T10:00:00+00:00', 'sv')).toContain(
            '12:00:00',
        );
    });

    it('does not move with the timezone of the viewer', () => {
        vi.stubEnv('TZ', 'Pacific/Pago_Pago');

        expect(formatDateTime('2026-12-17T23:30:00+01:00', 'en')).toContain(
            '11:30:00',
        );
    });

    it('gives back text that is no moment', () => {
        expect(formatDateTime('never', 'en')).toBe('never');
    });
});

describe('formatDateMinute', () => {
    it('gives the time in Stockholm without seconds', () => {
        expect(formatDateMinute('2026-12-17T10:04:05Z', 'sv')).toBe(
            '17 dec. 2026 11:04',
        );
        expect(formatDateMinute('never', 'en')).toBe('never');
    });
});

describe('formatMonth', () => {
    it('formats a month in Swedish', () => {
        expect(formatMonth('2026-08', 'sv')).toBe('augusti 2026');
    });

    it('formats a month in English', () => {
        expect(formatMonth('2026-08', 'en')).toBe('August 2026');
    });

    it('does not shift a month by the timezone', () => {
        vi.stubEnv('TZ', 'Pacific/Pago_Pago');

        expect(formatMonth('2027-01', 'en')).toBe('January 2027');

        vi.unstubAllEnvs();
    });
});

describe('formatRate', () => {
    it('drops trailing zeros and uses the decimal mark of the language', () => {
        expect(formatRate('11.4825000000', 'sv')).toBe('11,4825');
        expect(formatRate('11.4825000000', 'en')).toBe('11.4825');
        expect(formatRate('2.0000000000', 'en')).toBe('2');
    });
});

describe('formatMoneyLoose', () => {
    it('formats a complete currency code like formatMoney', () => {
        expect(formatMoneyLoose({ minor: 123450, currency: 'SEK' }, 'en')).toBe(
            formatMoney({ minor: 123450, currency: 'SEK' }, 'en'),
        );
    });

    it('never throws for an empty or half-typed currency code', () => {
        for (const currency of ['', 'E', 'EU', 'eur', '12', 'EURO']) {
            expect(() =>
                formatMoneyLoose({ minor: 1250, currency }, 'en'),
            ).not.toThrow();
        }

        expect(formatMoneyLoose({ minor: 1250, currency: 'EU' }, 'en')).toBe(
            '12.50 EU',
        );
        expect(formatMoneyLoose({ minor: 5, currency: '' }, 'en')).toBe('0.05');
        expect(formatMoneyLoose({ minor: -250, currency: 'E' }, 'en')).toBe(
            '-2.50 E',
        );
    });
});

describe('formatMonthShort', () => {
    it('shortens the month and keeps the year', () => {
        expect(formatMonthShort('2027-01', 'sv')).toBe('jan. 2027');
        expect(formatMonthShort('2027-01', 'en')).toBe('Jan 2027');
    });
});

describe('formatList', () => {
    it('joins names as the language does', () => {
        expect(formatList(['A'], 'sv')).toBe('A');
        expect(formatList(['A', 'B', 'C'], 'sv')).toBe('A, B och C');
        expect(formatList(['A', 'B'], 'en')).toBe('A and B');
    });
});
