<?php

declare(strict_types=1);

namespace App\Mortgage;

use App\Audit\Audited;
use App\Households\Household;
use Carbon\CarbonImmutable;
use Database\Factories\MortgageFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Override;

/**
 * The household's mortgage: one per household, made of loan parts. Its money is in the household's base currency.
 *
 * `exempt_from_requirement` is set when the loan is not under the amortisation requirement (for example a loan taken
 * before the rules began), which hides the requirement.
 *
 * @property int $id
 * @property int $household_id
 * @property string $name
 * @property bool $exempt_from_requirement
 * @property string|null $note
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
#[Fillable(['name', 'exempt_from_requirement', 'note'])]
#[UseFactory(MortgageFactory::class)]
class Mortgage extends Model
{
    use Audited;

    /** @use HasFactory<MortgageFactory> */
    use HasFactory;

    /**
     * A mortgage is under the amortisation requirement unless it is said not to be.
     *
     * @var array<string, mixed>
     */
    #[Override]
    protected $attributes = [
        'exempt_from_requirement' => false,
    ];

    /**
     * A mortgage is made with its baseline scenario, in the same transaction.
     */
    protected static function booted(): void
    {
        static::created(static function (self $mortgage): void {
            $mortgage->makeBaseline(MortgageScenario::BASELINE_NAME);
        });
    }

    /**
     * A mortgage's changes belong to its household.
     */
    public function auditHouseholdId(): ?int
    {
        return $this->household_id;
    }

    /**
     * @return BelongsTo<Household, $this>
     */
    public function household(): BelongsTo
    {
        return $this->belongsTo(Household::class);
    }

    /**
     * The loan parts, in the order they are shown.
     *
     * @return HasMany<MortgagePart, $this>
     */
    public function parts(): HasMany
    {
        return $this->hasMany(MortgagePart::class)->orderBy('sort_order')->orderBy('id')->chaperone('mortgage');
    }

    /**
     * The scenarios, the baseline first, then by name.
     *
     * @return HasMany<MortgageScenario, $this>
     */
    public function scenarios(): HasMany
    {
        return $this->hasMany(MortgageScenario::class)->orderByDesc('is_baseline')->orderBy('name')->orderBy('id')->chaperone('mortgage');
    }

    /**
     * The baseline scenario, which every mortgage has. A mortgage is made with one; should it be missing (it cannot be
     * deleted), it is made here, under a free name, so that no mortgage is ever without one.
     */
    public function baseline(): MortgageScenario
    {
        $existing = $this->scenarios()->where('is_baseline', true)->first();

        if ($existing instanceof MortgageScenario) {
            return $existing;
        }

        $taken = $this->scenarios()->pluck('name')->all();
        $name = MortgageScenario::BASELINE_NAME;

        for ($number = 2; in_array($name, $taken, true); $number++) {
            $name = MortgageScenario::BASELINE_NAME.' '.$number;
        }

        try {
            return $this->makeBaseline($name);
        } catch (UniqueConstraintViolationException) {
            // Another request made it at the same moment (the database allows one baseline): use that one.
            return $this->scenarios()->where('is_baseline', true)->firstOrFail();
        }
    }

    /**
     * Makes the baseline scenario with this name, as a savepoint of the surrounding transaction when there is one.
     */
    private function makeBaseline(string $name): MortgageScenario
    {
        return DB::transaction(function () use ($name): MortgageScenario {
            $baseline = new MortgageScenario(['name' => $name, 'assumptions' => []]);
            $baseline->is_baseline = true;
            $baseline->mortgage()->associate($this);
            $baseline->save();

            return $baseline;
        });
    }

    /**
     * The mortgage with its parts and every part's terms, which is what the API shows.
     */
    public function withPartsAndTerms(): self
    {
        return $this->load(['household', 'parts.terms']);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'exempt_from_requirement' => 'boolean',
        ];
    }
}
