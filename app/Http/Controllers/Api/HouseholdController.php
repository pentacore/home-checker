<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Households\PayerChanger;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\UpdateHouseholdRequest;
use App\Http\Resources\HouseholdResource;
use App\Models\User;
use Dedoc\Scramble\Attributes\Group;
use Dedoc\Scramble\Attributes\Response as ResponseDoc;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

#[Group('Household', 'The household of the signed-in person: its members, payer and rounding.')]
final class HouseholdController extends Controller
{
    /**
     * Get Household
     *
     * Returns the signed-in person's household with its members, who pays the bills and how the transfers to the payer are rounded. Only the caller's own household is ever shown.
     */
    #[ResponseDoc(403, 'The token does not have the `read` ability.', type: 'array{message: string}')]
    #[ResponseDoc(404, 'The signed-in person belongs to no household.', type: 'array{message: string}')]
    public function show(Request $request): HouseholdResource
    {
        return HouseholdResource::make($request->user()->householdOrFail()->load('members'));
    }

    /**
     * Update Household
     *
     * Changes the household fields that are sent: who pays the bills (`payer_id`, an active manager of this household) and the step the transfers are rounded up to (`transfer_rounding_minor`). Fields left out stay as they are. A new payer pays from the first month after the stored ones, which keep theirs. From that month the old payer contributes a share of the costs, in place of any contribution of theirs from then on, and both need an income in force.
     */
    #[ResponseDoc(403, 'The token does not have the `update` ability.', type: 'array{message: string}')]
    #[ResponseDoc(404, 'The signed-in person belongs to no household.', type: 'array{message: string}')]
    #[ResponseDoc(422, 'A field is not valid, the new payer is not an active manager of the household, or the old or the new payer has no income in force.', type: 'array{message: string, errors?: array<string, list<string>>}')]
    public function update(UpdateHouseholdRequest $request, PayerChanger $payerChanger): HouseholdResource
    {
        $household = $request->user()->householdOrFail();

        DB::transaction(function () use ($request, $household, $payerChanger): void {
            // The payer first: it takes the household's lock, which must be the first of the transaction.
            if ($request->has('payer_id')) {
                $payerChanger->change($household, User::query()->findOrFail($request->integer('payer_id')));
                $household->refresh();
            }

            $household->update($request->safe()->except('payer_id'));
        });

        return HouseholdResource::make($household->load('members'));
    }
}
