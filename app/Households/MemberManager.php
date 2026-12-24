<?php

declare(strict_types=1);

namespace App\Households;

use App\Audit\Audit;
use App\Costs\ContributionKind;
use App\Costs\Exceptions\MonthCannotBePlanned;
use App\Costs\MonthKey;
use App\Costs\MonthStatus;
use App\Households\Exceptions\ContributionRefused;
use App\Households\Exceptions\MemberChangeRefused;
use App\Models\User;
use App\Money\Money;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Adds, changes, deactivates and reactivates the members of a household.
 *
 * Each change is one transaction that locks the household's row before anything else, reads the acting manager and the
 * member again under that lock and decides on what it finds: who may act, and who is the payer or the last manager, can
 * have changed since the request was let in. Whatever is refused leaves nothing behind. The member's row is locked next,
 * against a sign-in under way (`App\Auth\SignInStamp`), without blocking the audits that refer to it.
 *
 * A change that affects how the person signs in or what they may do is in the audit trail, without any secret, and the
 * person gets a notice of it. A change to what is so already writes nothing.
 *
 * Every method throws `AuthorizationException` when `$by` is no active manager any more, and `ModelNotFoundException` when
 * the member is not of their household.
 */
final readonly class MemberManager
{
    public function __construct(private ContributionEditor $contributions) {}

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
            [$household, $manager] = $this->lock($by);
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
            $this->record($manager, $member, MemberEvent::Added, [], ['name' => $name, 'email' => $email, 'locale' => $locale, 'role' => $role->value]);

            return $member;
        });
    }

    /**
     * Changes the name and language, those that are given. Neither gives access to anything, so it is in the audit trail
     * and there is no notice.
     */
    public function changeProfile(User $by, User $member, ?string $name = null, ?string $locale = null): User
    {
        return $this->change($by, $member, function (User $manager, User $current) use ($name, $locale): User {
            $current->fill(array_filter(['name' => $name, 'locale' => $locale], is_string(...)));
            [$old, $new] = $this->changes($current);

            if ($new !== []) {
                $current->save();
                Audit::record($current, 'updated', $old, $new);
            }

            return $current;
        });
    }

    /**
     * Changes the address a member signs in with, which stays verified, and their role.
     *
     * @throws MemberChangeRefused when yourself, the payer or the last active manager would become a contributor
     * @throws ValidationException when the email is taken
     */
    public function changeAccount(User $by, User $member, string $email, MemberRole $role): void
    {
        $this->change($by, $member, function (User $manager, User $current, Household $household) use ($email, $role): void {
            if ($role === MemberRole::Contributor && $current->isManager()) {
                $this->refuseIfNeeded($household, $manager, $current);
            }

            $current->forceFill(['email' => $this->freeEmail($email, $current), 'role' => $role]);
            [$old, $new] = $this->changes($current);

            if ($new === []) {
                return;
            }

            if (isset($old['email'])) {
                // Reset links are kept by address: one for the old address would work for whoever has it next.
                DB::table($this->resetTable())->where('email', $old['email'])->delete();
            }

            $current->save();
            $this->record($manager, $current, MemberEvent::AccountChanged, $old, $new);
        });
    }

    /**
     * Removes another member's two-factor login and passkeys, for someone who has lost their phone.
     *
     * @throws MemberChangeRefused for your own, which the security page removes
     */
    public function removeTwoFactor(User $by, User $member): void
    {
        $this->change($by, $member, function (User $manager, User $current): void {
            throw_if($current->is($manager), MemberChangeRefused::yourself());

            $passkeys = $current->passkeys()->count();
            $twoFactor = $current->two_factor_secret !== null;

            if ($passkeys === 0 && ! $twoFactor) {
                return;
            }

            $current->forceFill(['two_factor_secret' => null, 'two_factor_recovery_codes' => null, 'two_factor_confirmed_at' => null])->save();
            $current->passkeys()->delete();
            $this->record($manager, $current, MemberEvent::TwoFactorRemoved, ['two_factor' => $twoFactor, 'passkeys' => $passkeys], ['two_factor' => false, 'passkeys' => 0]);
        });
    }

    /**
     * Ends a member's contribution after the month `$lastMonth` is in, and their access at once: every way to sign in is
     * refused while they are deactivated, and what they are signed in with now (sessions, remember cookies, API tokens, a
     * reset link) never works again. Does nothing for someone deactivated already.
     *
     * @throws MemberChangeRefused for yourself, the payer, the last active manager, or a month before the latest closed one
     * @throws ContributionRefused when their transfer for a later month is received
     */
    public function deactivate(User $by, User $member, CarbonImmutable $lastMonth): void
    {
        $lastMonth = $lastMonth->startOfMonth();

        $this->change($by, $member, function (User $manager, User $current, Household $household) use ($lastMonth): void {
            if (! $current->isActive()) {
                return;
            }

            $this->refuseIfNeeded($household, $manager, $current);

            $closed = $household->costMonths()->where('status', MonthStatus::Closed)->max('month');
            throw_if(is_string($closed) && $lastMonth->toDateString() < CarbonImmutable::parse($closed)->toDateString(), MemberChangeRefused::lastMonthClosed());

            $this->contributions->end($current, $lastMonth);

            $current->tokens()->delete();
            Password::broker()->deleteToken($current);
            $current->setRememberToken(Str::random(60));

            // The revocation is an instant to the microsecond, read after the member's row was locked: see SignInStamp.
            $current->forceFill(['deactivated_at' => now(), 'sessions_revoked_at' => CarbonImmutable::now('UTC')])->save();

            $this->record($manager, $current, MemberEvent::Deactivated, ['active' => true], ['active' => false, 'last_month' => MonthKey::format($lastMonth)]);
        });
    }

    /**
     * Lets a deactivated member sign in again with what they know: the password, two-factor login and passkeys they had.
     * They contribute nothing until a contribution is set. Does nothing for someone who is active.
     */
    public function reactivate(User $by, User $member): void
    {
        $this->change($by, $member, function (User $manager, User $current): void {
            if ($current->isActive()) {
                return;
            }

            // One that a request under way made right after the deactivation.
            $current->tokens()->delete();
            $current->forceFill(['deactivated_at' => null])->save();
            $this->record($manager, $current, MemberEvent::Reactivated, ['active' => false], ['active' => true]);
        });
    }

    /**
     * Runs a change of a member under the locks, with the manager, the member and the household as they are now.
     *
     * @template TResult
     *
     * @param  Closure(User, User, Household): TResult  $change
     * @return TResult
     */
    private function change(User $by, User $member, Closure $change): mixed
    {
        return DB::transaction(function () use ($by, $member, $change): mixed {
            [$household, $manager] = $this->lock($by);
            $current = $household->members()->lock('for no key update')->findOrFail($member->id);

            return $change($manager, $current, $household);
        });
    }

    /**
     * The household, locked against every other change of its members and against a month that opens, and the acting
     * manager as they are now.
     *
     * @return array{Household, User}
     *
     * @throws AuthorizationException when they are not an active manager
     */
    private function lock(User $by): array
    {
        $household = Household::lockAgainstOpening((int) $by->household_id);
        $manager = $household->members()->findOrFail($by->id);

        throw_unless($manager->isManager() && $manager->isActive(), AuthorizationException::class, __('This part of the app is only for managers.'));

        return [$household, $manager];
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
        $email = Str::lower(mb_trim($email));
        $taken = User::query()->whereRaw('lower(email) = ?', [$email])->when($member, fn ($query, User $own) => $query->whereKeyNot($own->id))->exists();

        if ($taken) {
            throw ValidationException::withMessages(['email' => __('Someone else already has this email address.')]);
        }

        return $email;
    }

    /**
     * The columns about to be saved, before and after.
     *
     * @return array{array<string, mixed>, array<string, mixed>}
     */
    private function changes(User $member): array
    {
        $new = $member->getDirty();

        return [array_intersect_key($member->getRawOriginal(), $new), $new];
    }

    /**
     * @param  array<string, mixed>  $old
     * @param  array<string, mixed>  $new
     */
    private function record(User $manager, User $member, MemberEvent $event, array $old, array $new): void
    {
        Audit::record($member, $event->value, $old, $new);
        MemberNotice::query()->create(['user_id' => $member->id, 'by_user_id' => $manager->id, 'kind' => $event]);
    }

    private function resetTable(): string
    {
        return config()->string('auth.passwords.users.table');
    }
}
