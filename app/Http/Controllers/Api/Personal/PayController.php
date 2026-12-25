<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Personal;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Personal\StorePersonalPayRequest;
use App\Http\Resources\PersonalPayResource;
use App\Personal\PaymentEditor;
use App\Personal\PersonalPay;
use Dedoc\Scramble\Attributes\Group;
use Dedoc\Scramble\Attributes\PathParameter;
use Dedoc\Scramble\Attributes\Response as ResponseDoc;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;

#[Group('Personal Pay', "The caller's own pay after tax over time, which the household's split never uses. Private to the caller.")]
final class PayController extends Controller
{
    /**
     * List Personal Pay
     *
     * Returns the caller's own pay after tax over time, the latest `from` first; each is in force until the next one starts. It is empty when none is entered, and the months then go by the caller's income in the household. It is private to the token's owner and not the income the household splits by. The token needs the `read` and `personal` abilities.
     */
    #[ResponseDoc(403, 'The token does not have both the `read` and the `personal` ability.', type: 'array{message: string}')]
    public function index(Request $request): AnonymousResourceCollection
    {
        return PersonalPayResource::collection($request->user()->personalPays()->orderByDesc('valid_from')->get());
    }

    /**
     * Set Personal Pay
     *
     * Sets what the caller is paid after tax each month from a month on (`from`, `YYYY-MM`), in the household's base currency. One that starts in the same month is replaced (200), else one is added (201). It counts in the caller's own months only and never changes the household's split. It is private to the token's owner. The token needs the `create` and `personal` abilities.
     */
    #[ResponseDoc(403, 'The token does not have both the `create` and the `personal` ability.', type: 'array{message: string}')]
    #[ResponseDoc(404, 'The signed-in person belongs to no household.', type: 'array{message: string}')]
    #[ResponseDoc(422, "A field is not valid, or the currency is not the household's.", type: 'array{message: string, errors?: array<string, list<string>>}')]
    public function store(StorePersonalPayRequest $request, PaymentEditor $editor): JsonResponse
    {
        $pay = $editor->setPay($request->user(), $request->amount(), $request->from());

        return PersonalPayResource::make($pay)->response()->setStatusCode($pay->wasRecentlyCreated ? 201 : 200);
    }

    /**
     * Delete Personal Pay
     *
     * Deletes a pay of the caller's own, so that the one before it applies from its month on, or the income in the household when there is none. Closed months keep what they froze. It is private to the token's owner. The token needs the `delete` and `personal` abilities.
     */
    #[PathParameter('pay', "The id of one of the caller's own pays.", type: 'string', format: 'uuid', example: '01942f1e-7c1b-7000-8000-000000000000')]
    #[ResponseDoc(403, 'The token does not have both the `delete` and the `personal` ability.', type: 'array{message: string}')]
    #[ResponseDoc(404, "The pay is not one of the caller's.", type: 'array{message: string}')]
    public function destroy(PersonalPay $pay, PaymentEditor $editor): Response
    {
        $editor->removePay($pay);

        return response()->noContent();
    }
}
