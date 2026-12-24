<?php

declare(strict_types=1);

namespace App\Costs;

use App\Models\User;
use Database\Factories\CostMonthLineShareFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Attributes\WithoutTimestamps;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One sharer's part of a line, frozen when its month closed and removed when it reopens. It is not audited: the
 * month's `closed` and `reopened` events stand for these rows.
 *
 * @property int $id
 * @property int $cost_month_line_id
 * @property int $user_id
 * @property string $ratio
 * @property int $part_minor
 */
#[Fillable(['cost_month_line_id', 'user_id', 'ratio', 'part_minor'])]
#[UseFactory(CostMonthLineShareFactory::class)]
#[WithoutTimestamps]
class CostMonthLineShare extends Model
{
    /** @use HasFactory<CostMonthLineShareFactory> */
    use HasFactory;

    /**
     * @return BelongsTo<CostMonthLine, $this>
     */
    public function line(): BelongsTo
    {
        return $this->belongsTo(CostMonthLine::class, 'cost_month_line_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'part_minor' => 'integer',
        ];
    }
}
