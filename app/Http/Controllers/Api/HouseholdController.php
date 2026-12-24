<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\UpdateHouseholdRequest;
use App\Http\Resources\HouseholdResource;
use Dedoc\Scramble\Attributes\Group;
use Dedoc\Scramble\Attributes\Response as ResponseDoc;
use Illuminate\Http\Request;

#[Group('Household', 'The household of the signed-in person: its members, payer and rounding.')]
final class HouseholdController extends Controller
{
    /**
     * Get Household
     *
     * Returns the signed-in person's household with its members, who pays the bills and how the partner's transfer is rounded. Only the caller's own household is ever shown.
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
     * Changes the household fields that are sent: who pays the bills (`payer_id`, a member of this household) and the partner rounding step. Fields left out stay as they are.
     */
    #[ResponseDoc(403, 'The token does not have the `update` ability.', type: 'array{message: string}')]
    #[ResponseDoc(404, 'The signed-in person belongs to no household.', type: 'array{message: string}')]
    public function update(UpdateHouseholdRequest $request): HouseholdResource
    {
        $household = $request->user()->householdOrFail();
        $changes = $request->validated();

        if (array_key_exists('partner_rounding_minor', $changes)) {
            $changes['transfer_rounding_minor'] = $changes['partner_rounding_minor'];
            unset($changes['partner_rounding_minor']);
        }

        $household->update($changes);

        return HouseholdResource::make($household->load('members'));
    }
}
