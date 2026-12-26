import { computed, ref } from 'vue';
import type { ComputedRef, Ref } from 'vue';
import { formatMoneyLoose } from '@/composables/useFormat';
import { useTranslate } from '@/composables/useTranslate';
import {
    checkShares,
    equalShares,
    formatPercent,
    inShareOrder,
    parsePartyKey,
    parsePercent,
    partyKey,
} from '@/lib/ledger';
import type { PartyRef, ShareCheck, ShareRow } from '@/lib/ledger';
import { parseMoneyInput } from '@/lib/parseMoneyInput';
import type { SplitMode } from '@/typefinder/enums';
import type { PartyResource } from '@/typefinder/resources';

/** A share as the API takes it. */
export type SharePart = {
    party: PartyRef;
    amount_minor?: number;
    percent?: string;
};

export type ShareSplit = {
    mode: Ref<SplitMode>;
    /** By party key: who is ticked in an equal split. */
    included: Ref<Record<string, boolean>>;
    /** By party key: the amount or the percentage as it is typed. */
    texts: Ref<Record<string, string>>;
    /** The keys of an edited entry's shares in their stored order; empty for a new entry. */
    order: Ref<string[]>;
    choices: ComputedRef<PartyResource[]>;
    check: ComputedRef<ShareCheck>;
    /** The live line under the shares: what is missing, or that they add up. */
    checkText: ComputedRef<string>;
    /** In an equal split, by party key: what each ticked person holds, as it is written. */
    equalTexts: ComputedRef<Record<string, string>>;
    /** The keys of those who hold something as it is now. */
    holders: ComputedRef<string[]>;
    /** All active members share it equally: the start of a new entry. */
    startEqual: (parties: PartyResource[]) => void;
    /** The shares to send, or null when they cannot be sent. */
    parts: () => SharePart[] | null;
};

/**
 * How an expense of the ledger is split between those who can be chosen: equally, by amount or by percentage, with a live
 * check that the shares add up. For every form that writes one; `ShareFields` draws it.
 */
export function useShareSplit(options: {
    choices: ComputedRef<PartyResource[]>;
    payerKey: Ref<string>;
    totalMinor: ComputedRef<number | null>;
    /** The currency code, perhaps half typed. */
    code: ComputedRef<string>;
}): ShareSplit {
    const { choices, payerKey, totalMinor, code } = options;
    const { t } = useTranslate();

    const mode = ref<SplitMode>('equal');
    const order = ref<string[]>([]);
    const included = ref<Record<string, boolean>>({});
    const texts = ref<Record<string, string>>({});

    const rows = computed<ShareRow[]>(() =>
        choices.value.map((party) => ({
            key: partyKey(party),
            included: included.value[partyKey(party)] === true,
            text: texts.value[partyKey(party)] ?? '',
        })),
    );

    const check = computed(() =>
        checkShares(
            mode.value,
            totalMinor.value !== null && totalMinor.value > 0
                ? totalMinor.value
                : null,
            code.value,
            payerKey.value,
            rows.value,
        ),
    );

    const money = (minor: number): string =>
        formatMoneyLoose({ minor, currency: code.value });

    /** In the order the API will allocate the remainder. */
    const equalTexts = computed<Record<string, string>>(() => {
        const ticked = inShareOrder(rows.value, order.value).filter(
            (row) => row.included,
        );

        if (totalMinor.value === null || totalMinor.value <= 0) {
            return {};
        }

        const amounts = equalShares(totalMinor.value, ticked.length);

        return Object.fromEntries(
            ticked.map((row, index) => [row.key, money(amounts[index] ?? 0)]),
        );
    });

    const holders = computed(() =>
        rows.value
            .filter((row) =>
                mode.value === 'equal' ? row.included : /[1-9]/.test(row.text),
            )
            .map(({ key }) => key),
    );

    const checkText = computed(() => {
        const result = check.value;

        if (mode.value === 'equal') {
            return result.status === 'ok'
                ? t('Shared equally by :count', {
                      count: rows.value.filter((row) => row.included).length,
                  })
                : t('Tick at least one person besides the payer.');
        }

        const amount = (value: number): string =>
            mode.value === 'amounts'
                ? money(value)
                : `${formatPercent(value).replace('.', ',')} %`;
        const difference = Math.abs(result.expected - result.placed);

        // Only the message of the status that holds is built.
        switch (result.status) {
            case 'ok':
                return mode.value === 'amounts'
                    ? t('The shares add up to the total.')
                    : t('The shares add up to 100 %.');
            case 'no_total':
                return t('Enter the total first.');
            case 'invalid':
                return mode.value === 'amounts'
                    ? t(
                          'Enter amounts like 12 500 or 12500,50, with at most the decimals the currency has.',
                      )
                    : t(
                          'Enter percentages like 33,33, with at most six decimals.',
                      );
            case 'short':
                return t(':amount left to place', {
                    amount: amount(difference),
                });
            case 'over':
                return t(':amount too much', { amount: amount(difference) });
            default:
                return t('Someone besides the payer must hold a share.');
        }
    });

    function startEqual(parties: PartyResource[]): void {
        mode.value = 'equal';
        order.value = [];
        texts.value = {};
        included.value = Object.fromEntries(
            parties
                .filter((party) => party.type === 'member' && party.active)
                .map((party) => [partyKey(party), true]),
        );
    }

    function parts(): SharePart[] | null {
        if (check.value.status !== 'ok') {
            return null;
        }

        const found: SharePart[] = [];

        for (const row of inShareOrder(rows.value, order.value)) {
            const party = parsePartyKey(row.key);

            if (party === null) {
                continue;
            }

            if (mode.value === 'equal') {
                if (row.included) {
                    found.push({ party });
                }
            } else if (row.text.trim() !== '') {
                const amount = parseMoneyInput(row.text, code.value);
                const percent = parsePercent(row.text);

                if (mode.value === 'amounts' && amount !== null) {
                    found.push({ party, amount_minor: amount });
                } else if (mode.value === 'percentages' && percent) {
                    found.push({ party, percent: formatPercent(percent) });
                }
            }
        }

        return found;
    }

    return {
        mode,
        included,
        texts,
        order,
        choices,
        check,
        checkText,
        equalTexts,
        holders,
        startEqual,
        parts,
    };
}
