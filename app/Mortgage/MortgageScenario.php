<?php

declare(strict_types=1);

namespace App\Mortgage;

use App\Audit\Audited;
use Carbon\CarbonImmutable;
use Database\Factories\MortgageScenarioFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;
use Override;

/**
 * A named what-if over the mortgage's real terms: a list of assumptions (a new rate, a new amortisation, a lump sum, a
 * value of the home) that `MortgageProjector` applies on top of them. Nothing about the future is stored besides it.
 *
 * Every mortgage has exactly one baseline scenario, made with the mortgage and never deleted; the forecast of the
 * household follows it. `assumptions` holds the list as `Assumption::toArray()` shapes.
 *
 * @property int $id
 * @property int $mortgage_id
 * @property string $name
 * @property bool $is_baseline
 * @property list<array<string, int|string|null>> $assumptions
 * @property string|null $note
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
#[Fillable(['name', 'assumptions', 'note'])]
#[UseFactory(MortgageScenarioFactory::class)]
class MortgageScenario extends Model
{
    use Audited;

    /** @use HasFactory<MortgageScenarioFactory> */
    use HasFactory;

    /** The name of the baseline scenario a mortgage is made with. The name can be changed, it is not looked up by. */
    public const string BASELINE_NAME = 'Baseline';

    /** The most scenarios a mortgage can have, the baseline included. */
    public const int MAX_PER_MORTGAGE = 50;

    /**
     * A scenario starts without assumptions and is not the baseline.
     *
     * @var array<string, mixed>
     */
    #[Override]
    protected $attributes = [
        'is_baseline' => false,
        'assumptions' => '[]',
    ];

    /**
     * The baseline is never deleted, whichever way it is reached.
     */
    protected static function booted(): void
    {
        static::deleting(static function (self $scenario): void {
            throw_if($scenario->is_baseline, LogicException::class, 'The baseline scenario is never deleted.');
        });
    }

    /**
     * A scenario's changes belong to the household of its mortgage.
     */
    public function auditHouseholdId(): ?int
    {
        $householdId = $this->mortgage()->value('household_id');

        return is_numeric($householdId) ? (int) $householdId : null;
    }

    /**
     * The assumptions that are still valid, as value objects, in their order.
     *
     * @return list<Assumption>
     */
    public function assumptionList(): array
    {
        return Assumption::listFrom($this->assumptions);
    }

    /**
     * @return BelongsTo<Mortgage, $this>
     */
    public function mortgage(): BelongsTo
    {
        return $this->belongsTo(Mortgage::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_baseline' => 'boolean',
            'assumptions' => 'array',
        ];
    }
}
