<?php

declare(strict_types=1);

namespace App\Http\Controllers\Web;

use App\Costs\MonthKey;
use App\Http\Controllers\Controller;
use App\Http\Resources\PersonalMonthResource;
use App\Http\Resources\PersonalMonthSummaryResource;
use App\Http\Resources\PersonalPaymentResource;
use App\Http\Resources\PersonalPayResource;
use App\Http\Resources\PersonalShareResource;
use App\Http\Resources\SharedPagePaymentResource;
use App\Http\Resources\SharedPageResource;
use App\Http\Resources\SharedPaymentsResource;
use App\Models\User;
use App\Personal\PersonalAccess;
use App\Personal\PersonalMonths;
use App\Personal\PersonalPaymentView;
use App\Personal\PersonalShares;
use App\Personal\SharedPayments;
use App\Personal\ShareLevel;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Inertia\Inertia;
use Inertia\Response;
use Pentacore\Typefinder\Attributes\TypefinderPage;

/**
 * The personal pages: the caller's own months and payments, and what others share with them. They only read; every change on
 * them is a call to the API from the browser. The props are the API's own resources, and never a user.
 *
 * What is someone else's is looked up through `PersonalAccess` alone, on every request.
 */
final class PersonalController extends Controller
{
    /**
     * A month of the caller's own, the current one when none is given. `month` is null until they have started, and then
     * nothing is stored by looking. `months` are those there is a page for, the latest first, and `coming` the 12 to come,
     * which go with the current month alone.
     */
    #[TypefinderPage(
        component: 'personal/Month',
        props: [
            'month' => '?'.PersonalMonthResource::class,
            'months' => 'list<'.PersonalMonthSummaryResource::class.'>',
            'coming' => 'list<'.PersonalMonthResource::class.'>',
            'currentMonth' => 'string',
            'readOnly' => 'bool',
            'owner' => '?array{id: int, name: string}',
        ],
    )]
    public function month(Request $request, ?CarbonImmutable $month = null): Response
    {
        return $this->monthOf($request, $request->user(), $month, readOnly: false);
    }

    /**
     * The caller's own payments and pay, and how much each of the others may see.
     */
    #[TypefinderPage(
        component: 'personal/Payments',
        props: [
            'payments' => 'list<'.PersonalPaymentResource::class.'>|list<'.SharedPagePaymentResource::class.'>',
            'pays' => 'list<'.PersonalPayResource::class.'>',
            'shares' => 'list<'.PersonalShareResource::class.'>',
            'isPayer' => 'bool',
            'currentMonth' => 'string',
            'baseCurrency' => 'string',
            'readOnly' => 'bool',
            'owner' => '?array{id: int, name: string}',
        ],
    )]
    public function payments(Request $request): Response
    {
        $owner = $request->user();
        $household = $owner->householdOrFail();

        return Inertia::render('personal/Payments', [
            'payments' => $this->data(PersonalPaymentResource::collection(PersonalPaymentView::all($owner)), $request),
            'pays' => $this->data(PersonalPayResource::collection($owner->personalPays()->orderByDesc('valid_from')->get()), $request),
            'shares' => $this->data(PersonalShareResource::collection(PersonalShares::levels($owner)), $request),
            'isPayer' => $household->payer_id === $owner->id,
            'currentMonth' => MonthKey::format(CarbonImmutable::now()),
            'baseCurrency' => $household->base_currency,
            'readOnly' => false,
            'owner' => null,
        ]);
    }

    /**
     * Who shares with the caller, and what there is to see of each.
     */
    #[TypefinderPage(
        component: 'personal/Shared',
        props: ['people' => 'list<'.SharedPageResource::class.'>'],
    )]
    public function shared(Request $request): Response
    {
        return Inertia::render('personal/Shared', [
            'people' => $this->data(SharedPageResource::collection(PersonalShares::with($request->user())), $request),
        ]);
    }

    /**
     * The payments someone shares with the caller. Only the whole page gives the owner's own list, without the pay and what
     * they share with others; anything less is `SharedPayments` and nothing else of them.
     */
    #[TypefinderPage(
        component: 'personal/SharedPayments',
        props: [
            'owner' => 'array{id: int, name: string}',
            'shared' => SharedPaymentsResource::class,
            'currentMonth' => 'string',
        ],
    )]
    public function sharedPayments(Request $request, int $owner): Response
    {
        $share = PersonalAccess::share($request->user(), $owner, ShareLevel::Picked);
        $currentMonth = MonthKey::format(CarbonImmutable::now());

        if ($share->level !== ShareLevel::All) {
            return Inertia::render('personal/SharedPayments', [
                'owner' => $this->nameOf($share->owner),
                'shared' => SharedPaymentsResource::make(SharedPayments::of($share->owner)),
                'currentMonth' => $currentMonth,
            ]);
        }

        return Inertia::render('personal/Payments', [
            'payments' => $this->data(SharedPagePaymentResource::collection(PersonalPaymentView::all($share->owner)), $request),
            'pays' => [],
            'shares' => [],
            'isPayer' => false,
            'currentMonth' => $currentMonth,
            'baseCurrency' => $share->owner->householdOrFail()->base_currency,
            'readOnly' => true,
            'owner' => $this->nameOf($share->owner),
        ]);
    }

    /**
     * A month of someone who shares their whole page with the caller, as they see it themselves.
     */
    public function sharedMonth(Request $request, int $owner, ?CarbonImmutable $month = null): Response
    {
        return $this->monthOf($request, PersonalAccess::shared($request->user(), $owner, ShareLevel::All), $month, readOnly: true);
    }

    private function monthOf(Request $request, User $owner, ?CarbonImmutable $month, bool $readOnly): Response
    {
        // Someone outside a household has no such page.
        $owner->householdOrFail();

        $current = CarbonImmutable::now()->startOfMonth();
        $isCurrent = ! $month instanceof CarbonImmutable || $month->isSameMonth($current);
        $started = $owner->personalMonths()->exists();

        abort_if(! $started && ! $isCurrent, 404);

        return Inertia::render('personal/Month', [
            'month' => $started ? PersonalMonthResource::make(PersonalMonths::showOrFail($owner, $month ?? $current)) : null,
            'months' => $started ? $this->data(PersonalMonthSummaryResource::collection(PersonalMonths::listed($owner)), $request) : [],
            'coming' => $started && $isCurrent ? $this->data(PersonalMonthResource::collection(PersonalMonths::coming($owner)), $request) : [],
            'currentMonth' => MonthKey::format($current),
            'readOnly' => $readOnly,
            'owner' => $readOnly ? $this->nameOf($owner) : null,
        ]);
    }

    /**
     * All a page may know of someone who shares, besides what they share.
     *
     * @return array{id: int, name: string}
     */
    private function nameOf(User $owner): array
    {
        return ['id' => $owner->id, 'name' => $owner->name];
    }

    /**
     * What the API answers with in `data`.
     *
     * @return array<mixed>
     */
    private function data(JsonResource $resource, Request $request): array
    {
        return $resource->response($request)->getData(true)['data'];
    }
}
