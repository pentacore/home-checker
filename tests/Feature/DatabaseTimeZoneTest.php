<?php

declare(strict_types=1);

use App\Costs\CostMonth;
use App\Costs\CostMonthMember;
use App\Households\Household;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

it('stores and reads back the instant now() gave', function (string $wallClock): void {
    $this->travelTo(CarbonImmutable::parse($wallClock, 'Europe/Stockholm'));
    $household = Household::factory()->create();
    $payer = User::factory()->inHousehold($household)->create();
    $other = User::factory()->inHousehold($household)->create();
    $household->update(['payer_id' => $payer->id]);
    $month = CostMonth::factory()->for($household)->create();
    $now = now();

    $member = CostMonthMember::factory()->create(['cost_month_id' => $month->id, 'user_id' => $other->id, 'received_at' => $now]);

    $stored = DB::selectOne('select extract(epoch from received_at)::bigint as epoch from cost_month_members where id = ?', [$member->id]);

    expect($stored->epoch)->toBe($now->getTimestamp())
        ->and($member->fresh()->received_at->getTimestamp())->toBe($now->getTimestamp())
        ->and($member->fresh()->received_at->equalTo($now))->toBeTrue();
})->with([
    'winter time' => '2027-01-15 12:00:00',
    'summer time' => '2026-07-15 12:00:00',
]);
