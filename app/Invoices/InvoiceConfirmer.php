<?php

declare(strict_types=1);

namespace App\Invoices;

use App\Audit\Audit;
use App\Costs\CostGroup;
use App\Costs\CostItem;
use App\Costs\CostMonth;
use App\Costs\CostMonthLine;
use App\Costs\Exceptions\MonthAlreadyExists;
use App\Costs\LineConverter;
use App\Costs\LineEditor;
use App\Costs\LineSource;
use App\Costs\MonthCloser;
use App\Costs\MonthLock;
use App\Costs\MonthOpener;
use App\Costs\MonthStatus;
use App\Costs\RuleBook;
use App\Costs\StoredMonthView;
use App\Currency\CurrencyConverter;
use App\Households\Household;
use App\Invoices\Exceptions\CannotConfirm;
use App\Models\User;
use App\Money\AmountTooLarge;
use App\Money\Currencies;
use App\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * The only code that turns an invoice into household data, and only on a person's decision. It puts the amount the
 * person confirmed on one line of one month, attaches the invoice to that line, remembers which cost the supplier's
 * invoices go to, and marks the import `confirmed`: all in one transaction, so a refusal anywhere leaves every table
 * as it was.
 *
 * The import row is locked first, so two confirmations of it (a double click, a retry) end with one winner and a 409; the
 * household row is locked too, so two imports of the same invoice cannot both pass the duplicate check; the month is
 * locked by the same code every other change to it goes through. A planned month is opened for the invoice. A closed
 * month is refused unless the person allows reopening it; it is then reopened (audited as such, with the import as the
 * reason) and closed again only when the person asks. The only things written are the target line (or the new cost and
 * line), the supplier match, the month's status when it is reopened or closed again, and the import.
 */
final readonly class InvoiceConfirmer
{
    public function __construct(
        private MonthOpener $opener,
        private MonthCloser $closer,
        private LineEditor $lines,
        private CurrencyConverter $converter,
    ) {}

    /**
     * @throws CannotConfirm when the import is not waiting for review, repeats a confirmed invoice, the month is closed and may not be reopened, the line already has an invoice, or the decision names something that is not so (a 422 with errors)
     * @throws AmountTooLarge when the amount, converted, is more than a line can count
     */
    public function confirm(InvoiceImport $import, ConfirmDecision $decision, User $by): Confirmation
    {
        return DB::transaction(function () use ($import, $decision, $by): Confirmation {
            // The import as it is now, locked: a request that loaded it earlier may be a second click on the same button.
            $locked = InvoiceImport::query()->where('household_id', $import->household_id)->lockForUpdate()->findOrFail($import->id);
            $invoice = $locked->extractedInvoice();

            if ($locked->status !== InvoiceImportStatus::Extracted || ! $invoice instanceof ExtractedInvoice) {
                throw CannotConfirm::notWaiting($locked->status);
            }

            // From the import as it is now, not from the one the request found: it may have been read in between.
            $amount = $this->amountOf($decision, $invoice);

            // `no key update` keeps this from blocking the inserts that only reference the household.
            $household = Household::query()->lock('for no key update')->findOrFail($locked->household_id);

            if (! $decision->allowDuplicate) {
                $duplicate = InvoiceReview::duplicateOf($locked, $invoice);

                if ($duplicate instanceof InvoiceImport) {
                    throw CannotConfirm::duplicate($duplicate->id);
                }
            }

            $month = $this->monthFor($household, $decision);
            $reopened = $month->status === MonthStatus::Closed;

            if ($reopened) {
                throw_unless($decision->reopen, CannotConfirm::monthClosed($month->month));

                $month = $this->closer->reopen($month);
                Audit::record($month, 'reopened_for_invoice', [], ['invoice_import_id' => $locked->id]);
            }

            $line = match ($decision->target) {
                'line', 'item' => $this->putOnExistingLine($month, $household, $decision, $amount, $invoice, $locked),
                'new_item' => $this->putOnNewItem($month, $household, $decision, $amount, $invoice, $locked),
                default => $this->addOneOffLine($month, $household, $decision, $amount, $invoice, $locked),
            };

            $this->rememberSupplier($household, $decision, $invoice, $line);

            $locked->update([
                'status' => InvoiceImportStatus::Confirmed,
                'confirmed_by' => $by->id,
                'confirmed_at' => now(),
                'cost_month_line_id' => $line->id,
            ]);

            if ($reopened && $decision->closeAgain) {
                $this->closer->close($month, $by);
            }

            $stored = CostMonth::query()->with(['household', 'payer', 'partner', 'lines.item'])->findOrFail($month->id);

            return new Confirmation($locked, $month->month, StoredMonthView::lineOf($stored, $line));
        });
    }

    /**
     * The amount to book: what the person typed, completed from what the AI read on the locked import. A person who
     * typed no amount accepts the total, in its currency; one who typed an amount without a currency means the
     * invoice's. Nothing is invented: with no total read (or a credit note's, which is a magnitude and would raise the
     * cost it credits) the person must give the amount, and with no currency read, the currency.
     *
     * @throws CannotConfirm 422 when the amount or the currency is missing and was not read
     */
    private function amountOf(ConfirmDecision $decision, ExtractedInvoice $invoice): Money
    {
        $total = $invoice->total;

        if ($decision->amountMinor === null) {
            if ($invoice->documentType === 'credit_note') {
                throw CannotConfirm::invalid('amount_minor', __('A credit note has no amount to put on a line. Enter the amount the line should count.'));
            }

            if (! $total instanceof Money) {
                throw CannotConfirm::invalid('amount_minor', __('The AI read no total from this invoice. Enter the amount.'));
            }

            if ($decision->currency !== null && $decision->currency !== $total->currency) {
                throw CannotConfirm::invalid('currency', __('The total the AI read is in :currency. To use another currency, enter the amount too.', ['currency' => $total->currency]));
            }

            return $total;
        }

        $currency = $decision->currency ?? $total?->currency;

        if ($currency === null) {
            throw CannotConfirm::invalid('currency', __('The AI read no currency from this invoice. Enter the currency.'));
        }

        return Money::of($decision->amountMinor, $currency);
    }

    /**
     * The household's stored month, locked; a month that is only planned is opened first.
     */
    private function monthFor(Household $household, ConfirmDecision $decision): CostMonth
    {
        $stored = $household->costMonths()->where('month', $decision->month->toDateString())->first();

        if (! $stored instanceof CostMonth) {
            try {
                $stored = $this->opener->open($household, $decision->month);
            } catch (MonthAlreadyExists) {
                // Opened by someone else in the meantime: that month is the one.
                $stored = $household->costMonths()->where('month', $decision->month->toDateString())->firstOrFail();
            }
        }

        return MonthLock::acquire($stored);
    }

    /**
     * The invoice's amount as the actual of a line the person named, directly (`line`) or through its cost (`item`).
     */
    private function putOnExistingLine(CostMonth $month, Household $household, ConfirmDecision $decision, Money $amount, ExtractedInvoice $invoice, InvoiceImport $import): CostMonthLine
    {
        $line = $decision->target === 'line' ? $this->lineByIdInMonth($month, $decision) : $this->lineOfItem($month, $household, $decision);

        if ($line->invoice_import_id !== null) {
            throw CannotConfirm::lineHasInvoice($line->invoice_import_id);
        }

        return $this->putAmountOnLine($line, $decision, $amount, $invoice, $import);
    }

    private function lineByIdInMonth(CostMonth $month, ConfirmDecision $decision): CostMonthLine
    {
        // The same answer for a line of another month and one of another household: nothing says which exists.
        $line = $month->lines()->whereKey((int) $decision->lineId)->lockForUpdate()->first();

        return $line instanceof CostMonthLine ? $line : throw CannotConfirm::invalid('target.line_id', __('The line is not a line of that month.'));
    }

    private function lineOfItem(CostMonth $month, Household $household, ConfirmDecision $decision): CostMonthLine
    {
        $itemId = (int) $decision->itemId;

        if (! $household->costItems()->whereKey($itemId)->exists()) {
            throw CannotConfirm::invalid('target.item_id', __('The cost does not exist.'));
        }

        $inForce = array_filter(RuleBook::forHousehold($household)->itemsActiveIn($month->month), fn (CostItem $item): bool => $item->id === $itemId);

        if ($inForce === []) {
            throw CannotConfirm::invalid('target.item_id', __('The cost is not in force in that month.'));
        }

        $line = $month->lines()->where('cost_item_id', $itemId)->lockForUpdate()->first();

        return $line instanceof CostMonthLine ? $line : throw CannotConfirm::invalid('target.item_id', __('The cost has no line in that month.'));
    }

    /**
     * Makes the cost the invoice is the first of, valid from the month with the invoice's amount, and puts the amount on
     * its line, which the new cost makes in the open month.
     */
    private function putOnNewItem(CostMonth $month, Household $household, ConfirmDecision $decision, Money $amount, ExtractedInvoice $invoice, InvoiceImport $import): CostMonthLine
    {
        $name = (string) $decision->name;
        $group = $household->costGroups()->whereKey((int) $decision->costGroupId)->first();

        if (! $group instanceof CostGroup) {
            throw CannotConfirm::invalid('target.cost_group_id', __('The group does not exist.'));
        }

        if ($household->costItems()->where('name', $name)->exists()) {
            throw CannotConfirm::invalid('target.name', __('A cost with this name already exists.'));
        }

        $item = $household->costItems()->create(['cost_group_id' => $group->id, 'name' => $name, 'currency' => $amount->currency]);
        $item->versions()->create([
            'amount_minor' => $amount->minor,
            'currency' => $amount->currency,
            'split_rule' => $decision->splitRule ?? $group->default_split_rule,
            'valid_from' => $month->month,
        ]);

        // The new version has reached the open month through the rule listener: the line is there.
        $line = $month->lines()->where('cost_item_id', $item->id)->lockForUpdate()->firstOrFail();

        return $this->putAmountOnLine($line, $decision, $amount, $invoice, $import);
    }

    private function addOneOffLine(CostMonth $month, Household $household, ConfirmDecision $decision, Money $amount, ExtractedInvoice $invoice, InvoiceImport $import): CostMonthLine
    {
        if ($decision->costGroupId !== null && ! $household->costGroups()->whereKey($decision->costGroupId)->exists()) {
            throw CannotConfirm::invalid('target.cost_group_id', __('The group does not exist.'));
        }

        return $this->lines->add($month, [
            'name' => (string) $decision->name,
            'cost_group_id' => $decision->costGroupId,
            'currency' => $amount->currency,
            'amount_minor' => $amount->minor,
            'split_rule' => $decision->splitRule ?? throw CannotConfirm::invalid('target.split_rule', __('The split rule is required.')),
            'occurred_on' => $decision->occurredOn?->toDateString(),
            'note' => $this->note(null, $invoice, $import, null),
            'source' => LineSource::Import,
            'invoice_import_id' => $import->id,
        ]);
    }

    /**
     * Sets the line's actual to the invoice's amount (converted into the line's own currency at the line's day when the
     * invoice is in another), links the invoice and adds it to the note. Nothing else on the line changes.
     */
    private function putAmountOnLine(CostMonthLine $line, ConfirmDecision $decision, Money $amount, ExtractedInvoice $invoice, InvoiceImport $import): CostMonthLine
    {
        $converted = null;

        if ($amount->currency !== $line->currency) {
            $converted = $this->converter->convert($amount, $line->currency, $decision->occurredOn ?? $line->occurred_on)->converted;

            throw_if($converted->minor > LineConverter::MAX_BASE_MINOR, AmountTooLarge::inCurrency($line->currency));
        }

        $changes = [
            'actual_minor' => ($converted ?? $amount)->minor,
            'note' => $this->note($line->note, $invoice, $import, $converted instanceof Money ? $amount : null),
            'invoice_import_id' => $import->id,
        ];

        if ($decision->occurredOn instanceof CarbonImmutable) {
            $changes['occurred_on'] = $decision->occurredOn->toDateString();
        }

        return $this->lines->update($line, $changes);
    }

    /**
     * Remembers the cost the supplier's invoices go to, when the target has one and the person did not say no.
     */
    private function rememberSupplier(Household $household, ConfirmDecision $decision, ExtractedInvoice $invoice, CostMonthLine $line): void
    {
        $key = InvoiceMatcher::supplierKey($invoice->supplier ?? '');

        if (! $decision->rememberSupplier || $key === '' || $line->cost_item_id === null) {
            return;
        }

        $household->supplierMatches()->updateOrCreate(['supplier_key' => $key], ['cost_item_id' => $line->cost_item_id]);
    }

    /**
     * The line's note with `Invoice <number>` after what was already there; the original amount follows in brackets when
     * it was converted, so the line can be explained. The whole note stays within the limit the line API puts on a note
     * (`CostMonthLine::NOTE_MAX_LENGTH`), or the next edit of the line would be refused: the invoice number is
     * cut with an ellipsis, and when not even that fits the note is left as it was (the line's `invoice` still says which
     * invoice is behind it). The word `Invoice` is stored data, not a translation.
     */
    private function note(?string $existing, ExtractedInvoice $invoice, InvoiceImport $import, ?Money $original): string
    {
        $label = 'Invoice ';
        $number = $invoice->invoiceNumber ?? '(import '.$import->id.')';
        $converted = '';

        if ($original instanceof Money) {
            $digits = Currencies::fractionDigits($original->currency);
            $converted = ' ('.$original->currency.' '.bcdiv((string) $original->minor, bcpow('10', (string) $digits), $digits).')';
        }

        $prefix = $existing === null || $existing === '' ? '' : $existing."\n";
        $room = CostMonthLine::NOTE_MAX_LENGTH - mb_strlen($prefix) - mb_strlen($label) - mb_strlen($converted);

        if ($room < mb_strlen($number)) {
            // At least one character of the number and the ellipsis, or nothing is added.
            if ($room < 2) {
                return $existing ?? '';
            }

            $number = mb_substr($number, 0, $room - 1).'…';
        }

        return $prefix.$label.$number.$converted;
    }
}
