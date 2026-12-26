<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Personal;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Personal\StorePersonalPaymentRequest;
use App\Http\Requests\Api\Personal\UpdatePersonalPaymentRequest;
use App\Http\Resources\PersonalPaymentResource;
use App\Personal\PaymentEditor;
use App\Personal\PersonalPayment;
use App\Personal\PersonalPaymentView;
use Dedoc\Scramble\Attributes\Group;
use Dedoc\Scramble\Attributes\PathParameter;
use Dedoc\Scramble\Attributes\Response as ResponseDoc;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;

#[Group('Personal Payments', "The caller's own memberships, other payments and extra incomes, which the household does not share. Private to the caller.")]
final class PaymentController extends Controller
{
    /**
     * List Personal Payments
     *
     * Returns every payment and extra income of the caller's own, in the order they were made, each with its prices, the amount and month of the next payment, and the last payment when there is an end. `next_month` is null when nothing more is due. These are private to the token's owner and not the household's costs. The token needs the `read` and `personal` abilities.
     */
    #[ResponseDoc(403, 'The token does not have both the `read` and the `personal` ability.', type: 'array{message: string}')]
    public function index(Request $request): AnonymousResourceCollection
    {
        return PersonalPaymentResource::collection(PersonalPaymentView::all($request->user()));
    }

    /**
     * Add Personal Payment
     *
     * Adds a payment of the caller's own, such as a membership, or an extra income such as a benefit, from its `first_month` on. The open months from then on get a line for it. A household cost is a cost item instead. It is private to the token's owner, unless `shared` is set and the owner shares picked payments with someone, or shares the whole page. The token needs the `create` and `personal` abilities.
     */
    #[ResponseDoc(403, 'The token does not have both the `create` and the `personal` ability.', type: 'array{message: string}')]
    #[ResponseDoc(422, 'A field is not valid, the last month is before the first, or money in would be shared.', type: 'array{message: string, errors?: array<string, list<string>>}')]
    public function store(StorePersonalPaymentRequest $request, PaymentEditor $editor): JsonResponse
    {
        $payment = $editor->create(
            $request->user(),
            $request->string('name')->toString(),
            $request->direction(),
            $request->price(),
            $request->comment(),
            $request->boolean('shared'),
            $request->lastMonth(),
            $request->categoryId(),
        );

        return PersonalPaymentResource::make(PersonalPaymentView::stored($payment))->response()->setStatusCode(201);
    }

    /**
     * Update Personal Payment
     *
     * Changes the name, comment, category, last month or `shared` of one of the caller's own payments; a field left out stays as it is, and null takes the comment, the category or the last month away. The open months follow, but keep what was typed on their lines. The amount and how often it is paid are changed with a new price. `shared` shows the payment to everyone the owner shares picked payments with, so set it only when the owner asks for it. It is private to the token's owner. The token needs the `update` and `personal` abilities.
     */
    #[PathParameter('payment', "The id of one of the caller's own payments.", type: 'string', format: 'uuid', example: '01942f1e-7c1b-7000-8000-000000000000')]
    #[ResponseDoc(403, 'The token does not have both the `update` and the `personal` ability.', type: 'array{message: string}')]
    #[ResponseDoc(404, "The payment is not one of the caller's.", type: 'array{message: string}')]
    #[ResponseDoc(422, 'A field is not valid, the last month is before the first, or money in would be shared.', type: 'array{message: string, errors?: array<string, list<string>>}')]
    public function update(UpdatePersonalPaymentRequest $request, PersonalPayment $payment, PaymentEditor $editor): PersonalPaymentResource
    {
        $editor->change($payment, $request->changes());

        return PersonalPaymentResource::make(PersonalPaymentView::stored($payment));
    }

    /**
     * Delete Personal Payment
     *
     * Deletes one of the caller's own payments that was entered by mistake, with its prices and its lines in the open months. It is refused (422) when a line of it is in a closed month or has an actual amount or a note: give it a last month instead, as for a payment that has ended. It is private to the token's owner. The token needs the `delete` and `personal` abilities.
     */
    #[PathParameter('payment', "The id of one of the caller's own payments.", type: 'string', format: 'uuid', example: '01942f1e-7c1b-7000-8000-000000000000')]
    #[ResponseDoc(403, 'The token does not have both the `delete` and the `personal` ability.', type: 'array{message: string}')]
    #[ResponseDoc(404, "The payment is not one of the caller's.", type: 'array{message: string}')]
    #[ResponseDoc(422, 'The payment has been used in a month.', type: 'array{message: string}')]
    public function destroy(PersonalPayment $payment, PaymentEditor $editor): Response
    {
        $editor->delete($payment);

        return response()->noContent();
    }
}
