<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Households\MemberManager;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\UpdateMemberRequest;
use App\Http\Resources\MemberResource;
use App\Models\User;
use Dedoc\Scramble\Attributes\Group;
use Dedoc\Scramble\Attributes\PathParameter;
use Dedoc\Scramble\Attributes\Response as ResponseDoc;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

#[Group('Members', 'The people with a login in the household. Accounts are managed in the browser; their names and languages can be changed here.')]
final class MemberController extends Controller
{
    /**
     * List Members
     *
     * Returns every member of the caller's household by id, with their role and whether they are active. A deactivated member is listed too: old months, the ledger and the history still name them.
     */
    #[ResponseDoc(403, 'The token does not have the `read` ability.', type: 'array{message: string}')]
    #[ResponseDoc(404, 'The signed-in person belongs to no household.', type: 'array{message: string}')]
    public function index(Request $request): AnonymousResourceCollection
    {
        return MemberResource::collection($request->user()->householdOrFail()->members()->orderBy('id')->get());
    }

    /**
     * Update Member
     *
     * Changes the name or the app language of a member of the caller's household; a field left out stays as it is. The email and the role are refused with a 422: they decide who can sign in and what they see, so they are changed in the browser under Settings > Members, as is adding or deactivating a member.
     */
    #[PathParameter('member', "The id of a member of the caller's household.", example: 1)]
    #[ResponseDoc(403, 'The token does not have the `update` ability.', type: 'array{message: string}')]
    #[ResponseDoc(404, "The user is not a member of the caller's household.", type: 'array{message: string}')]
    #[ResponseDoc(422, 'A field is not valid, or is one that is only changed in the browser.', type: 'array{message: string, errors: array<string, list<string>>}')]
    public function update(UpdateMemberRequest $request, User $member, MemberManager $manager): MemberResource
    {
        return MemberResource::make($manager->changeProfile(
            $request->user(),
            $member,
            $request->has('name') ? $request->string('name')->toString() : null,
            $request->has('locale') ? $request->string('locale')->toString() : null,
        ));
    }
}
