import { parseMoneyInput } from '@/lib/parseMoneyInput';
import type { EntryKind, PartyType, SplitMode } from '@/typefinder/enums';
import type {
    LedgerEntryResource,
    PartyResource,
} from '@/typefinder/resources';

/** A member or a contact, as the ledger names them. */
export type PartyRef = {
    type: PartyType;
    id: number;
};

/** 100 % in millionths of a percent: the unit percentages are added in, so no float is ever involved. */
export const PERCENT_TOTAL = 100_000_000;

/** `member:3`: a string that names a party and no other, as the API's `party` and `with` filters take it. */
export const partyKey = (party: PartyRef): string =>
    `${party.type}:${party.id}`;

/**
 * The parties an entry of a kind can name, as the API has it: a deactivated
 * member only in a payment, or on an entry that names them already.
 */
export function partiesFor(
    kind: EntryKind,
    parties: PartyResource[],
    entry: Pick<LedgerEntryResource, 'payer' | 'shares'> | null,
): PartyResource[] {
    const named =
        entry === null
            ? []
            : [entry.payer, ...entry.shares.map((share) => share.party)].map(
                  partyKey,
              );

    return parties.filter(
        (party) =>
            kind === 'payment' ||
            party.active ||
            named.includes(partyKey(party)),
    );
}

/** The party a key such as `member:3` names, or null when it is not a type and a positive id. */
export function parsePartyKey(key: string): PartyRef | null {
    const match = /^(member|contact):([1-9]\d{0,17})$/.exec(key);

    if (match === null) {
        return null;
    }

    return { type: match[1] as PartyType, id: Number(match[2]) };
}

/**
 * An amount divided evenly over `count` parties, the remainder going one
 * minor unit at a time to the earlier parties: what the recorder does, so a
 * stored entry can be recognised as an equal split.
 */
export function equalShares(total: number, count: number): number[] {
    if (count < 1) {
        return [];
    }

    const base = Math.floor(total / count);
    const remainder = total - base * count;

    return Array.from(
        { length: count },
        (_unused, index) => base + (index < remainder ? 1 : 0),
    );
}

/**
 * Turns a percentage a person typed ("33,33") into millionths of a percent
 * (33 330 000), or null when it is not a plain percentage of at most six
 * decimals between 0 and 100. Pure string work, like parseMoneyInput.
 */
export function parsePercent(value: string): number | null {
    const compact = value.replace(/[\s  ]/g, '');
    const match = /^(\d{1,3})(?:[.,](\d{1,6}))?$/.exec(compact);

    if (match === null) {
        return null;
    }

    const [, whole = '', fraction = ''] = match;
    const micro = Number(whole + fraction.padEnd(6, '0'));

    return micro <= PERCENT_TOTAL ? micro : null;
}

/** Millionths of a percent as the string the API takes: 33 330 000 is "33.33". */
export function formatPercent(micro: number): string {
    const text = String(micro).padStart(7, '0');
    const whole = text.slice(0, text.length - 6);
    const fraction = text.slice(text.length - 6).replace(/0+$/, '');

    return fraction === '' ? whole : `${whole}.${fraction}`;
}

/** One party's line in the split: ticked in an equal split, or the text typed for an amount or a percentage. */
export type ShareRow = {
    key: string;
    included: boolean;
    text: string;
};

export type ShareCheck = {
    /**
     * `ok`: the shares can be sent. `no_total`: there is no total to add amounts up against. `invalid`: a value
     * cannot be read. `short` and `over`: the shares add up to less or more than the total (or 100 %). `no_other`: no
     * one besides the payer holds anything, which changes no balance.
     */
    status: 'ok' | 'no_total' | 'invalid' | 'short' | 'over' | 'no_other';
    /** What the shares add up to, in minor units (amounts) or millionths of a percent (percentages). */
    placed: number;
    /** What they should add up to. */
    expected: number;
};

/**
 * The live check of an expense's split: whether the shares typed so far can
 * be sent, and if they add up, by how much they miss. It repeats the rules the
 * API applies, so the dialog can say what is wrong before a request is made.
 */
export function checkShares(
    mode: SplitMode,
    totalMinor: number | null,
    currency: string,
    payerKey: string,
    rows: ShareRow[],
): ShareCheck {
    if (mode === 'equal') {
        const others = rows.filter(
            (row) => row.included && row.key !== payerKey,
        );

        return {
            status: others.length > 0 ? 'ok' : 'no_other',
            placed: others.length,
            expected: 1,
        };
    }

    const expected = mode === 'amounts' ? (totalMinor ?? 0) : PERCENT_TOTAL;
    const parse = (text: string): number | null =>
        mode === 'amounts'
            ? parseMoneyInput(text, currency)
            : parsePercent(text);
    const filled = rows.filter((row) => row.text.trim() !== '');
    const values = filled.map((row) => ({
        key: row.key,
        value: parse(row.text),
    }));

    if (values.some((entry) => entry.value === null)) {
        return { status: 'invalid', placed: 0, expected };
    }

    const placed = values.reduce((sum, entry) => sum + (entry.value ?? 0), 0);

    if (mode === 'amounts' && totalMinor === null) {
        return { status: 'no_total', placed, expected };
    }

    if (placed !== expected) {
        return {
            status: placed < expected ? 'short' : 'over',
            placed,
            expected,
        };
    }

    const holdsOther = values.some(
        (entry) => entry.key !== payerKey && (entry.value ?? 0) > 0,
    );

    return { status: holdsOther ? 'ok' : 'no_other', placed, expected };
}

/**
 * The split an entry was probably made with. The API stores the shares, not
 * the mode, so an entry is an equal split when its shares are exactly what an
 * equal split of its total gives (the remainder to the earlier shares), and
 * fixed amounts otherwise.
 */
export function inferSplit(
    totalMinor: number,
    shares: { key: string; minor: number }[],
): 'equal' | 'amounts' {
    const equal = equalShares(totalMinor, shares.length);

    return shares.length > 0 &&
        shares.every((share, index) => share.minor === equal[index])
        ? 'equal'
        : 'amounts';
}

/**
 * The rows in the order an entry's shares were stored, the rest after them in
 * their own order. The API gives the remainder of an equal split to the
 * earlier parts, so an edit that sends the parts in another order could move a
 * minor unit from one person to another.
 */
export function inShareOrder<T extends { key: string }>(
    rows: T[],
    order: string[],
): T[] {
    const rank = (key: string): number => {
        const position = order.indexOf(key);

        return position === -1 ? order.length : position;
    };

    // Array.prototype.sort is stable, so rows of equal rank keep their own order.
    return [...rows].sort((a, b) => rank(a.key) - rank(b.key));
}
