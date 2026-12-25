<?php

declare(strict_types=1);

use App\Audit\Audit;
use App\Costs\ContributionKind;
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
    MemberIncome::factory()->for($this->sam)->create(['amount' => Money::of(3640000, 'SEK'), 'valid_from' => '2026-08-01']);
    MemberIncome::factory()->for($this->alex)->create(['amount' => Money::of(2480000, 'SEK'), 'valid_from' => '2026-08-01']);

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

/**
 * An open November of four: Sam pays, Alex and Kim are on a share (Kim earns 31 000) and Robin pays 1 500 a month.
 *
 * @return array{0: User, 1: User} Kim and Robin.
 */
function openNovemberOfFour(Household $household): array
{
    $kim = User::factory()->inHousehold($household)->create(['name' => 'Kim', 'locale' => 'en']);
    MemberIncome::factory()->for($kim)->create(['amount' => Money::of(3100000, 'SEK'), 'valid_from' => '2026-08-01']);
    $robin = User::factory()->inHousehold($household)->create(['name' => 'Robin', 'locale' => 'en']);
    $robin->contributions()->sole()->update(['kind' => ContributionKind::Fixed, 'amount_minor' => 150000]);
    resolve(MonthOpener::class)->open($household, CarbonImmutable::parse('2026-11-01'));

    return [$kim, $robin];
}

it('stores an override with a required reason and shows it in the month', function (): void {
    $this->withHeaders(transferBearer($this->sam, 'update'))
        ->patchJson('/api/v1/months/2026-12/transfers/'.$this->alex->id, ['override' => ['amount_minor' => 322000, 'reason' => 'The sheet used 39 %']])
        ->assertOk()
        ->assertJsonPath('data.status', 'open')
        ->assertJsonPath('data.transfers.0.override', ['minor' => 322000, 'currency' => 'SEK'])
        ->assertJsonPath('data.transfers.0.override_reason', 'The sheet used 39 %')
        ->assertJsonPath('data.transfers.0.effective', ['minor' => 322000, 'currency' => 'SEK'])
        ->assertJsonPath('data.totals.payer_remainder', ['minor' => 824450 - 322000, 'currency' => 'SEK'])
        ->assertJsonCount(2, 'data.lines');

    expect($this->month->participants()->sole()->override_minor)->toBe(322000)
        ->and($this->month->participants()->sole()->override_reason)->toBe('The sheet used 39 %');

    // The calculated transfer stays beside it, and the month shows both.
    $this->withHeaders(transferBearer($this->sam, 'read'))
        ->getJson('/api/v1/months/2026-12')
        ->assertJsonPath('data.transfers.0.override', ['minor' => 322000, 'currency' => 'SEK'])
        ->assertJsonPath('data.transfers.0.calculated', ['minor' => 340000, 'currency' => 'SEK']);

    // Null takes the override, and its reason, away.
    $this->withHeaders(transferBearer($this->sam, 'update'))
        ->patchJson('/api/v1/months/2026-12/transfers/'.$this->alex->id, ['override' => null])
        ->assertOk()
        ->assertJsonPath('data.transfers.0.override', null)
        ->assertJsonPath('data.transfers.0.override_reason', null)
        ->assertJsonPath('data.transfers.0.effective', ['minor' => 340000, 'currency' => 'SEK']);

    expect($this->month->participants()->sole()->override_minor)->toBeNull()
        ->and($this->month->participants()->sole()->override_reason)->toBeNull();
});

it('refuses an override without a reason or without an amount', function (array $override, string $field): void {
    $this->withHeaders(transferBearer($this->sam, 'update'))
        ->patchJson('/api/v1/months/2026-12/transfers/'.$this->alex->id, ['override' => $override])
        ->assertUnprocessable()
        ->assertJsonValidationErrors($field);

    expect($this->month->participants()->sole()->override_minor)->toBeNull();
})->with([
    'no reason' => [['amount_minor' => 322000], 'override.reason'],
    'blank reason' => [['amount_minor' => 322000, 'reason' => '   '], 'override.reason'],
    'empty reason' => [['amount_minor' => 322000, 'reason' => ''], 'override.reason'],
    'no amount' => [['reason' => 'Because'], 'override.amount_minor'],
]);

it('refuses an override below zero or above the shared amount', function (): void {
    $sv = $this->withHeaders(transferBearer($this->alex, 'update'))
        ->patchJson('/api/v1/months/2026-12/transfers/'.$this->alex->id, ['override' => ['amount_minor' => 824451, 'reason' => 'Too much']])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('override.amount_minor');

    expect($sv->json('errors')['override.amount_minor'][0])->toBe('Överföringen kan inte vara större än månadens delade belopp.');

    $en = $this->withHeaders(transferBearer($this->sam, 'update'))
        ->patchJson('/api/v1/months/2026-12/transfers/'.$this->alex->id, ['override' => ['amount_minor' => 900000, 'reason' => 'Too much']])
        ->assertUnprocessable();

    expect($en->json('errors')['override.amount_minor'][0])->toBe('The transfer cannot be larger than the shared amount of the month.');

    $this->withHeaders(transferBearer($this->sam, 'update'))
        ->patchJson('/api/v1/months/2026-12/transfers/'.$this->alex->id, ['override' => ['amount_minor' => -1, 'reason' => 'Negative']])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('override.amount_minor');

    expect($this->month->participants()->sole()->override_minor)->toBeNull();

    // The shared amount itself, and nothing at all, are fine. With one transfer in the month the payer remainder is never negative.
    $this->withHeaders(transferBearer($this->sam, 'update'))
        ->patchJson('/api/v1/months/2026-12/transfers/'.$this->alex->id, ['override' => ['amount_minor' => 824450, 'reason' => 'Alex pays it all']])
        ->assertOk()
        ->assertJsonPath('data.totals.payer_remainder', ['minor' => 0, 'currency' => 'SEK']);
    $this->withHeaders(transferBearer($this->sam, 'update'))
        ->patchJson('/api/v1/months/2026-12/transfers/'.$this->alex->id, ['override' => ['amount_minor' => 0, 'reason' => 'Nothing this month']])
        ->assertOk();
});

it('counts funding from savings out of the shared amount an override may reach', function (): void {
    $rent = CostMonthLine::query()->where('cost_month_id', $this->month->id)->where('item_name', 'Avgift')->sole();
    $this->withHeaders(transferBearer($this->sam, 'update'))->patchJson('/api/v1/months/2026-12/lines/'.$rent->id, ['from_savings_minor' => 290000])->assertOk();

    $this->withHeaders(transferBearer($this->sam, 'update'))
        ->patchJson('/api/v1/months/2026-12/transfers/'.$this->alex->id, ['override' => ['amount_minor' => 534451, 'reason' => 'Too much']])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('override.amount_minor');
    $this->withHeaders(transferBearer($this->sam, 'update'))
        ->patchJson('/api/v1/months/2026-12/transfers/'.$this->alex->id, ['override' => ['amount_minor' => 534450, 'reason' => 'All of it']])
        ->assertOk();
});

it('will not close a month whose override has grown above the shared amount', function (): void {
    $this->withHeaders(transferBearer($this->sam, 'update'))
        ->patchJson('/api/v1/months/2026-12/transfers/'.$this->alex->id, ['override' => ['amount_minor' => 800000, 'reason' => 'Agreed']])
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
        ->patchJson('/api/v1/months/2026-12/transfers/'.$this->alex->id, ['override' => ['amount_minor' => 322000, 'reason' => 'Late']])
        ->assertConflict()
        ->assertExactJson(['message' => 'The month 2026-12 is closed. Reopen it before changing it.']);

    // An override together with received is refused as a whole.
    $this->withHeaders(transferBearer($this->sam, 'update'))
        ->patchJson('/api/v1/months/2026-12/transfers/'.$this->alex->id, ['override' => null, 'received' => true])
        ->assertConflict();

    expect($this->month->participants()->sole()->received_at)->toBeNull();

    $this->withHeaders(transferBearer($this->sam, 'update'))
        ->patchJson('/api/v1/months/2026-12/transfers/'.$this->alex->id, ['received' => true])
        ->assertOk()
        ->assertJsonPath('data.status', 'closed');

    expect($this->month->participants()->sole()->received_at)->not->toBeNull()
        ->and($this->month->participants()->sole()->override_minor)->toBeNull();
});

it('marks and clears received', function (): void {
    $response = $this->withHeaders(transferBearer($this->sam, 'update'))
        ->patchJson('/api/v1/months/2026-12/transfers/'.$this->alex->id, ['received' => true])
        ->assertOk()
        ->assertJsonPath('data.status', 'open');

    expect($response->json('data.transfers.0.received_at'))->toStartWith('2026-12-17T10:00:00')
        ->and($this->month->participants()->sole()->received_at?->toDateTimeString())->toBe('2026-12-17 10:00:00');

    // Marking it again keeps the first time.
    $this->travelTo('2026-12-18 08:00:00');
    $this->withHeaders(transferBearer($this->sam, 'update'))->patchJson('/api/v1/months/2026-12/transfers/'.$this->alex->id, ['received' => true])->assertOk();

    expect($this->month->participants()->sole()->received_at?->toDateTimeString())->toBe('2026-12-17 10:00:00');

    $this->withHeaders(transferBearer($this->sam, 'update'))
        ->patchJson('/api/v1/months/2026-12/transfers/'.$this->alex->id, ['received' => false])
        ->assertOk()
        ->assertJsonPath('data.transfers.0.received_at', null);

    expect($this->month->participants()->sole()->received_at)->toBeNull();

    $this->withHeaders(transferBearer($this->sam, 'update'))
        ->patchJson('/api/v1/months/2026-12/transfers/'.$this->alex->id, ['received' => 'maybe'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('received');
});

it('keeps the override when a month is reopened and closed again', function (): void {
    $this->withHeaders(transferBearer($this->sam, 'update'))
        ->patchJson('/api/v1/months/2026-12/transfers/'.$this->alex->id, ['override' => ['amount_minor' => 322000, 'reason' => 'Agreed']])
        ->assertOk();
    $this->withHeaders(transferBearer($this->sam, 'update'))->postJson('/api/v1/months/2026-12/close')->assertOk()
        ->assertJsonPath('data.transfers.0.effective', ['minor' => 322000, 'currency' => 'SEK'])
        ->assertJsonPath('data.transfers.0.calculated', ['minor' => 340000, 'currency' => 'SEK']);
    $this->withHeaders(transferBearer($this->sam, 'update'))->postJson('/api/v1/months/2026-12/reopen')->assertOk()
        ->assertJsonPath('data.transfers.0.override', ['minor' => 322000, 'currency' => 'SEK']);
});

it('is scoped to the household and needs the update ability', function (): void {
    $other = Household::factory()->create(['name' => 'Other']);
    $stranger = User::factory()->inHousehold($other)->create(['name' => 'Stranger']);

    // A person of another household does not exist for the stranger, and their own month 2026-12 is only planned, so 409.
    $this->withHeaders(transferBearer($stranger, 'update'))->patchJson('/api/v1/months/2026-12/transfers/'.$this->alex->id, ['received' => true])->assertNotFound();
    $this->withHeaders(transferBearer($stranger, 'update'))->patchJson('/api/v1/months/2026-12/transfers/'.$stranger->id, ['received' => true])->assertConflict();
    $this->withHeaders(transferBearer($this->sam, 'read', 'create', 'delete'))->patchJson('/api/v1/months/2026-12/transfers/'.$this->alex->id, ['received' => true])->assertForbidden();

    expect($this->month->participants()->sole()->received_at)->toBeNull()
        ->and(CostMonth::query()->count())->toBe(1);
});

it('sets an override for one person without moving the others', function (): void {
    [$kim, $robin] = openNovemberOfFour($this->household);

    $response = $this->withHeaders(transferBearer($this->sam, 'update'))
        ->patchJson('/api/v1/months/2026-11/transfers/'.$kim->id, ['override' => ['amount_minor' => 100000, 'reason' => 'Kim was away']])
        ->assertOk()
        ->assertJsonPath('data.month', '2026-11')
        ->assertJsonCount(2, 'data.lines')
        ->assertJsonPath('data.transfers.*.member_id', [$this->alex->id, $kim->id, $robin->id])
        ->assertJsonPath('data.transfers.*.calculated.minor', [190000, 230000, 150000])
        ->assertJsonPath('data.transfers.*.effective.minor', [190000, 100000, 150000])
        ->assertJsonPath('data.transfers.*.override_reason', [null, 'Kim was away', null])
        ->assertJsonPath('data.totals.payer_remainder.minor', 824450 - 440000);

    expect($response->json('data.transfers.0.override'))->toBeNull()
        ->and($response->json('data.transfers.2.override'))->toBeNull();

    // A fixed amount can be set by hand too.
    $this->withHeaders(transferBearer($this->sam, 'update'))
        ->patchJson('/api/v1/months/2026-11/transfers/'.$robin->id, ['override' => ['amount_minor' => 0, 'reason' => 'Between jobs']])
        ->assertOk()
        ->assertJsonPath('data.transfers.*.calculated.minor', [190000, 230000, 150000])
        ->assertJsonPath('data.transfers.*.effective.minor', [190000, 100000, 0])
        ->assertJsonPath('data.totals.payer_remainder.minor', 824450 - 290000);
});

it('marks one persons transfer as received on a closed month', function (): void {
    [$kim] = openNovemberOfFour($this->household);
    $this->withHeaders(transferBearer($this->sam, 'update'))->postJson('/api/v1/months/2026-11/close')
        ->assertOk()
        ->assertJsonPath('data.transfers.*.effective.minor', [190000, 230000, 150000]);

    $response = $this->withHeaders(transferBearer($this->sam, 'update'))
        ->patchJson('/api/v1/months/2026-11/transfers/'.$kim->id, ['received' => true])
        ->assertOk()
        ->assertJsonPath('data.status', 'closed')
        ->assertJsonPath('data.transfers.0.received_at', null)
        ->assertJsonPath('data.transfers.2.received_at', null);

    expect($response->json('data.transfers.1.received_at'))->toStartWith('2026-12-17T10:00:00');

    // Kim no longer takes part, and has moved out; what they transferred is still theirs to mark.
    $kim->forceFill(['deactivated_at' => now()])->save();
    $this->withHeaders(transferBearer($this->sam, 'update'))
        ->patchJson('/api/v1/months/2026-11/transfers/'.$kim->id, ['received' => false])
        ->assertOk()
        ->assertJsonPath('data.transfers.1.received_at', null);
});

it('answers 404 for a member who is not in the month', function (): void {
    [$kim] = openNovemberOfFour($this->household);

    // Kim joined after December was opened, and the payer transfers nothing.
    foreach ([$kim->id, $this->sam->id, 999999] as $id) {
        foreach ([['received' => true], ['override' => ['amount_minor' => 100, 'reason' => 'No']]] as $body) {
            $this->withHeaders(transferBearer($this->sam, 'update'))
                ->patchJson('/api/v1/months/2026-12/transfers/'.$id, $body)
                ->assertNotFound()
                ->assertExactJson(['message' => 'Not found.']);
        }
    }

    // The old way in is gone.
    $this->withHeaders(transferBearer($this->sam, 'update'))->patchJson('/api/v1/months/2026-12', ['transfer_received' => true])->assertMethodNotAllowed();

    expect($this->month->participants()->sole()->received_at)->toBeNull();
});

it('refuses an override above the shared total', function (): void {
    [$kim, $robin] = openNovemberOfFour($this->household);

    foreach ([$kim, $robin] as $member) {
        $this->withHeaders(transferBearer($this->sam, 'update'))
            ->patchJson('/api/v1/months/2026-11/transfers/'.$member->id, ['override' => ['amount_minor' => 824451, 'reason' => 'Too much']])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('override.amount_minor');
    }

    // Up to the shared total is allowed, and then the payer has a surplus from what the others transfer.
    $this->withHeaders(transferBearer($this->sam, 'update'))
        ->patchJson('/api/v1/months/2026-11/transfers/'.$kim->id, ['override' => ['amount_minor' => 824450, 'reason' => 'All of it']])
        ->assertOk()
        ->assertJsonPath('data.totals.payer_remainder.minor', -340000);
});

it('changes one transfer through the tool', function (): void {
    [$kim] = openNovemberOfFour($this->household);

    $response = $this->postJson('/mcp', [
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => 'tools/call',
        'params' => ['name' => 'homechecker_month_transfers_update', 'arguments' => ['month' => '2026-11', 'member' => $kim->id, 'body' => ['received' => true]]],
    ], transferBearer($this->sam, 'update'))->assertOk();

    expect($response->json('result.isError'))->toBeFalse()
        ->and(array_map(is_null(...), array_column(json_decode((string) $response->json('result.content.0.text'), true)['data']['transfers'], 'received_at')))->toBe([true, false, true]);

    // The audit trail says who changed whose transfer, and through which tool.
    $transfer = $this->household->costMonths()->where('month', '2026-11-01')->sole()->participants()->where('user_id', $kim->id)->sole();
    $entry = Audit::query()->where('auditable_type', 'cost_month_member')->where('event', 'updated')->sole();

    expect($entry->auditable_id)->toBe($transfer->id)
        ->and($entry->user_id)->toBe($this->sam->id)
        ->and($entry->household_id)->toBe($this->household->id)
        ->and($entry->channel)->toBe('mcp')
        ->and($entry->tool)->toBe('homechecker_month_transfers_update')
        ->and(array_keys($entry->new_values))->toBe(['received_at']);
});
