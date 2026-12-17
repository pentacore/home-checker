import { describe, expect, it } from 'vite-plus/test';
import { parseDecimalInput, parseSignedDecimalInput } from '@/lib/decimalInput';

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

describe('parseSignedDecimalInput', () => {
    const percent = { whole: 3, decimals: 4 };

    it('reads a minus, a plus and no sign, keeping the digits as typed', () => {
        expect(parseSignedDecimalInput('-1,5', percent)).toBe('-1.5');
        expect(parseSignedDecimalInput('+0,25', percent)).toBe('0.25');
        expect(parseSignedDecimalInput('2.0500', percent)).toBe('2.0500');
        expect(parseSignedDecimalInput('- 1 0', percent)).toBe('-10');
    });

    it('gives a zero no sign', () => {
        expect(parseSignedDecimalInput('-0', percent)).toBe('0');
        expect(parseSignedDecimalInput('-0,00', percent)).toBe('0.00');
    });

    it('rejects what is not a plain decimal within the limits', () => {
        for (const bad of [
            '',
            '-',
            '--1',
            '1-',
            '1e2',
            '-.5',
            '1,23456',
            '1234',
        ]) {
            expect(parseSignedDecimalInput(bad, percent)).toBeNull();
        }
    });
});
