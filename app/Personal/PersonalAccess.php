<?php

declare(strict_types=1);

namespace App\Personal;

use App\Models\User;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * The only way to someone else's personal data. A person's own needs no lookup: it starts from the caller.
 *
 * It goes by what is stored now, so sharing that is lowered or ended stops at once, and nobody gets in by their role.
 */
final class PersonalAccess
{
    /**
     * The person whose data the caller asks for, who shares at least what is needed with them. What is then shown is for
     * whoever calls this: with `Picked` only `SharedPayments`.
     *
     * @throws ModelNotFoundException the same whether they do not share it, are deactivated or do not exist
     */
    public static function shared(User $caller, int $ownerId, ShareLevel $needs): User
    {
        return self::share($caller, $ownerId, $needs)->owner;
    }

    /**
     * The same with the level that is shared, both from one reading: asked for apart, the sharing could end in between.
     *
     * @throws ModelNotFoundException as `shared()`
     */
    public static function share(User $caller, int $ownerId, ShareLevel $needs): PersonalShare
    {
        return PersonalShare::query()
            ->inForce()
            ->with('owner')
            ->where('owner_id', $ownerId)
            ->where('recipient_id', $caller->id)
            ->whereIn('level', array_filter(ShareLevel::cases(), fn (ShareLevel $level): bool => $level->includes($needs)))
            ->firstOrFail();
    }
}
