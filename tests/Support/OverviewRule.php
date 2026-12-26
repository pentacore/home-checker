<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Households\HouseholdPart;
use App\Households\HouseholdPartLine;
use App\Households\HouseholdParts;
use App\Models\User;
use App\Money\Money;
use App\Personal\Expenses\MonthSpending;
use App\Personal\Overview\Explanation;
use App\Personal\Overview\Missing;
use App\Personal\Overview\OverviewEntry;
use App\Personal\Overview\OverviewMonth;
use App\Personal\Overview\OverviewRow;
use App\Personal\Overview\PersonalOverview;
use App\Personal\Overview\RowKind;
use App\Personal\PaymentDirection;
use App\Personal\PersonalLineView;
use App\Personal\PersonalMonths;
use App\Personal\PersonalMonthView;
use Carbon\CarbonImmutable;

/**
 * What every overview keeps, whatever it is of. Read overviews through this in the tests, so that none is left unchecked.
 */
final class OverviewRule
{
    /**
     * The twelve months of a person that end with the given one, read anew and checked.
     */
    public static function read(User $owner, string $month = '2026-12', string $told = ''): PersonalOverview
    {
        $reader = User::query()->findOrFail($owner->id);
        $overview = PersonalOverview::of($reader, CarbonImmutable::parse($month.'-15'));
        $last = PersonalHome::month($month);
        $months = array_map(fn (int $back): CarbonImmutable => $last->subMonths($back), range(11, 0));
        expect(array_map(fn (OverviewMonth $each): string => $each->month->toDateString(), $overview->months))
            ->toBe(array_map(fn (CarbonImmutable $each): string => $each->toDateString(), $months));

        // The months as Kvar has them.
        $spending = MonthSpending::for($reader, $months[0], $last);
        $parts = HouseholdParts::of($reader, $months, withLines: true);
        $views = PersonalMonths::between($reader, $months[0], $last, $parts, array_combine(array_keys($parts), array_map($spending->in(...), $months)));

        foreach ($overview->months as $each) {
            $key = $each->month->format('Y-m');
            self::check($each, $views[$key] ?? null, $parts[$key], $told.' '.$key);
        }

        return $overview;
    }

    private static function check(OverviewMonth $month, ?PersonalMonthView $view, HouseholdPart $part, string $told): void
    {
        $minor = fn (OverviewRow|OverviewEntry $each): int => $each->amount->minor;

        expect($month->running)->toBe($month->month->isSameMonth(CarbonImmutable::now()), $told)
            ->and($month->missing === [Missing::BeforeStart])->toBe(! $view instanceof PersonalMonthView, $told);

        foreach ($month->rows as $row) {
            expect(array_sum(array_map($minor, $row->entries)))->toBe($row->amount->minor, $told)
                ->and($row->amount->minor)->not->toBe(0, $told)
                ->and($row->kind === RowKind::Category)->toBe($row->categoryId !== null, $told);
        }

        $last = [RowKind::Uncategorised, RowKind::Adjustment];
        $named = array_values(array_filter($month->rows, fn (OverviewRow $row): bool => ! in_array($row->kind, $last, true)));
        $amounts = array_map($minor, $named);
        rsort($amounts);
        expect(array_map($minor, $named))->toBe($amounts, $told)
            ->and(array_slice($month->rows, 0, count($named)))->toBe($named, $told);

        if ($month->missing !== []) {
            expect([$month->total, $month->explanation, $month->incomplete])->toBe([null, null, false], $told);

            return;
        }

        $names = array_column(array_filter($part->lines ?? [], fn (HouseholdPartLine $line): bool => $line->lacksFigure), 'name');
        expect($month->total?->minor)->toBe(array_sum(array_map($minor, $month->rows)), $told)
            ->and($month->explanation)->toBeInstanceOf(Explanation::class, $told)
            ->and($month->incomplete)->toBe($part->incomplete || $names !== [], $told)
            ->and($month->withoutFigure)->toBe($names, $told);

        [$total, $why] = [$month->total, $month->explanation];
        assert($why instanceof Explanation && $view instanceof PersonalMonthView);

        expect($total?->minor)->toBe(
            $why->out->minor - $why->laidOut->minor - $why->lentAndRepaid->minor + $why->shareOfOthers->minor + $why->cardPurchases->minor - $why->billsLeftOut->minor + $why->changed->minor,
            $told,
        );

        // `out` is really what left: Kvar is what came in less it.
        if ($view->left instanceof Money) {
            $in = array_sum(array_map(fn (PersonalLineView $line): int => $line->direction === PaymentDirection::In ? (int) $line->base?->minor : 0, $view->lines));
            $received = (int) $view->moves?->minor + (int) $view->movesOut?->minor;
            expect($why->out->minor)->toBe((int) $view->pay->effective()?->minor + $in + $received - $view->left->minor, $told);
        }
    }
}
