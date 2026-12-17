<?php

declare(strict_types=1);

namespace App\Mortgage;

use App\Http\Rules\MortgageRules;
use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * One what-if of a scenario, read from and written to the list stored on the scenario.
 *
 * The shapes, with every month the first day of a month:
 * - `rate_change {part_id: ?int, from_month, rate: ?string, delta: ?string}`: from the month on, the rate of the part
 *   (every part when `part_id` is null) is `rate`, or its rate then plus `delta`; exactly one of the two, percent strings.
 * - `amortisation_change {part_id, from_month, monthly_amortisation_minor}`: from the month on, the part amortises this.
 * - `lump_sum {part_id, month, amount_minor}`: paid off the part at the start of the month, at most what is left.
 * - `valuation {from_month, amount_minor: ?int, annual_growth_percent: ?string}`: from the month on, the home is worth the
 *   amount, or grows by the percent a year; exactly one of the two. A later entry replaces an earlier one from its month.
 *
 * `fromArray()` checks a stored array again, so that a stored entry that no longer fits is dropped by `listFrom()` instead
 * of breaking a projection.
 */
final readonly class Assumption
{
    /**
     * @param  numeric-string|null  $rate
     * @param  numeric-string|null  $delta
     * @param  numeric-string|null  $annualGrowthPercent
     */
    private function __construct(
        public AssumptionType $type,
        public CarbonImmutable $month,
        public ?int $partId = null,
        public ?string $rate = null,
        public ?string $delta = null,
        public ?int $amountMinor = null,
        public ?int $monthlyAmortisationMinor = null,
        public ?string $annualGrowthPercent = null,
    ) {}

    /**
     * Builds an assumption from its array, normalising the numbers (numeric strings become integers, rates get four decimals).
     *
     * @param  array<array-key, mixed>  $data
     *
     * @throws InvalidArgumentException when the array is not a valid assumption of its type
     */
    public static function fromArray(array $data): self
    {
        $type = is_string($data['type'] ?? null) ? AssumptionType::tryFrom($data['type']) : null;

        throw_unless($type instanceof AssumptionType, InvalidArgumentException::class, 'The assumption has no known type.');

        $month = self::month($data[$type === AssumptionType::LumpSum ? 'month' : 'from_month'] ?? null);

        return match ($type) {
            AssumptionType::RateChange => self::rateChange($month, $data),
            AssumptionType::AmortisationChange => new self(
                $type,
                $month,
                partId: self::partId($data['part_id'] ?? null),
                monthlyAmortisationMinor: self::minor($data['monthly_amortisation_minor'] ?? null, 0),
            ),
            AssumptionType::LumpSum => new self(
                $type,
                $month,
                partId: self::partId($data['part_id'] ?? null),
                amountMinor: self::minor($data['amount_minor'] ?? null, 1),
            ),
            AssumptionType::Valuation => self::valuation($month, $data),
        };
    }

    /**
     * The valid assumptions of a stored list, in their order; an entry that is not valid any more is left out.
     *
     * @return list<self>
     */
    public static function listFrom(mixed $stored): array
    {
        if (! is_array($stored)) {
            return [];
        }

        $assumptions = [];

        foreach ($stored as $entry) {
            if (! is_array($entry)) {
                continue;
            }

            try {
                $assumptions[] = self::fromArray($entry);
            } catch (InvalidArgumentException) {
                continue;
            }
        }

        return $assumptions;
    }

    /**
     * The array the assumption is stored as and shown as.
     *
     * @return array<string, int|string|null>
     */
    public function toArray(): array
    {
        $month = $this->month->toDateString();

        return match ($this->type) {
            AssumptionType::RateChange => ['type' => $this->type->value, 'part_id' => $this->partId, 'from_month' => $month, 'rate' => $this->rate, 'delta' => $this->delta],
            AssumptionType::AmortisationChange => ['type' => $this->type->value, 'part_id' => $this->partId, 'from_month' => $month, 'monthly_amortisation_minor' => $this->monthlyAmortisationMinor],
            AssumptionType::LumpSum => ['type' => $this->type->value, 'part_id' => $this->partId, 'month' => $month, 'amount_minor' => $this->amountMinor],
            AssumptionType::Valuation => ['type' => $this->type->value, 'from_month' => $month, 'amount_minor' => $this->amountMinor, 'annual_growth_percent' => $this->annualGrowthPercent],
        };
    }

    /**
     * @param  array<array-key, mixed>  $data
     */
    private static function rateChange(CarbonImmutable $month, array $data): self
    {
        $rate = $data['rate'] ?? null;
        $delta = $data['delta'] ?? null;

        throw_if(($rate === null) === ($delta === null), InvalidArgumentException::class, 'A rate change has exactly one of a rate and a delta.');

        return new self(
            AssumptionType::RateChange,
            $month,
            partId: ($data['part_id'] ?? null) === null ? null : self::partId($data['part_id']),
            rate: $rate === null ? null : self::percent($rate, MortgageRules::RATE_PATTERN),
            delta: $delta === null ? null : self::percent($delta, MortgageRules::SIGNED_RATE_PATTERN),
        );
    }

    /**
     * @param  array<array-key, mixed>  $data
     */
    private static function valuation(CarbonImmutable $month, array $data): self
    {
        $amount = $data['amount_minor'] ?? null;
        $growth = $data['annual_growth_percent'] ?? null;

        throw_if(($amount === null) === ($growth === null), InvalidArgumentException::class, 'A valuation has exactly one of an amount and a growth.');

        return new self(
            AssumptionType::Valuation,
            $month,
            amountMinor: $amount === null ? null : self::minor($amount, 1),
            annualGrowthPercent: $growth === null ? null : self::percent($growth, MortgageRules::SIGNED_RATE_PATTERN),
        );
    }

    private static function month(mixed $value): CarbonImmutable
    {
        throw_if(! is_string($value) || preg_match('/^([1-9]\d{3})-(0[1-9]|1[0-2])-01$/D', $value, $matches) !== 1, InvalidArgumentException::class, 'The assumption has no valid month.');

        $year = (int) $matches[1];

        throw_if($year < 1900 || $year > 2100, InvalidArgumentException::class, 'The month is outside 1900 to 2100.');

        return CarbonImmutable::createFromFormat('!Y-m-d', $matches[0]) ?: throw new InvalidArgumentException('The assumption has no valid month.');
    }

    private static function partId(mixed $value): int
    {
        throw_if((! is_int($value) || $value <= 0) && (! is_string($value) || preg_match('/^[1-9]\d{0,17}$/D', $value) !== 1), InvalidArgumentException::class, 'The assumption has no valid part.');

        return (int) $value;
    }

    private static function minor(mixed $value, int $min): int
    {
        $number = match (true) {
            is_int($value) => $value,
            is_string($value) && preg_match('/^\d{1,13}$/D', $value) === 1 => (int) $value,
            default => throw new InvalidArgumentException('The assumption has no valid amount.'),
        };

        throw_if($number < $min || $number > MortgageLimits::MAX_MINOR, InvalidArgumentException::class, 'The amount is out of range.');

        return $number;
    }

    /**
     * @return numeric-string
     */
    private static function percent(mixed $value, string $pattern): string
    {
        throw_if(! is_string($value) || preg_match($pattern, $value) !== 1 || ! is_numeric($value), InvalidArgumentException::class, 'The assumption has no valid percent.');

        return bcadd($value, '0', 4);
    }
}
