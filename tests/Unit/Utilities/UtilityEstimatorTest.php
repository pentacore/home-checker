<?php

declare(strict_types=1);

use App\Costs\CostGroup;
use App\Costs\CostItem;
use App\Households\Household;
use App\Utilities\UtilityEstimator;
use App\Utilities\UtilityReading;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    $household = Household::factory()->create();
    $group = CostGroup::factory()->for($household)->create();
    $this->item = CostItem::factory()->for($household)->for($group, 'group')->electricity()->create();
});

function readingOf(CostItem $item, string $month, int $total): void
{
    UtilityReading::factory()->for($item, 'item')->totalling($total)->create(['month' => $month]);
}

it('averages the last three readings before the month', function (): void {
    readingOf($this->item, '2026-05-01', 1_000_000);
    readingOf($this->item, '2026-06-01', 40100);
    readingOf($this->item, '2026-07-01', 36900);
    readingOf($this->item, '2026-08-01', 59700);

    $estimate = UtilityEstimator::estimate($this->item, CarbonImmutable::parse('2026-09-01'));

    // (40100 + 36900 + 59700) / 3 = 45566.67, the oldest reading is ignored.
    expect($estimate?->minor)->toBe(45567)
        ->and($estimate?->currency)->toBe('SEK');
});

it('averages fewer readings when there are fewer', function (): void {
    readingOf($this->item, '2026-07-01', 36900);
    readingOf($this->item, '2026-08-01', 59700);

    // (36900 + 59700) / 2 = 48300.
    expect(UtilityEstimator::estimate($this->item, CarbonImmutable::parse('2026-09-01'))?->minor)->toBe(48300);

    $other = CostItem::factory()->for($this->item->household)->for($this->item->group, 'group')->electricity()->create();
    readingOf($other, '2026-07-01', 1);
    readingOf($other, '2026-08-01', 2);

    // (1 + 2) / 2 = 1.5, a half rounds up.
    expect(UtilityEstimator::estimate($other, CarbonImmutable::parse('2026-09-01'))?->minor)->toBe(2);
});

it('returns null without readings', function (): void {
    expect(UtilityEstimator::estimate($this->item, CarbonImmutable::parse('2026-09-01')))->toBeNull();
});

it('ignores readings in or after the month', function (): void {
    readingOf($this->item, '2026-08-01', 40000);
    readingOf($this->item, '2026-09-01', 99999999);
    readingOf($this->item, '2026-10-01', 99999999);

    expect(UtilityEstimator::estimate($this->item, CarbonImmutable::parse('2026-09-01'))?->minor)->toBe(40000)
        // Any day of the month counts as the month.
        ->and(UtilityEstimator::estimate($this->item, CarbonImmutable::parse('2026-09-17'))?->minor)->toBe(40000)
        ->and(UtilityEstimator::estimate($this->item, CarbonImmutable::parse('2026-08-01')))->toBeNull();
});

it('ignores the readings of another item', function (): void {
    $other = CostItem::factory()->for($this->item->household)->for($this->item->group, 'group')->electricity()->create();
    readingOf($other, '2026-08-01', 777);

    expect(UtilityEstimator::estimate($this->item, CarbonImmutable::parse('2026-09-01')))->toBeNull();
});

it('estimates from readings it is handed the way it does from the database', function (): void {
    readingOf($this->item, '2026-05-01', 1_000_000);
    readingOf($this->item, '2026-06-01', 40100);
    readingOf($this->item, '2026-07-01', 36900);
    readingOf($this->item, '2026-08-01', 59700);
    readingOf($this->item, '2026-09-01', 99999999);

    $readings = $this->item->readings()->get();

    foreach (['2026-04-01', '2026-06-01', '2026-08-01', '2026-09-01', '2026-09-17', '2026-12-01'] as $month) {
        $month = CarbonImmutable::parse($month);

        expect(UtilityEstimator::estimateFrom($readings, $month)?->minor)->toBe(UtilityEstimator::estimate($this->item, $month)?->minor)
            // In any order, and as a plain array.
            ->and(UtilityEstimator::estimateFrom($readings->reverse()->values()->all(), $month)?->minor)->toBe(UtilityEstimator::estimate($this->item, $month)?->minor);
    }

    expect(UtilityEstimator::estimateFrom($readings, CarbonImmutable::parse('2026-09-01'))?->minor)->toBe(45567)
        ->and(UtilityEstimator::estimateFrom($readings, CarbonImmutable::parse('2026-09-01'))?->currency)->toBe('SEK')
        ->and(UtilityEstimator::estimateFrom([], CarbonImmutable::parse('2026-09-01')))->toBeNull();
});
