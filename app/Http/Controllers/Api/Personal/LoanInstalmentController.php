<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Personal;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Personal\ShowLoanInstalmentRequest;
use App\Http\Resources\PersonalLoanInstalmentResource;
use Dedoc\Scramble\Attributes\Group;
use Dedoc\Scramble\Attributes\Response as ResponseDoc;

#[Group('Personal Debts', "The caller's own loans, credit cards and instalments, with what is left, how they are paid and when they are paid off. Private to the caller.")]
final class LoanInstalmentController extends Controller
{
    /**
     * Work Out Personal Loan Instalment
     *
     * Works out what a loan costs each month from its original amount, its nominal yearly interest and the whole time it is paid off in, for when the lender does not show the lowest amount, and stores nothing. The payment is the same every month, rounded to the nearest minor unit, so a little can be left when the time is over. With `paid`, the number of payments made, `left` is what is owed after them. It is an estimate: the lender may round in another way or add fees, so say so, and let the owner check it before it is stored as the `minimum_minor` of a loan. It is private to the token's owner. The token needs the `read` and `personal` abilities.
     */
    #[ResponseDoc(403, 'The token does not have both the `read` and the `personal` ability.', type: 'array{message: string}')]
    #[ResponseDoc(422, 'A field is not valid.', type: 'array{message: string, errors?: array<string, list<string>>}')]
    public function __invoke(ShowLoanInstalmentRequest $request): PersonalLoanInstalmentResource
    {
        return PersonalLoanInstalmentResource::make(['instalment' => $request->instalment(), 'currency' => $request->string('currency')->toString()]);
    }
}
