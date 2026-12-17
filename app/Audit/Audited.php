<?php

declare(strict_types=1);

namespace App\Audit;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Date;

/**
 * Records every create, update and delete of the model in the audit trail, with only the columns that changed.
 *
 * The row is written inside the model event, so it shares the write's transaction: a rolled-back write leaves no
 * row. Household data is written through models that use this trait; a bulk query or raw SQL bypasses it.
 *
 * @mixin Model
 */
trait Audited
{
    /**
     * The household the record belongs to; null leaves the change out of the trail.
     */
    abstract public function auditHouseholdId(): ?int;

    public static function bootAudited(): void
    {
        static::created(static fn (self $model) => $model->recordAudit('created', [], $model->getAttributes()));

        static::updated(static function (self $model): void {
            $new = $model->getChanges();
            $old = array_intersect_key($model->getRawOriginal(), $new);

            $model->recordAudit('updated', $old, $new);
        });

        static::deleted(static fn (self $model) => $model->recordAudit('deleted', $model->getAttributes(), []));
    }

    /**
     * The name of the event written for a change; override it to tell one kind of update from another.
     *
     * @param  array<string, mixed>  $old  The changed columns before the change.
     * @param  array<string, mixed>  $new  The changed columns after it.
     */
    public function auditEvent(string $default, array $old, array $new): string
    {
        return $default;
    }

    /**
     * Columns that never appear in the trail, besides the primary key and the timestamps.
     *
     * @return list<string>
     */
    public function auditExcluded(): array
    {
        return [];
    }

    /**
     * @param  array<string, mixed>  $old
     * @param  array<string, mixed>  $new
     */
    private function recordAudit(string $event, array $old, array $new): void
    {
        $householdId = $this->auditHouseholdId();

        if ($householdId === null) {
            return;
        }

        $excluded = array_flip([...$this->auditExcluded(), $this->getKeyName(), $this->getCreatedAtColumn(), $this->getUpdatedAtColumn()]);
        $old = $this->auditValues(array_diff_key($old, $excluded));
        $new = $this->auditValues(array_diff_key($new, $excluded));

        // A save whose only change is a timestamp is not a change.
        if ($old === [] && $new === []) {
            return;
        }

        Audit::write($this, $householdId, $this->auditEvent($event, $old, $new), $old, $new);
    }

    /**
     * The values as the database holds them, except a date cast, which is a plain `Y-m-d` whichever way it was set.
     *
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    private function auditValues(array $values): array
    {
        foreach ($values as $column => $value) {
            if (is_string($value) && $this->hasCast($column, ['date', 'immutable_date'])) {
                $values[$column] = Date::parse($value)->toDateString();
            }
        }

        return $values;
    }
}
