<?php

declare(strict_types=1);

namespace App\Ledger;

use App\Households\Household;
use App\Money\Money;
use Illuminate\Support\Facades\DB;

/**
 * Who owes whom, always computed from the shares and never stored, so a changed or deleted entry changes the balance.
 *
 * Every share is what its holder owes the payer of the entry, in the base currency. A share held by the payer is the
 * payer's own part and nobody's debt. The two directions between a pair are netted: what A owes B minus what B owes A.
 */
final readonly class BalanceCalculator
{
    private function __construct(private Household $household) {}

    public static function for(Household $household): self
    {
        return new self($household);
    }

    /**
     * Every pair whose net is not zero, the largest first.
     *
     * @return list<Balance>
     */
    public function pairs(): array
    {
        $nets = [];

        foreach ($this->owed() as $row) {
            $creditor = Party::of(PartyType::from($row->payer_type), (int) $row->payer_id);
            $debtor = Party::of(PartyType::from($row->party_type), (int) $row->party_id);

            // One slot per pair whichever way round it is read: from the side of the party with the smaller key.
            [$first, $second] = strcmp($creditor->key(), $debtor->key()) < 0 ? [$creditor, $debtor] : [$debtor, $creditor];
            $slot = $first->key().'|'.$second->key();
            $sign = $creditor->equals($first) ? 1 : -1;

            $nets[$slot] ??= ['first' => $first, 'second' => $second, 'net' => 0, 'entries' => 0];
            $nets[$slot]['net'] += $sign * (int) $row->owed;
            $nets[$slot]['entries'] += (int) $row->entries;
        }

        $currency = $this->household->base_currency;
        $balances = [];

        foreach ($nets as $net) {
            if ($net['net'] === 0) {
                continue;
            }

            $firstIsOwed = $net['net'] > 0;
            $balances[] = new Balance(
                $firstIsOwed ? $net['first'] : $net['second'],
                $firstIsOwed ? $net['second'] : $net['first'],
                Money::of(abs($net['net']), $currency),
                $net['entries'],
            );
        }

        usort($balances, fn (Balance $a, Balance $b): int => [$b->amount->minor, $a->creditor->key(), $a->debtor->key()] <=> [$a->amount->minor, $b->creditor->key(), $b->debtor->key()]);

        return $balances;
    }

    /**
     * What `$b` owes `$a` in the base currency: above zero when `$b` owes `$a`, below zero when `$a` owes `$b`.
     */
    public function between(Party $a, Party $b): Money
    {
        $net = 0;

        foreach ($this->owed() as $row) {
            $payer = Party::of(PartyType::from($row->payer_type), (int) $row->payer_id);
            $holder = Party::of(PartyType::from($row->party_type), (int) $row->party_id);

            if ($payer->equals($a) && $holder->equals($b)) {
                $net += (int) $row->owed;
            } elseif ($payer->equals($b) && $holder->equals($a)) {
                $net -= (int) $row->owed;
            }
        }

        return Money::of($net, $this->household->base_currency);
    }

    /**
     * What each party owes each payer, summed over their entries, in one grouped query.
     *
     * @return list<object{payer_type: string, payer_id: int|string, party_type: string, party_id: int|string, owed: int|string, entries: int|string}>
     */
    private function owed(): array
    {
        /** @var list<object{payer_type: string, payer_id: int|string, party_type: string, party_id: int|string, owed: int|string, entries: int|string}> */
        return DB::table('ledger_shares')
            ->join('ledger_entries', 'ledger_entries.id', '=', 'ledger_shares.ledger_entry_id')
            ->where('ledger_entries.household_id', $this->household->id)
            ->where('ledger_shares.amount_minor', '>', 0)
            ->whereRaw('NOT (ledger_shares.party_type = ledger_entries.payer_type AND ledger_shares.party_id = ledger_entries.payer_id)')
            ->groupBy('ledger_entries.payer_type', 'ledger_entries.payer_id', 'ledger_shares.party_type', 'ledger_shares.party_id')
            ->selectRaw('ledger_entries.payer_type, ledger_entries.payer_id, ledger_shares.party_type, ledger_shares.party_id, SUM(ledger_shares.base_amount_minor) AS owed, COUNT(*) AS entries')
            ->get()
            ->all();
    }
}
