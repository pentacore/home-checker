<?php

declare(strict_types=1);

namespace App\Audit;

use Database\Factories\AuditFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * One line of the audit trail: who changed which record, through which channel, and what the changed columns were
 * before and after. Rows are only ever added; the database refuses to update or delete one.
 *
 * @property int $id
 * @property int $household_id
 * @property int|null $user_id
 * @property int|null $token_id
 * @property string $channel
 * @property string|null $tool
 * @property string|null $call_id
 * @property string $event
 * @property string $auditable_type
 * @property int $auditable_id
 * @property array<string, mixed> $old_values
 * @property array<string, mixed> $new_values
 * @property Carbon $created_at
 */
#[Fillable(['household_id', 'user_id', 'token_id', 'channel', 'tool', 'call_id', 'event', 'auditable_type', 'auditable_id', 'old_values', 'new_values'])]
#[UseFactory(AuditFactory::class)]
class Audit extends Model
{
    /** @use HasFactory<AuditFactory> */
    use HasFactory;

    public const UPDATED_AT = null;

    /**
     * Records an event that is not a model change, such as an import or a restore.
     *
     * @param  Model  $auditable  A model that uses `Audited`, or a user.
     * @param  array<string, mixed>  $old
     * @param  array<string, mixed>  $new
     *
     * @throws LogicException when the model is not audited or belongs to no household
     */
    public static function record(Model $auditable, string $event, array $old = [], array $new = []): self
    {
        throw_unless(method_exists($auditable, 'auditHouseholdId'), LogicException::class, sprintf('%s does not say which household its audits belong to.', $auditable::class));

        $householdId = $auditable->auditHouseholdId();

        throw_if($householdId === null, LogicException::class, sprintf('%s #%s belongs to no household.', $auditable::class, (string) $auditable->getKey()));

        return self::write($auditable, (int) $householdId, $event, $old, $new);
    }

    /**
     * Adds the row, with who and what is behind it taken from the audit context.
     *
     * @param  array<string, mixed>  $old
     * @param  array<string, mixed>  $new
     */
    public static function write(Model $auditable, int $householdId, string $event, array $old, array $new): self
    {
        $context = resolve(AuditContext::class);

        return self::query()->create([
            'household_id' => $householdId,
            'user_id' => $context->userId(),
            'token_id' => $context->tokenId(),
            'channel' => $context->channel()->value,
            'tool' => $context->tool(),
            'call_id' => $context->callId(),
            'event' => $event,
            'auditable_type' => $auditable->getMorphClass(),
            'auditable_id' => $auditable->getKey(),
            'old_values' => $old,
            'new_values' => $new,
        ]);
    }

    /**
     * @return MorphTo<Model, $this>
     */
    public function auditable(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'old_values' => 'array',
            'new_values' => 'array',
        ];
    }
}
