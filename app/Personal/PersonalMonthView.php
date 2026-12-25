<?php

declare(strict_types=1);

namespace App\Personal;

use App\Costs\MonthStatus;
use App\Households\HouseholdPart;
use App\Households\HouseholdPartState;
use App\Money\Money;
use Carbon\CarbonImmutable;
use SensitiveParameter;

/**
 * One person's month as it is shown. `left` is what comes in less what goes out that month, and `spread` the same with every
 * payment counted by its monthly part. Either is null when a part of it is not known, and never too high instead.
 *
 * `cardsWithoutPurchases` names the cards counted as if nothing new were bought with them, in a month to come: what is left is
 * then no more than a guess.
 *
 * In a closed month everything is what was frozen, and `householdChanged` says that the household's part is another one
 * today. Its `household` says stored and closed, since it does not follow the household any more.
 */
final readonly class PersonalMonthView
{
    /**
     * @param  string  $baseCurrency  The household's currency, which every figure but those of a line as it was agreed is in.
     * @param  list<PersonalLineView>  $lines
     * @param  list<string>  $cardsWithoutPurchases
     */
    public function __construct(
        public CarbonImmutable $month,
        public MonthStatus $status,
        #[SensitiveParameter] public string $baseCurrency,
        public PayLine $pay,
        public HouseholdPart $household,
        #[SensitiveParameter] public array $lines,
        #[SensitiveParameter] public ?Money $left,
        #[SensitiveParameter] public ?Money $spread,
        public bool $householdChanged,
        #[SensitiveParameter] public array $cardsWithoutPurchases = [],
    ) {}

    /**
     * A closed month from what it froze alone.
     *
     * @param  HouseholdPart  $today  The household's part as it is now, only to tell whether it has changed.
     */
    public static function frozen(PersonalMonth $month, HouseholdPart $today): self
    {
        $household = new HouseholdPart(
            $month->household_state ?? HouseholdPartState::NotReady,
            $month->money($month->household_minor),
            incomplete: $month->household_incomplete ?? false,
            stored: true,
            closed: true,
        );

        return new self(
            month: $month->month,
            status: MonthStatus::Closed,
            baseCurrency: $month->base_currency,
            pay: new PayLine($month->money($month->pay_minor), $month->money($month->pay_actual_minor), $month->pay_source ?? PaySource::None),
            household: $household,
            lines: array_values($month->lines->map(fn (PersonalMonthLine $line): PersonalLineView => PersonalLineView::of(
                $line,
                $month->money($line->base_minor),
                $line->rate,
                $line->rate_date,
                debtLeft: $line->debt_left_minor === null ? null : Money::of($line->debt_left_minor, $line->currency),
            ))->all()),
            left: $month->money($month->left_minor),
            spread: $month->money($month->spread_minor),
            householdChanged: $today->state !== HouseholdPartState::NotReady
                && ($today->state !== $household->state || $today->amount?->minor !== $household->amount?->minor),
        );
    }
}
