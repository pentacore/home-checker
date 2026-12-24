<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\User;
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
     *     auth: mixed,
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
            'auth' => [
                'user' => $this->signedIn($request),
            ],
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
