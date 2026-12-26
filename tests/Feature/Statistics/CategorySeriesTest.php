<?php

declare(strict_types=1);

use App\Categories\Category;
use App\Costs\CostItem;
use App\Costs\CostMonth;
use App\Costs\LineEditor;
use App\Costs\MonthCloser;
use App\Costs\MonthOpener;
use App\Costs\SplitRule;
use App\Households\Contact;
use App\Ledger\EntryKind;
use App\Ledger\EntryRecorder;
use App\Ledger\Party;
use App\Ledger\PartyType;
use App\Statistics\CategorySeries;
use App\Statistics\MonthRange;
use Illuminate\Support\Facades\DB;
use Tests\Support\PersonalHome;
use Tests\Support\SpendingHome;

beforeEach(function (): void {
    $this->travelTo('2026-12-17 10:00:00');

    $this->home = SpendingHome::make();
    $this->household = $this->home->household;
    [$this->living, $this->food] = array_map(fn (string $name): int => Category::factory()->for($this->household)->create(['name' => $name])->id, ['Boende', 'Mat']);
    CostItem::query()->update(['category_id' => $this->living]);
    $this->month = openCategoryMonth('2026-12');
});

function openCategoryMonth(string $month): CostMonth
{
    return resolve(MonthOpener::class)->open(test()->household->refresh(), PersonalHome::month($month));
}

/**
 * @return list<array{month: string, closed: bool, total: int, from_savings: int, incomplete: bool, rows: list<array{category_id: int|null, amount: int}>}>
 */
function categoryMonths(string $from = '2026-12', string $to = '2026-12'): array
{
    return CategorySeries::for(test()->household, MonthRange::between(PersonalHome::month($from), PersonalHome::month($to), 'to'))->months;
}

/**
 * @return array<int|string, int> by category
 */
function categoryRows(): array
{
    return array_column(categoryMonths()[0]['rows'], 'amount', 'category_id');
}

it('counts the costs of a stored month in full, and what is from savings beside them', function (): void {
    $add = fn (int $minor, int $savings, ?int $category) => resolve(LineEditor::class)->add($this->month, ['name' => 'Målning', 'group_name' => 'Boende', 'split_rule' => SplitRule::Equal, 'currency' => 'SEK', 'amount_minor' => $minor, 'from_savings_minor' => $savings, 'occurred_on' => '2026-12-05', 'category_id' => $category]);
    $add(50000, 20000, $this->food);
    $add(2000000, 0, null);
    $expected = [
        'month' => '2026-12', 'closed' => false, 'total' => 3250000, 'from_savings' => 20000, 'incomplete' => false,
        'rows' => [['category_id' => $this->living, 'amount' => 1200000], ['category_id' => $this->food, 'amount' => 50000], ['category_id' => null, 'amount' => 2000000]],
    ];
    expect(categoryMonths())->toBe([$expected]);

    resolve(MonthCloser::class)->close($this->month, $this->home->sam);
    expect(categoryMonths())->toBe([[...$expected, 'closed' => true]]);

    // The label is that of today.
    CostItem::query()->update(['category_id' => $this->food]);
    expect(categoryRows())->toBe([$this->food => 1250000, '' => 2000000]);
});

it('has the stored months of the range and no other', function (): void {
    openCategoryMonth('2026-10');
    openCategoryMonth('2026-08');
    $this->home->entry($this->home->sam, day: '2026-11-12');
    $this->home->entry($this->home->sam, day: '2026-10-31', categoryId: $this->food);
    PersonalHome::make();

    expect(array_map(fn (array $month): array => [$month['month'], $month['total']], categoryMonths('2026-09')))->toBe([['2026-10', 1260000], ['2026-12', 1200000]])
        ->and(categoryMonths('2026-11', '2026-11'))->toBe([]);
});

it('counts the members alone, of an expense at least two of them share', function (): void {
    $recorder = resolve(EntryRecorder::class);
    $robin = Party::of(PartyType::Contact, Contact::factory()->for($this->household)->create(['id' => $this->home->sam->id])->id);
    [$sam, $alex] = [SpendingHome::party($this->home->sam), SpendingHome::party($this->home->alex)];
    $dinner = fn (array $parties, EntryKind $kind = EntryKind::Expense) => $recorder->record($this->household, $this->home->alex, [...$this->home->input($this->home->sam, 90000, kind: $kind, categoryId: $this->food), 'parts' => array_map(fn (Party $party): array => ['party' => $party], $parties)]);

    $dinner([$sam, $robin]);
    $dinner([$alex]);
    $dinner([$alex], EntryKind::Debt);
    expect(categoryRows())->toBe([$this->living => 1200000]);

    $dinner([$sam, $alex, $robin]);
    expect(categoryRows())->toBe([$this->living => 1200000, $this->food => 60000]);

    $this->home->alex->forceFill(['deactivated_at' => now()])->save();
    expect(categoryRows())->toBe([$this->living => 1200000, $this->food => 60000]);
});

it('says that a month is incomplete when a cost has no rate or no reading', function (string $lacks): void {
    if ($lacks === 'rate') {
        $this->month->lines()->sole()->update(['base_minor' => null]);
    } else {
        $power = CostItem::factory()->electricity()->for($this->household)->for(CostItem::query()->sole()->group, 'group')->create();
        $this->month->lines()->sole()->update(['cost_item_id' => $power->id, 'planned_minor' => 0, 'base_minor' => 0]);
    }

    expect(categoryMonths())->toBe([['month' => '2026-12', 'closed' => false, 'total' => 0, 'from_savings' => 0, 'incomplete' => true, 'rows' => []]]);

    // Paid, and nothing was to be paid.
    $this->month->lines()->sole()->update(['actual_minor' => 0, 'base_minor' => 0]);
    expect(categoryMonths()[0]['incomplete'])->toBeFalse();
})->with(['rate', 'reading']);

it('never changes for what is private', function (): void {
    $dinner = $this->home->entry($this->home->sam, categoryId: $this->food);
    $before = categoryMonths();
    $card = $this->home->card();
    $this->home->expense(1000);
    $this->home->expense(1000, card: $card);
    $this->home->sam->cardMarks()->create(['ledger_entry_id' => $dinner->id, 'personal_debt_id' => $card->id]);
    $this->home->withExample()->close();

    expect(categoryMonths())->toBe($before);
});

it('asks three queries for any range', function (): void {
    foreach (range(1, 11) as $month) {
        openCategoryMonth(sprintf('2026-%02d', $month));
        $this->home->entry($this->home->sam, day: sprintf('2026-%02d-12', $month));
    }

    DB::enableQueryLog();
    expect(categoryMonths('2026-01'))->toHaveCount(12)
        ->and(DB::getQueryLog())->toHaveCount(3);
});
