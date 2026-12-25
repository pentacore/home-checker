/**
 * The number of minor-unit digits of a currency (2 for SEK, 0 for JPY, 3 for
 * KWD), from Intl. Null for a code Intl does not know.
 */
function fractionDigits(currency: string): number | null {
    try {
        return (
            new Intl.NumberFormat('en', {
                style: 'currency',
                currency,
            }).resolvedOptions().maximumFractionDigits ?? 2
        );
    } catch {
        return null;
    }
}

/**
 * Turns an amount a person typed in major units ("12 500", "12500,50") into
 * integer minor units (1250000, 1250050), or null when it is not a plain
 * amount.
 *
 * - Spaces, non-breaking spaces and narrow no-break spaces are thousands
 *   separators and are dropped.
 * - A comma or a dot is the decimal mark. A value with both ("1,234.50") is
 *   rejected: either could be the decimal mark, so no reading is safe.
 * - More decimals than the currency has ("0,005" kr) is rejected, never rounded.
 * - No sign, no exponent, no currency symbol; the amount is not negative.
 * - An amount too large to hold exactly as an integer is rejected.
 *
 * Pure string work: the digits are joined as text and read once, so there is
 * no `parseFloat` and no multiplication that could drift (19.99 * 100).
 */
export function parseMoneyInput(
    value: string,
    currency: string,
): number | null {
    const digits = fractionDigits(currency);

    if (digits === null) {
        return null;
    }

    const compact = value.replace(/[\s  ]/g, '');
    const match = /^(\d+)(?:[.,](\d+))?$/.exec(compact);

    if (match === null) {
        return null;
    }

    const [, whole = '', fraction = ''] = match;

    if (fraction.length > digits) {
        return null;
    }

    const minor = Number(whole + fraction.padEnd(digits, '0'));

    return Number.isSafeInteger(minor) ? minor : null;
}

/**
 * Integer minor units as the text a money input holds: 1250050 SEK is
 * "12500.50". The dot is read back by parseMoneyInput whatever the language.
 * Pure string work, like parseMoneyInput.
 */
export function moneyInputValue(minor: number, currency: string): string {
    const digits = fractionDigits(currency) ?? 2;
    const text = String(Math.trunc(Math.abs(minor))).padStart(digits + 1, '0');
    const whole = text.slice(0, text.length - digits);
    const fraction = text.slice(text.length - digits);
    const sign = minor < 0 ? '-' : '';

    return digits === 0 ? `${sign}${whole}` : `${sign}${whole}.${fraction}`;
}
