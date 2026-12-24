<?php

declare(strict_types=1);

use App\Costs\ContributionKind;
use App\Costs\CostGroup;
use App\Costs\CostItem;
use App\Costs\CostItemVersion;
use App\Costs\CostMonth;
use App\Costs\CostMonthLine;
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
    CostItemVersion::factory()->for($this->rent, 'item')->create(['amount_minor' => 784550, 'split_rule' => SplitRule::IncomeShare, 'valid_from' => '2026-08-01']);

    $this->otherHousehold = Household::factory()->create(['name' => 'Other']);
    $this->stranger = User::factory()->inHousehold($this->otherHousehold)->create(['name' => 'Stranger']);
    $foreignGroup = CostGroup::factory()->for($this->otherHousehold)->create(['name' => 'Foreign']);
    $foreign = CostItem::factory()->for($this->otherHousehold)->for($foreignGroup, 'group')->create(['name' => 'Secret']);
    CostItemVersion::factory()->for($foreign, 'item')->create(['amount_minor' => 99999999, 'valid_from' => '2026-08-01']);
});

/**
 * @return array<string, string>
 */
function forecastBearer(User $user, string ...$abilities): array
{
    // The test app is reused between requests; forget the user the last token resolved to.
    resolve('auth')->forgetGuards();

    return ['Authorization' => 'Bearer '.$user->createToken('t', array_values($abilities))->plainTextToken];
}

it('returns the requested months', function (): void {
    $response = $this->withHeaders(forecastBearer($this->sam, 'read'))
        ->getJson('/api/v1/forecast?from=2026-09&months=3')
        ->assertOk()
        ->assertJsonCount(3, 'data')
        ->assertJsonPath('data.0.month', '2026-09')
        ->assertJsonPath('data.1.month', '2026-10')
        ->assertJsonPath('data.2.month', '2026-11')
        ->assertJsonPath('data.0.status', 'planned')
        ->assertJsonPath('data.0.payer_id', $this->sam->id)
        ->assertJsonPath('data.0.transfers.0.member_id', $this->alex->id)
        ->assertJsonPath('data.0.totals.total', ['minor' => 784550, 'currency' => 'SEK'])
        ->assertJsonPath('data.0.totals.from_savings', ['minor' => 0, 'currency' => 'SEK'])
        ->assertJsonPath('data.0.totals.shared', ['minor' => 784550, 'currency' => 'SEK'])
        ->assertJsonPath('data.0.transfers.0.parts', ['minor' => 279247, 'currency' => 'SEK'])
        ->assertJsonPath('data.0.totals.payer_remainder', ['minor' => 784550 - 280000, 'currency' => 'SEK'])
        ->assertJsonPath('data.0.transfers.0.calculated', ['minor' => 280000, 'currency' => 'SEK'])
        ->assertJsonPath('data.0.transfers.0.effective', ['minor' => 280000, 'currency' => 'SEK'])
        ->assertJsonPath('data.0.transfers.0.override', null)
        ->assertJsonPath('data.0.transfers.0.override_reason', null)
        ->assertJsonPath('data.0.transfers.0.received_at', null);

    // A summary: the lines stay out.
    expect($response->json('data.0'))->not->toHaveKey('lines');
});

it('plans twelve months from the current month by default', function (): void {
    $response = $this->withHeaders(forecastBearer($this->alex, 'read'))
        ->getJson('/api/v1/forecast')
        ->assertOk()
        ->assertJsonCount(12, 'data');

    expect($response->json('data.0.month'))->toBe('2026-12')
        ->and($response->json('data.11.month'))->toBe('2027-11');
});

it('caps months at 240', function (): void {
    $this->withHeaders(forecastBearer($this->sam, 'read'))
        ->getJson('/api/v1/forecast?months=240')
        ->assertOk()
        ->assertJsonCount(240, 'data');

    foreach (['241', '0', '-1', 'many', '1.5'] as $months) {
        $this->withHeaders(forecastBearer($this->sam, 'read'))
            ->getJson('/api/v1/forecast?months='.$months)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('months');
    }
});

it('refuses a start that is not a month', function (string $from): void {
    $this->withHeaders(forecastBearer($this->sam, 'read'))
        ->getJson('/api/v1/forecast?from='.urlencode($from))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('from');
})->with(['2026-13', '2026-00', '0000-01', '2026-1', '2026-09-01', 'next month']);

it('returns 422 with the reason when the household is not ready', function (): void {
    $this->household->update(['payer_id' => null]);

    $this->withHeaders(forecastBearer($this->sam, 'read'))
        ->getJson('/api/v1/forecast')
        ->assertUnprocessable()
        ->assertExactJson(['message' => 'The household has no payer. Choose who pays the bills in the household settings before planning a month.']);

    // In the language of the caller.
    $this->withHeaders(forecastBearer($this->alex, 'read'))
        ->getJson('/api/v1/forecast')
        ->assertUnprocessable()
        ->assertJsonPath('message', 'Hushållet har ingen betalare. Välj vem som betalar räkningarna i hushållets inställningar innan du planerar en månad.');

    $this->household->update(['payer_id' => $this->sam->id]);
    $this->alex->incomes()->delete();

    $this->withHeaders(forecastBearer($this->sam, 'read'))
        ->getJson('/api/v1/forecast?from=2026-09')
        ->assertUnprocessable()
        ->assertJsonPath('message', 'Alex has no income in force for 2026-09. Add an income that starts on or before that month.');
});

it('returns 503 when a rate is unavailable, in the language of the caller', function (): void {
    Http::fake(['api.frankfurter.dev/*' => Http::response('', 500)]);
    $netflix = CostItem::factory()->for($this->household)->for($this->group, 'group')->create(['name' => 'Netflix', 'currency' => 'EUR']);
    CostItemVersion::factory()->for($netflix, 'item')->create(['amount_minor' => 1299, 'valid_from' => '2026-08-01']);

    $english = $this->withHeaders(forecastBearer($this->sam, 'read'))
        ->getJson('/api/v1/forecast?months=2')
        ->assertStatus(503)
        ->assertExactJson(['message' => 'No exchange rate from EUR to SEK is available right now. Try again later.']);

    $swedish = $this->withHeaders(forecastBearer($this->alex, 'read'))
        ->getJson('/api/v1/forecast?months=2')
        ->assertStatus(503)
        ->assertExactJson(['message' => 'Ingen växelkurs från EUR till SEK är tillgänglig just nu. Försök igen senare.']);

    // Neither the raw reason of the rate source nor a trace reaches the caller.
    foreach ([$english, $swedish] as $response) {
        expect($response->getContent())->not->toContain('provider')->not->toContain('answered')->not->toContain('RateUnavailable')->not->toContain('trace');
    }
});

it('requires the read ability', function (): void {
    $this->withHeaders(forecastBearer($this->sam, 'create', 'update', 'delete'))
        ->getJson('/api/v1/forecast')
        ->assertForbidden();

    $this->withHeaders(forecastBearer($this->sam, '*'))
        ->getJson('/api/v1/forecast')
        ->assertForbidden();

    // The headers of the earlier calls stay on the test client until they are flushed.
    $this->flushHeaders();
    resolve('auth')->forgetGuards();

    $this->getJson('/api/v1/forecast')->assertUnauthorized();
});

it('plans only the callers own household', function (): void {
    $response = $this->withHeaders(forecastBearer($this->stranger, 'read'))
        ->getJson('/api/v1/forecast');

    // The stranger's household has one member and no payer: it cannot be planned, and it is never ours.
    $response->assertUnprocessable();

    expect($response->json('message'))->not->toContain('Sam');
});

it('answers through the forecast tool, also with the reason', function (): void {
    $token = $this->sam->createToken('t', ['read'])->plainTextToken;
    $call = fn (array $arguments) => $this->postJson('/mcp', [
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => 'tools/call',
        'params' => ['name' => 'homechecker_forecast_show', 'arguments' => $arguments],
    ], ['Authorization' => 'Bearer '.$token])->assertOk();

    $ok = $call(['from' => '2026-09', 'months' => 2]);

    expect($ok->json('result.isError'))->toBeFalse()
        ->and(json_decode((string) $ok->json('result.content.0.text'), true)['data'])->toHaveCount(2);

    $this->household->update(['payer_id' => null]);

    $refused = $call(['months' => 1]);

    expect($refused->json('result.isError'))->toBeTrue()
        ->and((string) $refused->json('result.content.0.text'))->toContain('422')->toContain('payer');
});

it('answers a missing rate through the forecast tool as a tool error with the status only', function (): void {
    Http::fake(['api.frankfurter.dev/*' => Http::response('', 500)]);
    $netflix = CostItem::factory()->for($this->household)->for($this->group, 'group')->create(['name' => 'Netflix', 'currency' => 'EUR']);
    CostItemVersion::factory()->for($netflix, 'item')->create(['amount_minor' => 1299, 'valid_from' => '2026-08-01']);

    $response = $this->postJson('/mcp', [
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => 'tools/call',
        'params' => ['name' => 'homechecker_forecast_show', 'arguments' => ['months' => 1]],
    ], ['Authorization' => 'Bearer '.$this->alex->createToken('t', ['read'])->plainTextToken])->assertOk();

    expect($response->json('result.isError'))->toBeTrue()
        ->and((string) $response->json('result.content.0.text'))->toContain('503')
        // A 5xx carries only its status text through MCP, never the reason of the rate source.
        ->and((string) $response->json('result.content.0.text'))->not->toContain('provider')->not->toContain('EUR');
});

it('reports a pending conversion of a stored month in the forecast', function (): void {
    $december = CostMonth::factory()->for($this->household)->create(['month' => '2026-12-01']);
    CostMonthLine::factory()->for($december, 'month')->create(['item_name' => 'Netflix', 'currency' => 'EUR', 'planned_minor' => 1299, 'base_minor' => null]);

    $response = $this->withHeaders(forecastBearer($this->sam, 'read'))
        ->getJson('/api/v1/forecast?from=2026-12&months=2')
        ->assertOk()
        ->assertJsonPath('data.0.status', 'open')
        ->assertJsonPath('data.0.totals.pending_conversions', 1)
        ->assertJsonPath('data.1.status', 'planned')
        ->assertJsonPath('data.1.totals.pending_conversions', 0);

    expect($response->json('data.0'))->not->toHaveKey('lines');
});

it('forecasts a transfer per person, by who contributes in each month', function (): void {
    $robin = User::factory()->inHousehold($this->household)->create(['name' => 'Robin']);
    $robin->contributions()->sole()->update(['kind' => ContributionKind::Fixed, 'amount_minor' => 150000, 'valid_from' => '2026-10-01']);
    $this->alex->contributions()->create(['kind' => ContributionKind::None, 'currency' => 'SEK', 'valid_from' => '2026-11-01']);
    $robin->contributions()->create(['kind' => ContributionKind::None, 'currency' => 'SEK', 'valid_from' => '2026-12-01']);

    $months = $this->withHeaders(forecastBearer($this->sam, 'read'))
        ->getJson('/api/v1/forecast?from=2026-09&months=4')
        ->assertOk()
        ->json('data');

    expect(array_map(fn (array $month): array => array_column($month['transfers'], 'member_id'), $months))
        ->toBe([[$this->alex->id], [$this->alex->id, $robin->id], [$robin->id], []])
        // Alex's 2 792,47 less their part of the 1 500 Robin pays, 533,90, is rounded up to 2 300.
        ->and(array_map(fn (array $month): int => $month['totals']['payer_remainder']['minor'], $months))
        ->toBe([784550 - 280000, 784550 - 230000 - 150000, 784550 - 150000, 784550]);
});
