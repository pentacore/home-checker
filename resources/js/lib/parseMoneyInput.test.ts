import { describe, expect, it } from 'vite-plus/test';
import { moneyInputValue, parseMoneyInput } from '@/lib/parseMoneyInput';

describe('parseMoneyInput', () => {
    it('reads whole major units as minor units', () => {
        expect(parseMoneyInput('38000', 'SEK')).toBe(3800000);
        expect(parseMoneyInput('0', 'SEK')).toBe(0);
    });

    it('reads a comma or a dot as the decimal mark', () => {
        expect(parseMoneyInput('38000,50', 'SEK')).toBe(3800050);
        expect(parseMoneyInput('38000.5', 'SEK')).toBe(3800050);
        expect(parseMoneyInput('0,05', 'SEK')).toBe(5);
    });

    it('ignores spaces and non-breaking spaces between thousands', () => {
        expect(parseMoneyInput('38 000,50', 'SEK')).toBe(3800050);
        expect(parseMoneyInput('38 000', 'SEK')).toBe(3800000);
        expect(parseMoneyInput('1 234 567 ,5', 'SEK')).toBe(123456750);
        expect(parseMoneyInput(' 38000 ', 'SEK')).toBe(3800000);
    });

    it('rejects a value with both a comma and a dot, since either could be the decimal mark', () => {
        expect(parseMoneyInput('1,234.50', 'SEK')).toBeNull();
        expect(parseMoneyInput('1.234,50', 'SEK')).toBeNull();
    });

    it('rejects more decimals than the currency has', () => {
        expect(parseMoneyInput('0,005', 'SEK')).toBeNull();
        expect(parseMoneyInput('1,234', 'SEK')).toBeNull();
        expect(parseMoneyInput('1000,5', 'JPY')).toBeNull();
        expect(parseMoneyInput('1000.0', 'JPY')).toBeNull();
    });

    it('takes the number of decimals from the currency', () => {
        expect(parseMoneyInput('1000', 'JPY')).toBe(1000);
        expect(parseMoneyInput('1,234', 'KWD')).toBe(1234);
        expect(parseMoneyInput('12,5', 'EUR')).toBe(1250);
    });

    it('rejects empty input and input that is not a plain amount', () => {
        for (const value of [
            '',
            '   ',
            ',',
            ',5',
            '5,',
            '-5',
            '+5',
            '1,2,3',
            '1.2.3',
            'abc',
            '12 kr',
            '1e3',
            '0x10',
        ]) {
            expect(parseMoneyInput(value, 'SEK'), value).toBeNull();
        }
    });

    it('rejects an amount too large to hold exactly and an unknown currency', () => {
        expect(parseMoneyInput('90071992547409,92', 'SEK')).toBeNull();
        expect(parseMoneyInput('100', 'XX')).toBeNull();
        expect(parseMoneyInput('100', '')).toBeNull();
    });
});

describe('moneyInputValue', () => {
    it('writes minor units as the major-unit text an input holds', () => {
        expect(moneyInputValue(3800000, 'SEK')).toBe('38000.00');
        expect(moneyInputValue(3800050, 'SEK')).toBe('38000.50');
        expect(moneyInputValue(5, 'SEK')).toBe('0.05');
        expect(moneyInputValue(0, 'SEK')).toBe('0.00');
        expect(moneyInputValue(1000, 'JPY')).toBe('1000');
        expect(moneyInputValue(1234, 'KWD')).toBe('1.234');
    });

    it('is read back unchanged by parseMoneyInput', () => {
        for (const minor of [0, 1, 99, 100, 10000, 3800050, 123456789]) {
            expect(parseMoneyInput(moneyInputValue(minor, 'SEK'), 'SEK')).toBe(
                minor,
            );
        }
    });
});
