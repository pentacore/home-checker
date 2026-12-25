<?php

declare(strict_types=1);

namespace App\Households;

use App\Audit\Audit;
use App\Auth\EmailAddress;
use App\Auth\PasswordResetLinks;
use App\Costs\ContributionKind;
use App\Costs\Exceptions\MonthCannotBePlanned;
use App\Costs\MonthKey;
use App\Costs\MonthStatus;
use App\Households\Exceptions\ContributionRefused;
use App\Households\Exceptions\MemberChangeRefused;
use App\Models\User;
use App\Money\Money;
use App\Personal\PersonalShares;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Adds, changes, deactivates and reactivates the members of a household.
 *
 * Each change is one transaction under the locks of `MemberChanges`, which decides on the household, the acting manager
 * and the member as they are then. Whatever is refused leaves nothing behind.
 *
 * A change that affects how the person signs in or what they may do is in the audit trail, without any secret, and the
 * person gets a notice of it. A change to what is so already writes nothing.
 *
 * Every method throws `AuthorizationException` when `$by` is no active manager any more, and `ModelNotFoundException` when
 * the member is not of their household.
 */
final readonly class MemberManager
{
    public function __construct(private ContributionEditor $contributions, private MemberChanges $changes) {}

    /**
     * Adds a member who contributes from the month `$from` is in. Their password is random and shown to nobody.
     *
     * @param  Money|null  $amount  Per month, for a `fixed` contribution and no other.
     * @param  Money|null  $income  An income from the same month, with a `share` only.
     *
     * @throws ValidationException when the email is taken
     * @throws ContributionRefused|MonthCannotBePlanned when they cannot contribute like that; nobody is added then
     */
    public function add(User $by, string $name, string $email, string $locale, MemberRole $role, ContributionKind $kind, CarbonImmutable $from, ?Money $amount, ?Money $income): User
    {
        return DB::transaction(function () use ($by, $name, $email, $locale, $role, $kind, $from, $amount, $income): User {
            [$household, $manager] = $this->changes->lock($by);
            $email = $this->freeEmail($email);

            $member = new User([
                'name' => $name,
                'email' => $email,
                'locale' => $locale,
                'password' => Str::random(64),
                'household_id' => $household->id,
            ]);
            // A manager vouches for the address, as the command on the server does.
            $member->forceFill(['role' => $role, 'email_verified_at' => now()])->save();

            $this->contributions->set($member, $from, $kind, $amount, $income);
            $this->changes->record($manager, $member, MemberEvent::Added, [], ['name' => $name, 'email' => $email, 'locale' => $locale, 'role' => $role->value]);

            return $member;
        });
    }

    /**
     * Changes the name and language, those that are given. Neither gives access to anything, so it is in the audit trail
     * and there is no notice.
     */
    public function changeProfile(User $by, User $member, ?string $name = null, ?string $locale = null): User
    {
        return $this->changes->run($by, $member, function (User $manager, User $current) use ($name, $locale): User {
            $current->fill(array_filter(['name' => $name, 'locale' => $locale], is_string(...)));
            [$old, $new] = $this->dirty($current);

            if ($new !== []) {
                $current->save();
                Audit::record($current, 'updated', $old, $new);
            }

            return $current;
        });
    }

    /**
     * Changes the address a member signs in with, which stays verified, and their role; and in the same go the name and
     * language, those that are given. What `changeProfile` changes has the same trace here, and no notice.
     *
     * @throws MemberChangeRefused when yourself, the payer or the last active manager would become a contributor
     * @throws ValidationException when the email is taken
     */
    public function changeAccount(User $by, User $member, string $email, MemberRole $role, ?string $name = null, ?string $locale = null): void
    {
        $this->changes->run($by, $member, function (User $manager, User $current, Household $household) use ($email, $role, $name, $locale): void {
            if ($role === MemberRole::Contributor && $current->isManager()) {
                $this->refuseIfNeeded($household, $manager, $current);
            }

            $current->fill(array_filter(['name' => $name, 'locale' => $locale], is_string(...)));
            [$oldProfile, $newProfile] = $this->dirty($current);
            $current->forceFill(['email' => $this->freeEmail($email, $current), 'role' => $role]);
            [$old, $new] = $this->dirty($current);
            [$old, $new] = [array_diff_key($old, $newProfile), array_diff_key($new, $newProfile)];

            $current->save();

            if ($newProfile !== []) {
                Audit::record($current, 'updated', $oldProfile, $newProfile);
            }

            if ($new === []) {
                return;
            }

            if (! $current->isManager()) {
                MemberLinks::forgetMadeBy($current);
            }

            $this->changes->record($manager, $current, MemberEvent::AccountChanged, $old, $new);
        });
    }

    /**
     * Removes another member's two-factor login and passkeys, for someone who has lost their phone.
     *
     * @throws MemberChangeRefused for your own, which the security page removes
     */
    public function removeTwoFactor(User $by, User $member): void
    {
        $this->changes->run($by, $member, function (User $manager, User $current): void {
            throw_if($current->is($manager), MemberChangeRefused::yourself());

            $passkeys = $current->passkeys()->count();
            $twoFactor = $current->two_factor_secret !== null;

            if ($passkeys === 0 && ! $twoFactor) {
                return;
            }

            $current->forceFill(['two_factor_secret' => null, 'two_factor_recovery_codes' => null, 'two_factor_confirmed_at' => null])->save();
            $current->passkeys()->delete();
            $this->changes->record($manager, $current, MemberEvent::TwoFactorRemoved, ['two_factor' => $twoFactor, 'passkeys' => $passkeys], ['two_factor' => false, 'passkeys' => 0]);
        });
    }

    /**
     * Ends a member's contribution after the month `$lastMonth` is in, and their access at once: every way to sign in is
     * refused while they are deactivated, and what they are signed in with now (sessions, remember cookies, API tokens, a
     * reset or one-time link) never works again. What they share and what is shared with them ends too; the history does not
     * mention it. Does nothing for someone deactivated already.
     *
     * @throws MemberChangeRefused for yourself, the payer, the last active manager, or a month before the latest closed one
     * @throws ContributionRefused when a transfer that it changes, theirs or that of someone on a share, is received for a later month
     * @throws ValidationException when the last month is after `latestLastMonth()`
     */
    public function deactivate(User $by, User $member, CarbonImmutable $lastMonth): void
    {
        $lastMonth = $lastMonth->startOfMonth();

        $this->changes->run($by, $member, function (User $manager, User $current, Household $household) use ($lastMonth): void {
            if (! $current->isActive()) {
                return;
            }

            $this->refuseIfNeeded($household, $manager, $current);

            $latest = self::latestLastMonth($household);

            if ($lastMonth->greaterThan($latest)) {
                // The field of the form the month is typed in.
                throw ValidationException::withMessages(['last_month' => __('The last contributing month cannot be after :month.', ['month' => MonthKey::format($latest)])]);
            }

            $closed = $household->costMonths()->where('status', MonthStatus::Closed)->max('month');
            throw_if(is_string($closed) && $lastMonth->toDateString() < CarbonImmutable::parse($closed)->toDateString(), MemberChangeRefused::lastMonthClosed());

            $this->contributions->end($current, $lastMonth);

            $current->tokens()->delete();
            PasswordResetLinks::forget($current->email);
            MemberLinks::forget($current);
            MemberLinks::forgetMadeBy($current);
            PersonalShares::forget($current);
            $current->setRememberToken(Str::random(60));

            // The revocation is an instant to the microsecond, read after the member's row was locked: see SignInStamp.
            $current->forceFill(['deactivated_at' => now(), 'sessions_revoked_at' => CarbonImmutable::now('UTC')])->save();

            $this->changes->record($manager, $current, MemberEvent::Deactivated, ['active' => true], ['active' => false, 'last_month' => MonthKey::format($lastMonth)]);
        });
    }

    /**
     * Lets a deactivated member sign in again with what they know: the password, two-factor login and passkeys they had.
     * They contribute nothing until a contribution is set. Does nothing for someone who is active.
     */
    public function reactivate(User $by, User $member): void
    {
        $this->changes->run($by, $member, function (User $manager, User $current): void {
            if ($current->isActive()) {
                return;
            }

            // What a request that was under way at the deactivation can have made right after it: an API token, a reset link
            // or one-time link, or the remember token that a sign-in writes for someone who had none.
            $current->tokens()->delete();
            PasswordResetLinks::forget($current->email);
            MemberLinks::forget($current);
            $current->setRememberToken(Str::random(60));
            $current->forceFill(['deactivated_at' => null])->save();
            $this->changes->record($manager, $current, MemberEvent::Reactivated, ['active' => false], ['active' => true]);
        });
    }

    /**
     * The latest month that can be the last one someone contributes to: this month, or the latest stored one if that is
     * later. A month mistyped as years ahead would keep them in the forecast until then.
     */
    public static function latestLastMonth(Household $household): CarbonImmutable
    {
        $current = CarbonImmutable::now()->startOfMonth();
        $stored = $household->costMonths()->max('month');

        return is_string($stored) ? $current->max(CarbonImmutable::parse($stored)) : $current;
    }

    /**
     * Refuses to take a member's role or access when the household or the acting manager would be left without. The
     * household's lock is held, so what is counted here cannot change.
     */
    private function refuseIfNeeded(Household $household, User $manager, User $member): void
    {
        $managers = $household->members()->where('role', MemberRole::Manager)->whereNull('deactivated_at')->pluck('id');

        // First the one the acting manager can do least about: with nobody else to ask, "ask another manager" is no help.
        throw_if($managers->all() === [$member->id], MemberChangeRefused::lastManager());
        throw_if($member->is($manager), MemberChangeRefused::yourself());
        throw_if($household->payer_id === $member->id, MemberChangeRefused::payer());
    }

    /**
     * The address as it is stored, in lower case as the sign-in looks it up.
     *
     * @throws ValidationException when someone else has it, in this household or another
     */
    private function freeEmail(string $email, ?User $member = null): string
    {
        if (EmailAddress::isTaken($email, $member)) {
            throw ValidationException::withMessages(['email' => __('Someone else already has this email address.')]);
        }

        return EmailAddress::normalize($email);
    }

    /**
     * The columns about to be saved, before and after.
     *
     * @return array{array<string, mixed>, array<string, mixed>}
     */
    private function dirty(User $member): array
    {
        $new = $member->getDirty();

        return [array_intersect_key($member->getRawOriginal(), $new), $new];
    }
}
