<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Personal;

use App\Http\Controllers\Controller;
use App\Http\Resources\PersonalDebtResource;
use App\Personal\Debts\DebtMoves;
use App\Personal\Debts\DebtView;
use App\Personal\Debts\PersonalDebt;
use Carbon\CarbonImmutable;
use Dedoc\Scramble\Attributes\Group;
use Dedoc\Scramble\Attributes\PathParameter;
use Dedoc\Scramble\Attributes\Response as ResponseDoc;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

#[Group('Personal Debt Loans', "The loans of the caller's own collected debts, which are paid together. Private to the caller.")]
final class DebtMoveController extends Controller
{
    /**
     * Undo Personal Debt Move
     *
     * Undoes the move of a month into one of the caller's own collected debts: the debts that moved are back as they were, and the loans that came with them are deleted, with all that is entered about them. `moves` of the debt names both, so tell the owner first. The answer is the collected debt in full (200); when it has no other loan it is deleted too, and there is no answer (204): a payment it replaced does not come back. It is refused (422) when the collected debt has a closed line or an actual amount in that month or later: reopen the month or take the amount away first. It is private to the token's owner. The token needs the `delete` and `personal` abilities.
     */
    #[PathParameter('debt', "The id of one of the caller's own debts, one that is made of loans.", type: 'string', format: 'uuid', example: '01942f1e-7c1b-7000-8000-000000000000')]
    #[PathParameter('moveMonth', 'The month of the move as `YYYY-MM`.', type: 'string', example: '2027-01')]
    #[ResponseDoc(403, 'The token does not have both the `delete` and the `personal` ability.', type: 'array{message: string}')]
    #[ResponseDoc(404, "Nothing moved into the debt that month, or it is not one of the caller's.", type: 'array{message: string}')]
    #[ResponseDoc(422, 'The debt has been paid on since the move, another loan would lack a minimum, or the debt would go but has a line with a note.', type: 'array{message: string}')]
    public function destroy(Request $request, PersonalDebt $debt, CarbonImmutable $moveMonth, DebtMoves $moves): PersonalDebtResource|Response
    {
        $left = $moves->undo($debt, $moveMonth);

        return $left instanceof PersonalDebt ? PersonalDebtResource::make(DebtView::find($request->user(), $left->id)) : response()->noContent();
    }
}
