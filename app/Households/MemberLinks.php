<?php

declare(strict_types=1);

namespace App\Households;

use App\Audit\Audit;
use App\Auth\PasswordResetLinks;
use App\Concerns\PasswordValidationRules;
use App\Households\Exceptions\MemberChangeRefused;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use SensitiveParameter;

/**
 * One-time links with which a member chooses their own password: when they are new, or have forgotten it. There may be no
 * mail server, so a manager hands the link over. Whoever has it can use it, so it works once, for a week at most, and only
 * until a newer one is made, the member changes their password in another way (`User::booted`) or is deactivated, or the
 * one who made it is no active manager any more.
 */
final readonly class MemberLinks
{
    use PasswordValidationRules;

    public const int DAYS_VALID = 7;

    public function __construct(private MemberChanges $changes) {}

    /**
     * Makes a link for a member, in place of an earlier one, and returns its token, which is stored nowhere. The password
     * they have works until the link is used.
     *
     * @param  bool  $tell  False for someone who is being added: the notice of that is enough.
     *
     * @throws AuthorizationException when `$by` is no active manager any more
     * @throws ModelNotFoundException when the member is not of their household
     * @throws MemberChangeRefused for yourself, who has the security page, and for a deactivated member
     */
    public function create(User $by, User $member, bool $tell = true): string
    {
        return $this->changes->run($by, $member, function (User $manager, User $current) use ($tell): string {
            throw_if($current->is($manager), MemberChangeRefused::yourself());
            throw_unless($current->isActive(), MemberChangeRefused::deactivated());

            $token = Str::random(64);

            self::forget($current);
            MemberLink::query()->create([
                'user_id' => $current->id,
                'token_hash' => MemberLink::hash($token),
                'created_by' => $manager->id,
                'expires_at' => now()->addDays(self::DAYS_VALID),
            ]);
            $this->changes->record($manager, $current, MemberEvent::LinkCreated, tell: $tell);

            return $token;
        });
    }

    /**
     * The link of a token, or null when it does not work, whatever the reason.
     */
    public function find(#[SensitiveParameter] string $token): ?MemberLink
    {
        return MemberLink::query()->usable($token)->first();
    }

    /**
     * Sets the password of the link's person and ends the link, every session and remember cookie of theirs and any
     * password reset under way. It signs nobody in: they log in with the new password, and two-factor login still applies.
     *
     * @return bool False when the link does not work (any more); nothing is changed then.
     *
     * @throws ValidationException when the password is not good enough; the link goes on working
     */
    public function redeem(#[SensitiveParameter] string $token, #[SensitiveParameter] string $password): bool
    {
        $link = $this->find($token);

        if (! $link instanceof MemberLink) {
            return false;
        }

        // Before the locks, since the rules may ask a service on the internet. The form compares the confirmation.
        Validator::make(['password' => $password, 'password_confirmation' => $password], ['password' => $this->passwordRules()])->validate();

        $householdId = (int) $link->user->household_id;

        return DB::transaction(function () use ($householdId, $link, $token, $password): bool {
            // The household first, as in every change of a member, or the audit's own lock on it could deadlock with one. The
            // shared lock is enough to wait for them; two uses of a link are put in order by the member's row.
            Household::lockBeforeMonths($householdId);
            $member = User::query()->whereKey($link->user_id)->where('household_id', $householdId)->lock('for no key update')->first();

            // The link may have been used or replaced, or the member deactivated, while this waited.
            if (! $member instanceof User || ! MemberLink::query()->usable($token)->lockForUpdate()->first() instanceof MemberLink) {
                return false;
            }

            $member->setRememberToken(Str::random(60));
            // The revocation is an instant to the microsecond, read after the member's row was locked: see SignInStamp.
            $member->forceFill(['password' => $password, 'sessions_revoked_at' => CarbonImmutable::now('UTC')])->save();
            PasswordResetLinks::forget($member->email);
            self::forget($member);

            // By whoever is signed in where the link was opened, if anyone: that need not be the person it is for.
            Audit::record($member, MemberEvent::LinkUsed->value);

            return true;
        });
    }

    /**
     * Ends the link of a member, if they have one.
     */
    public static function forget(User $member): void
    {
        MemberLink::query()->where('user_id', $member->id)->delete();
    }

    /**
     * Ends the links that someone made for others, when they may not make any more: they may still know them.
     */
    public static function forgetMadeBy(User $manager): void
    {
        MemberLink::query()->where('created_by', $manager->id)->delete();
    }
}
