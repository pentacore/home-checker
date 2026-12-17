<?php

declare(strict_types=1);

namespace App\Http\Controllers\Web\Settings;

use App\Api\TokenAbility;
use App\Api\TokenLifetime;
use App\Http\Controllers\Controller;
use App\Http\Requests\Settings\StoreApiTokenRequest;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Laravel\Sanctum\PersonalAccessToken;
use Pentacore\Typefinder\Attributes\TypefinderPage;

/**
 * Personal access tokens for the API and the MCP server. This is the one part of the app that exists only in the
 * UI: a token is what lets a client call the API, so it cannot be made through the API itself.
 */
final class ApiTokenController extends Controller
{
    #[TypefinderPage(
        component: 'settings/ApiTokens',
        props: [
            'tokens' => 'list<array{id: int, name: string, abilities: list<string>, created_at: string, last_used_at: ?string, expires_at: ?string, expired: bool}>',
            'abilities' => 'list<string>',
            'lifetimes' => 'list<string>',
        ],
    )]
    public function index(Request $request): Response
    {
        return Inertia::render('settings/ApiTokens', [
            'tokens' => $request->user()?->tokens()->latest('id')->get()->map(fn (PersonalAccessToken $token): array => [
                'id' => $token->id,
                'name' => $token->name,
                'abilities' => array_values($token->abilities ?? []),
                'created_at' => $token->created_at?->toIso8601String(),
                'last_used_at' => $token->last_used_at?->toIso8601String(),
                'expires_at' => $token->expires_at?->toIso8601String(),
                // Sanctum refuses a token from the moment its expiry has passed.
                'expired' => $token->expires_at?->isPast() ?? false,
            ])->all() ?? [],
            // Every ability a token can carry; `*` is not one of them.
            'abilities' => array_map(fn (TokenAbility $ability): string => $ability->value, TokenAbility::cases()),
            // How long a new token may work; the page selects TokenLifetime::DEFAULT.
            'lifetimes' => array_map(fn (TokenLifetime $lifetime): string => $lifetime->value, TokenLifetime::cases()),
        ]);
    }

    /**
     * Creates a token with exactly the chosen abilities and lifetime and flashes its plain text for the next response
     * only. Sanctum keeps just a hash of it, so it cannot be shown again.
     */
    public function store(StoreApiTokenRequest $request): RedirectResponse
    {
        /** @var list<string> $abilities */
        $abilities = array_values($request->validated('abilities'));
        $lifetime = TokenLifetime::from($request->string('expires_in')->toString());

        $token = $request->user()?->createToken(
            $request->string('name')->toString(),
            $abilities,
            $lifetime->expiresAt(CarbonImmutable::now()),
        );

        Inertia::flash('newToken', [
            'name' => $request->string('name')->toString(),
            'token' => $token?->plainTextToken,
        ]);

        return to_route('api-tokens.index');
    }

    /**
     * Revokes one of the signed-in user's own tokens; the id of anyone else's token is a 404.
     */
    public function destroy(Request $request, string $token): RedirectResponse
    {
        $request->user()?->tokens()->whereKey($token)->firstOrFail()->delete();

        return to_route('api-tokens.index');
    }
}
