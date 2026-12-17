<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\StorePropertyValuationRequest;
use App\Http\Resources\PropertyValuationResource;
use App\Mortgage\Property;
use App\Mortgage\PropertyValuation;
use Dedoc\Scramble\Attributes\Group;
use Dedoc\Scramble\Attributes\PathParameter;
use Dedoc\Scramble\Attributes\Response as ResponseDoc;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

#[Group('Property Valuations', 'What the home was worth on a day: the price paid, a revaluation or an estimate. Only a purchase and a revaluation count for the amortisation requirement.')]
final class PropertyValuationController extends Controller
{
    /**
     * List Property Valuations
     *
     * Returns the valuations of the caller's property, the latest day first; an empty list when the household has no property yet.
     */
    #[ResponseDoc(403, 'The token does not have the `read` ability.', type: 'array{message: string}')]
    public function index(Request $request): AnonymousResourceCollection
    {
        $property = $request->user()->householdOrFail()->property()->first();

        return PropertyValuationResource::collection(
            $property instanceof Property ? $property->valuations()->latest('valued_on')->orderByDesc('id')->get() : [],
        );
    }

    /**
     * Add Property Valuation
     *
     * Adds a valuation to the caller's property: its day, its value in minor units and its kind (`purchase`, `revaluation` or `estimate`). The currency is always the household's base currency. The property has one valuation of each kind per day, and at most 100 valuations.
     */
    #[ResponseDoc(403, 'The token does not have the `create` ability.', type: 'array{message: string}')]
    #[ResponseDoc(422, 'The body is not valid, or the property already has 100 valuations.', type: 'array{message: string, errors?: array<string, list<string>>}')]
    #[ResponseDoc(409, 'The household has no property yet, or a valuation of this kind and day was made at the same moment.', type: 'array{message: string}')]
    public function store(StorePropertyValuationRequest $request): JsonResponse
    {
        $household = $request->user()->householdOrFail();
        $property = $household->property()->first();

        if (! $property instanceof Property) {
            return response()->json(['message' => __('Create the property first.')], 409);
        }

        $valuation = DB::transaction(function () use ($property, $household, $request): ?PropertyValuation {
            // The property is locked so that two valuations made at once cannot pass the cap.
            Property::query()->whereKey($property->id)->lockForUpdate()->firstOrFail();

            if ($property->valuations()->count() >= PropertyValuation::MAX_PER_PROPERTY) {
                return null;
            }

            return $property->valuations()->create([
                'valued_on' => $request->validated('valued_on'),
                'amount_minor' => $request->integer('amount_minor'),
                'currency' => $household->base_currency,
                'kind' => $request->validated('kind'),
                'note' => $request->validated('note'),
            ]);
        });

        if (! $valuation instanceof PropertyValuation) {
            return response()->json(['message' => __('A property has at most :max valuations.', ['max' => PropertyValuation::MAX_PER_PROPERTY])], 422);
        }

        return PropertyValuationResource::make($valuation)->response()->setStatusCode(201);
    }

    /**
     * Delete Property Valuation
     *
     * Deletes a valuation of the caller's property, for example one entered by mistake. The deletion is kept in the audit trail.
     */
    #[PathParameter('valuation', "The id of a valuation of the caller's property.", example: 1)]
    #[ResponseDoc(403, 'The token does not have the `delete` ability.', type: 'array{message: string}')]
    #[ResponseDoc(404, "The valuation does not exist in the caller's property.", type: 'array{message: string}')]
    public function destroy(PropertyValuation $valuation): Response
    {
        $valuation->delete();

        return response()->noContent();
    }
}
