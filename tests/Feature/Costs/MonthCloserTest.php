<?php

declare(strict_types=1);

use App\Audit\Audit;
use App\Costs\ContributionKind;
use App\Costs\CostGroup;
use App\Costs\CostItem;
use App\Costs\CostItemVersion;
use App\Costs\CostMonth;
use App\Costs\CostMonthLine;
use App\Costs\CostMonthLineShare;
use App\Costs\CostMonthMember;
use App\Costs\Exceptions\MonthCannotClose;
use App\Costs\Exceptions\MonthIsClosed;
use App\Costs\MonthCloser;
use App\Costs\MonthEditor;
use App\Costs\MonthOpener;
use App\Costs\MonthStatus;
use App\Costs\SplitRule;
use App\Households\Household;
use App\Households\MemberContribution;
use App\Households\MemberIncome;
use App\Models\User;
use App\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Http;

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
    $rentShare = $rent->shares()->sole();
    $broadbandShare = $broadband->shares()->sole();
    $partnerParts = $rentShare->part_minor + $broadbandShare->part_minor;
    $calculated = $month->participants()->sole()->calculated_minor;

    expect($month->status)->toBe(MonthStatus::Closed)
        ->and($month->closed_by)->toBe($this->sam->id)
        ->and($month->closed_at)->not->toBeNull()
        ->and($month->shared_total_minor)->toBe(824450)
        ->and($calculated)->toBe((int) (ceil($partnerParts / 10000) * 10000))
        ->and($rentShare->ratio)->toBe('0.4052287582')
        // 784 550 at 40,52287582 %, rounded half up.
        ->and($rentShare->part_minor)->toBe(317922)
        ->and($broadbandShare->ratio)->toBe('0.5000000000')
        ->and($broadbandShare->part_minor)->toBe(19950)
        ->and($response->json('data.transfers.0.calculated.minor'))->toBe($calculated)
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
        ->and($netflix->shares()->sole()->part_minor)->toBe(7470);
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
        ->and($month->participants()->sole()->calculated_minor)->toBeNull()
        ->and(CostMonthLineShare::query()->count())->toBe(0)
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
    $this->household->update(['transfer_rounding_minor' => 50000]);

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
        ->and($month->participants()->sole()->calculated_minor)->toBeNull()
        ->and(CostMonthLineShare::query()->count())->toBe(0)
        ->and($netflix->fresh()?->rate)->toBe('11.50000000')
        ->and($netflix->fresh()?->base_minor)->toBe(14939);

    $this->withHeaders(closerBearer($this->sam, 'update'))->patchJson('/api/v1/months/2026-12/lines/'.$rent->id, ['actual_minor' => 800000])->assertOk();
    $this->withHeaders(closerBearer($this->alex, 'update'))->postJson('/api/v1/months/2026-12/close')->assertOk();

    $month->refresh();

    expect($firstShared)->toBe(824450 + 14939)
        ->and($month->shared_total_minor)->toBe(800000 + 39900 + 14939)
        ->and($month->closed_by)->toBe($this->alex->id)
        ->and($rent->shares()->sole()->part_minor)->toBe(324183);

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

    $this->withHeaders(closerBearer($this->sam, 'update'))->patchJson('/api/v1/months/2026-09/transfers/'.$this->alex->id, ['received' => true])->assertConflict();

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

it('keeps participants, overrides and received marks when a month is reopened', function (): void {
    $kim = User::factory()->inHousehold($this->household)->notContributing()->create(['name' => 'Kim']);
    MemberContribution::factory()->create(['user_id' => $kim->id, 'kind' => ContributionKind::Fixed, 'amount_minor' => 100000, 'valid_from' => '2026-12-01']);
    $month = closerDecember();
    $month->participants()->where('user_id', $this->alex->id)->sole()->update(['override_minor' => 290000, 'override_reason' => 'Agreed', 'received_at' => '2026-12-05 09:00:00']);
    $people = fn (): array => $month->participants()->get()->map(fn (CostMonthMember $member): array => $member->only(['id', 'user_id', 'kind', 'fixed_minor', 'override_minor', 'override_reason', 'received_at']))->all();
    $before = $people();

    $closed = resolve(MonthCloser::class)->close($month, $this->sam);

    expect($closed->participants->pluck('calculated_minor')->all())->toBe([300000, 100000])
        ->and(CostMonthLineShare::query()->count())->toBe(2);

    // Neither what anyone contributes now nor who pays now touches a month that is reopened.
    MemberContribution::factory()->create(['user_id' => $this->alex->id, 'kind' => ContributionKind::None, 'valid_from' => '2026-12-01']);
    $this->household->update(['payer_id' => $this->alex->id]);
    $reopened = resolve(MonthCloser::class)->reopen($month);

    expect($people())->toEqual($before)
        ->and($reopened->payer_id)->toBe($this->sam->id)
        ->and($reopened->participants->pluck('calculated_minor')->all())->toBe([null, null])
        ->and(CostMonthLineShare::query()->count())->toBe(0);
});

it('refuses to close while anyones override is above what the month shares', function (): void {
    $kim = User::factory()->inHousehold($this->household)->create(['name' => 'Kim']);
    MemberIncome::factory()->for($kim)->create(['valid_from' => '2026-08-01']);
    $month = closerDecember();
    $month->participants()->where('user_id', $kim->id)->sole()->update(['override_minor' => 824451, 'override_reason' => 'Too much']);

    expect(fn (): CostMonth => resolve(MonthCloser::class)->close($month, $this->sam))->toThrow(MonthCannotClose::class)
        ->and($month->fresh()->status)->toBe(MonthStatus::Open)
        ->and(CostMonthLineShare::query()->count())->toBe(0);
});

it('changes one persons transfer and refuses someone who does not take part', function (): void {
    $kim = User::factory()->inHousehold($this->household)->create(['name' => 'Kim']);
    MemberIncome::factory()->for($kim)->create(['valid_from' => '2026-08-01']);
    $month = closerDecember();
    $editor = resolve(MonthEditor::class);

    $editor->update($month, $kim, ['override' => ['amount_minor' => 5000, 'reason' => 'Agreed'], 'received' => true]);

    expect($month->participants()->get()->map(fn (CostMonthMember $member): array => [$member->user_id, $member->override_minor, $member->override_reason, $member->received_at !== null])->all())->toBe([
        [$this->alex->id, null, null, false],
        [$kim->id, 5000, 'Agreed', true],
    ])
        ->and(fn (): CostMonth => $editor->update($month, $this->sam, ['received' => true]))->toThrow(ModelNotFoundException::class);
});

it('shows and changes a month of three people through the API', function (): void {
    $kim = User::factory()->inHousehold($this->household)->create(['name' => 'Kim']);
    MemberIncome::factory()->for($kim)->create(['valid_from' => '2026-08-01']);
    $month = closerDecember();

    $this->withHeaders(closerBearer($this->sam, 'read'))->getJson('/api/v1/months/2026-12')->assertOk()
        ->assertJsonPath('data.transfers.*.member_id', [$this->alex->id, $kim->id]);
    $this->withHeaders(closerBearer($this->sam, 'update'))->patchJson('/api/v1/months/2026-12/transfers/'.$kim->id, ['received' => true])->assertOk();

    expect($month->participants()->whereNotNull('received_at')->pluck('user_id')->all())->toBe([$kim->id]);
});
