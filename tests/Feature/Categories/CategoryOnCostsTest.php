<?php

declare(strict_types=1);

use App\Audit\Audit;
use App\Categories\Category;
use App\Costs\CostGroup;
use App\Costs\CostItem;
use App\Costs\CostItemVersion;
use App\Costs\CostMonth;
use App\Costs\CostMonthLine;
use App\Costs\LineSource;
use App\Costs\MonthCloser;
use App\Costs\MonthLineView;
use App\Costs\MonthOpener;
use App\Costs\MonthPlanner;
use App\Costs\MonthView;
use App\Costs\SplitRule;
use App\Costs\StoredMonthView;
use App\Households\Household;
use App\Households\MemberIncome;
use App\Models\User;
use App\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;

beforeEach(function (): void {
    $this->travelTo('2026-12-17 10:00:00');

    $this->household = Household::factory()->create(['name' => 'Home']);
    $this->sam = User::factory()->inHousehold($this->household)->create(['name' => 'Sam', 'locale' => 'en']);
    $this->alex = User::factory()->inHousehold($this->household)->create(['name' => 'Alex', 'locale' => 'en']);
    $this->household->update(['payer_id' => $this->sam->id]);
    MemberIncome::factory()->for($this->sam)->create(['amount' => Money::of(3640000, 'SEK'), 'valid_from' => '2026-08-01']);
    MemberIncome::factory()->for($this->alex)->create(['amount' => Money::of(2480000, 'SEK'), 'valid_from' => '2026-08-01']);

    $this->group = CostGroup::factory()->for($this->household)->create(['name' => 'Boende']);
    $this->rent = CostItem::factory()->for($this->household)->for($this->group, 'group')->create(['name' => 'Avgift']);
    CostItemVersion::factory()->for($this->rent, 'item')->create(['amount_minor' => 784550, 'split_rule' => SplitRule::IncomeShare, 'valid_from' => '2026-08-01']);

    $this->housing = Category::factory()->for($this->household)->create(['name' => 'Boende']);
    $this->food = Category::factory()->for($this->household)->create(['name' => 'Mat']);
    $this->removed = Category::factory()->for($this->household)->removed()->create(['name' => 'Resor']);
    $this->foreign = Category::factory()->create(['name' => 'Secret']);
});

/**
 * The headers of a new token with every ability.
 *
 * @return array<string, string>
 */
function costCategoryBearer(): array
{
    // The test app is reused between requests; forget the user the last token resolved to.
    resolve('auth')->forgetGuards();

    return ['Authorization' => 'Bearer '.test()->sam->createToken('t', ['read', 'create', 'update', 'delete'])->plainTextToken];
}

function costCategoryMonth(string $month, bool $closed = false): CostMonth
{
    $opened = resolve(MonthOpener::class)->open(test()->household->fresh(), CarbonImmutable::parse($month.'-01'));

    return $closed ? resolve(MonthCloser::class)->close($opened, test()->sam) : $opened;
}

function categoryOfLine(MonthView $month, string $name): ?int
{
    return array_find($month->lines, fn (MonthLineView $line): bool => $line->name === $name)?->categoryId;
}

/**
 * The answer about a month without the categories of its lines.
 *
 * @return array<string, mixed>
 */
function monthWithoutCategories(string $month): array
{
    $data = test()->getJson('/api/v1/months/'.$month, costCategoryBearer())->assertOk()->json('data');
    $data['lines'] = array_map(fn (array $line): array => array_diff_key($line, ['category_id' => true]), $data['lines']);

    return $data;
}

it('gives a cost a category, keeps it when it is left out and takes it away with null', function (): void {
    $body = ['name' => 'Hyra', 'cost_group_id' => $this->group->id, 'currency' => 'SEK', 'amount_minor' => 1000000, 'valid_from' => '2026-08-01'];

    $this->postJson('/api/v1/cost-items', $body, costCategoryBearer())->assertCreated()->assertJsonPath('data.category_id', null);
    $url = '/api/v1/cost-items/'.$this->postJson('/api/v1/cost-items', [...$body, 'name' => 'Parkering', 'category_id' => $this->housing->id], costCategoryBearer())
        ->assertCreated()
        ->assertJsonPath('data.category_id', $this->housing->id)
        ->json('data.id');

    $this->patchJson($url, ['name' => 'Garage'], costCategoryBearer())->assertOk()->assertJsonPath('data.category_id', $this->housing->id);
    $this->patchJson($url, ['category_id' => $this->food->id], costCategoryBearer())->assertOk()->assertJsonPath('data.category_id', $this->food->id);
    $this->getJson($url, costCategoryBearer())->assertOk()->assertJsonPath('data.category_id', $this->food->id);
    $this->patchJson($url, ['category_id' => null], costCategoryBearer())->assertOk()->assertJsonPath('data.category_id', null);
});

it('refuses a category that is removed or not of the household on a cost', function (): void {
    $body = ['name' => 'Hyra', 'cost_group_id' => $this->group->id, 'currency' => 'SEK', 'amount_minor' => 1000000, 'valid_from' => '2026-08-01'];
    $url = '/api/v1/cost-items/'.$this->rent->id;

    foreach ([$this->removed->id, $this->foreign->id, 999999, 'food', 1.5, true, '99999999999999999999'] as $id) {
        $this->postJson('/api/v1/cost-items', [...$body, 'category_id' => $id], costCategoryBearer())->assertUnprocessable()->assertJsonValidationErrors('category_id');
        $this->patchJson($url, ['category_id' => $id], costCategoryBearer())->assertUnprocessable()->assertJsonValidationErrors('category_id');
    }

    // The same words for both, so that they do not tell that another household has it.
    $message = fn (int $id): mixed => $this->patchJson($url, ['category_id' => $id], costCategoryBearer())->json('errors.category_id');
    expect($message($this->foreign->id))->toBe($message($this->removed->id))->toBe($message(999999));

    // The one the cost has already is no choice of a new one.
    $this->rent->update(['category_id' => $this->removed->id]);
    $this->patchJson($url, ['name' => 'Avgiften', 'category_id' => $this->removed->id], costCategoryBearer())->assertOk()->assertJsonPath('data.category_id', $this->removed->id);
});

it('shows the category of the cost as it is today in open, closed and planned months, and changes nothing else', function (): void {
    costCategoryMonth('2026-11', closed: true);
    costCategoryMonth('2026-12');
    $months = ['2026-11', '2026-12', '2027-01'];
    $before = array_map(monthWithoutCategories(...), $months);
    $audits = Audit::query()->count();

    foreach ([$this->housing->id, $this->food->id, null] as $id) {
        $this->patchJson('/api/v1/cost-items/'.$this->rent->id, ['category_id' => $id], costCategoryBearer())->assertOk();

        foreach (CostMonth::query()->with(StoredMonthView::RELATIONS)->get() as $month) {
            expect(categoryOfLine(StoredMonthView::of($month), 'Avgift'))->toBe($id);
        }

        expect(categoryOfLine(MonthView::fromPlanned(MonthPlanner::for($this->household->fresh())->plan(CarbonImmutable::parse('2027-01-01'))), 'Avgift'))->toBe($id);

        foreach ($months as $position => $month) {
            $this->getJson('/api/v1/months/'.$month, costCategoryBearer())->assertOk()->assertJsonPath('data.lines.0.category_id', $id);
            expect(monthWithoutCategories($month))->toBe($before[$position]);
        }
    }

    // The cost is what changed, and no line.
    expect(Audit::query()->count())->toBe($audits + 3);
});

it('gives a one-off line a category of its own', function (): void {
    costCategoryMonth('2026-12');
    $body = ['name' => 'Present', 'currency' => 'SEK', 'amount_minor' => 30000, 'split_rule' => 'equal'];

    $this->postJson('/api/v1/months/2026-12/lines', $body, costCategoryBearer())->assertCreated()->assertJsonPath('data.category_id', null);
    $url = '/api/v1/months/2026-12/lines/'.$this->postJson('/api/v1/months/2026-12/lines', [...$body, 'category_id' => $this->food->id], costCategoryBearer())
        ->assertCreated()
        ->assertJsonPath('data.category_id', $this->food->id)
        ->json('data.id');

    $this->patchJson($url, ['actual_minor' => 25000], costCategoryBearer())->assertOk()->assertJsonPath('data.category_id', $this->food->id);
    $this->patchJson($url, ['category_id' => $this->housing->id, 'name' => 'Presenter'], costCategoryBearer())
        ->assertOk()
        ->assertJsonPath('data.category_id', $this->housing->id)
        ->assertJsonPath('data.name', 'Presenter');
    $this->patchJson($url, ['category_id' => null], costCategoryBearer())->assertOk()->assertJsonPath('data.category_id', null);

    foreach ([$this->removed->id, $this->foreign->id] as $id) {
        $this->postJson('/api/v1/months/2026-12/lines', [...$body, 'category_id' => $id], costCategoryBearer())->assertUnprocessable()->assertJsonValidationErrors('category_id');
        $this->patchJson($url, ['category_id' => $id], costCategoryBearer())->assertUnprocessable()->assertJsonValidationErrors('category_id');
    }

    CostMonthLine::query()->where('item_name', 'Presenter')->update(['category_id' => $this->removed->id]);
    $this->patchJson($url, ['category_id' => $this->removed->id], costCategoryBearer())->assertOk()->assertJsonPath('data.category_id', $this->removed->id);
});

it('takes the category of a one-off line from an invoice, and refuses one on the line of a cost', function (): void {
    $month = costCategoryMonth('2026-12');
    $invoice = CostMonthLine::factory()->for($month, 'month')->create(['source' => LineSource::Import]);
    $rent = $month->lines()->where('cost_item_id', $this->rent->id)->sole();

    $this->patchJson('/api/v1/months/2026-12/lines/'.$invoice->id, ['category_id' => $this->food->id], costCategoryBearer())->assertOk()->assertJsonPath('data.category_id', $this->food->id);
    $this->patchJson('/api/v1/months/2026-12/lines/'.$rent->id, ['category_id' => $this->food->id], costCategoryBearer())->assertUnprocessable()->assertJsonValidationErrors('category_id');
});

it('changes the category of a one-off line in a closed month, and nothing else there', function (): void {
    $november = costCategoryMonth('2026-11');
    $line = CostMonthLine::factory()->for($november, 'month')->create(['item_name' => 'Present', 'actual_minor' => 30000]);
    resolve(MonthCloser::class)->close($november->fresh(), $this->sam);
    $before = monthWithoutCategories('2026-11');
    $url = '/api/v1/months/2026-11/lines/'.$line->id;

    $this->patchJson($url, ['category_id' => $this->food->id], costCategoryBearer())->assertOk()->assertJsonPath('data.category_id', $this->food->id);
    expect(monthWithoutCategories('2026-11'))->toBe($before);
    $this->patchJson($url, ['category_id' => null], costCategoryBearer())->assertOk()->assertJsonPath('data.category_id', null);
    $this->patchJson($url, ['category_id' => $this->removed->id], costCategoryBearer())->assertUnprocessable()->assertJsonValidationErrors('category_id');

    $closed = ['message' => 'The month 2026-11 is closed. Reopen it before changing it.'];
    $this->patchJson($url, ['category_id' => $this->food->id, 'note' => 'From the market'], costCategoryBearer())->assertConflict()->assertExactJson($closed);
    $this->patchJson($url, ['note' => 'From the market'], costCategoryBearer())->assertConflict()->assertExactJson($closed);
    $this->patchJson($url, [], costCategoryBearer())->assertConflict()->assertExactJson($closed);
    $this->postJson('/api/v1/months/2026-11/lines', ['name' => 'Late', 'currency' => 'SEK', 'amount_minor' => 1, 'split_rule' => 'equal', 'category_id' => $this->food->id], costCategoryBearer())->assertConflict();
    $rent = $november->lines()->where('cost_item_id', $this->rent->id)->sole();
    $this->patchJson('/api/v1/months/2026-11/lines/'.$rent->id, ['category_id' => null], costCategoryBearer())->assertConflict()->assertExactJson($closed);

    expect($line->fresh()?->category_id)->toBeNull()
        ->and(monthWithoutCategories('2026-11'))->toBe($before);
});

it('changes a category without asking for a rate the line still waits for', function (): void {
    Http::fake(['api.frankfurter.dev/*' => Http::response('', 503)]);
    $month = costCategoryMonth('2026-12');
    $line = CostMonthLine::factory()->for($month, 'month')->create(['currency' => 'EUR', 'base_minor' => null]);

    $this->patchJson('/api/v1/months/2026-12/lines/'.$line->id, ['category_id' => $this->food->id], costCategoryBearer())->assertOk()->assertJsonPath('data.category_id', $this->food->id);

    Http::assertNothingSent();
});

it('takes a category id sent as text, alone, on a one-off line', function (bool $closed): void {
    $month = costCategoryMonth('2026-11');
    $line = CostMonthLine::factory()->for($month, 'month')->create(['item_name' => 'Present', 'actual_minor' => 30000]);

    if ($closed) {
        resolve(MonthCloser::class)->close($month->fresh(), $this->sam);
    }

    $this->patchJson('/api/v1/months/2026-11/lines/'.$line->id, ['category_id' => (string) $this->food->id], costCategoryBearer())
        ->assertOk()
        ->assertJsonPath('data.category_id', $this->food->id);

    expect($line->fresh()?->category_id)->toBe($this->food->id);
})->with(['an open month' => false, 'a closed month' => true]);

it('takes a category id sent as text on a new line, with other fields and on a cost', function (): void {
    costCategoryMonth('2026-12');
    $food = (string) $this->food->id;
    $line = ['name' => 'Present', 'currency' => 'SEK', 'amount_minor' => 30000, 'split_rule' => 'equal', 'category_id' => $food];
    $cost = ['name' => 'Hyra', 'cost_group_id' => $this->group->id, 'currency' => 'SEK', 'amount_minor' => 1000000, 'valid_from' => '2026-08-01', 'category_id' => $food];

    $url = '/api/v1/months/2026-12/lines/'.$this->postJson('/api/v1/months/2026-12/lines', $line, costCategoryBearer())
        ->assertCreated()
        ->assertJsonPath('data.category_id', $this->food->id)
        ->json('data.id');
    $this->patchJson($url, ['category_id' => (string) $this->housing->id, 'split_rule' => 'income_share'], costCategoryBearer())
        ->assertOk()
        ->assertJsonPath('data.category_id', $this->housing->id);

    $this->postJson('/api/v1/cost-items', $cost, costCategoryBearer())->assertCreated()->assertJsonPath('data.category_id', $this->food->id);
    $this->patchJson('/api/v1/cost-items/'.$this->rent->id, ['category_id' => $food], costCategoryBearer())->assertOk()->assertJsonPath('data.category_id', $this->food->id);
});
