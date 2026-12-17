<?php

declare(strict_types=1);

namespace App\Http\Rules;

use App\Mortgage\Assumption;
use App\Mortgage\AssumptionType;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Validator;
use InvalidArgumentException;

/**
 * The validation of a scenario's assumption list, shared by the requests that take one: the bounds of every field are
 * static rules, and what each type needs, allows and forbids is checked after them, entry by entry.
 */
final class AssumptionRules
{
    /** The most assumptions a scenario holds. */
    public const int MAX = 100;

    /**
     * The keys an assumption of each type has, besides `type`. Every key it must have is in `required`; of two keys that
     * exclude each other exactly one is given.
     *
     * @var array<string, array{required: list<string>, optional: list<string>, one_of: list<string>}>
     */
    private const array SHAPES = [
        'rate_change' => ['required' => ['from_month'], 'optional' => ['part_id'], 'one_of' => ['rate', 'delta']],
        'amortisation_change' => ['required' => ['part_id', 'from_month', 'monthly_amortisation_minor'], 'optional' => [], 'one_of' => []],
        'lump_sum' => ['required' => ['part_id', 'month', 'amount_minor'], 'optional' => [], 'one_of' => []],
        'valuation' => ['required' => ['from_month'], 'optional' => [], 'one_of' => ['amount_minor', 'annual_growth_percent']],
    ];

    /**
     * The rules of the `assumptions` list in a request body; a part must be one of the mortgage's.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public static function rules(?int $mortgageId): array
    {
        return [
            /** The what-ifs of the scenario, at most 100; each has a `type` and the fields of that type: `rate_change` (`part_id` or null for every part, `from_month`, one of `rate` and `delta`), `amortisation_change` (`part_id`, `from_month`, `monthly_amortisation_minor`), `lump_sum` (`part_id`, `month`, `amount_minor`) or `valuation` (`from_month`, one of `amount_minor` and `annual_growth_percent`). A month is the first day of a month. */
            'assumptions' => ['sometimes', 'array', 'max:'.self::MAX, 'list'],
            'assumptions.*' => ['array'],
            /** `rate_change`, `amortisation_change`, `lump_sum` or `valuation`. */
            'assumptions.*.type' => ['required', Rule::enum(AssumptionType::class)],
            /** The id of a part of the mortgage; null in a `rate_change` means every part. */
            'assumptions.*.part_id' => ['sometimes', 'nullable', 'integer', MortgageRules::wholeNumber(), 'min:1', 'max:999999999999999999', Rule::exists('mortgage_parts', 'id')->where('mortgage_id', $mortgageId)],
            /** The first day of the month the change starts in, `Y-m-d`. */
            'assumptions.*.from_month' => ['sometimes', ...MortgageRules::firstOfMonth()],
            /** The first day of the month the lump sum is paid in, `Y-m-d`. */
            'assumptions.*.month' => ['sometimes', ...MortgageRules::firstOfMonth()],
            /** The new rate of a `rate_change`, a percent string from `0` to `100` with up to four decimals. */
            'assumptions.*.rate' => ['sometimes', 'nullable', ...MortgageRules::rate()],
            /** The change of a rate in a `rate_change`, a percent string from `-100` to `100`; the rate then is held to 0 to 100. */
            'assumptions.*.delta' => ['sometimes', 'nullable', ...MortgageRules::signedRate()],
            /** The new monthly amortisation of an `amortisation_change` in minor units; 0 up to 1 000 000 000 000. */
            'assumptions.*.monthly_amortisation_minor' => ['sometimes', ...MortgageRules::minor(0)],
            /** A lump sum, or the value of the home in a `valuation`, in minor units; 1 up to 1 000 000 000 000. */
            'assumptions.*.amount_minor' => ['sometimes', 'nullable', ...MortgageRules::minor(1)],
            /** The yearly growth of the home in a `valuation`, a percent string from `-100` to `100`, compounded monthly. */
            'assumptions.*.annual_growth_percent' => ['sometimes', 'nullable', ...MortgageRules::signedRate()],
        ];
    }

    /**
     * Checks each entry has what its type needs and nothing else: the fields it must have, exactly one of two that exclude
     * each other, and none that belong to another type.
     */
    public static function check(Validator $validator, mixed $assumptions): void
    {
        if (! is_array($assumptions)) {
            return;
        }

        foreach ($assumptions as $index => $entry) {
            $type = is_array($entry) && is_string($entry['type'] ?? null) ? $entry['type'] : null;

            if ($type === null || ! isset(self::SHAPES[$type])) {
                continue;
            }

            $shape = self::SHAPES[$type];
            $allowed = [...$shape['required'], ...$shape['optional'], ...$shape['one_of'], 'type'];

            foreach ($shape['required'] as $key) {
                if (($entry[$key] ?? null) === null && ! $validator->errors()->has("assumptions.$index.$key")) {
                    $validator->errors()->add("assumptions.$index.$key", __('validation.required', ['attribute' => $key]));
                }
            }

            if ($shape['one_of'] !== []) {
                $given = array_filter($shape['one_of'], fn (string $key): bool => ($entry[$key] ?? null) !== null);

                if (count($given) !== 1 && ! $validator->errors()->hasAny(array_map(fn (string $key): string => "assumptions.$index.$key", $shape['one_of']))) {
                    $validator->errors()->add("assumptions.$index.".$shape['one_of'][0], __('Give exactly one of :fields.', ['fields' => implode(', ', $shape['one_of'])]));
                }
            }

            foreach ($entry as $key => $value) {
                if ($value !== null && ! in_array($key, $allowed, true)) {
                    $validator->errors()->add("assumptions.$index.$key", __('The :attribute field does not belong to a :type assumption.', ['attribute' => (string) $key, 'type' => $type]));
                }
            }
        }
    }

    /**
     * The list as it is stored: every entry as its type's shape, numbers as integers and rates with four decimals.
     *
     * @param  list<array<array-key, mixed>>  $assumptions  A list that passed validation.
     * @return list<array<string, int|string|null>>
     */
    public static function normalise(array $assumptions): array
    {
        try {
            return array_map(fn (array $entry): array => Assumption::fromArray($entry)->toArray(), $assumptions);
        } catch (InvalidArgumentException) {
            // The rules above say what `Assumption::fromArray()` takes, so this is a net under them, not a way to validate.
            throw ValidationException::withMessages(['assumptions' => __('An assumption is not valid.')]);
        }
    }
}
