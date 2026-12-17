<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Households\Household;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\UpdateMortgageRequest;
use App\Http\Resources\MortgageResource;
use App\Mortgage\Mortgage;
use Dedoc\Scramble\Attributes\Group;
use Dedoc\Scramble\Attributes\Response as ResponseDoc;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

#[Group('Mortgage', "The household's mortgage: one per household, made of loan parts that each have a balance, a rate and an amortisation. There is no way to delete it.")]
final class MortgageController extends Controller
{
    /**
     * Show Mortgage
     *
     * Returns the mortgage of the caller's household with its loan parts, each with the term in force this month and its whole term history, and the base currency every amount is in; `{"data": null}` when none has been made yet.
     */
    #[ResponseDoc(403, 'The token does not have the `read` ability.', type: 'array{message: string}')]
    public function show(Request $request): MortgageResource|JsonResponse
    {
        $mortgage = $request->user()->householdOrFail()->mortgage()->first();

        return $mortgage instanceof Mortgage ? MortgageResource::make($mortgage->withPartsAndTerms()) : response()->json(['data' => null]);
    }

    /**
     * Update Mortgage
     *
     * Creates the mortgage of the caller's household, or changes its name, its exemption from the amortisation requirement and its note; a key left out stays as it is. A household has one mortgage, so this is the only way to make it; it answers 201 when it made the mortgage and 200 when it changed it.
     */
    #[ResponseDoc(403, 'The token does not have the `update` ability.', type: 'array{message: string}')]
    public function update(UpdateMortgageRequest $request): JsonResponse
    {
        $household = $request->user()->householdOrFail();
        $attributes = $request->safe()->only(['name', 'exempt_from_requirement', 'note']);

        if (array_key_exists('exempt_from_requirement', $attributes)) {
            $attributes['exempt_from_requirement'] = $request->boolean('exempt_from_requirement');
        }

        // The household is locked so that two first requests make one mortgage, not one and a failure; then the mortgage
        // (`ensureBaseline`), in the one lock order (DECISIONS.md, "Lock order").
        [$mortgage, $created] = DB::transaction(function () use ($household, $attributes): array {
            Household::lockForWrites($household->id);
            $mortgage = $household->mortgage()->first();

            if ($mortgage instanceof Mortgage) {
                $mortgage->ensureBaseline();
                $mortgage->update($attributes);

                return [$mortgage, false];
            }

            return [$household->mortgage()->create($attributes), true];
        });

        return MortgageResource::make($mortgage->withPartsAndTerms())->response()->setStatusCode($created ? 201 : 200);
    }
}
