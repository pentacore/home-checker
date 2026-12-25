<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Personal;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Personal\StorePersonalPaymentPriceRequest;
use App\Http\Resources\PersonalPaymentResource;
use App\Personal\PaymentEditor;
use App\Personal\PersonalPayment;
use App\Personal\PersonalPaymentPrice;
use App\Personal\PersonalPaymentView;
use Dedoc\Scramble\Attributes\Group;
use Dedoc\Scramble\Attributes\PathParameter;
use Dedoc\Scramble\Attributes\Response as ResponseDoc;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;

#[Group('Personal Payment Prices', "What the caller's own payments cost and how often they are paid, over time. Private to the caller.")]
final class PaymentPriceController extends Controller
{
    /**
     * Set Personal Payment Price
     *
     * Sets what one of the caller's own payments costs and how often it is paid from a month on (`from`, `YYYY-MM`). The schedule restarts there: that month is the first paid at the price. A price that starts in the same month is replaced (200), else one is added (201); earlier prices stay. A payment made once has no later price: replace its first one. The open months follow, but keep what was typed on their lines. The answer is the payment. It is private to the token's owner. The token needs the `create` and `personal` abilities.
     */
    #[PathParameter('payment', "The id of one of the caller's own payments.", type: 'string', format: 'uuid', example: '01942f1e-7c1b-7000-8000-000000000000')]
    #[ResponseDoc(403, 'The token does not have both the `create` and the `personal` ability.', type: 'array{message: string}')]
    #[ResponseDoc(404, "The payment is not one of the caller's.", type: 'array{message: string}')]
    #[ResponseDoc(422, 'A field is not valid, the month is outside the payment, a price would follow one that is paid once, or that one is in a closed month.', type: 'array{message: string, errors?: array<string, list<string>>}')]
    public function store(StorePersonalPaymentPriceRequest $request, PersonalPayment $payment, PaymentEditor $editor): JsonResponse
    {
        $price = $editor->setPrice($payment, $request->price());

        return PersonalPaymentResource::make(PersonalPaymentView::stored($payment))->response()->setStatusCode($price->wasRecentlyCreated ? 201 : 200);
    }

    /**
     * Delete Personal Payment Price
     *
     * Deletes a price of one of the caller's own payments, so that the one before it applies from its month on. The first price cannot be deleted (422): replace it, or delete the payment. Closed months keep what they froze. It is private to the token's owner. The token needs the `delete` and `personal` abilities.
     */
    #[PathParameter('payment', "The id of one of the caller's own payments.", type: 'string', format: 'uuid', example: '01942f1e-7c1b-7000-8000-000000000000')]
    #[PathParameter('price', 'The id of a price of that payment.', type: 'string', format: 'uuid', example: '01942f1e-7c1b-7000-8000-000000000000')]
    #[ResponseDoc(403, 'The token does not have both the `delete` and the `personal` ability.', type: 'array{message: string}')]
    #[ResponseDoc(404, "The price is not one of that payment, or the payment is not one of the caller's.", type: 'array{message: string}')]
    #[ResponseDoc(422, 'The price is the first of the payment.', type: 'array{message: string}')]
    public function destroy(PersonalPayment $payment, PersonalPaymentPrice $price, PaymentEditor $editor): Response
    {
        $editor->removePrice($price);

        return response()->noContent();
    }
}
