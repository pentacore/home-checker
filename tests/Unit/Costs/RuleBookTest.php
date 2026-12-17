<?php

declare(strict_types=1);

use App\Costs\CostGroup;
use App\Costs\CostItem;
use App\Costs\CostItemVersion;
use App\Costs\RuleBook;
use App\Costs\SplitRule;
use App\Households\Household;
use App\Utilities\UtilityKind;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    $this->household = Household::factory()->create();
    $this->group = CostGroup::factory()->for($this->household)->create();
});

it('picks the version in force on the first of the month', function (): void {
    $item = CostItem::factory()->for($this->household)->for($this->group, 'group')->create();
    $august = CostItemVersion::factory()->for($item, 'item')->create(['amount_minor' => 900000, 'valid_from' => '2026-08-01']);
    $november = CostItemVersion::factory()->for($item, 'item')->create(['amount_minor' => 950000, 'valid_from' => '2026-11-01']);
    $book = RuleBook::forHousehold($this->household);
    $item = $book->itemsActiveIn(CarbonImmutable::parse('2026-11-01'))[0];

    expect($book->versionFor($item, CarbonImmutable::parse('2026-10-31'))?->is($august))->toBeTrue()
        ->and($book->versionFor($item, CarbonImmutable::parse('2026-10-15'))?->is($august))->toBeTrue()
        ->and($book->versionFor($item, CarbonImmutable::parse('2026-08-01'))?->is($august))->toBeTrue()
        ->and($book->versionFor($item, CarbonImmutable::parse('2026-11-01'))?->is($november))->toBeTrue()
        ->and($book->versionFor($item, CarbonImmutable::parse('2027-02-20'))?->is($november))->toBeTrue()
        ->and($book->versionFor($item, CarbonImmutable::parse('2026-07-31')))->toBeNull()
        ->and($book->versionFor($item, CarbonImmutable::parse('2026-07-01')))->toBeNull();
});

it('does not change the month it is given', function (): void {
    $item = CostItem::factory()->for($this->household)->for($this->group, 'group')->create();
    CostItemVersion::factory()->for($item, 'item')->create(['valid_from' => '2026-08-01']);
    $month = Date::parse('2026-10-15');

    RuleBook::forHousehold($this->household)->versionFor($item, $month);

    expect($month->toDateString())->toBe('2026-10-15');
});

it('makes no line after last_month', function (): void {
    $item = CostItem::factory()->for($this->household)->for($this->group, 'group')->create(['last_month' => '2026-12-01']);
    CostItemVersion::factory()->for($item, 'item')->create(['valid_from' => '2026-08-01']);
    $book = RuleBook::forHousehold($this->household);
    $item = $book->itemsActiveIn(CarbonImmutable::parse('2026-12-01'))[0];

    expect($book->versionFor($item, CarbonImmutable::parse('2026-12-01')))->not->toBeNull()
        ->and($book->versionFor($item, CarbonImmutable::parse('2026-12-31')))->not->toBeNull()
        ->and($book->versionFor($item, CarbonImmutable::parse('2027-01-01')))->toBeNull()
        ->and($book->itemsActiveIn(CarbonImmutable::parse('2027-01-15')))->toBe([]);
});

it('lists the items that are active in a month, in name order', function (): void {
    $bil = CostItem::factory()->for($this->household)->for($this->group, 'group')->create(['name' => 'Bil']);
    $hyra = CostItem::factory()->for($this->household)->for($this->group, 'group')->create(['name' => 'Hyra']);
    $ended = CostItem::factory()->for($this->household)->for($this->group, 'group')->create(['name' => 'Avslutad', 'last_month' => '2026-09-01']);
    $later = CostItem::factory()->for($this->household)->for($this->group, 'group')->create(['name' => 'Senare']);
    $none = CostItem::factory()->for($this->household)->for($this->group, 'group')->create(['name' => 'Utan version']);
    CostItemVersion::factory()->for($hyra, 'item')->create(['valid_from' => '2026-08-01']);
    CostItemVersion::factory()->for($bil, 'item')->create(['valid_from' => '2026-09-01']);
    CostItemVersion::factory()->for($ended, 'item')->create(['valid_from' => '2026-08-01']);
    CostItemVersion::factory()->for($later, 'item')->create(['valid_from' => '2026-12-01']);

    $otherHousehold = Household::factory()->create();
    $otherItem = CostItem::factory()->for($otherHousehold)->for(CostGroup::factory()->for($otherHousehold)->create(), 'group')->create();
    CostItemVersion::factory()->for($otherItem, 'item')->create(['valid_from' => '2026-08-01']);

    $book = RuleBook::forHousehold($this->household);
    $names = fn (string $month): array => array_map(fn (CostItem $item): string => $item->name, $book->itemsActiveIn(CarbonImmutable::parse($month)));

    expect($names('2026-08-20'))->toBe(['Avslutad', 'Hyra'])
        ->and($names('2026-10-01'))->toBe(['Bil', 'Hyra'])
        ->and($names('2026-12-01'))->toBe(['Bil', 'Hyra', 'Senare'])
        ->and($none->name)->toBe('Utan version');
});

it('keeps the amount of a utility item empty', function (): void {
    $item = CostItem::factory()->for($this->household)->for($this->group, 'group')->electricity()->create();
    CostItemVersion::factory()->for($item, 'item')->create(['valid_from' => '2026-08-01', 'split_rule' => SplitRule::Equal]);

    $version = RuleBook::forHousehold($this->household)->versionFor($item, CarbonImmutable::parse('2026-09-01'));

    expect($item->utility_kind)->toBe(UtilityKind::Electricity)
        ->and($version?->amount_minor)->toBeNull()
        ->and($version?->amount)->toBeNull()
        ->and($version?->currency)->toBe('SEK')
        ->and($version?->split_rule)->toBe(SplitRule::Equal);
});

it('loads every item with one query', function (): void {
    $queries = function (int $items): int {
        $household = Household::factory()->create();
        $group = CostGroup::factory()->for($household)->create();

        foreach (range(1, $items) as $number) {
            $item = CostItem::factory()->for($household)->for($group, 'group')->create();
            CostItemVersion::factory()->for($item, 'item')->create(['valid_from' => '2026-08-01']);
            CostItemVersion::factory()->for($item, 'item')->create(['valid_from' => '2026-11-01']);
        }

        DB::flushQueryLog();
        DB::enableQueryLog();

        $book = RuleBook::forHousehold($household);
        $active = $book->itemsActiveIn(CarbonImmutable::parse('2026-12-01'));

        foreach ($active as $item) {
            $book->versionFor($item, CarbonImmutable::parse('2026-10-01'));
        }

        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        expect($active)->toHaveCount($items);

        return $count;
    };

    expect($queries(20))->toBe($queries(3))->toBeLessThanOrEqual(2);
});
