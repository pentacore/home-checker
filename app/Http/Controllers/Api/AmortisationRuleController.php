<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Households\Household;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\StoreAmortisationRuleRequest;
use App\Http\Resources\AmortisationRuleResource;
use App\Mortgage\AmortisationRule;
use Dedoc\Scramble\Attributes\Group;
use Dedoc\Scramble\Attributes\PathParameter;
use Dedoc\Scramble\Attributes\Response as ResponseDoc;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

#[Group('Amortisation Rules', "The amortisation requirement as the household's own data: bands of loan to value, each from a day on. A rule is never edited: a change is a new generation from a later day, a mistaken row is deleted.")]
final class AmortisationRuleController extends Controller
{
    /**
     * List Amortisation Rules
     *
     * Returns every rule row of the caller's household, the latest day first and within a day the lowest edge first. A generation is the rows of the latest day on or before a date; every household starts with the law of 2016-06-01 and of 2026-04-01 (above 70 % loan to value 2 %, above 50 % 1 %, otherwise nothing).
     */
    #[ResponseDoc(403, 'The token does not have the `read` ability.', type: 'array{message: string}')]
    public function index(Request $request): AnonymousResourceCollection
    {
        return AmortisationRuleResource::collection($request->user()->householdOrFail()->amortisationRules()->get());
    }

    /**
     * Add Amortisation Rule
     *
     * Adds one band to the caller's rules: from `valid_from` on, a loan to value above `ltv_over_percent` requires `required_percent` of the highest credit a year. A rule is never edited, and a rule applies only from its day: to change the requirement from a later day (a change of the law, say), add every band of the new generation on that day, since the generation in force on a date is all rows of the latest day on or before it, and an incomplete generation leaves the bands it lacks uncovered (nothing is required there). A band with an edge of `0` covers what no higher edge does. A day has one row per edge, and a household holds at most 200 rows. The change is kept in the audit trail.
     */
    #[ResponseDoc(403, 'The token does not have the `create` ability.', type: 'array{message: string}')]
    #[ResponseDoc(409, 'A row for this day and edge was made at the same moment.', type: 'array{message: string}')]
    #[ResponseDoc(422, 'The body is not valid, a row for this day and edge exists, or the household already has 200 rows.', type: 'array{message: string, errors?: array<string, list<string>>}')]
    public function store(StoreAmortisationRuleRequest $request): JsonResponse
    {
        $household = $request->user()->householdOrFail();

        $rule = DB::transaction(function () use ($household, $request): ?AmortisationRule {
            // The household is locked so that the count cannot be passed by two requests at once.
            Household::lockForWrites($household->id);

            if ($household->amortisationRules()->count() >= AmortisationRule::MAX_PER_HOUSEHOLD) {
                return null;
            }

            return $household->amortisationRules()->create($request->attributesForRule());
        });

        if (! $rule instanceof AmortisationRule) {
            return response()->json(['message' => __('A household has at most :max amortisation rules.', ['max' => AmortisationRule::MAX_PER_HOUSEHOLD])], 422);
        }

        return AmortisationRuleResource::make($rule)->response()->setStatusCode(201);
    }

    /**
     * Delete Amortisation Rule
     *
     * Deletes one band of the caller's rules, for example one entered by mistake. The generation in force is worked out from the rows that are left: deleting the only row of the latest day makes the day before apply again, and with no row left nothing is required (the status then says `no_rule`). Deleting one band of a generation leaves it incomplete: the status then says `no_band` when no band is left that covers the loan to value (the band from 0 is gone, or the loan to value falls in a gap between two bands), and nothing is required where a band is missing. The deletion is kept in the audit trail.
     */
    #[PathParameter('rule', "The id of a rule of the caller's household.", example: 1)]
    #[ResponseDoc(403, 'The token does not have the `delete` ability.', type: 'array{message: string}')]
    #[ResponseDoc(404, "The rule does not exist in the caller's household.", type: 'array{message: string}')]
    public function destroy(AmortisationRule $rule): Response
    {
        DB::transaction(function () use ($rule): void {
            // Locked and looked at again, so that two deletes at once write one audit row and the second finds nothing.
            $locked = AmortisationRule::query()->whereKey($rule->id)->lockForUpdate()->first();

            abort_unless($locked instanceof AmortisationRule, 404);

            $locked->delete();
        });

        return response()->noContent();
    }
}
