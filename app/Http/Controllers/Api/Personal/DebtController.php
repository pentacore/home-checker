<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Personal;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Personal\ShowPersonalDebtRequest;
use App\Http\Requests\Api\Personal\StorePersonalDebtRequest;
use App\Http\Requests\Api\Personal\UpdatePersonalDebtRequest;
use App\Http\Resources\PersonalDebtResource;
use App\Http\Resources\PersonalDebtsResource;
use App\Personal\Debts\DebtEditor;
use App\Personal\Debts\DebtOverview;
use App\Personal\Debts\DebtView;
use App\Personal\Debts\PersonalDebt;
use Dedoc\Scramble\Attributes\Group;
use Dedoc\Scramble\Attributes\PathParameter;
use Dedoc\Scramble\Attributes\Response as ResponseDoc;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

#[Group('Personal Debts', "The caller's own loans, credit cards and instalments, with what is left, how they are paid and when they are paid off. Private to the caller.")]
final class DebtController extends Controller
{
    /**
     * List Personal Debts
     *
     * Returns the caller's own debts, each with what is left, the next payment and a forecast, those that are paid off or ended apart, and what they come to: `total_left`, `total_this_month` and `debt_free_month`. A debt in `never` is never paid off with its present payment: name it, with its `lowest_payment`. A debt with `moved` is part of a collected one and counted there. A card with `without_purchases` is counted as if nothing new were bought on it: say so with its figures. A total of null is not known, because an exchange rate is missing: it is not zero. It is private to the token's owner. The token needs the `read` and `personal` abilities.
     */
    #[ResponseDoc(403, 'The token does not have both the `read` and the `personal` ability.', type: 'array{message: string}')]
    #[ResponseDoc(404, 'The signed-in person belongs to no household.', type: 'array{message: string}')]
    public function index(Request $request): PersonalDebtsResource
    {
        return PersonalDebtsResource::make(DebtOverview::of($request->user()));
    }

    /**
     * Add Personal Debt
     *
     * Adds a debt of the caller's own with its first balance, its yearly interest and fee, and how it is paid, all from `month` on. A balance is what is owed before that month's payment, as the lender shows it, without interest not yet paid; for a card it is the bill. The open months from then on get a line for each payment due, so do not add the payment by itself too: give the id of one that is there already as `replaces_payment_id`. A person can have at most 50 debts. Several loans with one payment for all are added as a collected debt instead. A debt of the household, such as the mortgage, does not belong here. It is private to the token's owner, unless `shared` is set and the owner shares picked payments with someone, or shares the whole page. The token needs the `create` and `personal` abilities.
     */
    #[ResponseDoc(403, 'The token does not have both the `create` and the `personal` ability.', type: 'array{message: string}')]
    #[ResponseDoc(404, "The payment to replace is not one of the caller's.", type: 'array{message: string}')]
    #[ResponseDoc(422, 'A field is not valid, the way of paying is not for this kind of debt, a card would be shared, the payment cannot be replaced or there are 50 debts already: the message says which.', type: 'array{message: string, errors?: array<string, list<string>>}')]
    public function store(StorePersonalDebtRequest $request, DebtEditor $editor): JsonResponse
    {
        $user = $request->user();
        $replaced = $request->replacedPaymentId();
        $debt = $editor->create($user, $request->draft(), $replaced === null ? null : $user->personalPayments()->findOrFail($replaced));

        return PersonalDebtResource::make(DebtView::find($user, $debt->id))->response()->setStatusCode(201);
    }

    /**
     * Show Personal Debt
     *
     * Returns one of the caller's own debts in full: what the list says of it, its balances, rates and plans, the `loans` of a collected debt, and `months`, the debt month by month with what is owed before and left after each payment. A balance is what is owed before that month's payment, as the lender shows it, without interest not yet paid; for a card it is the bill. A response lists at most 600 months: `from` (`YYYY-MM`) picks the first one, and `next_from` tells where the rest starts. The months to come are a forecast. It is private to the token's owner. The token needs the `read` and `personal` abilities.
     */
    #[PathParameter('debt', "The id of one of the caller's own debts.", type: 'string', format: 'uuid', example: '01942f1e-7c1b-7000-8000-000000000000')]
    #[ResponseDoc(403, 'The token does not have both the `read` and the `personal` ability.', type: 'array{message: string}')]
    #[ResponseDoc(404, "The debt is not one of the caller's.", type: 'array{message: string}')]
    public function show(ShowPersonalDebtRequest $request, PersonalDebt $debt): PersonalDebtResource
    {
        return PersonalDebtResource::make(DebtView::find($request->user(), $debt->id, from: $request->fromMonth()));
    }

    /**
     * Update Personal Debt
     *
     * Changes the name, the comment, the category, `shared` or `is_new` of one of the caller's own debts, or ends a card with `ended_from`, the first month it is no longer used; a field left out stays as it is, and null takes the comment or the category away or the card up again. A card can only be ended when nothing is owed on it, and `ended_from` is refused, null too, for a debt that has moved into another. What is owed, the rate and the payment are changed with a new balance, rate or plan, and for a collected debt with those of its loans. `shared` shows the payment to everyone the owner shares picked payments with, so set it only when the owner asks for it. It is private to the token's owner. The token needs the `update` and `personal` abilities.
     */
    #[PathParameter('debt', "The id of one of the caller's own debts.", type: 'string', format: 'uuid', example: '01942f1e-7c1b-7000-8000-000000000000')]
    #[ResponseDoc(403, 'The token does not have both the `update` and the `personal` ability.', type: 'array{message: string}')]
    #[ResponseDoc(404, "The debt is not one of the caller's.", type: 'array{message: string}')]
    #[ResponseDoc(422, 'A field is not valid, a card would be shared, the debt cannot be ended from that month or has moved, or it is not one that can be new: the message says which.', type: 'array{message: string, errors?: array<string, list<string>>}')]
    public function update(UpdatePersonalDebtRequest $request, PersonalDebt $debt, DebtEditor $editor): PersonalDebtResource
    {
        $editor->change($debt, $request->changes());

        return PersonalDebtResource::make(DebtView::find($request->user(), $debt->id));
    }

    /**
     * Delete Personal Debt
     *
     * Deletes one of the caller's own debts that was entered by mistake, with all that is entered about it and its lines in the open months. It is refused (422) when a line of it is in a closed month or has an actual amount or a note: a debt that is paid off stays, apart from the others. A payment it replaced does not come back, but debts that moved into it do. One that has moved cannot be deleted: undo the move first. It is private to the token's owner. The token needs the `delete` and `personal` abilities.
     */
    #[PathParameter('debt', "The id of one of the caller's own debts.", type: 'string', format: 'uuid', example: '01942f1e-7c1b-7000-8000-000000000000')]
    #[ResponseDoc(403, 'The token does not have both the `delete` and the `personal` ability.', type: 'array{message: string}')]
    #[ResponseDoc(404, "The debt is not one of the caller's.", type: 'array{message: string}')]
    #[ResponseDoc(422, 'The debt has been used in a month, or has moved into another.', type: 'array{message: string}')]
    public function destroy(PersonalDebt $debt, DebtEditor $editor): Response
    {
        $editor->delete($debt);

        return response()->noContent();
    }
}
