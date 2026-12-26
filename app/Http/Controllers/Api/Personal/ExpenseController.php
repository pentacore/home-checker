<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Personal;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Personal\ShowPersonalExpensesRequest;
use App\Http\Requests\Api\Personal\StorePersonalExpenseRequest;
use App\Http\Requests\Api\Personal\UpdatePersonalExpenseRequest;
use App\Http\Resources\PersonalExpenseResource;
use App\Http\Resources\PersonalExpensesResource;
use App\Models\User;
use App\Personal\Debts\PersonalDebt;
use App\Personal\Expenses\ExpenseEditor;
use App\Personal\Expenses\ExpenseList;
use App\Personal\Expenses\PersonalExpense;
use Dedoc\Scramble\Attributes\Group;
use Dedoc\Scramble\Attributes\PathParameter;
use Dedoc\Scramble\Attributes\Response as ResponseDoc;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use SensitiveParameter;

#[Group('Personal Expenses', "What the caller bought for themselves, beside their shares of the household's ledger. Private to the caller.")]
final class ExpenseController extends Controller
{
    /**
     * List Personal Expenses
     *
     * Returns what the caller spent in a month, the present one unless `month` (`YYYY-MM`) says another: their own `expenses`, and apart from them the `shared` ones, which are the expenses in the household's ledger that they paid or have a share of. Amounts are integers in minor units (öre, cent). `card` names the card that paid, and `upcoming` says that the day has not come. In a month with `counts_ledger` false, which was opened before the ledger counted, the shared ones are listed with `counts` false and are in no figure of the caller's. Loans and repayments are not here, nor the fixed payments, the debts or the household's costs: the overview has all but the first two by category. It is private to the token's owner. The token needs the `read` and `personal` abilities.
     */
    #[ResponseDoc(403, 'The token does not have both the `read` and the `personal` ability.', type: 'array{message: string}')]
    #[ResponseDoc(404, 'The signed-in person belongs to no household.', type: 'array{message: string}')]
    #[ResponseDoc(422, 'The month is not a `YYYY-MM`, or more than 12 months ahead.', type: 'array{message: string, errors?: array<string, list<string>>}')]
    public function index(ShowPersonalExpensesRequest $request): PersonalExpensesResource
    {
        return PersonalExpensesResource::make(ExpenseList::in($request->user(), $request->month(), isOwn: true));
    }

    /**
     * List Coming Personal Expenses
     *
     * Returns what is entered for a day after today, up to a year ahead: the caller's own `expenses` and the `shared` ones in the ledger. They count already in the month of their day. Fixed payments are not here, see the coming months. Amounts are integers in minor units (öre, cent). It is private to the token's owner. The token needs the `read` and `personal` abilities.
     */
    #[ResponseDoc(403, 'The token does not have both the `read` and the `personal` ability.', type: 'array{message: string}')]
    #[ResponseDoc(404, 'The signed-in person belongs to no household.', type: 'array{message: string}')]
    public function coming(Request $request): PersonalExpensesResource
    {
        return PersonalExpensesResource::make(ExpenseList::coming($request->user()));
    }

    /**
     * Add Personal Expense
     *
     * Adds something the caller bought for themselves, with `total_minor` in minor units (öre, cent) of `currency`. It counts in the month of its day, also when that day is ahead. With `debt_id` one of the caller's cards paid it, so that it leaves their money with the bill. It does not share anything: what is split with someone is an entry in the household's ledger instead, and must not be added here too. Nor is it for what comes back every month, which is a payment. In another currency the total is converted at the rate of the day, or at `rate`. It is private to the token's owner, and to those the owner shares the whole page with including the expenses. The token needs the `create` and `personal` abilities.
     */
    #[ResponseDoc(403, 'The token does not have both the `create` and the `personal` ability.', type: 'array{message: string}')]
    #[ResponseDoc(404, "The card is not one of the caller's debts, or the caller belongs to no household.", type: 'array{message: string}')]
    #[ResponseDoc(409, 'The month of the day is closed.', type: 'array{message: string}')]
    #[ResponseDoc(422, 'A field is not valid, no exchange rate can be had, the debt is not a card in use that month, or there are 1000 expenses in the month already: the message says which.', type: 'array{message: string, errors?: array<string, list<string>>}')]
    public function store(StorePersonalExpenseRequest $request, ExpenseEditor $editor): JsonResponse
    {
        $user = $request->user();
        $expense = $editor->create($user, $request->draft($this->card($user, $request->cardId())));

        return $this->stored($user, $expense)->response()->setStatusCode(201);
    }

    /**
     * Update Personal Expense
     *
     * Changes the given fields of one of the caller's own expenses, amounts in minor units (öre, cent); a field left out stays as it is. Null takes the category or the card away, and as `rate` it means that of the day. Another day can move it to another month. In a closed month only the category can be changed. It does not change an entry in the ledger. It is private to the token's owner. The token needs the `update` and `personal` abilities.
     */
    #[PathParameter('expense', "The id of one of the caller's own expenses.", type: 'string', format: 'uuid', example: '01942f1e-7c1b-7000-8000-000000000000')]
    #[ResponseDoc(403, 'The token does not have both the `update` and the `personal` ability.', type: 'array{message: string}')]
    #[ResponseDoc(404, "The expense or the card is not one of the caller's.", type: 'array{message: string}')]
    #[ResponseDoc(409, 'The month it is in, or the one it would move to, is closed.', type: 'array{message: string}')]
    #[ResponseDoc(422, 'A field is not valid, no exchange rate can be had, the debt is not a card in use that month, or there are 1000 expenses in the month already: the message says which.', type: 'array{message: string, errors?: array<string, list<string>>}')]
    public function update(UpdatePersonalExpenseRequest $request, PersonalExpense $expense, ExpenseEditor $editor): PersonalExpenseResource
    {
        $user = $request->user();
        $card = $request->has('debt_id') ? ['card' => $this->card($user, $request->cardId())] : [];
        $editor->change($expense, [...$request->changes($expense), ...$card]);

        return $this->stored($user, $expense);
    }

    /**
     * Delete Personal Expense
     *
     * Deletes one of the caller's own expenses. It cannot be brought back. An entry in the ledger is not deleted here. It is private to the token's owner. The token needs the `delete` and `personal` abilities.
     */
    #[PathParameter('expense', "The id of one of the caller's own expenses.", type: 'string', format: 'uuid', example: '01942f1e-7c1b-7000-8000-000000000000')]
    #[ResponseDoc(403, 'The token does not have both the `delete` and the `personal` ability.', type: 'array{message: string}')]
    #[ResponseDoc(404, "The expense is not one of the caller's.", type: 'array{message: string}')]
    #[ResponseDoc(409, 'The month it is in is closed.', type: 'array{message: string}')]
    public function destroy(PersonalExpense $expense, ExpenseEditor $editor): Response
    {
        $editor->delete($expense);

        return response()->noContent();
    }

    private function card(User $user, #[SensitiveParameter] ?string $id): ?PersonalDebt
    {
        return $id === null ? null : $user->personalDebts()->findOrFail($id);
    }

    private function stored(User $user, PersonalExpense $expense): PersonalExpenseResource
    {
        return new PersonalExpenseResource($user->personalExpenses()->with('card')->findOrFail($expense->id), $user->householdOrFail()->base_currency);
    }
}
