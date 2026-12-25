<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Personal;

use App\Http\Controllers\Controller;
use App\Http\Resources\PersonalMonthResource;
use App\Http\Resources\PersonalMonthSummaryResource;
use App\Http\Resources\SharedPagePaymentResource;
use App\Http\Resources\SharedPageResource;
use App\Http\Resources\SharedPaymentsResource;
use App\Personal\PersonalAccess;
use App\Personal\PersonalMonths;
use App\Personal\PersonalPaymentView;
use App\Personal\PersonalShares;
use App\Personal\SharedPayments;
use App\Personal\ShareLevel;
use Carbon\CarbonImmutable;
use Dedoc\Scramble\Attributes\Group;
use Dedoc\Scramble\Attributes\PathParameter;
use Dedoc\Scramble\Attributes\Response as ResponseDoc;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

#[Group('Shared Personal Pages', 'What others in the household share with the caller of their own pages. It can be read and never changed.')]
final class SharedController extends Controller
{
    /**
     * List Shared Personal Pages
     *
     * Returns who shares something of their personal page with the caller, by id and name, with what can be asked for in `views`: `payments`, and `months` for their months and those to come. It is private to the two of them, so do not pass it on. The token needs the `read` and `personal` abilities.
     */
    #[ResponseDoc(403, 'The token does not have both the `read` and the `personal` ability.', type: 'array{message: string}')]
    public function index(Request $request): AnonymousResourceCollection
    {
        return SharedPageResource::collection(PersonalShares::with($request->user()));
    }

    /**
     * List Shared Personal Payments
     *
     * Returns the payments someone shares with the caller. With `payments` alone in `views` they are in `payments`, each with its amount, how often it is paid and the next and last payment, beside `sum`, what falls due this month, which is null when an exchange rate cannot be had. With `months` in `views` too they are listed as the owner's own, without `shared`. It is private to the two of them, so do not pass it on. The token needs the `read` and `personal` abilities.
     */
    #[PathParameter('owner', 'The `owner_id` of someone who shares with the caller.', type: 'integer', example: 1)]
    #[ResponseDoc(403, 'The token does not have both the `read` and the `personal` ability.', type: 'array{message: string}')]
    #[ResponseDoc(404, 'Nobody with that id shares this with the caller.', type: 'array{message: string}')]
    public function payments(Request $request, int $owner): AnonymousResourceCollection|SharedPaymentsResource
    {
        $share = PersonalAccess::share($request->user(), $owner, ShareLevel::Picked);

        // Only the whole page gives the owner's own list. Anything less is `SharedPayments` and nothing else of them.
        return $share->level === ShareLevel::All
            ? SharedPagePaymentResource::collection(PersonalPaymentView::all($share->owner))
            : SharedPaymentsResource::make(SharedPayments::of($share->owner));
    }

    /**
     * List Shared Personal Months
     *
     * Returns the months of someone who shares their whole page with the caller, the latest first, each with its `status`, as the owner's own list. It is private to the two of them, so do not pass it on. The token needs the `read` and `personal` abilities.
     */
    #[PathParameter('owner', 'The `owner_id` of someone who shares with the caller.', type: 'integer', example: 1)]
    #[ResponseDoc(403, 'The token does not have both the `read` and the `personal` ability.', type: 'array{message: string}')]
    #[ResponseDoc(404, 'Nobody with that id shares this with the caller.', type: 'array{message: string}')]
    public function months(Request $request, int $owner): AnonymousResourceCollection
    {
        return PersonalMonthSummaryResource::collection(PersonalMonths::listed(PersonalAccess::shared($request->user(), $owner, ShareLevel::All)));
    }

    /**
     * Show Shared Personal Month
     *
     * Returns one month of someone who shares their whole page with the caller, `month` being `YYYY-MM`, in full and as the owner sees it. A null in `left`, `spread` or an amount means that it is not known, not that it is zero. It is private to the two of them, so do not pass it on. The token needs the `read` and `personal` abilities.
     */
    #[PathParameter('owner', 'The `owner_id` of someone who shares with the caller.', type: 'integer', example: 1)]
    #[PathParameter('month', 'The month as `YYYY-MM`.', example: '2026-12')]
    #[ResponseDoc(403, 'The token does not have both the `read` and the `personal` ability.', type: 'array{message: string}')]
    #[ResponseDoc(404, 'Nobody with that id shares this with the caller, or there is no such month.', type: 'array{message: string}')]
    public function month(Request $request, int $owner, CarbonImmutable $month): PersonalMonthResource
    {
        return PersonalMonthResource::make(PersonalMonths::showOrFail(PersonalAccess::shared($request->user(), $owner, ShareLevel::All), $month));
    }

    /**
     * List Shared Coming Personal Months
     *
     * Returns the 12 months after the current one of someone who shares their whole page with the caller, the nearest first, each in full and as the owner sees it. A null in `left`, `spread` or an amount means that it is not known, not that it is zero. It is private to the two of them, so do not pass it on. The token needs the `read` and `personal` abilities.
     */
    #[PathParameter('owner', 'The `owner_id` of someone who shares with the caller.', type: 'integer', example: 1)]
    #[ResponseDoc(403, 'The token does not have both the `read` and the `personal` ability.', type: 'array{message: string}')]
    #[ResponseDoc(404, 'Nobody with that id shares this with the caller.', type: 'array{message: string}')]
    public function coming(Request $request, int $owner): AnonymousResourceCollection
    {
        return PersonalMonthResource::collection(PersonalMonths::coming(PersonalAccess::shared($request->user(), $owner, ShareLevel::All)));
    }
}
