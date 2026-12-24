<?php

declare(strict_types=1);

use App\Costs\CostGroup;
use App\Costs\CostItem;
use App\Costs\CostItemVersion;
use App\Costs\CostMonth;
use App\Costs\CostMonthLine;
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
    MemberIncome::factory()->for($this->sam)->create(['amount' => Money::of(3800000, 'SEK'), 'valid_from' => '2026-08-01']);
    MemberIncome::factory()->for($this->alex)->create(['amount' => Money::of(2100000, 'SEK'), 'valid_from' => '2026-08-01']);

    $this->group = CostGroup::factory()->for($this->household)->create(['name' => 'Boende']);
    $this->rent = CostItem::factory()->for($this->household)->for($this->group, 'group')->create(['name' => 'Avgift']);
    CostItemVersion::factory()->for($this->rent, 'item')->create(['amount_minor' => 784550, 'split_rule' => SplitRule::IncomeShare, 'valid_from' => '2026-08-01']);
    $this->broadband = CostItem::factory()->for($this->household)->for($this->group, 'group')->create(['name' => 'Bredband']);
    CostItemVersion::factory()->for($this->broadband, 'item')->create(['amount_minor' => 39900, 'split_rule' => SplitRule::Equal, 'valid_from' => '2026-08-01']);

    $this->month = resolve(MonthOpener::class)->open($this->household, CarbonImmutable::parse('2026-12-01'));
});

/**
 * @return array<string, string>
 */
function transferBearer(User $user, string ...$abilities): array
{
    // The test app is reused between requests; forget the user the last token resolved to.
    resolve('auth')->forgetGuards();

    return ['Authorization' => 'Bearer '.$user->createToken('t', array_values($abilities))->plainTextToken];
}

it('stores an override with a required reason and shows it in the month', function (): void {
    $this->withHeaders(transferBearer($this->sam, 'update'))
        ->patchJson('/api/v1/months/2026-12', ['transfer_override' => ['amount_minor' => 263000, 'reason' => 'The sheet used 36 %']])
        ->assertOk()
        ->assertJsonPath('data.status', 'open')
        ->assertJsonPath('data.transfer.override', ['minor' => 263000, 'currency' => 'SEK'])
        ->assertJsonPath('data.transfer.override_reason', 'The sheet used 36 %')
        ->assertJsonPath('data.transfer.effective', ['minor' => 263000, 'currency' => 'SEK'])
        ->assertJsonPath('data.totals.payer_remainder', ['minor' => 824450 - 263000, 'currency' => 'SEK'])
        ->assertJsonCount(2, 'data.lines');

    expect($this->month->participants()->sole()->override_minor)->toBe(263000)
        ->and($this->month->participants()->sole()->override_reason)->toBe('The sheet used 36 %');

    // The calculated transfer stays beside it, and the month shows both.
    $this->withHeaders(transferBearer($this->sam, 'read'))
        ->getJson('/api/v1/months/2026-12')
        ->assertJsonPath('data.transfer.override', ['minor' => 263000, 'currency' => 'SEK'])
        ->assertJsonPath('data.transfer.calculated', ['minor' => 300000, 'currency' => 'SEK']);

    // Null takes the override, and its reason, away.
    $this->withHeaders(transferBearer($this->sam, 'update'))
        ->patchJson('/api/v1/months/2026-12', ['transfer_override' => null])
        ->assertOk()
        ->assertJsonPath('data.transfer.override', null)
        ->assertJsonPath('data.transfer.override_reason', null)
        ->assertJsonPath('data.transfer.effective', ['minor' => 300000, 'currency' => 'SEK']);

    expect($this->month->participants()->sole()->override_minor)->toBeNull()
        ->and($this->month->participants()->sole()->override_reason)->toBeNull();
});

it('refuses an override without a reason or without an amount', function (array $override, string $field): void {
    $this->withHeaders(transferBearer($this->sam, 'update'))
        ->patchJson('/api/v1/months/2026-12', ['transfer_override' => $override])
        ->assertUnprocessable()
        ->assertJsonValidationErrors($field);

    expect($this->month->participants()->sole()->override_minor)->toBeNull();
})->with([
    'no reason' => [['amount_minor' => 263000], 'transfer_override.reason'],
    'blank reason' => [['amount_minor' => 263000, 'reason' => '   '], 'transfer_override.reason'],
    'empty reason' => [['amount_minor' => 263000, 'reason' => ''], 'transfer_override.reason'],
    'no amount' => [['reason' => 'Because'], 'transfer_override.amount_minor'],
]);

it('refuses an override below zero or above the shared amount', function (): void {
    $sv = $this->withHeaders(transferBearer($this->alex, 'update'))
        ->patchJson('/api/v1/months/2026-12', ['transfer_override' => ['amount_minor' => 824451, 'reason' => 'Too much']])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('transfer_override.amount_minor');

    expect($sv->json('errors')['transfer_override.amount_minor'][0])->toBe('Överföringen kan inte vara större än månadens delade belopp.');

    $en = $this->withHeaders(transferBearer($this->sam, 'update'))
        ->patchJson('/api/v1/months/2026-12', ['transfer_override' => ['amount_minor' => 900000, 'reason' => 'Too much']])
        ->assertUnprocessable();

    expect($en->json('errors')['transfer_override.amount_minor'][0])->toBe('The transfer cannot be larger than the shared amount of the month.');

    $this->withHeaders(transferBearer($this->sam, 'update'))
        ->patchJson('/api/v1/months/2026-12', ['transfer_override' => ['amount_minor' => -1, 'reason' => 'Negative']])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('transfer_override.amount_minor');

    expect($this->month->participants()->sole()->override_minor)->toBeNull();

    // The shared amount itself, and nothing at all, are fine: the payer remainder is never negative.
    $this->withHeaders(transferBearer($this->sam, 'update'))
        ->patchJson('/api/v1/months/2026-12', ['transfer_override' => ['amount_minor' => 824450, 'reason' => 'Partner pays it all']])
        ->assertOk()
        ->assertJsonPath('data.totals.payer_remainder', ['minor' => 0, 'currency' => 'SEK']);
    $this->withHeaders(transferBearer($this->sam, 'update'))
        ->patchJson('/api/v1/months/2026-12', ['transfer_override' => ['amount_minor' => 0, 'reason' => 'Nothing this month']])
        ->assertOk();
});

it('counts funding from savings out of the shared amount an override may reach', function (): void {
    $rent = CostMonthLine::query()->where('cost_month_id', $this->month->id)->where('item_name', 'Avgift')->sole();
    $this->withHeaders(transferBearer($this->sam, 'update'))->patchJson('/api/v1/months/2026-12/lines/'.$rent->id, ['from_savings_minor' => 400000])->assertOk();

    $this->withHeaders(transferBearer($this->sam, 'update'))
        ->patchJson('/api/v1/months/2026-12', ['transfer_override' => ['amount_minor' => 424451, 'reason' => 'Too much']])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('transfer_override.amount_minor');
    $this->withHeaders(transferBearer($this->sam, 'update'))
        ->patchJson('/api/v1/months/2026-12', ['transfer_override' => ['amount_minor' => 424450, 'reason' => 'All of it']])
        ->assertOk();
});

it('will not close a month whose override has grown above the shared amount', function (): void {
    $this->withHeaders(transferBearer($this->sam, 'update'))
        ->patchJson('/api/v1/months/2026-12', ['transfer_override' => ['amount_minor' => 800000, 'reason' => 'Agreed']])
        ->assertOk();

    // The shared amount falls below the override after it was set.
    $rent = CostMonthLine::query()->where('cost_month_id', $this->month->id)->where('item_name', 'Avgift')->sole();
    $this->withHeaders(transferBearer($this->sam, 'update'))->patchJson('/api/v1/months/2026-12/lines/'.$rent->id, ['actual_minor' => 100000])->assertOk();

    $this->withHeaders(transferBearer($this->sam, 'update'))
        ->postJson('/api/v1/months/2026-12/close')
        ->assertUnprocessable();

    expect($this->month->fresh()?->status->value)->toBe('open');
});

it('refuses an override on a closed month but accepts received', function (): void {
    $this->withHeaders(transferBearer($this->sam, 'update'))->postJson('/api/v1/months/2026-12/close')->assertOk();

    $this->withHeaders(transferBearer($this->sam, 'update'))
        ->patchJson('/api/v1/months/2026-12', ['transfer_override' => ['amount_minor' => 263000, 'reason' => 'Late']])
        ->assertConflict()
        ->assertExactJson(['message' => 'The month 2026-12 is closed. Reopen it before changing it.']);

    // An override together with received is refused as a whole.
    $this->withHeaders(transferBearer($this->sam, 'update'))
        ->patchJson('/api/v1/months/2026-12', ['transfer_override' => null, 'transfer_received' => true])
        ->assertConflict();

    expect($this->month->participants()->sole()->received_at)->toBeNull();

    $this->withHeaders(transferBearer($this->sam, 'update'))
        ->patchJson('/api/v1/months/2026-12', ['transfer_received' => true])
        ->assertOk()
        ->assertJsonPath('data.status', 'closed');

    expect($this->month->participants()->sole()->received_at)->not->toBeNull()
        ->and($this->month->participants()->sole()->override_minor)->toBeNull();
});

it('marks and clears received', function (): void {
    $response = $this->withHeaders(transferBearer($this->sam, 'update'))
        ->patchJson('/api/v1/months/2026-12', ['transfer_received' => true])
        ->assertOk()
        ->assertJsonPath('data.status', 'open');

    expect($response->json('data.transfer.received_at'))->toStartWith('2026-12-17T10:00:00')
        ->and($this->month->participants()->sole()->received_at?->toDateTimeString())->toBe('2026-12-17 10:00:00');

    // Marking it again keeps the first time.
    $this->travelTo('2026-12-18 08:00:00');
    $this->withHeaders(transferBearer($this->sam, 'update'))->patchJson('/api/v1/months/2026-12', ['transfer_received' => true])->assertOk();

    expect($this->month->participants()->sole()->received_at?->toDateTimeString())->toBe('2026-12-17 10:00:00');

    $this->withHeaders(transferBearer($this->sam, 'update'))
        ->patchJson('/api/v1/months/2026-12', ['transfer_received' => false])
        ->assertOk()
        ->assertJsonPath('data.transfer.received_at', null);

    expect($this->month->participants()->sole()->received_at)->toBeNull();

    $this->withHeaders(transferBearer($this->sam, 'update'))
        ->patchJson('/api/v1/months/2026-12', ['transfer_received' => 'maybe'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('transfer_received');
});

it('keeps the override when a month is reopened and closed again', function (): void {
    $this->withHeaders(transferBearer($this->sam, 'update'))
        ->patchJson('/api/v1/months/2026-12', ['transfer_override' => ['amount_minor' => 263000, 'reason' => 'Agreed']])
        ->assertOk();
    $this->withHeaders(transferBearer($this->sam, 'update'))->postJson('/api/v1/months/2026-12/close')->assertOk()
        ->assertJsonPath('data.transfer.effective', ['minor' => 263000, 'currency' => 'SEK'])
        ->assertJsonPath('data.transfer.calculated', ['minor' => 300000, 'currency' => 'SEK']);
    $this->withHeaders(transferBearer($this->sam, 'update'))->postJson('/api/v1/months/2026-12/reopen')->assertOk()
        ->assertJsonPath('data.transfer.override', ['minor' => 263000, 'currency' => 'SEK']);
});

it('is scoped to the household and needs the update ability', function (): void {
    $other = Household::factory()->create(['name' => 'Other']);
    $stranger = User::factory()->inHousehold($other)->create(['name' => 'Stranger']);

    // The stranger has no month 2026-12 of their own: theirs is planned, so 409, and ours is untouched.
    $this->withHeaders(transferBearer($stranger, 'update'))->patchJson('/api/v1/months/2026-12', ['transfer_received' => true])->assertConflict();
    $this->withHeaders(transferBearer($this->sam, 'read', 'create', 'delete'))->patchJson('/api/v1/months/2026-12', ['transfer_received' => true])->assertForbidden();

    expect($this->month->participants()->sole()->received_at)->toBeNull()
        ->and(CostMonth::query()->count())->toBe(1);
});
