<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Households\ContributionEditor;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\UpdateMemberContributionRequest;
use App\Http\Resources\MemberContributionResource;
use App\Models\User;
use App\Money\Money;
use Carbon\CarbonImmutable;
use Dedoc\Scramble\Attributes\Group;
use Dedoc\Scramble\Attributes\PathParameter;
use Dedoc\Scramble\Attributes\Response as ResponseDoc;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;

#[Group('Member Contributions', 'How each member contributes to the shared costs over time: a share, a fixed amount or nothing.')]
final class MemberContributionController extends Controller
{
    /**
     * List Member Contributions
     *
     * Returns every contribution of a member of the caller's household, the latest `valid_from` first; each is in force until the next one starts. The payer's own contribution is dormant while they pay the bills.
     */
    #[PathParameter('member', "The id of a member of the caller's household.", example: 1)]
    #[ResponseDoc(403, 'The token does not have the `read` ability.', type: 'array{message: string}')]
    #[ResponseDoc(404, "The user is not a member of the caller's household.", type: 'array{message: string}')]
    public function index(User $member): AnonymousResourceCollection
    {
        return MemberContributionResource::collection($member->contributions()->orderByDesc('valid_from')->get());
    }

    /**
     * Save Member Contribution
     *
     * Sets how a member of the caller's household contributes from a month on, `month` being `YYYY-MM`. A contribution that starts in the same month is replaced (200), else one is added (201); a later one still applies from its own month. The month must come after the latest closed month. The open months from then on get the new terms and are planned again; an amount set by hand for the member's transfer stays. A `share` needs an income in force for the member and for the payer: `income_minor` adds the member's in the same go. The payer's own contribution is dormant while they pay the bills.
     */
    #[PathParameter('member', "The id of a member of the caller's household.", example: 1)]
    #[PathParameter('month', 'The first month of the contribution as `YYYY-MM`.', example: '2027-01')]
    #[ResponseDoc(403, 'The token does not have the `update` ability.', type: 'array{message: string}')]
    #[ResponseDoc(404, "The user is not a member of the caller's household, or the month is not a `YYYY-MM`.", type: 'array{message: string}')]
    #[ResponseDoc(409, 'The month is not after the latest closed month, or a transfer it changes, of the member or of someone on a share, is marked as received for an open month.', type: 'array{message: string}')]
    #[ResponseDoc(422, 'A field is missing or does not belong to the kind, the member or the payer has no income in force, or the member is deactivated.', type: 'array{message: string, errors?: array<string, list<string>>}')]
    public function update(UpdateMemberContributionRequest $request, User $member, CarbonImmutable $month, ContributionEditor $editor): JsonResponse
    {
        $currency = $member->householdOrFail()->base_currency;
        $contribution = $editor->set(
            $member,
            $month,
            $request->kind(),
            $request->has('amount_minor') ? Money::of($request->integer('amount_minor'), $currency) : null,
            $request->has('income_minor') ? Money::of($request->integer('income_minor'), $currency) : null,
        );

        return MemberContributionResource::make($contribution)->response()->setStatusCode($contribution->wasRecentlyCreated ? 201 : 200);
    }

    /**
     * Delete Member Contribution
     *
     * Deletes the contribution of a member of the caller's household that starts in a month, `month` being `YYYY-MM`, to correct one entered by mistake. The one before it applies again from that month, and without one the member contributes nothing. The month must come after the latest closed month, and the open months from then on are planned again. To stop a contribution, save `none` from a month instead.
     */
    #[PathParameter('member', "The id of a member of the caller's household.", example: 1)]
    #[PathParameter('month', 'The first month of the contribution as `YYYY-MM`.', example: '2027-01')]
    #[ResponseDoc(403, 'The token does not have the `delete` ability.', type: 'array{message: string}')]
    #[ResponseDoc(404, "The user is not a member of the caller's household, or no contribution of theirs starts in the month.", type: 'array{message: string}')]
    #[ResponseDoc(409, 'The month is not after the latest closed month, or a transfer it changes, of the member or of someone on a share, is marked as received for an open month.', type: 'array{message: string}')]
    #[ResponseDoc(422, 'The contribution before it is a share and the member or the payer has no income in force, or the member is deactivated.', type: 'array{message: string, errors?: array<string, list<string>>}')]
    public function destroy(User $member, CarbonImmutable $month, ContributionEditor $editor): Response
    {
        $editor->remove($member->contributions()->where('valid_from', $month->toDateString())->firstOrFail());

        return response()->noContent();
    }
}
