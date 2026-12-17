<?php

declare(strict_types=1);

use App\Audit\Audit;
use App\Costs\CostGroup;
use App\Costs\CostItem;
use App\Costs\CostMonth;
use App\Costs\CostMonthLine;
use App\Costs\MonthStatus;
use App\Households\Household;
use App\Models\User;
use App\Money\Money;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

beforeEach(function (): void {
    $this->household = Household::factory()->create(['name' => 'Home']);
    $this->sam = User::factory()->inHousehold($this->household)->create(['name' => 'Sam']);
    $this->alex = User::factory()->inHousehold($this->household)->create(['name' => 'Alex']);
    $this->household->update(['payer_id' => $this->sam->id]);
    $this->group = CostGroup::factory()->for($this->household)->create(['name' => 'Boende']);
});

/**
 * Runs a write that the database refuses inside a savepoint, so the test's own transaction survives the failure.
 *
 * @param  Closure(): mixed  $write
 */
function refusedWrite(Closure $write): Closure
{
    return fn (): mixed => DB::transaction($write);
}

it('counts the actual amount over the planned one', function (): void {
    $month = CostMonth::factory()->for($this->household)->create();

    $planned = CostMonthLine::factory()->for($month, 'month')->create(['planned_minor' => 10000, 'actual_minor' => null]);
    $paid = CostMonthLine::factory()->for($month, 'month')->create(['planned_minor' => 10000, 'actual_minor' => 12500, 'currency' => 'EUR']);

    expect($planned->effective()->equals(Money::of(10000, 'SEK')))->toBeTrue()
        ->and($paid->effective()->equals(Money::of(12500, 'EUR')))->toBeTrue();
});

it('keeps a transfer override and its reason together', function (): void {
    $month = CostMonth::factory()->for($this->household)->create();

    expect(refusedWrite(fn () => $month->update(['transfer_override_minor' => 263000])))->toThrow(QueryException::class);

    $month->refresh();

    expect(refusedWrite(fn () => $month->update(['transfer_override_reason' => 'The sheet said so'])))->toThrow(QueryException::class);

    $month->refresh()->update(['transfer_override_minor' => 263000, 'transfer_override_reason' => 'The sheet said so']);
    expect($month->fresh()->transfer_override_minor)->toBe(263000);

    $month->update(['transfer_override_minor' => null, 'transfer_override_reason' => null]);
    expect($month->fresh()->transfer_override_reason)->toBeNull();
});

it('refuses negative amounts and savings', function (): void {
    $month = CostMonth::factory()->for($this->household)->create();

    expect(refusedWrite(fn () => CostMonthLine::factory()->for($month, 'month')->create(['from_savings_minor' => -1])))->toThrow(QueryException::class)
        ->and(refusedWrite(fn () => CostMonthLine::factory()->for($month, 'month')->create(['planned_minor' => -1])))->toThrow(QueryException::class);
});

it('holds at most one line per item of a month but any number of manual lines', function (): void {
    $month = CostMonth::factory()->for($this->household)->create();
    $other = CostMonth::factory()->for($this->household)->create(['month' => '2026-11-01']);
    $item = CostItem::factory()->for($this->household)->for($this->group, 'group')->create();

    CostMonthLine::factory()->for($month, 'month')->forItem($item)->create();
    CostMonthLine::factory()->for($other, 'month')->forItem($item)->create();
    CostMonthLine::factory()->for($month, 'month')->count(3)->create();

    expect(refusedWrite(fn () => CostMonthLine::factory()->for($month, 'month')->forItem($item)->create()))->toThrow(UniqueConstraintViolationException::class)
        ->and($month->lines()->count())->toBe(4);
});

it('refuses to delete an item a line rests on', function (): void {
    $month = CostMonth::factory()->for($this->household)->create();
    $item = CostItem::factory()->for($this->household)->for($this->group, 'group')->create();
    CostMonthLine::factory()->for($month, 'month')->forItem($item)->create();

    expect($item->hasMonthLines())->toBeTrue()
        ->and(refusedWrite(fn () => DB::table('cost_items')->where('id', $item->id)->delete()))->toThrow(QueryException::class);
});

it('audits the closing and reopening of a month by name', function (): void {
    $month = CostMonth::factory()->for($this->household)->create();

    $month->update(['status' => MonthStatus::Closed, 'closed_at' => now(), 'closed_by' => $this->sam->id]);
    $month->update(['status' => MonthStatus::Open, 'closed_at' => null, 'closed_by' => null]);
    $month->update(['transfer_received_at' => now()]);

    $events = Audit::query()->where('auditable_type', 'cost_month')->where('auditable_id', $month->id)->orderBy('id')->pluck('event')->all();

    expect($events)->toBe(['created', 'closed', 'reopened', 'updated']);
});

it('audits a line through its month and household', function (): void {
    $month = CostMonth::factory()->for($this->household)->create();
    $line = CostMonthLine::factory()->for($month, 'month')->create(['item_name' => 'Avgift']);
    $line->update(['actual_minor' => 5]);
    $line->delete();

    $audits = Audit::query()->where('auditable_type', 'cost_month_line')->where('auditable_id', $line->id)->orderBy('id')->get();

    expect($audits->pluck('event')->all())->toBe(['created', 'updated', 'deleted'])
        ->and($audits->every(fn (Audit $audit): bool => $audit->household_id === $this->household->id))->toBeTrue()
        ->and($audits[1]->new_values)->toBe(['actual_minor' => 5]);
});
