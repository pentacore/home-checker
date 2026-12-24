<?php

declare(strict_types=1);

namespace App\Households;

use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Factories\MemberLinkFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use SensitiveParameter;

/**
 * A one-time link with which a member chooses their password. The link itself is known only to whoever it was given to:
 * the row has the hash of its token. `MemberLinks` makes and uses them.
 *
 * @property int $id
 * @property int $user_id
 * @property string $token_hash
 * @property int|null $created_by
 * @property CarbonImmutable $expires_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read User $user
 */
#[Fillable(['user_id', 'token_hash', 'created_by', 'expires_at'])]
#[Hidden(['token_hash'])]
#[UseFactory(MemberLinkFactory::class)]
class MemberLink extends Model
{
    /** @use HasFactory<MemberLinkFactory> */
    use HasFactory;

    public static function hash(#[SensitiveParameter] string $token): string
    {
        return hash('sha256', $token);
    }

    /**
     * Who chooses a password with it.
     *
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * The link of a token that still works: not expired, and of someone who may sign in.
     *
     * @param  Builder<static>  $query
     */
    #[Scope]
    protected function usable(Builder $query, #[SensitiveParameter] string $token): void
    {
        $query->where('token_hash', self::hash($token))
            ->where('expires_at', '>', now())
            ->whereHas('user', fn (Builder $user) => $user->whereNull('deactivated_at')->whereNotNull('household_id'));
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'expires_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
