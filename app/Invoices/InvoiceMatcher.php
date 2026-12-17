<?php

declare(strict_types=1);

namespace App\Invoices;

use App\Costs\CostItem;
use App\Costs\RuleBook;
use App\Households\Household;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/**
 * Suggests which cost item an invoice belongs to. It only suggests: a person decides at confirmation.
 *
 * Suppliers and items are compared by their normalised names (`supplierKey()`), so "Vattenfall Eldistribution AB" and
 * "vattenfall eldistribution" are the same supplier. A supplier a person has confirmed an invoice of before is
 * remembered (`supplier_matches`) and wins; otherwise an item whose name is a whole word or words of the supplier's
 * name, or has the supplier's name as such, is suggested, the most specific (longest) name first.
 */
final readonly class InvoiceMatcher
{
    /** Words that only say what kind of company a supplier is (`publ` is the "(publ)" of a public AB; Oy is Finnish and AS Norwegian or Danish). */
    private const array LEGAL_SUFFIXES = ['ab', 'aktiebolag', 'publ', 'hb', 'kb', 'oy', 'as', 'ltd', 'gmbh'];

    /** Legal forms of more than one word, as they read after accents are folded (`ek för`, an economic association). */
    private const array LEGAL_PHRASES = ['ek for'];

    /** A name or key with fewer letters and digits than this (spaces not counted) says too little to match by: it would be part of nearly every supplier. */
    private const int MIN_NAME_LENGTH = 3;

    /**
     * The supplier's name as it is compared: lower case, accents folded (å, ä and ö become a and o), punctuation and
     * the legal forms (`ab`, `aktiebolag`, `publ`, `hb`, `kb`, `oy`, `as`, `ltd`, `gmbh` and `ek för`) dropped, whitespace collapsed. Empty when nothing is left.
     */
    public static function supplierKey(string $name): string
    {
        $words = preg_split('/[^a-z0-9]+/', Str::lower(Str::ascii($name)), -1, PREG_SPLIT_NO_EMPTY);

        if ($words === false) {
            return '';
        }

        $kept = array_filter($words, fn (string $word): bool => ! in_array($word, self::LEGAL_SUFFIXES, true));
        $key = implode(' ', $kept);

        foreach (self::LEGAL_PHRASES as $phrase) {
            $key = trim((string) preg_replace('/(?<![a-z0-9])'.preg_quote($phrase, '/').'(?![a-z0-9])/', ' ', $key));
        }

        return mb_substr((string) preg_replace('/\s+/', ' ', $key), 0, 255);
    }

    /**
     * The item the invoice most likely belongs to, among those in force in the invoice's month (the current month when
     * the invoice has no date); null when nothing fits.
     */
    public function suggest(Household $household, ExtractedInvoice $invoice): ?CostItem
    {
        $key = self::supplierKey($invoice->supplier ?? '');

        if ($key === '') {
            return null;
        }

        $active = RuleBook::forHousehold($household)->itemsActiveIn($invoice->month() ?? CarbonImmutable::now());

        $rememberedId = (int) SupplierMatch::query()->where('household_id', $household->id)->where('supplier_key', $key)->value('cost_item_id');

        foreach ($active as $item) {
            if ($item->id === $rememberedId) {
                return $item;
            }
        }

        // A supplier key that is too short matches nothing by containment, only by what a person remembered.
        if ($this->significantLength($key) < self::MIN_NAME_LENGTH) {
            return null;
        }

        $best = null;
        $bestLength = 0;

        foreach ($active as $item) {
            $name = self::supplierKey($item->name);

            if ($this->significantLength($name) < self::MIN_NAME_LENGTH || mb_strlen($name) <= $bestLength) {
                continue;
            }

            if (str_contains(' '.$key.' ', ' '.$name.' ') || str_contains(' '.$name.' ', ' '.$key.' ')) {
                $best = $item;
                $bestLength = mb_strlen($name);
            }
        }

        return $best;
    }

    /**
     * How many letters and digits a normalised name has, spaces not counted.
     */
    private function significantLength(string $key): int
    {
        return mb_strlen(str_replace(' ', '', $key));
    }
}
