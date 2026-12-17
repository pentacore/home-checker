<?php

declare(strict_types=1);

namespace App\Ledger;

use App\Currency\CurrencyConverter;
use App\Currency\RateUnavailable;
use App\Households\Household;
use App\Ledger\Exceptions\InvalidLedgerEntry;
use App\Models\User;
use App\Money\AmountTooLarge;
use App\Money\Currencies;
use App\Money\Money;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Writes ledger entries with their shares, whole or not at all.
 *
 * Everything that can fail or take a while (checking the parties, splitting, fetching the rate) is done before the
 * transaction, so a bad entry or a missing rate writes nothing. Entry and shares are written one model at a time, so
 * every row reaches the audit trail, and in one transaction, so a failing share write leaves no entry behind.
 *
 * Each input is `{kind, occurred_on, description, payer: Party, total_minor, currency, rate?: ?string, split: SplitMode,
 * parts: list<array{party: Party, amount_minor?: int, percent?: string}>}`. A debt or payment names exactly one other
 * party in `parts`, who holds the whole total (`split` is ignored). An expense is divided by `split`, and the payer may
 * hold a share of their own.
 *
 * @phpstan-type EntryInput array{kind: EntryKind, occurred_on: CarbonInterface|string, description: string, payer: Party, total_minor: int, currency: string, rate?: ?string, split: SplitMode, parts: list<array{party: Party, amount_minor?: int, percent?: string}>}
 * @phpstan-type PlannedEntry array{attributes: array<string, mixed>, shares: list<array{party: Party, amount_minor: int, base_amount_minor: int}>}
 */
final readonly class EntryRecorder
{
    public function __construct(
        private ShareSplitter $splitter,
        private CurrencyConverter $converter,
    ) {}

    /**
     * @param  EntryInput  $data
     *
     * @throws InvalidLedgerEntry when the entry is not valid: a party of another household, shares that do not add up, a payment to oneself
     * @throws RateUnavailable when the total is in another currency than the base currency and no rate can be had
     */
    public function record(Household $household, User $by, array $data): LedgerEntry
    {
        $plan = $this->plan($household, $data);

        return DB::transaction(function () use ($household, $by, $plan): LedgerEntry {
            $entry = new LedgerEntry($plan['attributes']);
            $entry->household_id = $household->id;
            $entry->created_by = $by->id;
            $entry->setRelation('household', $household);
            $entry->save();

            $this->writeShares($entry, $plan['shares']);

            return $entry->load('shares');
        });
    }

    /**
     * Replaces everything the entry says, its shares included, in one transaction. The entry keeps its id and its
     * author; the audit trail says who changed it and from what.
     *
     * @param  EntryInput  $data
     *
     * @throws InvalidLedgerEntry as `record`
     * @throws RateUnavailable as `record`
     */
    public function replace(LedgerEntry $entry, User $by, array $data): LedgerEntry
    {
        $household = $entry->household;
        $plan = $this->plan($household, $data);

        return DB::transaction(function () use ($entry, $plan): LedgerEntry {
            $entry->fill($plan['attributes']);
            $entry->save();

            $this->deleteShares($entry);
            $this->writeShares($entry, $plan['shares']);

            return $entry->unsetRelation('shares')->load('shares');
        });
    }

    /**
     * Deletes the entry with its shares, each one audited.
     */
    public function remove(LedgerEntry $entry): void
    {
        DB::transaction(function () use ($entry): void {
            $this->deleteShares($entry);
            $entry->delete();
        });
    }

    /**
     * @param  EntryInput  $data
     * @return PlannedEntry
     */
    private function plan(Household $household, array $data): array
    {
        $totalMinor = $data['total_minor'];
        $currency = $data['currency'];

        throw_if($totalMinor <= 0, InvalidLedgerEntry::totalNotPositive());
        throw_if($totalMinor > LedgerEntry::MAX_MINOR, InvalidLedgerEntry::totalTooLarge($household->base_currency));

        try {
            Currencies::fractionDigits($currency);
        } catch (InvalidArgumentException) {
            throw InvalidLedgerEntry::unknownCurrency($currency);
        }

        $total = Money::of($totalMinor, $currency);
        $payer = $data['payer'];
        $parts = $data['parts'];

        $this->assertBelongToHousehold($household, [$payer, ...array_map(fn (array $part): Party => $part['party'], $parts)]);

        $amounts = $this->amounts($data['kind'], $data['split'], $total, $payer, $parts);
        $occurredOn = CarbonImmutable::parse($data['occurred_on'] instanceof CarbonInterface ? $data['occurred_on']->toDateString() : $data['occurred_on']);
        [$base, $rate, $rateDate, $overridden] = $this->convert($household, $total, $occurredOn, $data['rate'] ?? null);

        // A total that rounds to nothing in the base currency would count in no balance.
        throw_if($base->minor <= 0, InvalidLedgerEntry::totalRoundsToNothing());

        // The base shares come from the base total in proportion to the shares in the entry's currency, so the two
        // sets add up to their totals however awkward the rate.
        $baseShares = $base->allocate(array_map(fn (Money $share): string => (string) $share->minor, array_values($amounts)));
        $shares = [];

        foreach (array_keys($amounts) as $position => $key) {
            $shares[] = [
                'party' => Party::fromKey($key),
                'amount_minor' => $amounts[$key]->minor,
                'base_amount_minor' => $baseShares[$position]->minor,
            ];
        }

        return [
            'attributes' => [
                'kind' => $data['kind'],
                'occurred_on' => $occurredOn,
                'description' => $data['description'],
                'payer_type' => $payer->type,
                'payer_id' => $payer->id,
                'total' => $total,
                'rate' => $rate,
                'rate_date' => $rateDate,
                'rate_overridden' => $overridden,
                'base_total_minor' => $base->minor,
            ],
            'shares' => $shares,
        ];
    }

    /**
     * @param  list<Party>  $parties
     *
     * @throws InvalidLedgerEntry when one of them is not a member or contact of the household
     */
    private function assertBelongToHousehold(Household $household, array $parties): void
    {
        foreach ([PartyType::Member, PartyType::Contact] as $type) {
            $ids = array_values(array_unique(array_map(fn (Party $party): int => $party->id, array_filter($parties, fn (Party $party): bool => $party->type === $type))));

            if ($ids === []) {
                continue;
            }

            $known = match ($type) {
                PartyType::Member => $household->members()->whereIn('id', $ids)->count(),
                PartyType::Contact => $household->contacts()->whereIn('id', $ids)->count(),
            };

            throw_if($known !== count($ids), InvalidLedgerEntry::foreignParty());
        }
    }

    /**
     * What each party holds, in the entry's currency, keyed by `Party::key()`.
     *
     * @param  list<array{party: Party, amount_minor?: int, percent?: string}>  $parts
     * @return array<string, Money>
     */
    private function amounts(EntryKind $kind, SplitMode $mode, Money $total, Party $payer, array $parts): array
    {
        if ($kind !== EntryKind::Expense) {
            throw_unless(count($parts) === 1, InvalidLedgerEntry::needsOneOtherHolder());

            $holder = $parts[0]['party'];

            throw_if($holder->equals($payer), InvalidLedgerEntry::payerOwesThemselves());

            return [$holder->key() => $total];
        }

        $shares = $this->splitter->split($total, $mode, $parts);
        $others = array_filter($shares, fn (Money $share, string $key): bool => $key !== $payer->key() && $share->minor > 0, ARRAY_FILTER_USE_BOTH);

        throw_if($others === [], InvalidLedgerEntry::nobodyElseHoldsAShare());

        return $shares;
    }

    /**
     * The total in the base currency and how it got there: `[base total, rate, rate date, rate typed by hand]`.
     *
     * @return array{0: Money, 1: string|null, 2: CarbonImmutable|null, 3: bool}
     */
    private function convert(Household $household, Money $total, CarbonImmutable $occurredOn, ?string $rate): array
    {
        if ($total->currency === $household->base_currency) {
            throw_if($rate !== null, InvalidLedgerEntry::rateForBaseCurrency());

            return [$total, null, null, false];
        }

        try {
            $conversion = $this->converter->convert($total, $household->base_currency, $occurredOn, $rate);
        } catch (InvalidArgumentException) {
            // Only a rate typed by hand can be malformed: the currencies were checked above.
            throw InvalidLedgerEntry::invalidRate((string) $rate);
        } catch (AmountTooLarge) {
            throw InvalidLedgerEntry::totalTooLarge($household->base_currency);
        }

        throw_if($conversion->converted->minor > LedgerEntry::MAX_MINOR, InvalidLedgerEntry::totalTooLarge($household->base_currency));

        return [$conversion->converted, $conversion->rate, $conversion->rateDate, $conversion->overridden];
    }

    /**
     * @param  list<array{party: Party, amount_minor: int, base_amount_minor: int}>  $shares
     */
    private function writeShares(LedgerEntry $entry, array $shares): void
    {
        foreach ($shares as $share) {
            $entry->shares()->create([
                'party_type' => $share['party']->type,
                'party_id' => $share['party']->id,
                'amount_minor' => $share['amount_minor'],
                'base_amount_minor' => $share['base_amount_minor'],
            ]);
        }
    }

    /**
     * One by one, so each deletion is audited.
     */
    private function deleteShares(LedgerEntry $entry): void
    {
        foreach ($entry->shares()->get() as $share) {
            $share->delete();
        }
    }
}
