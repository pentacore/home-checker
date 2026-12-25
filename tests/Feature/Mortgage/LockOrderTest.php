<?php

declare(strict_types=1);

use App\Costs\CostGroup;
use App\Costs\CostItem;
use App\Costs\CostItemVersion;
use App\Costs\MonthEditor;
use App\Costs\MonthOpener;
use App\Costs\MonthRefresher;
use App\Costs\SplitRule;
use App\Households\Household;
use App\Households\MemberIncome;
use App\Models\User;
use App\Money\Money;
use App\Mortgage\Mortgage;
use App\Mortgage\MortgagePart;
use App\Mortgage\MortgagePartTerm;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/*
 * The one lock order of the application (DECISIONS.md, "Lock order"): the household row first, then the mortgage (or the
 * property), then a part or a scenario, then a term or an actual, then the months in month order, then their lines. Every
 * insert of an audited row takes `FOR KEY SHARE` on the household row through the audit's foreign key, so a `FOR UPDATE` on
 * the household taken after a child row's lock deadlocks against any audited write; these tests read the lock statements a
 * request runs and fail when a path locks out of that order.
 */

beforeEach(function (): void {
    $this->travelTo('2026-12-17 10:00:00');

    $this->household = Household::factory()->create(['name' => 'Home', 'base_currency' => 'SEK']);
    $this->sam = User::factory()->inHousehold($this->household)->create(['name' => 'Sam', 'locale' => 'en']);
    $this->alex = User::factory()->inHousehold($this->household)->create(['name' => 'Alex']);
    $this->household->update(['payer_id' => $this->sam->id]);
    MemberIncome::factory()->for($this->sam)->create(['amount' => Money::of(3640000, 'SEK'), 'valid_from' => '2026-08-01']);
    MemberIncome::factory()->for($this->alex)->create(['amount' => Money::of(2480000, 'SEK'), 'valid_from' => '2026-08-01']);

    $this->mortgage = Mortgage::factory()->for($this->household)->create(['name' => 'Bolånet']);
    $this->part = MortgagePart::factory()->for($this->mortgage, 'mortgage')->create(['name' => 'Bunden', 'opening_month' => '2026-08-01', 'opening_balance_minor' => 247000000]);
    MortgagePartTerm::factory()->for($this->part, 'part')->create(['valid_from' => '2026-08-01', 'rate' => '2.9500', 'monthly_amortisation_minor' => 475000]);
});

/**
 * @return array<string, string>
 */
function lockBearer(User $user, string ...$abilities): array
{
    resolve('auth')->forgetGuards();

    return ['Authorization' => 'Bearer '.$user->createToken('t', array_values($abilities))->plainTextToken];
}

/**
 * Runs the callback and answers the row locks it took, in order, as `table mode`.
 *
 * @return list<string>
 */
function locksTakenBy(Closure $callback): array
{
    $locks = [];

    DB::listen(function ($query) use (&$locks): void {
        if (preg_match('/from "(\w+)".*\b(for update|for no key update|for share|for key share)$/s', $query->sql, $match) === 1) {
            $locks[] = $match[1].' '.$match[2];
        }
    });

    $callback();

    return $locks;
}

/**
 * The household row is locked before anything else or not at all: never after another row.
 *
 * @param  list<string>  $locks
 */
function householdLockedFirst(array $locks): bool
{
    return array_all($locks, fn (string $lock, int $index): bool => $index === 0 || ! str_starts_with($lock, 'households '));
}

it('locks the household without blocking audits, then the mortgage, when the mortgage is changed', function (): void {
    $locks = locksTakenBy(fn () => $this->withHeaders(lockBearer($this->sam, 'update'))->putJson('/api/v1/mortgage', ['name' => 'Huset'])->assertOk());

    expect($locks)->toBe(['households for no key update', 'mortgages for update']);
});

it('locks the household without blocking audits when the first mortgage or property is made', function (): void {
    $other = Household::factory()->create(['name' => 'New']);
    $member = User::factory()->inHousehold($other)->create(['locale' => 'en']);

    $mortgageLocks = locksTakenBy(fn () => $this->withHeaders(lockBearer($member, 'update'))->putJson('/api/v1/mortgage', ['name' => 'Lånet'])->assertCreated());
    $propertyLocks = locksTakenBy(fn () => $this->withHeaders(lockBearer($member, 'update'))->putJson('/api/v1/property', ['name' => 'Huset'])->assertCreated());

    expect($mortgageLocks)->toBe(['households for no key update'])
        ->and($propertyLocks)->toBe(['households for no key update']);
});

it('locks only the mortgage, and the household never after it, when a scenario or a part is added', function (): void {
    $scenario = locksTakenBy(fn () => $this->withHeaders(lockBearer($this->sam, 'create'))->postJson('/api/v1/mortgage/scenarios', ['name' => 'Snabbt', 'assumptions' => []])->assertCreated());
    $part = locksTakenBy(fn () => $this->withHeaders(lockBearer($this->sam, 'create'))->postJson('/api/v1/mortgage/parts', [
        'name' => 'Rörligt',
        'opening_month' => '2026-08-01',
        'opening_balance_minor' => 100000000,
        'rate_type' => 'variable',
        'rate' => '4.0000',
        'monthly_amortisation_minor' => 100000,
    ])->assertCreated());

    expect($scenario[0])->toBe('mortgages for update')
        ->and(collect($scenario)->filter(fn (string $lock): bool => str_starts_with($lock, 'households '))->all())->toBe([])
        ->and($part[0])->toBe('mortgages for update')
        ->and(collect($part)->filter(fn (string $lock): bool => str_starts_with($lock, 'households '))->all())->toBe([]);
});

it('locks the household before the part when a part is deleted', function (): void {
    $locks = locksTakenBy(fn () => $this->withHeaders(lockBearer($this->sam, 'delete'))->deleteJson('/api/v1/mortgage/parts/'.$this->part->id)->assertNoContent());

    expect(array_slice($locks, 0, 2))->toBe(['households for no key update', 'mortgage_parts for update'])
        ->and(householdLockedFirst($locks))->toBeTrue();
});

it('locks the household first, exclusively, when a term or a cost version is deleted', function (): void {
    $term = MortgagePartTerm::factory()->for($this->part, 'part')->create(['valid_from' => '2027-03-01', 'rate' => '2.0000', 'monthly_amortisation_minor' => 1]);
    $group = CostGroup::factory()->for($this->household)->create(['name' => 'Boende']);
    $item = CostItem::factory()->for($this->household)->for($group, 'group')->create(['name' => 'El']);
    $version = CostItemVersion::factory()->for($item, 'item')->create(['amount_minor' => 1100000, 'valid_from' => '2027-03-01']);

    $termLocks = locksTakenBy(fn () => $this->withHeaders(lockBearer($this->sam, 'delete'))->deleteJson('/api/v1/mortgage/parts/'.$this->part->id.'/terms/'.$term->id)->assertNoContent());
    $versionLocks = locksTakenBy(fn () => $this->withHeaders(lockBearer($this->sam, 'delete'))->deleteJson('/api/v1/cost-items/'.$item->id.'/versions/'.$version->id)->assertNoContent());

    expect($termLocks[0])->toBe('households for update')
        ->and(householdLockedFirst($termLocks))->toBeTrue()
        ->and($versionLocks[0])->toBe('households for update')
        ->and(householdLockedFirst($versionLocks))->toBeTrue();
});

it('locks the household before the versions when a cost item is deleted', function (): void {
    $group = CostGroup::factory()->for($this->household)->create(['name' => 'Boende']);
    $item = CostItem::factory()->for($this->household)->for($group, 'group')->create(['name' => 'El']);
    CostItemVersion::factory()->for($item, 'item')->create(['amount_minor' => 1100000, 'valid_from' => '2026-08-01']);

    $locks = locksTakenBy(fn () => $this->withHeaders(lockBearer($this->sam, 'delete'))->deleteJson('/api/v1/cost-items/'.$item->id)->assertNoContent());

    expect($locks[0])->toBe('households for no key update')
        ->and(householdLockedFirst($locks))->toBeTrue();
});

it('locks the household without blocking audits when an amortisation rule is added', function (): void {
    $locks = locksTakenBy(fn () => $this->withHeaders(lockBearer($this->sam, 'create'))->postJson('/api/v1/amortisation/rules', [
        'valid_from' => '2027-01-01',
        'ltv_over_percent' => '0',
        'required_percent' => '0',
        'source' => 'Test',
    ])->assertCreated());

    expect($locks)->toBe(['households for no key update']);
});

it('keeps the shared lock of the household when a month opens', function (): void {
    $group = CostGroup::factory()->for($this->household)->create(['name' => 'Boende']);
    $item = CostItem::factory()->for($this->household)->for($group, 'group')->create(['name' => 'El']);
    CostItemVersion::factory()->for($item, 'item')->create(['amount_minor' => 1100000, 'split_rule' => SplitRule::IncomeShare, 'valid_from' => '2026-08-01']);

    $locks = locksTakenBy(fn () => resolve(MonthOpener::class)->open($this->household->fresh(), CarbonImmutable::parse('2026-12-01')));

    expect($locks)->toContain('households for key share')
        ->and(householdLockedFirst($locks))->toBeTrue();
});

it('locks the household so that no month can open, then the months in order, when a contribution or the payer is changed', function (): void {
    foreach (['2026-10', '2026-11', '2026-12'] as $month) {
        resolve(MonthOpener::class)->open($this->household->fresh(), CarbonImmutable::parse($month.'-01'));
    }

    $path = '/api/v1/members/'.$this->alex->id.'/contributions/2026-11';
    $months = [];
    $set = locksTakenBy(function () use ($path, &$months): void {
        DB::listen(function ($query) use (&$months): void {
            if (str_contains($query->sql, 'from "cost_months"') && str_ends_with($query->sql, 'for update')) {
                $months[] = $query->sql;
            }
        });

        $this->withHeaders(lockBearer($this->sam, 'update'))->putJson($path, ['kind' => 'fixed', 'amount_minor' => 100000])->assertCreated();
    });
    $removed = locksTakenBy(fn () => $this->withHeaders(lockBearer($this->sam, 'delete'))->deleteJson($path)->assertNoContent());
    $payer = locksTakenBy(fn () => $this->withHeaders(lockBearer($this->sam, 'update'))->patchJson('/api/v1/household', ['payer_id' => $this->alex->id])->assertOk());

    // A month being opened holds `for key share`, which only `for update` waits for: `for no key update` would let it by.
    expect(array_slice($set, 0, 2))->toBe(['households for update', 'cost_months for update'])
        ->and($months[0])->toContain('order by "month" asc')
        ->and(array_slice($removed, 0, 2))->toBe(['households for update', 'cost_months for update'])
        ->and($payer[0])->toBe('households for update');
});

it('takes the shared lock of the household before a month is changed or refreshed', function (): void {
    $month = resolve(MonthOpener::class)->open($this->household->fresh(), CarbonImmutable::parse('2026-12-01'));

    // The audit of a change takes it in any case: after the month's lock it would cross a contribution change, which holds
    // the household and waits for the month.
    $edited = locksTakenBy(fn () => resolve(MonthEditor::class)->update($month, $this->alex, ['received' => true]));
    $refreshed = locksTakenBy(fn () => resolve(MonthRefresher::class)->refresh($month));
    $all = locksTakenBy(fn () => resolve(MonthRefresher::class)->refreshAll($this->household, $this->household->costMonths()->get()));

    expect(array_slice($edited, 0, 2))->toBe(['households for key share', 'cost_months for update'])
        ->and(array_slice($refreshed, 0, 2))->toBe(['households for key share', 'cost_months for update'])
        ->and(array_slice($all, 0, 2))->toBe(['households for key share', 'cost_months for update']);
});
