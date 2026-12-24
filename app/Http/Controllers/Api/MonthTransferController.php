<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Costs\CostMonth;
use App\Costs\MonthEditor;
use App\Costs\StoredMonthView;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\UpdateMonthTransferRequest;
use App\Http\Resources\MonthResource;
use App\Models\User;
use Carbon\CarbonImmutable;
use Dedoc\Scramble\Attributes\Group;
use Dedoc\Scramble\Attributes\PathParameter;
use Dedoc\Scramble\Attributes\Response as ResponseDoc;

#[Group('Month Transfers', 'What each person transfers to the payer for a month: set by hand, and marked as received.')]
final class MonthTransferController extends Controller
{
    /**
     * Update Month Transfer
     *
     * Changes what an opened month of the caller's household says about one member's transfer to the payer, `month` being `YYYY-MM` and `member` the `member_id` of one of the month's `transfers`. `override` is what the member transfers instead of the calculated amount, `{amount_minor, reason}`, in the base currency: the reason is required and not blank, the amount from 0 to the month's shared amount, and the calculated transfer stays beside it; null takes the override away. It changes nobody else's transfer: the payer carries the difference. An override is for an open month only. `received` marks the transfer as received (true) or not (false), and is allowed on a closed month too. The answer is the month in full. The token needs the `update` ability.
     */
    #[PathParameter('month', 'The month as `YYYY-MM`.', example: '2026-12')]
    #[PathParameter('member', 'The id of a member who transfers to the payer in the month.', example: 1)]
    #[ResponseDoc(403, 'The token does not have the `update` ability.', type: 'array{message: string}')]
    #[ResponseDoc(404, "The member is not one of the caller's household, or transfers nothing in the month (the payer never does), the month is not a `YYYY-MM`, or the signed-in person belongs to no household.", type: 'array{message: string}')]
    #[ResponseDoc(409, 'The month has not been opened yet, or an override is asked of a closed month.', type: 'array{message: string}')]
    #[ResponseDoc(422, 'The override has no reason, or is below zero or above the shared amount of the month.', type: 'array{message: string, errors: array<string, list<string>>}')]
    public function update(UpdateMonthTransferRequest $request, CarbonImmutable $month, User $member, MonthEditor $editor): MonthResource
    {
        $stored = CostMonth::openedBy($request->user()->householdOrFail(), $month);

        return MonthResource::make(StoredMonthView::of($editor->update($stored, $member, $request->changes())))->withLines();
    }
}
