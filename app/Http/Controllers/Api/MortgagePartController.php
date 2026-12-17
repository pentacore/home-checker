<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Households\Household;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\StoreMortgagePartRequest;
use App\Http\Requests\Api\UpdateMortgagePartRequest;
use App\Http\Resources\MortgagePartResource;
use App\Http\Rules\MortgageRules;
use App\Mortgage\Mortgage;
use App\Mortgage\MortgagePart;
use Dedoc\Scramble\Attributes\Group;
use Dedoc\Scramble\Attributes\PathParameter;
use Dedoc\Scramble\Attributes\Response as ResponseDoc;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

#[Group('Mortgage Parts', 'The loans a mortgage is made of. A part opens in a month with a balance; its rate and amortisation come from its terms.')]
final class MortgagePartController extends Controller
{
    /**
     * Add Mortgage Part
     *
     * Adds a loan part to the caller's mortgage together with its first term, in force from the part's `opening_month`: `rate` (a percent string with up to four decimals) and `monthly_amortisation_minor`. The balance is the balance at the start of the opening month, in the household's base currency. A fixed part may have a `rate_binding_ends_on`; a variable part may not. The name is unique in the mortgage, and a mortgage has at most 20 parts.
     */
    #[ResponseDoc(403, 'The token does not have the `create` ability.', type: 'array{message: string}')]
    #[ResponseDoc(409, 'The household has no mortgage yet, or a part with this name was made at the same moment.', type: 'array{message: string}')]
    #[ResponseDoc(422, 'The body is not valid, or the mortgage already has 20 parts.', type: 'array{message: string, errors?: array<string, list<string>>}')]
    public function store(StoreMortgagePartRequest $request): JsonResponse
    {
        $mortgage = $request->user()->householdOrFail()->mortgage()->first();

        if (! $mortgage instanceof Mortgage) {
            return response()->json(['message' => __('Create the mortgage first.')], 409);
        }

        $part = DB::transaction(function () use ($mortgage, $request): ?MortgagePart {
            // The mortgage is locked so that two parts made at once get their own place in the order and cannot pass the cap.
            Mortgage::query()->whereKey($mortgage->id)->lockForUpdate()->firstOrFail();

            if ($mortgage->parts()->count() >= MortgagePart::MAX_PER_MORTGAGE) {
                return null;
            }

            $part = $mortgage->parts()->create([
                'name' => $request->validated('name'),
                'opening_month' => $request->validated('opening_month'),
                'opening_balance_minor' => $request->integer('opening_balance_minor'),
                'rate_type' => $request->validated('rate_type'),
                'rate_binding_ends_on' => $request->validated('rate_binding_ends_on'),
                'sort_order' => $request->has('sort_order') ? $request->integer('sort_order') : (int) $mortgage->parts()->max('sort_order') + 1,
            ]);

            $part->terms()->create([
                'valid_from' => $part->opening_month,
                'rate' => MortgageRules::normaliseRate($request->validated('rate')),
                'monthly_amortisation_minor' => $request->integer('monthly_amortisation_minor'),
            ]);

            return $part;
        });

        if (! $part instanceof MortgagePart) {
            return response()->json(['message' => __('A mortgage has at most :max loan parts.', ['max' => MortgagePart::MAX_PER_MORTGAGE])], 422);
        }

        return MortgagePartResource::make($this->shown($part))->response()->setStatusCode(201);
    }

    /**
     * Update Mortgage Part
     *
     * Changes the name, the rate type, the end of the rate binding or the place in the list of a loan part of the caller's mortgage. The opening month and the opening balance are fixed when the part is made: to correct them, delete the part and add it again. A part that becomes variable must have no binding end (send `rate_binding_ends_on` as null). The rate and the amortisation are changed by adding a term.
     */
    #[PathParameter('part', "The id of a part of the caller's mortgage.", example: 1)]
    #[ResponseDoc(403, 'The token does not have the `update` ability.', type: 'array{message: string}')]
    #[ResponseDoc(404, "The part does not exist in the caller's mortgage.", type: 'array{message: string}')]
    public function update(UpdateMortgagePartRequest $request, MortgagePart $part): MortgagePartResource
    {
        $attributes = $request->safe()->only(['name', 'rate_type', 'rate_binding_ends_on', 'sort_order']);

        if (array_key_exists('sort_order', $attributes)) {
            $attributes['sort_order'] = $request->integer('sort_order');
        }

        $part->update($attributes);

        return MortgagePartResource::make($this->shown($part));
    }

    /**
     * Delete Mortgage Part
     *
     * Deletes a loan part of the caller's mortgage together with its terms, which is kept in the audit trail. A part the bank has reported actuals for cannot be deleted.
     */
    #[PathParameter('part', "The id of a part of the caller's mortgage.", example: 1)]
    #[ResponseDoc(403, 'The token does not have the `delete` ability.', type: 'array{message: string}')]
    #[ResponseDoc(404, "The part does not exist in the caller's mortgage.", type: 'array{message: string}')]
    #[ResponseDoc(409, 'The bank has reported actuals for the part.', type: 'array{message: string}')]
    public function destroy(MortgagePart $part): JsonResponse|Response
    {
        return DB::transaction(function () use ($part): JsonResponse|Response {
            // The household first, then the part (DECISIONS.md, "Lock order"): the part's terms are deleted and audited
            // here, and a term delete holds the household's row while it waits for the same term.
            Household::lockForWrites($part->owningHousehold()->id);
            $locked = MortgagePart::query()->whereKey($part->id)->lockForUpdate()->firstOrFail();

            if ($locked->hasActuals()) {
                return response()->json(['message' => __('A part the bank has reported actuals for cannot be deleted.')], 409);
            }

            $locked->delete();

            return response()->noContent();
        });
    }

    /**
     * The part with its terms and the household that gives its currency, for the answer.
     */
    private function shown(MortgagePart $part): MortgagePart
    {
        return $part->load(['terms', 'mortgage.household']);
    }
}
