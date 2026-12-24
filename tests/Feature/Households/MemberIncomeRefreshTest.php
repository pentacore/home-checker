<?php

declare(strict_types=1);

use App\Costs\CostGroup;
use App\Costs\CostItem;
use App\Costs\CostItemVersion;
use App\Costs\CostMonth;
use App\Costs\Events\CostRulesChanged;
use App\Costs\MonthCloser;
use App\Costs\MonthOpener;
use App\Costs\SplitRule;
use App\Households\Household;
use App\Households\MemberIncome;
use App\Models\User;
use App\Money\Money;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Event;

beforeEach(function (): void {
    $this->travelTo('2026-12-17 10:00:00');

    $this->household = Household::factory()->create(['name' => 'Home', 'transfer_rounding_minor' => 100]);
    $this->sam = User::factory()->inHousehold($this->household)->create(['locale' => 'en']);
    $this->alex = User::factory()->inHousehold($this->household)->create(['locale' => 'en']);
    $this->household->update(['payer_id' => $this->sam->id]);
    MemberIncome::factory()->for($this->sam)->create(['amount' => Money::of(3000000, 'SEK'), 'valid_from' => '2026-08-01']);
    MemberIncome::factory()->for($this->alex)->create(['amount' => Money::of(3000000, 'SEK'), 'valid_from' => '2026-08-01']);

    $group = CostGroup::factory()->for($this->household)->create(['name' => 'Boende']);
    $rent = CostItem::factory()->for($this->household)->for($group, 'group')->create(['name' => 'Avgift']);
    CostItemVersion::factory()->for($rent, 'item')->create(['amount_minor' => 1000000, 'split_rule' => SplitRule::IncomeShare, 'valid_from' => '2026-08-01']);

    // November is closed at the old incomes, December is open.
    $november = resolve(MonthOpener::class)->open($this->household, Date::parse('2026-11-01')->toImmutable());
    $this->closedNovember = CostMonth::query()->findOrFail($november->id);
    resolve(MonthCloser::class)->close($this->closedNovember, $this->sam);
    resolve(MonthOpener::class)->open($this->household, Date::parse('2026-12-01')->toImmutable());
});

function addIncome(User $by, User $member, int $amountMinor, string $validFrom): void
{
    resolve('auth')->forgetGuards();

    test()->withToken($by->createToken('t', ['create'])->plainTextToken)
        ->postJson('/api/v1/members/'.$member->id.'/incomes', ['amount_minor' => $amountMinor, 'currency' => 'SEK', 'valid_from' => $validFrom])
        ->assertCreated();
}

/**
 * @return array<string, mixed>
 */
function monthTransfer(User $user, string $month): array
{
    resolve('auth')->forgetGuards();

    return test()->withToken($user->createToken('t', ['read'])->plainTextToken)
        ->getJson('/api/v1/months/'.$month)
        ->assertOk()
        ->json('data');
}

it('splits the open month by an income added in or before it, and leaves the closed month as it closed', function (): void {
    expect(monthTransfer($this->sam, '2026-12')['transfers'][0]['calculated']['minor'])->toBe(500000)
        ->and(monthTransfer($this->sam, '2026-11')['transfers'][0]['calculated']['minor'])->toBe(500000);

    // Alex's income falls to a third of the household's from December 1.
    addIncome($this->sam, $this->alex, 1500000, '2026-12-01');

    expect(monthTransfer($this->sam, '2026-12')['transfers'][0]['calculated']['minor'])->toBe(333400)
        ->and(monthTransfer($this->sam, '2026-11')['transfers'][0]['calculated']['minor'])->toBe(500000);
});

it('announces the rule change from the income month after it is stored', function (): void {
    Event::fake([CostRulesChanged::class]);

    addIncome($this->sam, $this->alex, 1500000, '2026-12-15');

    Event::assertDispatched(fn (CostRulesChanged $event): bool => $event->household->is($this->household)
        && $event->fromMonth->toDateString() === '2026-12-01');
});
