<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\MemberContributionResource;
use Dedoc\Scramble\Attributes\Group;
use Dedoc\Scramble\Attributes\Response as ResponseDoc;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

#[Group('Me', 'The signed-in person and their own settings.')]
final class MyContributionController extends Controller
{
    /**
     * List My Contributions
     *
     * Returns how the caller contributes to the shared costs, the latest `valid_from` first; each contribution is in force until the next one starts. It is dormant while the caller pays the bills. Contributors can use it too. The token needs the `read` ability.
     */
    #[ResponseDoc(403, 'The token does not have the `read` ability.', type: 'array{message: string}')]
    #[ResponseDoc(404, 'The signed-in person belongs to no household.', type: 'array{message: string}')]
    public function index(Request $request): AnonymousResourceCollection
    {
        $user = $request->user();
        $user->householdOrFail();

        return MemberContributionResource::collection($user->contributions()->orderByDesc('valid_from')->get());
    }
}
