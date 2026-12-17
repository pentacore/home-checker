<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Households\Household;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\UpdatePropertyRequest;
use App\Http\Resources\PropertyResource;
use App\Mortgage\Property;
use Dedoc\Scramble\Attributes\Group;
use Dedoc\Scramble\Attributes\Response as ResponseDoc;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

#[Group('Property', "The home the household's mortgage is on: one per household, with its valuations. There is no way to delete it.")]
final class PropertyController extends Controller
{
    /**
     * Show Property
     *
     * Returns the property of the caller's household, or `{"data": null}` when none has been made yet.
     */
    #[ResponseDoc(403, 'The token does not have the `read` ability.', type: 'array{message: string}')]
    public function show(Request $request): PropertyResource|JsonResponse
    {
        $property = $request->user()->householdOrFail()->property()->first();

        return $property instanceof Property ? PropertyResource::make($property) : response()->json(['data' => null]);
    }

    /**
     * Update Property
     *
     * Creates the property of the caller's household, or replaces its name. A household has one property, so this is the only way to make it; it answers 201 when it made the property and 200 when it replaced the name.
     */
    #[ResponseDoc(403, 'The token does not have the `update` ability.', type: 'array{message: string}')]
    public function update(UpdatePropertyRequest $request): JsonResponse
    {
        $household = $request->user()->householdOrFail();

        // The household is locked so that two first requests make one property, not one and a failure.
        [$property, $created] = DB::transaction(function () use ($household, $request): array {
            Household::query()->whereKey($household->id)->lockForUpdate()->firstOrFail();
            $property = $household->property()->first();

            if ($property instanceof Property) {
                $property->update($request->validated());

                return [$property, false];
            }

            return [$household->property()->create($request->validated()), true];
        });

        return PropertyResource::make($property)->response()->setStatusCode($created ? 201 : 200);
    }
}
