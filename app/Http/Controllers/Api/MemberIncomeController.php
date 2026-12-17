<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Costs\Events\CostRulesChanged;
use App\Households\MemberIncome;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\StoreMemberIncomeRequest;
use App\Http\Resources\MemberIncomeResource;
use App\Models\User;
use App\Money\Money;
use Carbon\CarbonImmutable;
use Dedoc\Scramble\Attributes\Group;
use Dedoc\Scramble\Attributes\PathParameter;
use Dedoc\Scramble\Attributes\Response as ResponseDoc;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;

#[Group('Member Incomes', 'The monthly income of each member over time; it sets how income-share costs are split.')]
final class MemberIncomeController extends Controller
{
    /**
     * List Member Incomes
     *
     * Returns every income version of a member of the caller's household, the one in force from the latest `valid_from` first. Either member may read the other's incomes.
     */
    #[PathParameter('member', "The id of a member of the caller's household.", example: 1)]
    #[ResponseDoc(403, 'The token does not have the `read` ability.', type: 'array{message: string}')]
    #[ResponseDoc(404, "The user is not a member of the caller's household.", type: 'array{message: string}')]
    public function index(User $member): AnonymousResourceCollection
    {
        return MemberIncomeResource::collection(
            $member->incomes()->orderByDesc('valid_from')->orderByDesc('id')->get(),
        );
    }

    /**
     * Add Member Income
     *
     * Adds an income version for a member of the caller's household, in force from `valid_from` on. A change of income is a new version; an existing version is never edited, and a member has one version per `valid_from` date. The open months from its month on are planned again; closed months keep the incomes they closed with. Either member may add an income for the other.
     */
    #[PathParameter('member', "The id of a member of the caller's household.", example: 1)]
    #[ResponseDoc(403, 'The token does not have the `create` ability.', type: 'array{message: string}')]
    #[ResponseDoc(404, "The user is not a member of the caller's household.", type: 'array{message: string}')]
    public function store(StoreMemberIncomeRequest $request, User $member): JsonResponse
    {
        $income = $member->incomes()->create([
            'amount' => Money::of($request->integer('amount_minor'), $request->string('currency')->toString()),
            'valid_from' => $request->string('valid_from')->toString(),
        ]);

        // As for a deletion: the open months from the income's month are planned again. Their split already reads the
        // incomes as they stand; the event keeps every rule change on one path. No lock is held here.
        event(new CostRulesChanged($member->householdOrFail(), CarbonImmutable::parse($income->valid_from)->startOfMonth()));

        return MemberIncomeResource::make($income)->response()->setStatusCode(201);
    }

    /**
     * Delete Member Income
     *
     * Deletes an income version of a member of the caller's household, to correct one entered by mistake (a wrong amount or date). Only an income that starts after the latest stored month of the household can be deleted: a month splits its costs by the incomes in force on its first day, so a stored month keeps the incomes it rests on. The open months are then planned again from the income's month. Either member may delete the other's income; the deletion is in the audit trail.
     */
    #[PathParameter('income', "The id of an income of a member of the caller's household.", example: 1)]
    #[ResponseDoc(403, 'The token does not have the `delete` ability.', type: 'array{message: string}')]
    #[ResponseDoc(404, "The income is not one of a member of the caller's household.", type: 'array{message: string}')]
    #[ResponseDoc(409, 'A stored month rests on the income.', type: 'array{message: string}')]
    public function destroy(MemberIncome $income): JsonResponse|Response
    {
        $household = $income->user->householdOrFail();
        $from = CarbonImmutable::parse($income->valid_from)->startOfMonth();

        if (! $income->deleteIfDeletable()) {
            return response()->json(['message' => __('An income that a stored month rests on cannot be deleted. Only an income that starts after the latest stored month can.')], 409);
        }

        // After the household's lock is released, as for a cost version: the refresh locks the open months itself.
        event(new CostRulesChanged($household, $from));

        return response()->noContent();
    }
}
