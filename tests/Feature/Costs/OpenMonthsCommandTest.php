<?php

declare(strict_types=1);

use App\Costs\CostGroup;
use App\Costs\CostItem;
use App\Costs\CostItemVersion;
use App\Costs\CostMonth;
use App\Costs\SplitRule;
use App\Households\Household;
use App\Households\MemberIncome;
use App\Models\User;
use App\Money\Money;
use Illuminate\Console\Scheduling\Event as ScheduledEvent;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Log;

beforeEach(function (): void {
    $this->travelTo('2026-12-17 10:00:00');
});

/**
 * A household that is ready for a month: two members with incomes, a payer, and one item.
 */
function readyHousehold(string $name): Household
{
    $household = Household::factory()->create(['name' => $name]);
    $payer = User::factory()->inHousehold($household)->create(['name' => $name.' payer']);
    $partner = User::factory()->inHousehold($household)->create(['name' => $name.' partner']);
    $household->update(['payer_id' => $payer->id]);
    MemberIncome::factory()->for($payer)->create(['amount' => Money::of(3800000, 'SEK'), 'valid_from' => '2026-08-01']);
    MemberIncome::factory()->for($partner)->create(['amount' => Money::of(2100000, 'SEK'), 'valid_from' => '2026-08-01']);
    $group = CostGroup::factory()->for($household)->create(['name' => 'Boende']);
    $item = CostItem::factory()->for($household)->for($group, 'group')->create(['name' => 'Avgift']);
    CostItemVersion::factory()->for($item, 'item')->create(['amount_minor' => 784550, 'split_rule' => SplitRule::IncomeShare, 'valid_from' => '2026-08-01']);

    return $household;
}

it('opens the current month for every ready household', function (): void {
    $first = readyHousehold('First');
    $second = readyHousehold('Second');

    $this->artisan('homechecker:open-months')->assertSuccessful();

    $months = CostMonth::query()->orderBy('household_id')->get();

    expect($months)->toHaveCount(2)
        ->and($months->pluck('household_id')->all())->toBe([$first->id, $second->id])
        ->and($months->every(fn (CostMonth $month): bool => $month->month->toDateString() === '2026-12-01'))->toBeTrue()
        ->and($months->first()->lines()->count())->toBe(1);
});

it('is idempotent', function (): void {
    readyHousehold('First');

    $this->artisan('homechecker:open-months')->assertSuccessful();
    $this->artisan('homechecker:open-months')->assertSuccessful();

    expect(CostMonth::query()->count())->toBe(1)
        ->and(CostMonth::query()->firstOrFail()->lines()->count())->toBe(1);
});

it('continues past a household that is not ready and reports it', function (): void {
    Log::spy();
    $broken = readyHousehold('Broken');
    $broken->update(['payer_id' => null]);

    $fine = readyHousehold('Fine');

    $this->artisan('homechecker:open-months')
        ->expectsOutputToContain('Broken')
        ->expectsOutputToContain('no payer')
        ->assertSuccessful();

    expect(CostMonth::query()->pluck('household_id')->all())->toBe([$fine->id]);

    Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context = []): bool => str_contains($message, 'no payer') && ($context['household_id'] ?? null) === $broken->id);
});

it('exits with a failure when a household fails for another reason', function (): void {
    Log::spy();
    $broken = readyHousehold('Broken');
    $fine = readyHousehold('Fine');
    // Something unexpected goes wrong while the first household's month is saved.
    CostMonth::creating(function (CostMonth $month) use ($broken): void {
        throw_if($month->household_id === $broken->id, RuntimeException::class, 'disk on fire');
    });

    $this->artisan('homechecker:open-months')
        ->expectsOutputToContain('disk on fire')
        ->assertFailed();

    // The other household still got its month.
    expect(CostMonth::query()->pluck('household_id')->all())->toBe([$fine->id]);

    Log::shouldHaveReceived('error')->once();
});

it('is scheduled daily', function (): void {
    $events = collect(resolve(Schedule::class)->events())
        ->filter(fn (ScheduledEvent $event): bool => str_contains($event->command ?? '', 'homechecker:open-months'));

    expect($events)->toHaveCount(1)
        ->and($events->first()->expression)->toBe('30 2 * * *')
        ->and($events->first()->onOneServer)->toBeTrue();
});
