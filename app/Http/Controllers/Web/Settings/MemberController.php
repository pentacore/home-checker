<?php

declare(strict_types=1);

namespace App\Http\Controllers\Web\Settings;

use App\Costs\ContributionKind;
use App\Costs\Exceptions\MonthCannotBePlanned;
use App\Costs\MonthKey;
use App\Costs\MonthStatus;
use App\Households\Exceptions\ContributionRefused;
use App\Households\Exceptions\MemberChangeRefused;
use App\Households\Household;
use App\Households\MemberContribution;
use App\Households\MemberLinks;
use App\Households\MemberManager;
use App\Households\MemberRole;
use App\Http\Controllers\Controller;
use App\Http\Middleware\RememberInterruptedChange;
use App\Http\Requests\Settings\DeactivateMemberRequest;
use App\Http\Requests\Settings\StoreMemberRequest;
use App\Http\Requests\Settings\UpdateMemberAccountRequest;
use App\Http\Resources\MemberContributionResource;
use App\Models\User;
use App\Money\AmountTooLarge;
use App\Money\Money;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Pentacore\Typefinder\Attributes\TypefinderPage;
use SensitiveParameter;

/**
 * The members of the household, for its managers. Who can sign in, and as what, is decided here and nowhere in the API,
 * with the password confirmed. The page saves contributions through the API.
 *
 * Who may do what is decided in `MemberManager` and `MemberLinks`; a refusal comes back as an error of the form.
 */
final class MemberController extends Controller
{
    public function __construct(private readonly MemberManager $members, private readonly MemberLinks $links) {}

    /**
     * The active members first. `contribution` is in force this month (null when nothing was ever chosen), `planned` are the
     * later ones in order, and `income_from` is the first day the member has an income. `latestLastMonth` is the latest month a
     * deactivated member can contribute to.
     */
    #[TypefinderPage(
        component: 'settings/Members',
        props: [
            'members' => 'list<array{id: int, name: string, email: string, locale: string, role: '.MemberRole::class.', active: bool, deactivated_at: ?string, is_you: bool, is_payer: bool, has_two_factor: bool, contribution: ?'.MemberContributionResource::class.', planned: list<'.MemberContributionResource::class.'>, income_from: ?string}>',
            'currentMonth' => 'string',
            'latestClosedMonth' => '?string',
            'latestLastMonth' => 'string',
            'baseCurrency' => 'string',
        ],
    )]
    public function index(Request $request): Response
    {
        $household = $request->user()->householdOrFail();

        if (RememberInterruptedChange::pull($request)) {
            Inertia::flash('notSaved', true);
        }

        $closed = $household->costMonths()->where('status', MonthStatus::Closed)->max('month');

        return Inertia::render('settings/Members', [
            'members' => $this->rows($request, $household),
            'currentMonth' => MonthKey::format(CarbonImmutable::now()),
            'latestClosedMonth' => is_string($closed) ? MonthKey::format(CarbonImmutable::parse($closed)) : null,
            'latestLastMonth' => MonthKey::format(MemberManager::latestLastMonth($household)),
            'baseCurrency' => $household->base_currency,
        ]);
    }

    /**
     * Adds a member and shows the link with which they choose their password. Without the link nobody is added.
     */
    public function store(StoreMemberRequest $request): RedirectResponse
    {
        $by = $request->user();
        $currency = $by->householdOrFail()->base_currency;
        $money = fn (string $field): ?Money => $request->filled($field) ? Money::of($request->integer($field), $currency) : null;

        return $this->change(fn () => DB::transaction(function () use ($request, $by, $money): void {
            $member = $this->members->add(
                $by,
                $request->string('name')->toString(),
                $request->string('email')->toString(),
                $request->string('locale')->toString(),
                MemberRole::from($request->string('role')->toString()),
                ContributionKind::from($request->string('kind')->toString()),
                MonthKey::parse($request->string('month')->toString()),
                $money('amount_minor'),
                $money('income_minor'),
            );

            $this->showOnce($member, $this->links->create($by, $member, tell: false));
        }));
    }

    /**
     * Changes the name, the language, the email and the role: all of them or, when one is refused, none.
     */
    public function account(UpdateMemberAccountRequest $request, User $member): RedirectResponse
    {
        return $this->change(fn () => $this->members->changeAccount(
            $request->user(),
            $member,
            $request->string('email')->toString(),
            MemberRole::from($request->string('role')->toString()),
            $request->string('name')->toString(),
            $request->string('locale')->toString(),
        ));
    }

    /**
     * Makes a new one-time link in place of an earlier one and shows it.
     */
    public function link(Request $request, User $member): RedirectResponse
    {
        return $this->change(fn () => $this->showOnce($member, $this->links->create($request->user(), $member)));
    }

    public function removeTwoFactor(Request $request, User $member): RedirectResponse
    {
        return $this->change(
            fn () => $this->members->removeTwoFactor($request->user(), $member),
            __(':name logs in with only the password now.', ['name' => $member->name]),
        );
    }

    public function deactivate(DeactivateMemberRequest $request, User $member): RedirectResponse
    {
        return $this->change(
            fn () => $this->members->deactivate($request->user(), $member, MonthKey::parse($request->string('last_month')->toString())),
            __(':name is deactivated.', ['name' => $member->name]),
        );
    }

    public function reactivate(Request $request, User $member): RedirectResponse
    {
        return $this->change(
            fn () => $this->members->reactivate($request->user(), $member),
            __(':name can log in again. Choose what they contribute.', ['name' => $member->name]),
        );
    }

    /**
     * Makes the change and goes back to the page, with the reason as the error `member` when it is refused. A second error,
     * `income`, says that an income would mend it.
     *
     * @param  Closure(): mixed  $change
     *
     * @throws ValidationException
     */
    private function change(Closure $change, ?string $done = null): RedirectResponse
    {
        try {
            $change();
        } catch (MemberChangeRefused|ContributionRefused|MonthCannotBePlanned|AmountTooLarge $refused) {
            $errors = $refused instanceof ContributionRefused || $refused instanceof MonthCannotBePlanned ? $refused->errors : [];

            throw ValidationException::withMessages(['member' => $refused->getMessage(), ...$errors])->redirectTo(route('member-settings.index'));
        } catch (ValidationException $invalid) {
            throw $invalid->redirectTo(route('member-settings.index'));
        }

        if ($done !== null) {
            Inertia::flash('toast', ['type' => 'success', 'message' => $done]);
        }

        return to_route('member-settings.index');
    }

    /**
     * Flashes the link for the next response only, as a new API token: the database has a hash of it, so it cannot be shown
     * again, and Inertia keeps flash data out of the props and the history of the browser.
     */
    private function showOnce(User $member, #[SensitiveParameter] string $token): void
    {
        Inertia::flash('memberLink', [
            'name' => $member->name,
            'url' => route('member-links.show', $token),
            'days' => MemberLinks::DAYS_VALID,
        ]);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function rows(Request $request, Household $household): array
    {
        $month = CarbonImmutable::now()->startOfMonth();

        return array_values($household->members()
            ->with(['contributions' => fn ($contributions) => $contributions->orderBy('valid_from')])
            ->withCount('passkeys')
            ->withMin('incomes', 'valid_from')
            ->orderByRaw('deactivated_at is not null')
            ->orderBy('id')
            ->get()
            ->map(function (User $member) use ($request, $household, $month): array {
                [$begun, $planned] = $member->contributions->partition(fn (MemberContribution $version): bool => $version->valid_from <= $month);
                $current = $begun->last();
                $incomeFrom = $member->getAttribute('incomes_min_valid_from');

                return [
                    'id' => $member->id,
                    'name' => $member->name,
                    'email' => $member->email,
                    'locale' => $member->locale,
                    'role' => $member->role->value,
                    'active' => $member->isActive(),
                    'deactivated_at' => $member->deactivated_at?->toIso8601String(),
                    'is_you' => $member->is($request->user()),
                    'is_payer' => $member->id === $household->payer_id,
                    'has_two_factor' => $member->two_factor_secret !== null || $member->getAttribute('passkeys_count') > 0,
                    'contribution' => $current === null ? null : MemberContributionResource::make($current)->response($request)->getData(true)['data'],
                    'planned' => MemberContributionResource::collection($planned->values())->response($request)->getData(true)['data'],
                    'income_from' => is_string($incomeFrom) ? $incomeFrom : null,
                ];
            })
            ->all());
    }
}
