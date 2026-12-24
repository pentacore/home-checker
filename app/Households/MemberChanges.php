<?php

declare(strict_types=1);

namespace App\Households;

use App\Audit\Audit;
use App\Models\User;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

/**
 * The frame of every change a manager makes to a member (`MemberManager`, `MemberLinks`): the locks, who may act, and
 * the trace it leaves.
 *
 * The household's row is locked before anything else, and the acting manager and the member are read again under that
 * lock: who may act, and who is the payer or the last manager, can have changed since the request was let in. The member's
 * row is locked next, against a sign-in under way (`App\Auth\SignInStamp`), without blocking the audits that refer to it.
 */
final class MemberChanges
{
    /**
     * Runs a change of a member in one transaction, with the manager, the member and the household as they are now.
     *
     * @template TResult
     *
     * @param  Closure(User, User, Household): TResult  $change
     *
     * @param-immediately-invoked-callable $change
     *
     * @return TResult
     *
     * @throws AuthorizationException when `$by` is not an active manager
     */
    public function run(User $by, User $member, Closure $change): mixed
    {
        return DB::transaction(function () use ($by, $member, $change): mixed {
            [$household, $manager] = $this->lock($by);
            $current = $household->members()->lock('for no key update')->findOrFail($member->id);

            return $change($manager, $current, $household);
        });
    }

    /**
     * The household, locked against every other change of its members and against a month that opens, and the acting
     * manager as they are now. Call it in a transaction.
     *
     * @return array{Household, User}
     *
     * @throws AuthorizationException when they are not an active manager
     */
    public function lock(User $by): array
    {
        $household = Household::lockAgainstOpening((int) $by->household_id);
        $manager = $household->members()->findOrFail($by->id);

        throw_unless($manager->isManager() && $manager->isActive(), AuthorizationException::class, __('This part of the app is only for managers.'));

        return [$household, $manager];
    }

    /**
     * Writes the event in the audit trail and leaves the member a notice of it, unless they did it themselves. Neither may
     * hold a secret.
     *
     * @param  bool  $tell  False when the person learns of it from another notice.
     * @param  array<string, mixed>  $old
     * @param  array<string, mixed>  $new
     */
    public function record(User $manager, User $member, MemberEvent $event, array $old = [], array $new = [], bool $tell = true): void
    {
        Audit::record($member, $event->value, $old, $new);

        if ($tell && ! $member->is($manager)) {
            MemberNotice::query()->create(['user_id' => $member->id, 'by_user_id' => $manager->id, 'kind' => $event]);
        }
    }
}
