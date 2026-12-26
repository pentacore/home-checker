<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Personal;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Personal\UpdatePersonalShareRequest;
use App\Http\Resources\PersonalShareResource;
use App\Models\User;
use App\Personal\PersonalShares;
use Dedoc\Scramble\Attributes\Group;
use Dedoc\Scramble\Attributes\PathParameter;
use Dedoc\Scramble\Attributes\Response as ResponseDoc;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

#[Group('Personal Shares', "Who in the household may see the caller's own page, and how much of it. Private to the caller.")]
final class ShareController extends Controller
{
    /**
     * List Personal Shares
     *
     * Returns the other active members of the household by id and name, each with how much of the caller's personal page they may see: `none`, `picked` for the payments and debts that have `shared` on, or `all`, and with `includes_expenses` whether that has the caller's expenses, overview and which card paid. Null there means that the caller has not been asked since those came, and that the member sees nothing of them: ask the owner, and do not answer for them. It is private to the token's owner. The token needs the `read` and `personal` abilities.
     */
    #[ResponseDoc(403, 'The token does not have both the `read` and the `personal` ability.', type: 'array{message: string}')]
    #[ResponseDoc(404, 'The signed-in person belongs to no household.', type: 'array{message: string}')]
    public function index(Request $request): AnonymousResourceCollection
    {
        return PersonalShareResource::collection(PersonalShares::levels($request->user()));
    }

    /**
     * Update Personal Share
     *
     * Sets how much of the caller's personal page another active member of the household may see, at once and until it is changed. `none` ends the sharing. `picked` shares the payments that have `shared` on, and the payment of each debt that has, as they are planned. `all` shares the whole page: every month with its history, the pay, the caller's part of the household's costs, every payment, every debt with what is owed, its rates and its forecast, and all comments and notes. With `includes_expenses` it also shares what the caller spends day by day, their overview per category, and which card paid what, also in the shared ledger; a contributor who reads it gets the ledger entries they have no part in as one sum. Ask the owner about that too and send their answer: a new share of the whole page without `includes_expenses` is unanswered, and then the member sees nothing of the expenses until the owner has said yes. To answer only whether the expenses go with a page that is shared already, send `includes_expenses` without `level`: it never starts a sharing, and is refused when the whole page is not shared. The page is private otherwise, so change this only when the owner has asked for it, naming who and how much. The token needs the `update` and `personal` abilities.
     */
    #[PathParameter('member', "The id of another member of the caller's household.", example: 1)]
    #[ResponseDoc(403, 'The token does not have both the `update` and the `personal` ability.', type: 'array{message: string}')]
    #[ResponseDoc(404, "The user is not a member of the caller's household.", type: 'array{message: string}')]
    #[ResponseDoc(422, 'The level is not valid, `includes_expenses` is sent with less than `all` or alone when the whole page is not shared, or the member is deactivated or the caller.', type: 'array{message: string, errors?: array<string, list<string>>}')]
    public function update(UpdatePersonalShareRequest $request, User $member): PersonalShareResource
    {
        $includesExpenses = $request->includesExpenses();
        // An answer alone never sets the level: without one, that would end the sharing.
        $share = $request->isAnswerAlone()
            ? PersonalShares::answer($request->user(), $member, $includesExpenses === true)
            : PersonalShares::set($request->user(), $member, $request->level(), $includesExpenses);

        return PersonalShareResource::make(PersonalShares::toldTheOwner($member, $share));
    }
}
