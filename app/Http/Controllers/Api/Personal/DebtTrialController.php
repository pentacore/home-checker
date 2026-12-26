<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Personal;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Personal\TryPersonalDebtRequest;
use App\Http\Resources\PersonalDebtTrialResource;
use App\Personal\Debts\DebtEditor;
use App\Personal\Debts\PersonalDebt;
use Dedoc\Scramble\Attributes\Group;
use Dedoc\Scramble\Attributes\PathParameter;
use Dedoc\Scramble\Attributes\Response as ResponseDoc;

#[Group('Personal Debts', "The caller's own loans, credit cards and instalments, with what is left, how they are paid and when they are paid off. Private to the caller.")]
final class DebtTrialController extends Controller
{
    /**
     * Try Personal Debt Plan
     *
     * Tries another way of paying one of the caller's own debts from a month on (`from`, `YYYY-MM`), and stores nothing: no figure, month or line changes, and nobody else sees it. The answer has the forecast as it is (`now`) and with the plan (`tried`), both from the same month, with how many months earlier and how much less interest it is. For a collected debt `loans` says when each loan is paid off with either; it can be tried with `way` `minimum` too. For a card in use there is no last payment: compare what is owed after 12 months. To use it, store the same plan with `replace_later` set to true; `replaces` lists the later plans that go then, so tell the owner first. It is private to the token's owner. The token needs the `read` and `personal` abilities.
     */
    #[PathParameter('debt', "The id of one of the caller's own debts.", type: 'string', format: 'uuid', example: '01942f1e-7c1b-7000-8000-000000000000')]
    #[ResponseDoc(403, 'The token does not have both the `read` and the `personal` ability.', type: 'array{message: string}')]
    #[ResponseDoc(404, "The debt is not one of the caller's.", type: 'array{message: string}')]
    #[ResponseDoc(422, 'A field is not valid, or the plan could not be stored: the message says why.', type: 'array{message: string, errors?: array<string, list<string>>}')]
    public function __invoke(TryPersonalDebtRequest $request, PersonalDebt $debt, DebtEditor $editor): PersonalDebtTrialResource
    {
        return PersonalDebtTrialResource::make($editor->tryPlan($debt, $request->plan()));
    }
}
