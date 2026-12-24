<?php

declare(strict_types=1);

use App\Audit\Audit;
use App\Costs\ContributionKind;
use App\Costs\CostGroup;
use App\Costs\CostItem;
use App\Costs\CostItemVersion;
use App\Costs\CostMonth;
use App\Costs\CostMonthLine;
use App\Costs\LineSource;
use App\Costs\SplitRule;
use App\Households\Household;
use App\Households\MemberIncome;
use App\Models\User;
use App\Money\Money;
use Illuminate\Support\Facades\Http;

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
    $this->rentVersion = CostItemVersion::factory()->for($this->rent, 'item')->create(['amount_minor' => 784550, 'split_rule' => SplitRule::IncomeShare, 'valid_from' => '2026-08-01']);
    $this->broadband = CostItem::factory()->for($this->household)->for($this->group, 'group')->create(['name' => 'Bredband']);
    CostItemVersion::factory()->for($this->broadband, 'item')->create(['amount_minor' => 39900, 'split_rule' => SplitRule::Equal, 'valid_from' => '2026-08-01']);

    $this->otherHousehold = Household::factory()->create(['name' => 'Other']);
    $this->stranger = User::factory()->inHousehold($this->otherHousehold)->create(['name' => 'Stranger']);
    User::factory()->inHousehold($this->otherHousehold)->create(['name' => 'Stranger partner']);
    $this->otherHousehold->update(['payer_id' => $this->stranger->id]);
    $this->foreignMonth = CostMonth::factory()->for($this->otherHousehold)->create(['month' => '2026-12-01', 'payer_id' => $this->stranger->id]);
    CostMonthLine::factory()->for($this->foreignMonth, 'month')->create(['item_name' => 'Secret', 'planned_minor' => 99999999, 'base_minor' => 99999999]);
});

/**
 * @return array<string, string>
 */
function monthBearer(User $user, string ...$abilities): array
{
    // The test app is reused between requests; forget the user the last token resolved to.
    resolve('auth')->forgetGuards();

    return ['Authorization' => 'Bearer '.$user->createToken('t', array_values($abilities))->plainTextToken];
}

/**
 * A closed month of the household with two lines at frozen figures: rent 784 550 at 35,5932 % to the partner and
 * broadband 399 split half each, and a transfer set by hand.
 */
function closedNovember(): CostMonth
{
    $household = Household::query()->where('name', 'Home')->firstOrFail();
    $month = CostMonth::factory()->for($household)->closed()->participant([
        'calculated_minor' => 300000,
        'override_minor' => 263000,
        'override_reason' => 'The sheet used 36 %',
        'received_at' => '2026-11-05 09:00:00',
    ])->create(['month' => '2026-11-01', 'shared_total_minor' => 824450]);
    $rent = CostItem::query()->where('name', 'Avgift')->firstOrFail();
    CostMonthLine::factory()->for($month, 'month')->forItem($rent)->frozen('0.3559322034', 279248)->create(['planned_minor' => 784550, 'base_minor' => 784550, 'sort_order' => 1]);
    CostMonthLine::factory()->for($month, 'month')->frozen('0.5000000000', 19950)->create(['item_name' => 'Present', 'source' => LineSource::Manual, 'planned_minor' => 39900, 'actual_minor' => 39900, 'base_minor' => 39900, 'split_rule' => SplitRule::Equal, 'sort_order' => 2, 'note' => 'Birthday']);

    return $month;
}

it('lists months', function (): void {
    closedNovember();
    $december = CostMonth::factory()->for($this->household)->create(['month' => '2026-12-01']);
    CostMonthLine::factory()->for($december, 'month')->create(['item_name' => 'Netflix', 'currency' => 'EUR', 'planned_minor' => 1299, 'base_minor' => null]);
    CostMonth::factory()->for($this->household)->create(['month' => '2026-10-01']);

    $response = $this->withHeaders(monthBearer($this->sam, 'read'))
        ->getJson('/api/v1/months')
        ->assertOk()
        ->assertJsonCount(3, 'data')
        ->assertJsonPath('data.0.month', '2026-12')
        ->assertJsonPath('data.0.status', 'open')
        // The summary has no lines, so it says that a conversion is still pending and its figures are incomplete.
        ->assertJsonPath('data.0.totals.pending_conversions', 1)
        ->assertJsonPath('data.1.totals.pending_conversions', 0)
        ->assertJsonPath('data.2.totals.pending_conversions', 0)
        ->assertJsonPath('data.1.month', '2026-11')
        ->assertJsonPath('data.1.status', 'closed')
        ->assertJsonPath('data.1.payer_id', $this->sam->id)
        ->assertJsonPath('data.1.transfers.0.member_id', $this->alex->id)
        ->assertJsonPath('data.1.totals.total', ['minor' => 824450, 'currency' => 'SEK'])
        ->assertJsonPath('data.1.transfers.0.calculated', ['minor' => 300000, 'currency' => 'SEK'])
        ->assertJsonPath('data.1.transfers.0.override', ['minor' => 263000, 'currency' => 'SEK'])
        ->assertJsonPath('data.1.transfers.0.override_reason', 'The sheet used 36 %')
        ->assertJsonPath('data.1.transfers.0.effective', ['minor' => 263000, 'currency' => 'SEK'])
        ->assertJsonPath('data.2.month', '2026-10');

    // A summary: no lines. And never the other household's month.
    expect($response->json('data.0'))->not->toHaveKey('lines')
        ->and($response->getContent())->not->toContain('99999999');
});

it('shows a planned month without storing it', function (): void {
    $response = $this->withHeaders(monthBearer($this->sam, 'read'))
        ->getJson('/api/v1/months/2026-09')
        ->assertOk()
        ->assertJsonPath('data.month', '2026-09')
        ->assertJsonPath('data.status', 'planned')
        ->assertJsonPath('data.payer_id', $this->sam->id)
        ->assertJsonCount(2, 'data.lines')
        ->assertJsonPath('data.lines.0.id', null)
        ->assertJsonPath('data.lines.0.name', 'Avgift')
        ->assertJsonPath('data.lines.0.source', 'rule')
        ->assertJsonPath('data.lines.0.actual', null)
        ->assertJsonPath('data.totals.total', ['minor' => 824450, 'currency' => 'SEK'])
        ->assertJsonPath('data.transfers.0.received_at', null);

    expect($response->json('data.lines.1.id'))->toBeNull()
        ->and(CostMonth::query()->where('household_id', $this->household->id)->count())->toBe(0)
        ->and(CostMonthLine::query()->where('item_name', 'Avgift')->count())->toBe(0);
});

it('shows an open month', function (): void {
    $this->withHeaders(monthBearer($this->sam, 'create'))->postJson('/api/v1/months', ['month' => '2026-12'])->assertCreated();
    $rentLine = CostMonthLine::query()->where('item_name', 'Avgift')->whereRelation('month', 'household_id', $this->household->id)->firstOrFail();
    $rentLine->update(['actual_minor' => 810000, 'base_minor' => 810000, 'from_savings_minor' => 10000, 'note' => 'Från sparande']);

    $response = $this->withHeaders(monthBearer($this->alex, 'read'))
        ->getJson('/api/v1/months/2026-12')
        ->assertOk()
        ->assertJsonPath('data.month', '2026-12')
        ->assertJsonPath('data.status', 'open')
        ->assertJsonCount(2, 'data.lines')
        ->assertJsonPath('data.lines.0.id', $rentLine->id)
        ->assertJsonPath('data.lines.0.item_id', $this->rent->id)
        ->assertJsonPath('data.lines.0.name', 'Avgift')
        ->assertJsonPath('data.lines.0.group', 'Boende')
        ->assertJsonPath('data.lines.0.source', 'rule')
        ->assertJsonPath('data.lines.0.split_rule', 'income_share')
        ->assertJsonPath('data.lines.0.planned', ['minor' => 784550, 'currency' => 'SEK'])
        ->assertJsonPath('data.lines.0.actual', ['minor' => 810000, 'currency' => 'SEK'])
        ->assertJsonPath('data.lines.0.original', ['minor' => 810000, 'currency' => 'SEK'])
        ->assertJsonPath('data.lines.0.base', ['minor' => 810000, 'currency' => 'SEK'])
        ->assertJsonPath('data.lines.0.rate', null)
        ->assertJsonPath('data.lines.0.rate_overridden', false)
        ->assertJsonPath('data.lines.0.occurred_on', '2026-12-01')
        ->assertJsonPath('data.lines.0.from_savings', ['minor' => 10000, 'currency' => 'SEK'])
        ->assertJsonPath('data.lines.0.note', 'Från sparande')
        ->assertJsonPath('data.lines.0.shared', ['minor' => 800000, 'currency' => 'SEK'])
        ->assertJsonPath('data.lines.0.basis', 'rule')
        ->assertJsonPath('data.lines.1.name', 'Bredband')
        ->assertJsonPath('data.lines.1.actual', null)
        ->assertJsonPath('data.totals.total', ['minor' => 849900, 'currency' => 'SEK'])
        ->assertJsonPath('data.totals.from_savings', ['minor' => 10000, 'currency' => 'SEK'])
        ->assertJsonPath('data.totals.shared', ['minor' => 839900, 'currency' => 'SEK'])
        ->assertJsonPath('data.transfers.0.override', null);

    // The parts add up to the shared amount, line by line, and the transfer is the parts rounded up once.
    $lines = $response->json('data.lines');
    $partner = array_sum(array_map(fn (array $line): int => $line['shares'][1]['part']['minor'], $lines));
    $payer = array_sum(array_map(fn (array $line): int => $line['shares'][0]['part']['minor'], $lines));

    expect($partner + $payer)->toBe(839900)
        ->and($response->json('data.transfers.0.parts.minor'))->toBe($partner)
        ->and($response->json('data.transfers.0.calculated.minor'))->toBe((int) (ceil($partner / 10000) * 10000))
        ->and($response->json('data.totals.payer_remainder.minor'))->toBe(839900 - $response->json('data.transfers.0.effective.minor'));
});

it('shows a closed month at its frozen figures', function (): void {
    closedNovember();

    // Incomes change afterwards; the closed month keeps its ratio and its parts.
    MemberIncome::factory()->for($this->alex)->create(['amount' => Money::of(9900000, 'SEK'), 'valid_from' => '2026-11-01']);

    $response = $this->withHeaders(monthBearer($this->sam, 'read'))
        ->getJson('/api/v1/months/2026-11')
        ->assertOk()
        ->assertJsonPath('data.status', 'closed')
        ->assertJsonPath('data.lines.0.shares.1.part', ['minor' => 279248, 'currency' => 'SEK'])
        ->assertJsonPath('data.lines.0.shares.0.part', ['minor' => 784550 - 279248, 'currency' => 'SEK'])
        ->assertJsonPath('data.lines.1.shares.1.part', ['minor' => 19950, 'currency' => 'SEK'])
        ->assertJsonPath('data.lines.1.source', 'manual')
        ->assertJsonPath('data.lines.1.id', CostMonthLine::query()->where('item_name', 'Present')->firstOrFail()->id)
        ->assertJsonPath('data.lines.1.item_id', null)
        ->assertJsonPath('data.transfers.0.parts', ['minor' => 279248 + 19950, 'currency' => 'SEK'])
        ->assertJsonPath('data.totals.shared', ['minor' => 824450, 'currency' => 'SEK'])
        ->assertJsonPath('data.transfers.0.calculated', ['minor' => 300000, 'currency' => 'SEK'])
        ->assertJsonPath('data.transfers.0.effective', ['minor' => 263000, 'currency' => 'SEK'])
        ->assertJsonPath('data.totals.payer_remainder', ['minor' => 824450 - 263000, 'currency' => 'SEK']);

    expect($response->json('data.transfers.0.received_at'))->toStartWith('2026-11-05T09:00:00');
});

it('shows a foreign line with its rate and a pending conversion', function (): void {
    $month = CostMonth::factory()->for($this->household)->create(['month' => '2026-12-01']);
    $converted = CostMonthLine::factory()->for($month, 'month')->create(['item_name' => 'Netflix', 'currency' => 'EUR', 'planned_minor' => 1299, 'base_minor' => 14939, 'rate' => '11.50000000', 'rate_date' => '2026-12-01', 'sort_order' => 1]);
    $pending = CostMonthLine::factory()->for($month, 'month')->create(['item_name' => 'Disney', 'currency' => 'EUR', 'planned_minor' => 999, 'base_minor' => null, 'sort_order' => 2]);

    $this->withHeaders(monthBearer($this->sam, 'read'))
        ->getJson('/api/v1/months/2026-12')
        ->assertOk()
        ->assertJsonPath('data.lines.0.id', $converted->id)
        ->assertJsonPath('data.lines.0.original', ['minor' => 1299, 'currency' => 'EUR'])
        ->assertJsonPath('data.lines.0.base', ['minor' => 14939, 'currency' => 'SEK'])
        ->assertJsonPath('data.lines.0.rate', '11.50000000')
        ->assertJsonPath('data.lines.0.rate_date', '2026-12-01')
        ->assertJsonPath('data.lines.1.base', null)
        ->assertJsonPath('data.lines.1.rate', null)
        ->assertJsonPath('data.totals.total', ['minor' => 14939, 'currency' => 'SEK'])
        ->assertJsonPath('data.totals.pending_conversions', 1);

    // Once the conversion has succeeded nothing is pending.
    $pending->update(['base_minor' => 11489, 'rate' => '11.50000000', 'rate_date' => '2026-12-01']);

    $this->withHeaders(monthBearer($this->sam, 'read'))
        ->getJson('/api/v1/months/2026-12')
        ->assertOk()
        ->assertJsonPath('data.totals.total', ['minor' => 14939 + 11489, 'currency' => 'SEK'])
        ->assertJsonPath('data.totals.pending_conversions', 0);

    // A planned month, and a month without foreign lines, have none either.
    $this->withHeaders(monthBearer($this->sam, 'read'))
        ->getJson('/api/v1/months/2026-09')
        ->assertOk()
        ->assertJsonPath('data.totals.pending_conversions', 0);
});

it('opens a month', function (): void {
    $this->withHeaders(monthBearer($this->sam, 'create'))
        ->postJson('/api/v1/months', ['month' => '2026-12'])
        ->assertCreated()
        ->assertJsonPath('data.month', '2026-12')
        ->assertJsonPath('data.status', 'open')
        ->assertJsonPath('data.payer_id', $this->sam->id)
        ->assertJsonPath('data.transfers.0.member_id', $this->alex->id)
        ->assertJsonCount(2, 'data.lines')
        ->assertJsonPath('data.totals.total', ['minor' => 824450, 'currency' => 'SEK']);

    $month = CostMonth::query()->where('household_id', $this->household->id)->sole();

    expect($month->month->toDateString())->toBe('2026-12-01')
        ->and($month->lines()->count())->toBe(2);

    // Read ability alone cannot open a month.
    $this->withHeaders(monthBearer($this->sam, 'read', 'update', 'delete'))
        ->postJson('/api/v1/months', ['month' => '2026-11'])
        ->assertForbidden();
});

it('returns 409 for an existing month and 422 for a future one', function (): void {
    $this->withHeaders(monthBearer($this->sam, 'create'))->postJson('/api/v1/months', ['month' => '2026-12'])->assertCreated();

    $this->withHeaders(monthBearer($this->alex, 'create'))
        ->postJson('/api/v1/months', ['month' => '2026-12'])
        ->assertConflict()
        ->assertExactJson(['message' => 'Månaden 2026-12 är redan öppnad.']);

    $this->withHeaders(monthBearer($this->sam, 'create'))
        ->postJson('/api/v1/months', ['month' => '2027-01'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('month');

    expect(CostMonth::query()->where('household_id', $this->household->id)->count())->toBe(1);
});

it('returns 422 when the household is not ready or the month is not a month', function (): void {
    $this->household->update(['payer_id' => null]);

    $this->withHeaders(monthBearer($this->sam, 'create'))
        ->postJson('/api/v1/months', ['month' => '2026-12'])
        ->assertUnprocessable()
        ->assertExactJson(['message' => 'The household has no payer. Choose who pays the bills in the household settings before planning a month.']);

    foreach (['2026-13', '2026-1', '2026-12-01', 'december', '', null] as $month) {
        $this->withHeaders(monthBearer($this->sam, 'create'))
            ->postJson('/api/v1/months', ['month' => $month])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('month');
    }

    expect(CostMonth::query()->where('household_id', $this->household->id)->count())->toBe(0);
});

it('leaves a month usable when a rate is unavailable', function (): void {
    Http::fake(['api.frankfurter.dev/*' => Http::response('', 500)]);
    $netflix = CostItem::factory()->for($this->household)->for($this->group, 'group')->create(['name' => 'Netflix', 'currency' => 'EUR']);
    CostItemVersion::factory()->for($netflix, 'item')->create(['amount_minor' => 1299, 'valid_from' => '2026-08-01']);

    $this->withHeaders(monthBearer($this->sam, 'create'))
        ->postJson('/api/v1/months', ['month' => '2026-12'])
        ->assertCreated()
        ->assertJsonPath('data.lines.2.name', 'Netflix')
        ->assertJsonPath('data.lines.2.original', ['minor' => 1299, 'currency' => 'EUR'])
        ->assertJsonPath('data.lines.2.base', null)
        ->assertJsonPath('data.totals.total', ['minor' => 824450, 'currency' => 'SEK']);
});

it('deletes a version only after the latest stored month', function (): void {
    $november = CostItemVersion::factory()->for($this->rent, 'item')->create(['amount_minor' => 810000, 'valid_from' => '2026-11-01']);
    $december = CostItemVersion::factory()->for($this->rent, 'item')->create(['amount_minor' => 800000, 'valid_from' => '2026-12-01']);
    $january = CostItemVersion::factory()->for($this->rent, 'item')->create(['amount_minor' => 810000, 'valid_from' => '2027-01-01']);
    $url = fn (CostItemVersion $version): string => '/api/v1/cost-items/'.$this->rent->id.'/versions/'.$version->id;

    // Without months every version is deletable.
    expect($january->isDeletable())->toBeTrue();

    CostMonth::factory()->for($this->household)->create(['month' => '2026-12-01']);
    // Another household's later month is not ours.
    CostMonth::factory()->for($this->otherHousehold)->create(['month' => '2027-06-01', 'payer_id' => $this->stranger->id]);

    foreach ([$this->rentVersion, $november, $december] as $version) {
        $this->withHeaders(monthBearer($this->sam, 'delete'))
            ->deleteJson($url($version))
            ->assertConflict()
            ->assertJsonStructure(['message']);

        expect($version->fresh())->not->toBeNull()
            ->and($version->isDeletable())->toBeFalse();
    }

    $this->withHeaders(monthBearer($this->sam, 'delete'))
        ->deleteJson($url($january))
        ->assertNoContent();

    expect(CostItemVersion::query()->whereKey($january->id)->exists())->toBeFalse();
});

it('scopes everything to the household', function (): void {
    // Our household has no stored December: a plan, never the stranger's month.
    $own = $this->withHeaders(monthBearer($this->sam, 'read'))
        ->getJson('/api/v1/months/2026-12')
        ->assertOk()
        ->assertJsonPath('data.status', 'planned');

    expect($own->getContent())->not->toContain('Secret')->not->toContain('99999999');

    $this->withHeaders(monthBearer($this->sam, 'read'))
        ->getJson('/api/v1/months')
        ->assertOk()
        ->assertJsonCount(0, 'data');

    // The stranger's household has no payer ready for planning, but its own stored month is its own.
    $theirs = $this->withHeaders(monthBearer($this->stranger, 'read'))
        ->getJson('/api/v1/months/2026-12')
        ->assertOk()
        ->assertJsonPath('data.status', 'open')
        ->assertJsonPath('data.lines.0.name', 'Secret');

    expect($theirs->getContent())->not->toContain('Avgift');

    // Opening a month for us does not touch theirs.
    $this->withHeaders(monthBearer($this->sam, 'create'))->postJson('/api/v1/months', ['month' => '2026-12'])->assertCreated();

    expect(CostMonthLine::query()->where('cost_month_id', $this->foreignMonth->id)->count())->toBe(1);
});

it('is audited', function (): void {
    $this->withHeaders(monthBearer($this->sam, 'create'))->postJson('/api/v1/months', ['month' => '2026-12'])->assertCreated();

    $month = CostMonth::query()->where('household_id', $this->household->id)->sole();
    $created = Audit::query()->where('auditable_type', 'cost_month')->where('auditable_id', $month->id)->sole();
    $lineAudits = Audit::query()->where('auditable_type', 'cost_month_line')->where('household_id', $this->household->id)->get();

    expect($created->event)->toBe('created')
        ->and($created->channel)->toBe('api')
        ->and($created->user_id)->toBe($this->sam->id)
        ->and($created->household_id)->toBe($this->household->id)
        ->and($created->new_values['month'])->toBe('2026-12-01')
        ->and($created->new_values['status'])->toBe('open')
        ->and($lineAudits)->toHaveCount(2)
        ->and($lineAudits->pluck('event')->unique()->all())->toBe(['created'])
        ->and($lineAudits->pluck('user_id')->unique()->all())->toBe([$this->sam->id]);

    $this->withHeaders(monthBearer($this->sam, 'read'))
        ->getJson('/api/v1/audit')
        ->assertOk()
        ->assertJsonFragment(['auditable_type' => 'cost_month']);
});

it('requires the read ability for months and a signed in caller', function (): void {
    $this->withHeaders(monthBearer($this->sam, 'create', 'update', 'delete'))->getJson('/api/v1/months')->assertForbidden();
    $this->withHeaders(monthBearer($this->sam, 'create', 'update', 'delete'))->getJson('/api/v1/months/2026-12')->assertForbidden();
    $this->withHeaders(monthBearer($this->sam, '*'))->getJson('/api/v1/months')->assertForbidden();

    $this->flushHeaders();
    resolve('auth')->forgetGuards();

    $this->getJson('/api/v1/months')->assertUnauthorized();
    $this->postJson('/api/v1/months', ['month' => '2026-12'])->assertUnauthorized();
});

it('answers 404 for a month that is not a month', function (string $key): void {
    $this->withHeaders(monthBearer($this->sam, 'read'))
        ->getJson('/api/v1/months/'.$key)
        ->assertNotFound()
        ->assertExactJson(['message' => 'Not found.']);
})->with(['2026-13', '2026-00', '0999-12', '2026-1', '2026-12-01', 'december']);

it('opens and lists months through the tools', function (): void {
    $call = fn (string $tool, array|stdClass $arguments, User $user, string ...$abilities) => $this->postJson('/mcp', [
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => 'tools/call',
        'params' => ['name' => $tool, 'arguments' => $arguments],
    ], ['Authorization' => 'Bearer '.$user->createToken('t', array_values($abilities))->plainTextToken])->assertOk();

    $opened = $call('homechecker_months_open', ['body' => ['month' => '2026-12']], $this->sam, 'create');

    expect($opened->json('result.isError'))->toBeFalse();

    $again = $call('homechecker_months_open', ['body' => ['month' => '2026-12']], $this->sam, 'create');

    expect($again->json('result.isError'))->toBeTrue()
        ->and((string) $again->json('result.content.0.text'))->toContain('409');

    $list = $call('homechecker_months_list', new stdClass, $this->sam, 'read');
    $show = $call('homechecker_months_show', ['month' => '2026-12'], $this->sam, 'read');

    expect(json_decode((string) $list->json('result.content.0.text'), true)['data'])->toHaveCount(1)
        ->and(json_decode((string) $show->json('result.content.0.text'), true)['data']['status'])->toBe('open');

    // The audit rows of a tool call carry the tool.
    expect(Audit::query()->where('auditable_type', 'cost_month')->where('household_id', $this->household->id)->sole()->tool)->toBe('homechecker_months_open');
});

it('returns a transfer per participant and a share per sharer', function (): void {
    $kim = User::factory()->inHousehold($this->household)->create(['name' => 'Kim']);
    MemberIncome::factory()->for($kim)->create(['amount' => Money::of(2500000, 'SEK'), 'valid_from' => '2026-08-01']);
    $robin = User::factory()->inHousehold($this->household)->create(['name' => 'Robin']);
    $robin->contributions()->sole()->update(['kind' => ContributionKind::Fixed, 'amount_minor' => 150000]);
    // The payer comes first in the shares, whatever their id.
    $this->household->update(['payer_id' => $this->alex->id]);

    $sek = fn (int $minor): array => ['minor' => $minor, 'currency' => 'SEK'];
    $transfer = fn (User $member, string $kind, int $parts, int $reduction, int $amount): array => [
        'member_id' => $member->id,
        'kind' => $kind,
        'parts' => $sek($parts),
        'reduction' => $sek($reduction),
        'calculated' => $sek($amount),
        'override' => null,
        'override_reason' => null,
        'effective' => $sek($amount),
        'received_at' => null,
    ];
    $expected = [
        'payer_id' => $this->alex->id,
        'totals' => [
            'total' => $sek(824450),
            'from_savings' => $sek(0),
            'shared' => $sek(824450),
            'fixed_contributions' => $sek(150000),
            'payer_remainder' => $sek(824450 - 310000 - 210000 - 150000),
            'pending_conversions' => 0,
        ],
        'transfers' => [
            $transfer($this->sam, 'share', 354915 + 13300, 66993, 310000),
            $transfer($kim, 'share', 233497 + 13300, 44902, 210000),
            $transfer($robin, 'fixed', 0, 0, 150000),
        ],
    ];
    $shares = [
        [['member_id' => $this->alex->id, 'part' => $sek(196138)], ['member_id' => $this->sam->id, 'part' => $sek(354915)], ['member_id' => $kim->id, 'part' => $sek(233497)]],
        [['member_id' => $this->alex->id, 'part' => $sek(13300)], ['member_id' => $this->sam->id, 'part' => $sek(13300)], ['member_id' => $kim->id, 'part' => $sek(13300)]],
    ];

    $figures = fn (array $data): array => ['payer_id' => $data['payer_id'], 'totals' => $data['totals'], 'transfers' => $data['transfers']];

    // Planned, opened, closed and reopened: the same people and figures.
    $planned = $this->withHeaders(monthBearer($this->sam, 'read'))->getJson('/api/v1/months/2026-12')->assertOk()->json('data');
    $opened = $this->withHeaders(monthBearer($this->sam, 'create'))->postJson('/api/v1/months', ['month' => '2026-12'])->assertCreated()->json('data');
    $closed = $this->withHeaders(monthBearer($this->sam, 'update'))->postJson('/api/v1/months/2026-12/close')->assertOk()->json('data');
    $reopened = $this->withHeaders(monthBearer($this->sam, 'update'))->postJson('/api/v1/months/2026-12/reopen')->assertOk()->json('data');

    foreach (['planned' => $planned, 'open' => $opened, 'closed' => $closed] as $status => $month) {
        expect($month['status'])->toBe($status)
            ->and(array_keys($month))->toBe(['month', 'status', 'payer_id', 'totals', 'transfers', 'lines'])
            ->and($figures($month))->toBe($expected)
            ->and(array_column($month['lines'], 'shares'))->toBe($shares);
    }

    expect($reopened['status'])->toBe('open')
        ->and($figures($reopened))->toBe($expected);

    $this->withHeaders(monthBearer($this->sam, 'read'))->getJson('/api/v1/months')
        ->assertOk()
        ->assertJsonPath('data.0.transfers', $expected['transfers']);
});

it('returns no transfers for a person living alone', function (): void {
    $this->alex->contributions()->sole()->update(['kind' => ContributionKind::None]);

    $alone = function (array $month): void {
        expect($month['transfers'])->toBe([])
            ->and($month['totals']['shared']['minor'])->toBe(824450)
            ->and($month['totals']['fixed_contributions']['minor'])->toBe(0)
            ->and($month['totals']['payer_remainder']['minor'])->toBe(824450)
            ->and(array_column($month['lines'], 'shares'))->toBe([
                [['member_id' => $this->sam->id, 'part' => ['minor' => 784550, 'currency' => 'SEK']]],
                [['member_id' => $this->sam->id, 'part' => ['minor' => 39900, 'currency' => 'SEK']]],
            ]);
    };

    $alone($this->withHeaders(monthBearer($this->sam, 'read'))->getJson('/api/v1/months/2026-12')->assertOk()->json('data'));
    $alone($this->withHeaders(monthBearer($this->sam, 'create'))->postJson('/api/v1/months', ['month' => '2026-12'])->assertCreated()->json('data'));
    $alone($this->withHeaders(monthBearer($this->sam, 'update'))->postJson('/api/v1/months/2026-12/close')->assertOk()->json('data'));
    $alone($this->withHeaders(monthBearer($this->sam, 'update'))->postJson('/api/v1/months/2026-12/reopen')->assertOk()->json('data'));
});
