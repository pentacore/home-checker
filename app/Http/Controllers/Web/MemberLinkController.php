<?php

declare(strict_types=1);

namespace App\Http\Controllers\Web;

use App\Households\MemberLink;
use App\Households\MemberLinks;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Pentacore\Typefinder\Attributes\TypefinderPage;
use SensitiveParameter;
use Symfony\Component\HttpFoundation\Response;

/**
 * The page a one-time link opens, where a member chooses their password. It is open to everyone: the link is what lets
 * them in, and it may be opened in a browser where someone else is signed in, who then stays signed in.
 *
 * A link that does not work gives one and the same page, a 410, whatever the reason and whether or not it ever existed.
 */
final class MemberLinkController extends Controller
{
    public function __construct(private readonly MemberLinks $links) {}

    #[TypefinderPage(
        component: 'auth/MemberLink',
        props: ['link' => '?array{token: string, email: string, passwordRules: string}'],
    )]
    public function show(Request $request, #[SensitiveParameter] string $token): Response
    {
        $link = $this->links->find($token);

        if (! $link instanceof MemberLink) {
            return $this->dead($request);
        }

        return Inertia::render('auth/MemberLink', ['link' => [
            'token' => $token,
            // So that they know what to log in with, and see whose password it is.
            'email' => $link->user->email,
            'passwordRules' => Password::defaults()->toPasswordRulesString(),
        ]])->toResponse($request);
    }

    /**
     * @throws ValidationException
     */
    public function store(Request $request, #[SensitiveParameter] string $token): Response
    {
        $link = $this->links->find($token);

        if (! $link instanceof MemberLink) {
            return $this->dead($request);
        }

        try {
            $password = $request->validate(['password' => ['required', 'string', 'confirmed']])['password'];
            $redeemed = $this->links->redeem($token, $password);
        } catch (ValidationException $validationException) {
            // The page sends no referrer, so "back" would be a guess.
            throw $validationException->redirectTo(route('member-links.show', $token));
        }

        if (! $redeemed) {
            return $this->dead($request);
        }

        return $this->leave($request, $link);
    }

    private function dead(Request $request): Response
    {
        return Inertia::render('auth/MemberLink', ['link' => null])->toResponse($request)->setStatusCode(410);
    }

    /**
     * On to the login page, or for someone else who is signed in here to where they were going. By a full load: the
     * document of a link has a referrer policy of its own, which would otherwise last and leave a later form without a
     * page to go back to.
     */
    private function leave(Request $request, MemberLink $link): Response
    {
        $visitor = $request->user();

        if ($visitor !== null && ! $visitor->is($link->user)) {
            Inertia::flash('toast', ['type' => 'success', 'message' => __('The password for :email is saved.', ['email' => $link->user->email])]);

            return Inertia::location(to_route('home'));
        }

        if ($visitor !== null) {
            // Their session was ended with the others. Done here, so that the message below is not lost with it.
            Auth::guard('web')->logoutCurrentDevice();
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }

        $request->session()->flash('status', __('Your password is saved. You can log in with it now.'));

        return Inertia::location(to_route('login'));
    }
}
