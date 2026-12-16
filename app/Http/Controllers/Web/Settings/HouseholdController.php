<?php

declare(strict_types=1);

namespace App\Http\Controllers\Web\Settings;

use App\Http\Controllers\Controller;
use App\Http\Resources\HouseholdResource;
use App\Http\Resources\MemberIncomeResource;
use App\Http\Resources\MeResource;
use App\Models\User;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Pentacore\Typefinder\Attributes\TypefinderPage;

/**
 * The household settings page. It only reads: every change on the page is a call to the API from the browser, so
 * no capability exists only in the UI. The props are the API's own resources.
 */
final class HouseholdController extends Controller
{
    #[TypefinderPage(
        component: 'settings/Household',
        props: [
            'me' => MeResource::class,
            'household' => '?'.HouseholdResource::class,
            'memberIncomes' => 'list<array{member_id: int, incomes: list<MemberIncomeResource>}>',
        ],
    )]
    public function edit(Request $request): Response
    {
        $user = $request->user();
        $household = $user?->household()->with('members')->first();

        return Inertia::render('settings/Household', [
            'me' => MeResource::make($user),
            'household' => $household === null ? null : HouseholdResource::make($household),
            // One entry per member, the income in force from the latest `valid_from` first, as the API lists them.
            'memberIncomes' => $household?->members->sortBy('id')->values()->map(fn (User $member): array => [
                'member_id' => $member->id,
                'incomes' => $this->incomesOf($member, $request),
            ])->all() ?? [],
        ]);
    }

    /**
     * The member's incomes exactly as the API lists them, without the `data` wrapper: serialized through the
     * resource's own response, so the nested money is flat too.
     *
     * @return list<array<string, mixed>>
     */
    private function incomesOf(User $member, Request $request): array
    {
        $incomes = $member->incomes()->orderByDesc('valid_from')->orderByDesc('id')->get();

        return MemberIncomeResource::collection($incomes)->response($request)->getData(true)['data'];
    }
}
