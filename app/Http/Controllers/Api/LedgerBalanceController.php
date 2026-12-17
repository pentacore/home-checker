<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\LedgerBalanceResource;
use App\Ledger\Balance;
use App\Ledger\BalanceCalculator;
use App\Ledger\BalanceView;
use App\Ledger\PartyNames;
use Dedoc\Scramble\Attributes\Group;
use Dedoc\Scramble\Attributes\Response as ResponseDoc;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

#[Group('Ledger Balances', 'Who owes whom, netted per pair.')]
final class LedgerBalanceController extends Controller
{
    /**
     * List Ledger Balances
     *
     * Returns what each pair in the caller's household owes after the two directions are netted, the largest first; the token needs the `read` ability. Every row has the `creditor` (who is owed), the `debtor`, the `amount` in the base currency, always above zero, and the number of `entries` behind it. A pair that is settled is not listed, so a settled household gets an empty list. Balances are computed from the entries and never stored. To see the entries behind a balance, list the ledger entries with the `party` and `with` of the pair: their `pair_effect` values add up to the amount.
     */
    #[ResponseDoc(403, 'The token does not have the `read` ability.', type: 'array{message: string}')]
    #[ResponseDoc(404, 'The signed-in person belongs to no household.', type: 'array{message: string}')]
    public function index(Request $request): AnonymousResourceCollection
    {
        $household = $request->user()->householdOrFail();
        $names = PartyNames::for($household);

        return LedgerBalanceResource::collection(
            array_map(fn (Balance $balance): BalanceView => new BalanceView($balance, $names), BalanceCalculator::for($household)->pairs()),
        );
    }
}
