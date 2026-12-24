<?php

declare(strict_types=1);

namespace App\Households;

use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Factories\MemberNoticeFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Tells a person what someone did to their account, until they have seen it. It says what and by whom, not the values:
 * those are in the audit trail, which this does not replace.
 *
 * @property int $id
 * @property int $user_id
 * @property int|null $by_user_id
 * @property MemberEvent $kind
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable|null $seen_at
 */
#[Fillable(['user_id', 'by_user_id', 'kind'])]
#[UseFactory(MemberNoticeFactory::class)]
class MemberNotice extends Model
{
    /** @use HasFactory<MemberNoticeFactory> */
    use HasFactory;

    public const UPDATED_AT = null;

    /**
     * Who it is for.
     *
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Who did it.
     *
     * @return BelongsTo<User, $this>
     */
    public function by(): BelongsTo
    {
        return $this->belongsTo(User::class, 'by_user_id');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'kind' => MemberEvent::class,
            'created_at' => 'immutable_datetime',
            'seen_at' => 'immutable_datetime',
        ];
    }
}
