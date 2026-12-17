<?php

declare(strict_types=1);

use App\Audit\Audit;
use App\Costs\CostGroup;
use App\Costs\CostItem;
use App\Costs\CostItemVersion;
use App\Costs\CostMonth;
use App\Costs\CostMonthLine;
use App\Costs\Exceptions\MonthIsClosed;
use App\Costs\MonthCloser;
use App\Costs\MonthOpener;
use App\Costs\MonthStatus;
use App\Costs\SplitRule;
use App\Households\Household;
use App\Households\MemberIncome;
use App\Models\User;
use App\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;

beforeEach(function (): void {
    $this->travelTo('2026-12-17 10:00:00');

    $this->household = Household::factory()->create(['name' => 'Home', 'partner_rounding_minor' => 10000]);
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
});

/**
 * @return array<string, string>
 */
function closerBearer(User $user, string ...$abilities): array
{
    // The test app is reused between requests; forget the user the last token resolved to.
    resolve('auth')->forgetGuards();

    return ['Authorization' => 'Bearer '.$user->createToken('t', array_values($abilities))->plainTextToken];
}

function closerDecember(): CostMonth
{
    return resolve(MonthOpener::class)->open(Household::query()->where('name', 'Home')->firstOrFail(), CarbonImmutable::parse('2026-12-01'));
}

it('freezes ratios, parts and the calculated transfer', function (): void {
    $month = closerDecember();

    $response = $this->withHeaders(closerBearer($this->sam, 'update'))
        ->postJson('/api/v1/months/2026-12/close')
        ->assertOk()
        ->assertJsonPath('data.status', 'closed')
        ->assertJsonPath('data.totals.pending_conversions', 0)
        ->assertJsonCount(2, 'data.lines');

    $month->refresh();
    $rent = CostMonthLine::query()->where('cost_month_id', $month->id)->where('item_name', 'Avgift')->sole();
    $broadband = CostMonthLine::query()->where('cost_month_id', $month->id)->where('item_name', 'Bredband')->sole();
    $partnerParts = $rent->partner_part_minor + $broadband->partner_part_minor;

    expect($month->status)->toBe(MonthStatus::Closed)
        ->and($month->closed_by)->toBe($this->sam->id)
        ->and($month->closed_at)->not->toBeNull()
        ->and($month->shared_total_minor)->toBe(824450)
        ->and($month->calculated_transfer_minor)->toBe((int) (ceil($partnerParts / 10000) * 10000))
        ->and($rent->partner_ratio)->toBe('0.3559322034')
        // 784 550 at 35,59322034 %, rounded half up.
        ->and($rent->partner_part_minor)->toBe(279247)
        ->and($broadband->partner_ratio)->toBe('0.5000000000')
        ->and($broadband->partner_part_minor)->toBe(19950)
        ->and($response->json('data.transfer.calculated.minor'))->toBe($month->calculated_transfer_minor)
        ->and($response->json('data.totals.shared.minor'))->toBe(824450);
});

it('converts lines that wait for a rate when it closes', function (): void {
    $month = closerDecember();
    $netflix = CostMonthLine::factory()->for($month, 'month')->create(['item_name' => 'Netflix', 'currency' => 'EUR', 'planned_minor' => 1299, 'base_minor' => null]);

    $this->withHeaders(closerBearer($this->sam, 'read'))
        ->getJson('/api/v1/months/2026-12')
        ->assertJsonPath('data.totals.pending_conversions', 1);

    Http::fake(['api.frankfurter.dev/*' => Http::response('{"amount":1.0,"base":"EUR","date":"2026-12-01","rates":{"SEK":11.5}}')]);

    $this->withHeaders(closerBearer($this->sam, 'update'))
        ->postJson('/api/v1/months/2026-12/close')
        ->assertOk()
        ->assertJsonPath('data.totals.pending_conversions', 0)
        ->assertJsonPath('data.totals.total', ['minor' => 824450 + 14939, 'currency' => 'SEK']);

    expect($netflix->fresh()?->base_minor)->toBe(14939)
        ->and($netflix->fresh()?->partner_part_minor)->toBe(7470);
});

it('fails and changes nothing when a rate is unavailable', function (): void {
    Http::fake(['api.frankfurter.dev/*' => Http::response('', 500)]);
    $month = closerDecember();
    $netflix = CostMonthLine::factory()->for($month, 'month')->create(['item_name' => 'Netflix', 'currency' => 'EUR', 'planned_minor' => 1299, 'base_minor' => null]);
    $disney = CostMonthLine::factory()->for($month, 'month')->create(['item_name' => 'Disney', 'currency' => 'EUR', 'planned_minor' => 999, 'base_minor' => null]);
    $audits = Audit::query()->count();

    $this->withHeaders(closerBearer($this->sam, 'update'))
        ->postJson('/api/v1/months/2026-12/close')
        ->assertUnprocessable()
        ->assertJsonPath('errors.lines', ['Netflix', 'Disney'])
        ->assertJsonPath('message', 'The month 2026-12 cannot be closed: no exchange rate is available right now for Netflix, Disney. Try again later or type a rate by hand.');

    $month->refresh();

    expect($month->status)->toBe(MonthStatus::Open)
        ->and($month->closed_at)->toBeNull()
        ->and($month->shared_total_minor)->toBeNull()
        ->and($netflix->fresh()?->base_minor)->toBeNull()
        ->and($netflix->fresh()?->partner_ratio)->toBeNull()
        ->and(CostMonthLine::query()->where('cost_month_id', $month->id)->whereNotNull('partner_ratio')->count())->toBe(0)
        ->and(Audit::query()->count())->toBe($audits);

    // A rate typed by hand is enough for the month to close.
    $this->withHeaders(closerBearer($this->sam, 'update'))->patchJson('/api/v1/months/2026-12/lines/'.$netflix->id, ['rate' => '11'])->assertOk();
    $this->withHeaders(closerBearer($this->sam, 'update'))->patchJson('/api/v1/months/2026-12/lines/'.$disney->id, ['rate' => '11'])->assertOk();
    $this->withHeaders(closerBearer($this->sam, 'update'))->postJson('/api/v1/months/2026-12/close')->assertOk();
});

it('does not change when incomes or rules change afterwards', function (): void {
    closerDecember();
    $this->withHeaders(closerBearer($this->sam, 'update'))->postJson('/api/v1/months/2026-12/close')->assertOk();

    $before = $this->withHeaders(closerBearer($this->sam, 'read'))->getJson('/api/v1/months/2026-12')->assertOk()->json('data');

    MemberIncome::factory()->for($this->alex)->create(['amount' => Money::of(9900000, 'SEK'), 'valid_from' => '2026-12-01']);
    CostItemVersion::factory()->for($this->rent, 'item')->create(['amount_minor' => 900000, 'split_rule' => SplitRule::Equal, 'valid_from' => '2026-12-01']);
    $this->household->update(['partner_rounding_minor' => 50000]);

    $after = $this->withHeaders(closerBearer($this->sam, 'read'))->getJson('/api/v1/months/2026-12')->assertOk()->json('data');

    expect($after)->toBe($before)
        ->and($after['totals']['total'])->toBe(['minor' => 824450, 'currency' => 'SEK']);
});

it('reopens, accepts a change and closes again with new figures and an audit trail', function (): void {
    Http::fake(['api.frankfurter.dev/*' => Http::response('{"amount":1.0,"base":"EUR","date":"2026-12-05","rates":{"SEK":11.5}}')]);
    $month = closerDecember();
    $netflix = CostMonthLine::factory()->for($month, 'month')->create(['item_name' => 'Netflix', 'currency' => 'EUR', 'planned_minor' => 1299, 'base_minor' => 14939, 'rate' => '11.50000000', 'rate_date' => '2026-12-05']);
    $rent = CostMonthLine::query()->where('cost_month_id', $month->id)->where('item_name', 'Avgift')->sole();

    $this->withHeaders(closerBearer($this->sam, 'update'))->postJson('/api/v1/months/2026-12/close')->assertOk();
    $firstShared = $month->fresh()?->shared_total_minor;

    $this->withHeaders(closerBearer($this->alex, 'update'))
        ->postJson('/api/v1/months/2026-12/reopen')
        ->assertOk()
        ->assertJsonPath('data.status', 'open');

    $month->refresh();

    // The frozen figures are gone and the rates stay.
    expect($month->status)->toBe(MonthStatus::Open)
        ->and($month->closed_at)->toBeNull()
        ->and($month->closed_by)->toBeNull()
        ->and($month->shared_total_minor)->toBeNull()
        ->and($month->calculated_transfer_minor)->toBeNull()
        ->and($rent->fresh()?->partner_ratio)->toBeNull()
        ->and($rent->fresh()?->partner_part_minor)->toBeNull()
        ->and($netflix->fresh()?->rate)->toBe('11.50000000')
        ->and($netflix->fresh()?->base_minor)->toBe(14939);

    $this->withHeaders(closerBearer($this->sam, 'update'))->patchJson('/api/v1/months/2026-12/lines/'.$rent->id, ['actual_minor' => 800000])->assertOk();
    $this->withHeaders(closerBearer($this->alex, 'update'))->postJson('/api/v1/months/2026-12/close')->assertOk();

    $month->refresh();

    expect($firstShared)->toBe(824450 + 14939)
        ->and($month->shared_total_minor)->toBe(800000 + 39900 + 14939)
        ->and($month->closed_by)->toBe($this->alex->id)
        ->and($rent->fresh()?->partner_part_minor)->toBe(284746);

    $monthAudits = Audit::query()->where('auditable_type', 'cost_month')->where('auditable_id', $month->id)->where('event', '!=', 'created')->orderBy('id')->get();
    $lineUpdate = Audit::query()->where('auditable_type', 'cost_month_line')->where('auditable_id', $rent->id)->where('event', 'updated')->whereNotNull('new_values->actual_minor')->sole();

    expect($monthAudits->pluck('event')->all())->toBe(['closed', 'reopened', 'closed'])
        ->and($monthAudits->pluck('user_id')->all())->toBe([$this->sam->id, $this->alex->id, $this->alex->id])
        ->and($monthAudits->pluck('channel')->unique()->all())->toBe(['api'])
        ->and($monthAudits[0]->new_values['shared_total_minor'])->toBe($firstShared)
        ->and($monthAudits[1]->new_values['status'])->toBe('open')
        ->and($lineUpdate->user_id)->toBe($this->sam->id)
        ->and($lineUpdate->channel)->toBe('api')
        ->and($lineUpdate->id)->toBeGreaterThan($monthAudits[1]->id)
        ->and($lineUpdate->id)->toBeLessThan($monthAudits[2]->id);
});

it('is race safe', function (): void {
    $month = closerDecember();
    // A second request that loaded the month before the first one closed it.
    $stale = CostMonth::query()->findOrFail($month->id);
    $staleLine = CostMonthLine::query()->where('cost_month_id', $month->id)->where('item_name', 'Avgift')->sole();

    $this->withHeaders(closerBearer($this->sam, 'update'))->postJson('/api/v1/months/2026-12/close')->assertOk();

    expect($stale->status)->toBe(MonthStatus::Open)
        ->and(fn (): CostMonth => resolve(MonthCloser::class)->close($stale, $this->alex))->toThrow(MonthIsClosed::class);

    $this->withHeaders(closerBearer($this->alex, 'update'))
        ->postJson('/api/v1/months/2026-12/close')
        ->assertConflict()
        ->assertExactJson(['message' => 'Månaden 2026-12 är stängd. Öppna den igen innan du ändrar den.']);

    // A change that raced the close finds the month closed under the lock and writes nothing.
    $this->withHeaders(closerBearer($this->sam, 'update'))->patchJson('/api/v1/months/2026-12/lines/'.$staleLine->id, ['actual_minor' => 1])->assertConflict();

    expect($month->fresh()?->closed_by)->toBe($this->sam->id)
        ->and(Audit::query()->where('auditable_type', 'cost_month')->where('auditable_id', $month->id)->where('event', 'closed')->count())->toBe(1)
        ->and($staleLine->fresh()?->actual_minor)->toBeNull();
});

it('answers 409 for a planned month, a month that is open already and a month that is closed already', function (): void {
    foreach (['close', 'reopen'] as $action) {
        $this->withHeaders(closerBearer($this->sam, 'update'))
            ->postJson('/api/v1/months/2026-09/'.$action)
            ->assertConflict();
    }

    $this->withHeaders(closerBearer($this->sam, 'update'))->patchJson('/api/v1/months/2026-09', ['transfer_received' => true])->assertConflict();

    $month = closerDecember();

    $this->withHeaders(closerBearer($this->sam, 'update'))
        ->postJson('/api/v1/months/2026-12/reopen')
        ->assertConflict()
        ->assertExactJson(['message' => 'The month 2026-12 is open already.']);

    $this->withHeaders(closerBearer($this->sam, 'update'))->postJson('/api/v1/months/2026-12/close')->assertOk();
    $this->withHeaders(closerBearer($this->sam, 'update'))->postJson('/api/v1/months/2026-12/close')->assertConflict();

    expect($month->fresh()?->status)->toBe(MonthStatus::Closed)
        ->and(CostMonth::query()->where('household_id', $this->household->id)->count())->toBe(1);
});

it('cannot close a month that splits by income when a member has no income', function (): void {
    $month = closerDecember();
    MemberIncome::query()->where('user_id', $this->alex->id)->delete();

    $this->withHeaders(closerBearer($this->sam, 'update'))
        ->postJson('/api/v1/months/2026-12/close')
        ->assertUnprocessable()
        ->assertJsonPath('message', 'Alex has no income in force for 2026-12. Add an income that starts on or before that month.');

    expect($month->fresh()?->status)->toBe(MonthStatus::Open);
});

it('needs the update ability to close and reopen', function (): void {
    closerDecember();

    foreach (['close', 'reopen'] as $action) {
        $this->withHeaders(closerBearer($this->sam, 'read', 'create', 'delete'))->postJson('/api/v1/months/2026-12/'.$action)->assertForbidden();
    }
});

it('closes and reopens through the tools, with the tool in the audit trail', function (): void {
    $month = closerDecember();
    $call = fn (string $tool, array|stdClass $arguments, string ...$abilities) => $this->postJson('/mcp', [
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => 'tools/call',
        'params' => ['name' => $tool, 'arguments' => $arguments],
    ], ['Authorization' => 'Bearer '.$this->sam->createToken('t', array_values($abilities))->plainTextToken])->assertOk();

    $closed = $call('homechecker_months_close', ['month' => '2026-12'], 'update');
    $again = $call('homechecker_months_close', ['month' => '2026-12'], 'update');
    $reopened = $call('homechecker_months_reopen', ['month' => '2026-12'], 'update');

    expect($closed->json('result.isError'))->toBeFalse()
        ->and(json_decode((string) $closed->json('result.content.0.text'), true)['data']['status'])->toBe('closed')
        ->and($again->json('result.isError'))->toBeTrue()
        ->and((string) $again->json('result.content.0.text'))->toContain('409')
        ->and($reopened->json('result.isError'))->toBeFalse()
        ->and(Audit::query()->where('auditable_type', 'cost_month')->where('auditable_id', $month->id)->where('event', 'closed')->sole()->tool)->toBe('homechecker_months_close')
        ->and(Audit::query()->where('auditable_type', 'cost_month')->where('auditable_id', $month->id)->where('event', 'reopened')->sole()->channel)->toBe('mcp');
});
