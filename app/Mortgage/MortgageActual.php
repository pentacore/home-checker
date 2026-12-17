<?php

declare(strict_types=1);

namespace App\Mortgage;

use App\Audit\Audited;
use Carbon\CarbonImmutable;
use Database\Factories\MortgageActualFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * What the bank reported for a loan part in one month: the interest and the amortisation paid, in minor units of the
 * household's base currency. It replaces the calculated figures of that month in every projection, and the balance carries
 * on from it. `month` is the first day of the month; a part has at most one actual per month.
 *
 * @property int $id
 * @property int $mortgage_part_id
 * @property CarbonImmutable $month
 * @property int $interest_minor
 * @property int $amortisation_minor
 * @property string|null $note
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
#[Fillable(['month', 'interest_minor', 'amortisation_minor', 'note'])]
#[UseFactory(MortgageActualFactory::class)]
class MortgageActual extends Model
{
    use Audited;

    /** @use HasFactory<MortgageActualFactory> */
    use HasFactory;

    /**
     * An actual's changes belong to the household of its part's mortgage.
     */
    public function auditHouseholdId(): ?int
    {
        $householdId = Mortgage::query()
            ->whereKey(MortgagePart::query()->whereKey($this->mortgage_part_id)->select('mortgage_id'))
            ->value('household_id');

        return is_numeric($householdId) ? (int) $householdId : null;
    }

    /**
     * What the bank was paid in the month: the interest and the amortisation.
     */
    public function paymentMinor(): int
    {
        return $this->interest_minor + $this->amortisation_minor;
    }

    /**
     * The actual as the projector takes it.
     */
    public function projected(): ProjectedActual
    {
        return new ProjectedActual($this->mortgage_part_id, $this->month, $this->interest_minor, $this->amortisation_minor);
    }

    /**
     * @return BelongsTo<MortgagePart, $this>
     */
    public function part(): BelongsTo
    {
        return $this->belongsTo(MortgagePart::class, 'mortgage_part_id');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'month' => 'immutable_date',
            'interest_minor' => 'integer',
            'amortisation_minor' => 'integer',
        ];
    }
}
