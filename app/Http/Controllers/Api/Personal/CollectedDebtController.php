<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Personal;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Personal\StoreCollectedDebtRequest;
use App\Http\Resources\PersonalDebtResource;
use App\Personal\Debts\DebtView;
use App\Personal\Debts\LoanEditor;
use Dedoc\Scramble\Attributes\Group;
use Dedoc\Scramble\Attributes\Response as ResponseDoc;
use Illuminate\Http\JsonResponse;

#[Group('Personal Debts', "The caller's own loans, credit cards and instalments, with what is left, how they are paid and when they are paid off. Private to the caller.")]
final class CollectedDebtController extends Controller
{
    /**
     * Add Collected Debt
     *
     * Adds a debt of the caller's own that is made of several loans with one payment for all, such as one invoice for many agreements: each loan with its own balance, yearly interest and minimum, all from `month` on. A balance is what is owed before that month's payment, as the lender shows it, without interest not yet paid. It is paid every month, by a fixed amount or by the minimums. How a payment is divided among the loans is calculated: first the interest of all, then the rest of each minimum, then the highest interest first. The open months get one line for each payment, so do not add the payment by itself too: give the id of one that is there already as `replaces_payment_id`. Debts entered before that are now among the loans go in `move_debt_ids`, with `came_with_move` on the loans they became. A debt can have at most 20 loans, and a person 50 debts. It is private to the token's owner, unless `shared` is set and the owner shares picked payments with someone, or shares the whole page. The token needs the `create` and `personal` abilities.
     */
    #[ResponseDoc(403, 'The token does not have both the `create` and the `personal` ability.', type: 'array{message: string}')]
    #[ResponseDoc(404, "The payment to replace, or a debt that would move, is not one of the caller's.", type: 'array{message: string}')]
    #[ResponseDoc(422, 'A field is not valid, the loans are too large together, a loan lacks a minimum, the payment cannot be replaced, a debt cannot move or there are 50 debts already: the message says which.', type: 'array{message: string, errors?: array<string, list<string>>}')]
    public function store(StoreCollectedDebtRequest $request, LoanEditor $editor): JsonResponse
    {
        $user = $request->user();
        $replaced = $request->replacedPaymentId();
        $debt = $editor->create(
            $user,
            $request->draft(),
            $replaced === null ? null : $user->personalPayments()->findOrFail($replaced),
            array_values($user->personalDebts()->findOrFail($request->movedDebtIds())->all()),
        );

        return PersonalDebtResource::make(DebtView::find($user, $debt->id))->response()->setStatusCode(201);
    }
}
