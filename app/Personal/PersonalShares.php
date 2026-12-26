<?php

declare(strict_types=1);

namespace App\Personal;

use App\Models\User;
use App\Personal\Exceptions\PersonalChangeRefused;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

/**
 * Who shares what with whom. Nothing of it is in the household's history, and nobody is told.
 */
final class PersonalShares
{
    /**
     * Sets how much the owner shares with another active member of the household; null ends it.
     *
     * It locks the rows of both, in id order, and goes by them as they are then. A deactivation (`MemberManager`) locks the
     * member's row before it ends their sharing, so whichever comes second sees what the first did, and no share is left.
     *
     * @param  bool|null  $includesExpenses  Whether the whole page has the expenses, the overview and the cards too. Null is no answer: a page that is shared already keeps the one it has, and for one that is not the owner is still to be asked, and nothing of them is shown. Anything less never has them.
     * @return PersonalShare|null the share as it is now
     *
     * @throws PersonalChangeRefused when the recipient is the owner, or is deactivated
     * @throws ModelNotFoundException when the recipient is not of the owner's household, or the owner is no active member
     */
    public static function set(User $owner, User $recipient, ?ShareLevel $level, ?bool $includesExpenses = null): ?PersonalShare
    {
        return DB::transaction(function () use ($owner, $recipient, $level, $includesExpenses): ?PersonalShare {
            $pair = self::lock($owner, $recipient);

            if (! $level instanceof ShareLevel) {
                PersonalShare::query()->where($pair)->delete();

                return null;
            }

            $share = PersonalShare::query()->firstOrNew($pair);
            $unchanged = $share->exists && $share->level === ShareLevel::All ? $share->includes_expenses : null;
            $share->fill(['level' => $level, 'includes_expenses' => $level === ShareLevel::All ? $includesExpenses ?? $unchanged : false])->save();

            return $share;
        });
    }

    /**
     * Answers whether the expenses, the overview and the cards go with a whole page that is shared, and changes nothing else. It
     * goes by the share as it is once both rows are locked, as `set()`: an answer never turns on a sharing that has ended.
     *
     * @throws PersonalChangeRefused when the whole page is not shared with the recipient, or as `set()`
     * @throws ModelNotFoundException as `set()`
     */
    public static function answer(User $owner, User $recipient, bool $includesExpenses): PersonalShare
    {
        return DB::transaction(function () use ($owner, $recipient, $includesExpenses): PersonalShare {
            $share = PersonalShare::query()->where(self::lock($owner, $recipient))->where('level', ShareLevel::All)->first();
            throw_unless($share instanceof PersonalShare, PersonalChangeRefused::wholePageNotShared());

            $share->fill(['includes_expenses' => $includesExpenses])->save();

            return $share;
        });
    }

    /**
     * Locks the rows of both, in id order, and gives what their share is found by.
     *
     * @return array{owner_id: int, recipient_id: int}
     *
     * @throws PersonalChangeRefused as `set()`
     * @throws ModelNotFoundException as `set()`
     */
    private static function lock(User $owner, User $recipient): array
    {
        $people = User::query()->whereKey([$owner->id, $recipient->id])->orderBy('id')->lock('for no key update')->get();
        $from = $people->find($owner->id);
        $to = $people->find($recipient->id);

        if ($from?->household_id === null || ! $from->isActive() || $to?->household_id !== $from->household_id) {
            throw new ModelNotFoundException()->setModel(User::class);
        }

        throw_if($to->is($from), PersonalChangeRefused::sharedWithYourself());
        throw_unless($to->isActive(), PersonalChangeRefused::recipientDeactivated());

        return ['owner_id' => $from->id, 'recipient_id' => $to->id];
    }

    /**
     * What someone shares, by the id of who may see it. Who is not there may see nothing.
     *
     * @return array<int, ShareLevel>
     */
    public static function of(User $owner): array
    {
        return PersonalShare::query()->inForce()->where('owner_id', $owner->id)->orderBy('recipient_id')->get()
            ->mapWithKeys(fn (PersonalShare $share): array => [$share->recipient_id => $share->level])->all();
    }

    /**
     * The other active members of the owner's household, each with how much they may see, null for nothing, and the owner's answer
     * about the expenses, null for none.
     *
     * @return list<array{member: User, level: ShareLevel|null, includesExpenses: bool|null}>
     *
     * @throws ModelNotFoundException when the owner belongs to no household
     */
    public static function levels(User $owner): array
    {
        $shares = PersonalShare::query()->inForce()->where('owner_id', $owner->id)->get()->keyBy('recipient_id');

        return array_values($owner->householdOrFail()->members()->whereNull('deactivated_at')->whereKeyNot($owner->id)->orderBy('id')->get()
            ->map(fn (User $member): array => self::toldTheOwner($member, $shares->get($member->id)))->all());
    }

    /**
     * What the owner is told of what a member may see. The reader is never told whether the owner has answered.
     *
     * @return array{member: User, level: ShareLevel|null, includesExpenses: bool|null}
     */
    public static function toldTheOwner(User $member, ?PersonalShare $share): array
    {
        return ['member' => $member, 'level' => $share?->level, 'includesExpenses' => $share instanceof PersonalShare ? $share->includes_expenses : false];
    }

    /**
     * Whether anyone shares with someone.
     */
    public static function anyWith(User $recipient): bool
    {
        return PersonalShare::query()->inForce()->where('recipient_id', $recipient->id)->exists();
    }

    /**
     * Who shares with someone, and how much.
     *
     * @return list<array{owner: User, level: ShareLevel, includesExpenses: bool}>
     */
    public static function with(User $recipient): array
    {
        return array_values(PersonalShare::query()->inForce()->with('owner')->where('recipient_id', $recipient->id)->orderBy('owner_id')->get()
            ->map(fn (PersonalShare $share): array => ['owner' => $share->owner, 'level' => $share->level, 'includesExpenses' => $share->includesExpenses()])->all());
    }

    /**
     * Ends all sharing to and from a member who is being deactivated, so that it does not come back with them. Call it in the
     * transaction that holds the lock on their row.
     */
    public static function forget(User $member): void
    {
        PersonalShare::query()->where('owner_id', $member->id)->orWhere('recipient_id', $member->id)->delete();
    }
}
