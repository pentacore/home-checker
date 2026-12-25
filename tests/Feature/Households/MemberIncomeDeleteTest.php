<?php

declare(strict_types=1);

use App\Audit\Audit;
use App\Costs\CostMonth;
use App\Costs\Events\CostRulesChanged;
use App\Households\Household;
use App\Households\MemberIncome;
use App\Models\User;
use App\Money\Money;
use Illuminate\Support\Facades\Event;

beforeEach(function (): void {
    $this->household = Household::factory()->create(['name' => 'Home']);
    $this->sam = User::factory()->inHousehold($this->household)->create(['name' => 'Sam', 'locale' => 'en']);
    $this->alex = User::factory()->inHousehold($this->household)->create(['name' => 'Alex', 'locale' => 'sv']);
    $this->household->update(['payer_id' => $this->sam->id]);

    $this->first = MemberIncome::factory()->create(['user_id' => $this->sam->id, 'amount' => Money::of(3640000, 'SEK'), 'valid_from' => '2026-08-01']);
    $this->typo = MemberIncome::factory()->create(['user_id' => $this->sam->id, 'amount' => Money::of(41000000, 'SEK'), 'valid_from' => '2026-11-15']);

    $this->otherHousehold = Household::factory()->create(['name' => 'Other']);
    $this->stranger = User::factory()->inHousehold($this->otherHousehold)->create(['name' => 'Stranger']);
    $this->strangerIncome = MemberIncome::factory()->create(['user_id' => $this->stranger->id, 'valid_from' => '2027-01-01']);
});

/**
 * @return array<string, string>
 */
function incomeBearer(User $user, string ...$abilities): array
{
    resolve('auth')->forgetGuards();

    return ['Authorization' => 'Bearer '.$user->createToken('t', array_values($abilities))->plainTextToken];
}

it('deletes an income that starts after the latest stored month, audited, and refreshes the open months from it', function (): void {
    CostMonth::factory()->for($this->household)->create(['month' => '2026-11-01']);
    Event::fake([CostRulesChanged::class]);

    // Either member may delete the other's income, as either may add one.
    $this->withHeaders(incomeBearer($this->alex, 'delete'))
        ->deleteJson('/api/v1/member-incomes/'.$this->typo->id)
        ->assertNoContent();

    $audit = Audit::query()->where('auditable_type', 'member_income')->where('auditable_id', $this->typo->id)->where('event', 'deleted')->sole();

    expect(MemberIncome::query()->whereKey($this->typo->id)->exists())->toBeFalse()
        ->and(MemberIncome::query()->whereKey($this->first->id)->exists())->toBeTrue()
        ->and($audit->household_id)->toBe($this->household->id)
        ->and($audit->user_id)->toBe($this->alex->id)
        ->and($audit->old_values)->toMatchArray(['amount_minor' => 41000000, 'valid_from' => '2026-11-15']);

    Event::assertDispatched(fn (CostRulesChanged $event): bool => $event->household->is($this->household)
        && $event->fromMonth->toDateString() === '2026-11-01');
});

it('refuses with 409 to delete an income a stored month rests on', function (string $latest): void {
    CostMonth::factory()->for($this->household)->create(['month' => $latest]);

    $this->withHeaders(incomeBearer($this->sam, 'delete'))
        ->deleteJson('/api/v1/member-incomes/'.$this->typo->id)
        ->assertConflict()
        ->assertExactJson(['message' => 'An income that a stored month rests on cannot be deleted. Only an income that starts after the latest stored month can.']);

    expect(MemberIncome::query()->whereKey($this->typo->id)->exists())->toBeTrue()
        ->and(Audit::query()->where('auditable_type', 'member_income')->where('event', 'deleted')->exists())->toBeFalse();
})->with([
    'the month it starts in is a later month' => ['2026-12-01'],
    'a month long after it' => ['2027-06-01'],
]);

it('answers the refusal in the language of the caller', function (): void {
    CostMonth::factory()->for($this->household)->create(['month' => '2026-12-01']);

    $this->withHeaders(incomeBearer($this->alex, 'delete'))
        ->deleteJson('/api/v1/member-incomes/'.$this->typo->id)
        ->assertConflict()
        ->assertExactJson(['message' => 'En inkomst som en sparad månad vilar på kan inte tas bort. Bara en inkomst som börjar efter den senaste sparade månaden kan det.']);
});

it('deletes any income while the household has stored no month', function (): void {
    $this->withHeaders(incomeBearer($this->sam, 'delete'))
        ->deleteJson('/api/v1/member-incomes/'.$this->first->id)
        ->assertNoContent();

    expect(MemberIncome::query()->whereKey($this->first->id)->exists())->toBeFalse();
});

it('does not reach an income of another household, nor one that does not exist', function (string $id): void {
    $this->withHeaders(incomeBearer($this->sam, 'delete'))
        ->deleteJson('/api/v1/member-incomes/'.($id === 'stranger' ? $this->strangerIncome->id : $id))
        ->assertNotFound()
        ->assertExactJson(['message' => 'Not found.']);

    expect(MemberIncome::query()->whereKey($this->strangerIncome->id)->exists())->toBeTrue();
})->with([
    'another household' => ['stranger'],
    'no such income' => ['999999'],
    'longer than a bigint' => [str_repeat('9', 20)],
]);

it('needs the delete ability', function (): void {
    $this->withHeaders(incomeBearer($this->sam, 'read', 'create', 'update'))
        ->deleteJson('/api/v1/member-incomes/'.$this->typo->id)
        ->assertForbidden();

    expect(MemberIncome::query()->whereKey($this->typo->id)->exists())->toBeTrue();
});

it('deletes an income through its mcp tool', function (): void {
    resolve('auth')->forgetGuards();

    $response = $this->withHeaders(incomeBearer($this->sam, 'delete'))->postJson('/mcp', [
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => 'tools/call',
        'params' => ['name' => 'homechecker_member_incomes_delete', 'arguments' => ['income' => $this->typo->id]],
    ])->assertOk();

    expect($response->json('result.isError'))->toBeFalse()
        ->and(MemberIncome::query()->whereKey($this->typo->id)->exists())->toBeFalse()
        ->and(Audit::query()->where('auditable_type', 'member_income')->where('event', 'deleted')->sole()->channel)->toBe('mcp');
});
