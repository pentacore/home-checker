<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\StoreMortgagePartTermRequest;
use App\Http\Resources\MortgagePartTermResource;
use App\Http\Rules\MortgageRules;
use App\Mortgage\MortgagePart;
use App\Mortgage\MortgagePartTerm;
use Dedoc\Scramble\Attributes\Group;
use Dedoc\Scramble\Attributes\PathParameter;
use Dedoc\Scramble\Attributes\Response as ResponseDoc;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

#[Group('Mortgage Part Terms', 'The rate and the monthly amortisation of a loan part from a month on. A change is a new term; an old one is never edited.')]
final class MortgagePartTermController extends Controller
{
    /**
     * List Mortgage Part Terms
     *
     * Returns every term of a loan part of the caller's mortgage, the one that starts latest first.
     */
    #[PathParameter('part', "The id of a part of the caller's mortgage.", example: 1)]
    #[ResponseDoc(403, 'The token does not have the `read` ability.', type: 'array{message: string}')]
    #[ResponseDoc(404, "The part does not exist in the caller's mortgage.", type: 'array{message: string}')]
    public function index(MortgagePart $part): AnonymousResourceCollection
    {
        return MortgagePartTermResource::collection(
            $part->load('mortgage.household')->terms()->get()->each(fn (MortgagePartTerm $term) => $term->setRelation('part', $part)),
        );
    }

    /**
     * Add Mortgage Part Term
     *
     * Adds a term to a loan part of the caller's mortgage, in force from `valid_from`, the first day of a month not before the part's opening month, until the part's next term: `rate` (a percent string from 0 to 100 with up to four decimals) and `monthly_amortisation_minor`. A change of rate or amortisation is a new term; an existing term is never edited, and a part has one term per month and at most 100 terms. Cost items linked to the mortgage plan the months from `valid_from` on again.
     */
    #[PathParameter('part', "The id of a part of the caller's mortgage.", example: 1)]
    #[ResponseDoc(403, 'The token does not have the `create` ability.', type: 'array{message: string}')]
    #[ResponseDoc(404, "The part does not exist in the caller's mortgage.", type: 'array{message: string}')]
    #[ResponseDoc(409, 'A term for this month was made at the same moment.', type: 'array{message: string}')]
    #[ResponseDoc(422, 'The body is not valid, or the part already has 100 terms.', type: 'array{message: string, errors?: array<string, list<string>>}')]
    public function store(StoreMortgagePartTermRequest $request, MortgagePart $part): JsonResponse
    {
        $term = DB::transaction(function () use ($request, $part): ?MortgagePartTerm {
            // The part is locked so that two terms made at once cannot pass the cap.
            MortgagePart::query()->whereKey($part->id)->lockForUpdate()->firstOrFail();

            if ($part->terms()->count() >= MortgagePartTerm::MAX_PER_PART) {
                return null;
            }

            return $part->terms()->create([
                'valid_from' => $request->validated('valid_from'),
                'rate' => MortgageRules::normaliseRate($request->validated('rate')),
                'monthly_amortisation_minor' => $request->integer('monthly_amortisation_minor'),
            ]);
        });

        if (! $term instanceof MortgagePartTerm) {
            return response()->json(['message' => __('A loan part has at most :max terms.', ['max' => MortgagePartTerm::MAX_PER_PART])], 422);
        }

        return MortgagePartTermResource::make($term->setRelation('part', $part->load('mortgage.household')))->response()->setStatusCode(201);
    }

    /**
     * Delete Mortgage Part Term
     *
     * Deletes a term of a loan part that no month rests on: only a term that starts after the latest stored month of the household can be deleted, and never the part's first term (delete the part instead). The months before it keep their history.
     */
    #[PathParameter('part', "The id of a part of the caller's mortgage.", example: 1)]
    #[PathParameter('term', 'The id of a term of that part.', example: 1)]
    #[ResponseDoc(403, 'The token does not have the `delete` ability.', type: 'array{message: string}')]
    #[ResponseDoc(404, "The part does not exist in the caller's mortgage, or the term is not one of the part.", type: 'array{message: string}')]
    #[ResponseDoc(409, 'A stored month rests on the term, or it is the first term of the part.', type: 'array{message: string}')]
    public function destroy(MortgagePart $part, MortgagePartTerm $term): JsonResponse|Response
    {
        $term->setRelation('part', $part);

        if (! $term->deleteIfDeletable()) {
            return response()->json(['message' => __('A term that a stored month rests on, or the first term of a part, cannot be deleted.')], 409);
        }

        return response()->noContent();
    }
}
