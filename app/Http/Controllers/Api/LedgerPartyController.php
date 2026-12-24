<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\PartyResource;
use Dedoc\Scramble\Attributes\Group;
use Dedoc\Scramble\Attributes\Response as ResponseDoc;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

#[Group('Ledger Parties', 'The people a ledger entry can name: the household members and the contacts.')]
final class LedgerPartyController extends Controller
{
    /**
     * List Ledger Parties
     *
     * Returns every household member and every contact of the caller's household as `{type, id, name, active}`, members first, each group sorted by name. A ledger entry names its payer and its shares by `type` and `id`. A deactivated member (`active` false) can be named in a payment, but not in a new expense or debt.
     */
    #[ResponseDoc(403, 'The token does not have the `read` ability.', type: 'array{message: string}')]
    public function index(Request $request): AnonymousResourceCollection
    {
        $household = $request->user()->householdOrFail();

        return PartyResource::collection(
            $household->members()->orderBy('name')->orderBy('id')->get()
                ->concat($household->contacts()->orderBy('name')->orderBy('id')->get()),
        );
    }
}
