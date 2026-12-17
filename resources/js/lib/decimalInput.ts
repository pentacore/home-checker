/**
 * What a decimal text field may hold: at most `whole` digits before the mark
 * and `decimals` after it, as the API's rules for a reading say.
 */
export type DecimalLimits = {
    whole: number;
    decimals: number;
};

/**
 * Turns a decimal a person typed ("66,79", "1 234.5") into the string the API
 * takes ("66.79", "1234.5"), or null when it is not a plain non-negative
 * decimal within the limits.
 *
 * - Spaces, non-breaking spaces and narrow no-break spaces are dropped.
 * - A comma or a dot is the decimal mark; a value with both is rejected, as
 *   in parseMoneyInput, because either could be the mark.
 * - No sign, no exponent, no digit missing around the mark (".5", "5.").
 *
 * Pure string work: a decimal is never a float, so 0.1 + 0.2 never drifts.
 */
export function parseDecimalInput(
    value: string,
    limits: DecimalLimits,
): string | null {
    const compact = value.replace(/[\s  ]/g, '');
    const match = /^(\d+)(?:[.,](\d+))?$/.exec(compact);

    if (match === null) {
        return null;
    }

    const [, whole = '', fraction = ''] = match;

    if (whole.length > limits.whole || fraction.length > limits.decimals) {
        return null;
    }

    return fraction === '' ? whole : `${whole}.${fraction}`;
}
