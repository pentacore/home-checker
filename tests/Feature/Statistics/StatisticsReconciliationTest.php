<?php

declare(strict_types=1);

use App\Costs\CostGroup;
use App\Costs\CostItem;
use App\Costs\CostItemVersion;
use App\Costs\MonthOpener;
use App\Costs\SplitRule;
use App\Households\Household;
use App\Households\MemberIncome;
use App\Models\User;
use App\Money\Money;
use Carbon\CarbonImmutable;

beforeEach(function (): void {
    $this->travelTo('2026-12-17 10:00:00');

    $this->household = Household::factory()->create(['name' => 'Home', 'transfer_rounding_minor' => 10000]);
    $this->sam = User::factory()->inHousehold($this->household)->create(['name' => 'Sam', 'locale' => 'en']);
    $this->alex = User::factory()->inHousehold($this->household)->create(['name' => 'Alex', 'locale' => 'sv']);
    $this->household->update(['payer_id' => $this->sam->id]);
    MemberIncome::factory()->for($this->sam)->create(['amount' => Money::of(3640000, 'SEK'), 'valid_from' => '2026-08-01']);
    MemberIncome::factory()->for($this->alex)->create(['amount' => Money::of(2480000, 'SEK'), 'valid_from' => '2026-08-01']);

    $group = CostGroup::factory()->for($this->household)->create(['name' => 'Boende']);
    $rent = CostItem::factory()->for($this->household)->for($group, 'group')->create(['name' => 'Avgift']);
    CostItemVersion::factory()->for($rent, 'item')->create(['amount_minor' => 784550, 'split_rule' => SplitRule::IncomeShare, 'valid_from' => '2026-08-01']);
    $broadband = CostItem::factory()->for($this->household)->for($group, 'group')->create(['name' => 'Bredband']);
    CostItemVersion::factory()->for($broadband, 'item')->create(['amount_minor' => 39900, 'split_rule' => SplitRule::Equal, 'valid_from' => '2026-08-01']);
});

/**
 * @return array<string, string>
 */
function reconciliationBearer(User $user, string ...$abilities): array
{
    // The test app is reused between requests; forget the user the last token resolved to.
    resolve('auth')->forgetGuards();

    return ['Authorization' => 'Bearer '.$user->createToken('t', array_values($abilities))->plainTextToken];
}

it('shows the same split as the month page for months closed for real, rounded and overridden', function (): void {
    $opener = resolve(MonthOpener::class);

    foreach (['2026-10', '2026-11', '2026-12'] as $month) {
        $opener->open($this->household, CarbonImmutable::parse($month.'-01'));
    }

    // November: the partner transfers less than calculated, set by hand. December: a part is paid from savings.
    $this->withHeaders(reconciliationBearer($this->sam, 'update'))
        ->patchJson('/api/v1/months/2026-11/transfers/'.$this->alex->id, ['override' => ['amount_minor' => 322000, 'reason' => 'The sheet used 39 %']])
        ->assertOk();

    $december = $this->household->costMonths()->where('month', '2026-12-01')->sole();
    $line = $december->lines()->where('item_name', 'Avgift')->sole();
    $this->withHeaders(reconciliationBearer($this->sam, 'update'))
        ->patchJson('/api/v1/months/2026-12/lines/'.$line->id, ['from_savings_minor' => 50000])
        ->assertOk();

    foreach (['2026-10', '2026-11', '2026-12'] as $month) {
        $this->withHeaders(reconciliationBearer($this->sam, 'update'))->postJson('/api/v1/months/'.$month.'/close')->assertOk();
    }

    $overview = $this->withHeaders(reconciliationBearer($this->sam, 'read'))->getJson('/api/v1/statistics/overview')->assertOk();

    expect(array_column($overview->json('data.months'), 'month'))->toBe(['2026-10', '2026-11', '2026-12']);

    $rounded = false;
    $overridden = false;

    foreach ($overview->json('data.months') as $row) {
        $page = $this->withHeaders(reconciliationBearer($this->sam, 'read'))->getJson('/api/v1/months/'.$row['month'])->assertOk()->json('data');

        // The statistic and the month page say the same, figure by figure.
        expect($row['total'])->toBe($page['totals']['total'])
            ->and($row['from_savings'])->toBe($page['totals']['from_savings'])
            ->and($row['shared'])->toBe($page['totals']['shared'])
            ->and($row['members'][0]['amount'])->toBe($page['totals']['payer_remainder'])
            ->and($row['members'][1]['amount'])->toBe($page['transfers'][0]['effective'])
            ->and($row['members'][1]['calculated'])->toBe($page['transfers'][0]['calculated'])
            ->and($row['members'][1]['parts_unrounded'])->toBe($page['transfers'][0]['parts'])
            ->and($row['members'][1]['overridden'])->toBe($page['transfers'][0]['override'] !== null)
            ->and($row['members'][1]['override_reason'])->toBe($page['transfers'][0]['override_reason'])
            ->and($row['members'][0]['amount']['minor'] + $row['members'][1]['amount']['minor'])->toBe($row['shared']['minor']);
        $rounded = $rounded || $row['members'][1]['calculated']['minor'] !== $row['members'][1]['parts_unrounded']['minor'];
        $overridden = $overridden || $row['members'][1]['overridden'];
    }

    // The test covers the cases that make the figures differ: a transfer rounded up and a transfer set by hand.
    expect($rounded)->toBeTrue()
        ->and($overridden)->toBeTrue()
        ->and($overview->json('data.months.1.members.1.amount.minor'))->toBe(322000)
        ->and($overview->json('data.months.1.members.1.overridden'))->toBeTrue()
        ->and($overview->json('data.months.0.members.1.overridden'))->toBeFalse();

    $totals = $overview->json('data.totals');

    expect($totals['members'][0]['amount']['minor'] + $totals['members'][1]['amount']['minor'])->toBe($totals['shared']['minor'])
        ->and($totals['members'][1]['amount']['minor'])->toBe(array_sum(array_map(fn (array $month): int => $month['members'][1]['amount']['minor'], $overview->json('data.months'))));
});
