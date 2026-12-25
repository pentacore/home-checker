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
use Illuminate\Database\Eloquent\ModelNotFoundException;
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
 * parts: list<array{party: Party, amount_minor?: int, percent?: string}>, category_id?: ?int}`. A debt or
 * payment names exactly one other party in `parts`, who holds the whole total (`split` is ignored). An expense is divided
 * by `split`, and the payer may hold a share of their own. A `category_id` left out is none for a new entry, and what a replaced one has already.
 *
 * @phpstan-type EntryInput array{kind: EntryKind, occurred_on: CarbonInterface|string, description: string, payer: Party, total_minor: int, currency: string, rate?: ?string, split: SplitMode, parts: list<array{party: Party, amount_minor?: int, percent?: string}>, category_id?: ?int}
 * @phpstan-type PlannedEntry array{payer: Party, attributes: array<string, mixed>, shares: list<array{party: Party, amount_minor: int, base_amount_minor: int}>}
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
     * @throws InvalidLedgerEntry when the entry is not valid: a party of another household, a deactivated member in anything but a payment, shares that do not add up, a payment to oneself
     * @throws RateUnavailable when the total is in another currency than the base currency and no rate can be had
     */
    public function record(Household $household, User $by, array $data): LedgerEntry
    {
        $plan = $this->plan($household, $data);

        return DB::transaction(function () use ($household, $by, $plan): LedgerEntry {
            Household::lockBeforeMonths($household->id);
            $this->assertStillBelong($household, $plan);
            $this->assertNoneDeactivated($household, $plan);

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
     * @throws InvalidLedgerEntry as `record`, but a deactivated member the entry already names can stay on it
     * @throws RateUnavailable as `record`
     * @throws ModelNotFoundException when the entry has been deleted by now
     */
    public function replace(LedgerEntry $entry, User $by, array $data): LedgerEntry
    {
        $household = $entry->household;
        $plan = $this->plan($household, $data);

        return DB::transaction(function () use ($entry, $household, $plan): LedgerEntry {
            Household::lockBeforeMonths($household->id);
            // The entry as it is now, under the lock: another edit or a delete that got here first has finished.
            $locked = $this->lock($entry);
            $this->assertStillBelong($household, $plan);
            $this->assertNoneDeactivated($household, $plan, $locked);

            $locked->fill($plan['attributes']);
            $locked->save();

            $this->deleteShares($locked);
            $this->writeShares($locked, $plan['shares']);

            return $locked->unsetRelation('shares')->load('shares');
        });
    }

    /**
     * Deletes the entry with its shares, each one audited.
     *
     * @throws ModelNotFoundException when the entry has been deleted by now
     */
    public function remove(LedgerEntry $entry): void
    {
        DB::transaction(function () use ($entry): void {
            $locked = $this->lock($entry);

            $this->deleteShares($locked);
            $locked->delete();
        });
    }

    /**
     * The entry as it is stored now, locked until the transaction ends. A replace that races another replace or a delete
     * of the same entry waits here, so the shares of one never get written between the deleting and the writing of the
     * other (two sets on one entry, or shares for an entry that is gone).
     *
     * @throws ModelNotFoundException when it has been deleted by now
     */
    private function lock(LedgerEntry $entry): LedgerEntry
    {
        return LedgerEntry::query()->whereKey($entry->id)->where('household_id', $entry->household_id)->lockForUpdate()->firstOrFail();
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

        throw_unless(Currencies::exists($currency), InvalidLedgerEntry::unknownCurrency($currency));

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
            'payer' => $payer,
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
                ...(array_key_exists('category_id', $data) ? ['category_id' => $data['category_id']] : []),
            ],
            'shares' => $shares,
        ];
    }

    /**
     * The same check as `assertBelongToHousehold`, again inside the transaction and with the contacts locked against a
     * delete: `plan` checked before a rate was fetched, which can take a while, and a contact deleted meanwhile would be
     * left as the party of an entry. A contact deleted after this point waits for the transaction (the delete first
     * looks for entries that name the contact, and finds this one).
     *
     * @param  PlannedEntry  $plan
     *
     * @throws InvalidLedgerEntry when one of the parties is not a member or contact of the household any more
     */
    private function assertStillBelong(Household $household, array $plan): void
    {
        $this->assertBelongToHousehold($household, [$plan['payer'], ...array_map(fn (array $share): Party => $share['party'], $plan['shares'])], lock: true);
    }

    /**
     * A deactivated member can settle what they owe or are owed, but takes on nothing new. Runs after the household's
     * shared lock is taken, which a deactivation (`MemberManager`) waits for and holds back, so the members are read as
     * they are until the entry is written.
     *
     * @param  PlannedEntry  $plan
     * @param  LedgerEntry|null  $stored  The entry being edited: whoever it names now can stay.
     *
     * @throws InvalidLedgerEntry naming the first deactivated member
     */
    private function assertNoneDeactivated(Household $household, array $plan, ?LedgerEntry $stored = null): void
    {
        if ($plan['attributes']['kind'] === EntryKind::Payment) {
            return;
        }

        $named = [$plan['payer'], ...array_map(fn (array $share): Party => $share['party'], $plan['shares'])];
        $kept = $stored instanceof LedgerEntry ? [$stored->payer(), ...$stored->shares()->get()->map(fn (LedgerShare $share): Party => $share->party())->all()] : [];
        $new = array_filter($named, fn (Party $party): bool => $party->type === PartyType::Member && ! array_any($kept, $party->equals(...)));

        $deactivated = $household->members()->whereNotNull('deactivated_at')->whereIn('id', array_map(fn (Party $party): int => $party->id, $new))->orderBy('id')->first();

        throw_if($deactivated instanceof User, fn (): InvalidLedgerEntry => InvalidLedgerEntry::deactivatedParty((string) $deactivated?->name));
    }

    /**
     * @param  list<Party>  $parties
     * @param  bool  $lock  Hold a shared lock on the contacts until the transaction ends.
     *
     * @throws InvalidLedgerEntry when one of them is not a member or contact of the household
     */
    private function assertBelongToHousehold(Household $household, array $parties, bool $lock = false): void
    {
        foreach ([PartyType::Member, PartyType::Contact] as $type) {
            $ids = array_values(array_unique(array_map(fn (Party $party): int => $party->id, array_filter($parties, fn (Party $party): bool => $party->type === $type))));

            if ($ids === []) {
                continue;
            }

            // A lock cannot go with count(*), so the rows are read.
            $known = match ($type) {
                PartyType::Member => $household->members()->whereIn('id', $ids)->count(),
                PartyType::Contact => $lock
                    ? count($household->contacts()->whereIn('id', $ids)->sharedLock()->pluck('id')->all())
                    : $household->contacts()->whereIn('id', $ids)->count(),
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
