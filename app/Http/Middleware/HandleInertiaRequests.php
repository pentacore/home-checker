<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Auth\SignInMark;
use App\Households\MemberNotice;
use App\Models\User;
use App\Personal\PersonalShares;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use Inertia\Middleware;
use Override;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that's loaded on the first page visit.
     *
     * @see https://inertiajs.com/server-side-setup#root-template
     *
     * @var string
     */
    #[Override]
    protected $rootView = 'app';

    /**
     * Determines the current asset version.
     *
     * @see https://inertiajs.com/asset-versioning
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @see https://inertiajs.com/shared-data
     *
     * @return array<string, mixed>
     *
     * @typefinder-return array{
     *     name: mixed,
     *     version: ?string,
     *     auth: mixed,
     *     signInMark: string,
     *     notices: list<array{id: int, kind: string, by: ?string, created_at: string}>,
     *     sharedWithMe: bool,
     *     sidebarOpen: bool,
     *     locale: string,
     *     translations: array<string, string>,
     * }
     */
    public function share(Request $request): array
    {
        return [
            ...parent::share($request),
            'name' => config('app.name'),
            // For those who are signed in: a guest has no use for it, and it tells what is open to attack.
            'version' => $request->user() instanceof User ? config()->string('app.version') : null,
            'auth' => [
                'user' => $this->signedIn($request),
            ],
            // Not sent when a page asks for some of its props only: what it has besides is still of the sign-in it was made for.
            'signInMark' => fn (): string => SignInMark::of($request),
            'notices' => fn (): array => $this->notices($request),
            // Whether anyone shares their personal page with the person, and nothing of who or what.
            'sharedWithMe' => fn (): bool => $this->isSharedWith($request),
            'locale' => App::getLocale(),
            'translations' => $this->translations(...),
            'sidebarOpen' => ! $request->hasCookie('sidebar_state') || $request->cookie('sidebar_state') === 'true',
        ];
    }

    /**
     * What every page may know of the signed-in person. Each field is named here, so that a new column of the user or a
     * relation that happens to be loaded, the household with its members say, is never sent along.
     *
     * @return array{id: int, name: string, email: string, email_verified_at: string|null, locale: string, role: string}|null
     */
    private function signedIn(Request $request): ?array
    {
        $user = $request->user();

        return $user instanceof User ? [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'email_verified_at' => $user->email_verified_at?->toJSON(),
            'locale' => $user->locale,
            'role' => $user->role->value,
        ] : null;
    }

    /**
     * What others did to the account of the signed-in person that they have not dismissed, the first of them first.
     *
     * @return list<array{id: int, kind: string, by: string|null, created_at: string}>
     */
    private function notices(Request $request): array
    {
        $user = $request->user();

        return $user instanceof User ? array_values(MemberNotice::query()
            ->with('by:id,name')
            ->where('user_id', $user->id)
            ->whereNull('seen_at')
            ->orderBy('id')
            ->get()
            ->map(fn (MemberNotice $notice): array => [
                'id' => $notice->id,
                'kind' => $notice->kind->value,
                'by' => $notice->by?->name,
                'created_at' => $notice->created_at->toIso8601String(),
            ])->all()) : [];
    }

    private function isSharedWith(Request $request): bool
    {
        $user = $request->user();

        return $user instanceof User && PersonalShares::anyWith($user);
    }

    /**
     * The JSON translations of the current locale, keyed by their English text.
     *
     * @return array<string, string>
     */
    private function translations(): array
    {
        /** @var array<string, string> */
        return resolve('translator')->getLoader()->load(App::getLocale(), '*', '*');
    }
}
