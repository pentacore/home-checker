import { describe, expect, it } from 'vite-plus/test';
import { parseDecimalInput } from '@/lib/decimalInput';

const kwh = { whole: 9, decimals: 3 };

describe('parseDecimalInput', () => {
    it('reads a dot or a comma as the decimal mark', () => {
        expect(parseDecimalInput('192.404', kwh)).toBe('192.404');
        expect(parseDecimalInput('192,404', kwh)).toBe('192.404');
        expect(parseDecimalInput('66', kwh)).toBe('66');
    });

    it('drops the spaces of a thousands group', () => {
        expect(parseDecimalInput('1 234,5', kwh)).toBe('1234.5');
        expect(parseDecimalInput('1 234', kwh)).toBe('1234');
    });

    it('keeps the digits as typed, never as a float', () => {
        expect(parseDecimalInput('0.10', kwh)).toBe('0.10');
        expect(parseDecimalInput('007', kwh)).toBe('007');
    });

    it('rejects what is not a plain non-negative decimal', () => {
        for (const bad of [
            '',
            ' ',
            '-1',
            '1e3',
            '.5',
            '5.',
            '1,234.5',
            'abc',
        ]) {
            expect(parseDecimalInput(bad, kwh)).toBeNull();
        }
    });

    it('rejects more digits than the limits allow', () => {
        expect(parseDecimalInput('1.2345', kwh)).toBeNull();
        expect(parseDecimalInput('1234567890', kwh)).toBeNull();
        expect(parseDecimalInput('123456789.123', kwh)).toBe('123456789.123');
    });
});
