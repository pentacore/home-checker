<?php

declare(strict_types=1);

use App\Households\Household;
use App\Mcp\ToolManifest;
use App\Models\User;
use App\Mortgage\Mortgage;
use App\Mortgage\MortgagePart;
use App\Mortgage\MortgagePartTerm;
use App\Mortgage\MortgageScenario;

beforeEach(function (): void {
    $this->household = Household::factory()->create(['name' => 'Home', 'base_currency' => 'SEK']);
    $this->sam = User::factory()->inHousehold($this->household)->create(['name' => 'Sam', 'locale' => 'en']);
    $this->household->update(['payer_id' => $this->sam->id]);
    $this->mortgage = Mortgage::factory()->for($this->household)->create(['name' => 'Bolånet']);
    $this->part = MortgagePart::factory()->for($this->mortgage, 'mortgage')->create(['name' => 'Bunden', 'opening_month' => '2026-08-01', 'opening_balance_minor' => 247000000]);
    MortgagePartTerm::factory()->for($this->part, 'part')->create(['valid_from' => '2026-08-01', 'rate' => '2.9500', 'monthly_amortisation_minor' => 475000]);

    $this->otherHousehold = Household::factory()->create(['name' => 'Other', 'base_currency' => 'EUR']);
    $this->stranger = User::factory()->inHousehold($this->otherHousehold)->create(['name' => 'Stranger']);
    $this->foreignMortgage = Mortgage::factory()->for($this->otherHousehold)->create(['name' => 'Secret loan']);
    $this->foreignScenario = MortgageScenario::factory()->for($this->foreignMortgage, 'mortgage')->create(['name' => 'Secret scenario']);
});

/**
 * @return array<string, string>
 */
function projectionBearer(User $user, string ...$abilities): array
{
    // The test app is reused between requests; forget the user the last token resolved to.
    resolve('auth')->forgetGuards();

    return ['Authorization' => 'Bearer '.$user->createToken('t', array_values($abilities))->plainTextToken];
}

it('projects the baseline and a scenario', function (): void {
    $response = $this->withHeaders(projectionBearer($this->sam, 'read'))
        ->getJson('/api/v1/mortgage/projection?until=2026-10')
        ->assertOk()
        ->assertJsonPath('data.scenario.name', 'Baseline')
        ->assertJsonPath('data.scenario.is_baseline', true)
        ->assertJsonPath('data.currency', 'SEK')
        ->assertJsonPath('data.months.0.month', '2026-08')
        ->assertJsonPath('data.months.0.interest', ['minor' => 607208, 'currency' => 'SEK'])
        ->assertJsonPath('data.months.0.amortisation.minor', 475000)
        ->assertJsonPath('data.months.0.payment.minor', 1082208)
        ->assertJsonPath('data.months.0.balance.minor', 246525000)
        ->assertJsonPath('data.months.1.interest.minor', 606041)
        ->assertJsonPath('data.payoff_month', null)
        ->assertJsonPath('data.next_from', null)
        // Without `parts` the rows of the parts are left out.
        ->assertJsonMissingPath('data.months.0.parts');

    expect($response->json('data.months'))->toHaveCount(3)
        ->and($response->json('data.total_interest.minor'))->toBe(607208 + 606041 + 604873);

    $scenario = MortgageScenario::factory()->for($this->mortgage, 'mortgage')->withAssumptions([
        ['type' => 'lump_sum', 'part_id' => $this->part->id, 'month' => '2026-09-01', 'amount_minor' => 10000000],
    ])->create(['name' => 'Lump']);

    $this->withHeaders(projectionBearer($this->sam, 'read'))
        ->getJson('/api/v1/mortgage/projection?until=2026-10&scenario='.$scenario->id.'&parts=1')
        ->assertOk()
        ->assertJsonPath('data.scenario.id', $scenario->id)
        ->assertJsonPath('data.scenario.is_baseline', false)
        ->assertJsonPath('data.months.1.lump_sum.minor', 10000000)
        ->assertJsonPath('data.months.1.interest.minor', 581457)
        ->assertJsonPath('data.months.1.parts.0.part_id', $this->part->id)
        ->assertJsonPath('data.months.1.parts.0.balance_start.minor', 246525000)
        ->assertJsonPath('data.months.1.parts.0.lump_sum.minor', 10000000)
        ->assertJsonPath('data.months.1.parts.0.balance_end.minor', 236050000)
        ->assertJsonPath('data.months.1.parts.0.rate', '2.9500')
        ->assertJsonPath('data.months.1.parts.0.actual', false);
});

it('explains the total line by line', function (): void {
    $second = MortgagePart::factory()->for($this->mortgage, 'mortgage')->create(['name' => 'Rörligt', 'opening_month' => '2026-08-01', 'opening_balance_minor' => 100000000, 'sort_order' => 1]);
    MortgagePartTerm::factory()->for($second, 'part')->create(['valid_from' => '2026-08-01', 'rate' => '4.0000', 'monthly_amortisation_minor' => 100000]);

    $data = $this->withHeaders(projectionBearer($this->sam, 'read'))
        ->getJson('/api/v1/mortgage/projection?until=2026-12&parts=1')
        ->assertOk()
        ->json('data');

    foreach ($data['months'] as $month) {
        expect($month['parts'])->toHaveCount(2)
            ->and(array_sum(array_column(array_column($month['parts'], 'interest'), 'minor')))->toBe($month['interest']['minor'])
            ->and(array_sum(array_column(array_column($month['parts'], 'balance_end'), 'minor')))->toBe($month['balance']['minor'])
            ->and($month['payment']['minor'])->toBe($month['interest']['minor'] + $month['amortisation']['minor']);
    }

    expect(array_sum(array_column(array_column($data['months'], 'interest'), 'minor')))->toBe($data['total_interest']['minor']);
});

it('projects to payoff by default and names the payoff month', function (): void {
    $this->part->update(['opening_balance_minor' => 1000000]);

    $this->withHeaders(projectionBearer($this->sam, 'read'))
        ->getJson('/api/v1/mortgage/projection')
        ->assertOk()
        ->assertJsonCount(3, 'data.months')
        ->assertJsonPath('data.months.2.month', '2026-10')
        ->assertJsonPath('data.months.2.amortisation.minor', 50000)
        ->assertJsonPath('data.months.2.balance.minor', 0)
        ->assertJsonPath('data.payoff_month', '2026-10');
});

it('shows nothing for a household without parts and 404 without a mortgage', function (): void {
    $this->part->delete();

    $this->withHeaders(projectionBearer($this->sam, 'read'))
        ->getJson('/api/v1/mortgage/projection')
        ->assertOk()
        ->assertJsonPath('data.months', [])
        ->assertJsonPath('data.payoff_month', null)
        ->assertJsonPath('data.total_interest.minor', 0);

    $this->household->mortgage()->delete();

    $this->withHeaders(projectionBearer($this->sam, 'read'))->getJson('/api/v1/mortgage/projection')->assertNotFound();
    $this->withHeaders(projectionBearer($this->sam, 'read'))->getJson('/api/v1/mortgage/projection/compare?scenarios[]=1&scenarios[]=2')->assertNotFound();
});

it('bounds what a projection lists and says where the rest starts', function (): void {
    // A loan that never amortises: 100 years of months.
    $this->part->terms()->firstOrFail();
    MortgagePartTerm::query()->where('mortgage_part_id', $this->part->id)->update(['rate' => '0', 'monthly_amortisation_minor' => 0]);

    $first = $this->withHeaders(projectionBearer($this->sam, 'read'))
        ->getJson('/api/v1/mortgage/projection')
        ->assertOk()
        ->assertJsonCount(600, 'data.months')
        ->assertJsonPath('data.months.0.month', '2026-08')
        ->assertJsonPath('data.months.599.month', '2076-07')
        ->assertJsonPath('data.next_from', '2076-08')
        ->assertJsonPath('data.payoff_month', null);

    $second = $this->withHeaders(projectionBearer($this->sam, 'read'))
        ->getJson('/api/v1/mortgage/projection?from='.$first->json('data.next_from'))
        ->assertOk()
        ->assertJsonCount(600, 'data.months')
        ->assertJsonPath('data.months.0.month', '2076-08')
        ->assertJsonPath('data.months.599.month', '2126-07')
        ->assertJsonPath('data.next_from', null);

    expect($second->json('data.total_interest.minor'))->toBe(0);

    // With the rows of the parts a response lists at most 120 months.
    $this->withHeaders(projectionBearer($this->sam, 'read'))
        ->getJson('/api/v1/mortgage/projection?parts=1')
        ->assertOk()
        ->assertJsonCount(120, 'data.months')
        ->assertJsonCount(1, 'data.months.119.parts')
        ->assertJsonPath('data.next_from', '2036-08');

    // `from` only picks what is listed: the balance is still the one of the whole loan.
    $this->withHeaders(projectionBearer($this->sam, 'read'))
        ->getJson('/api/v1/mortgage/projection?from=2030-01&until=2030-03&parts=1')
        ->assertOk()
        ->assertJsonCount(3, 'data.months')
        ->assertJsonPath('data.months.0.month', '2030-01')
        ->assertJsonPath('data.months.0.parts.0.balance_start.minor', 247000000);
});

it('validates the query and never answers 500', function (): void {
    $get = fn (string $query) => $this->withHeaders(projectionBearer($this->sam, 'read'))->getJson('/api/v1/mortgage/projection?'.$query);

    foreach (['until=2026-13', 'until=2026-00', 'until=2026-1', 'until=1899-12', 'until=2101-01', 'until=0000-01', 'until=2026-09-01', 'until=soon', 'until[]=2026-09', 'from=2026-13', 'from=1899-12', 'from=2101-01'] as $query) {
        $get($query)->assertUnprocessable();
    }

    foreach (['scenario=abc', 'scenario=0', 'scenario=-1', 'scenario=1.5', 'scenario[]=1', 'scenario=99999999999999999999', 'scenario=%2B5', 'scenario=0x5', 'scenario=1e2', 'scenario=5.0', 'parts=maybe'] as $query) {
        $get($query)->assertUnprocessable();
    }

    $get('until=1900-01')->assertOk();
    $get('until=2100-12')->assertOk();
    $get('scenario=999999999')->assertNotFound();
    $get('scenario='.$this->foreignScenario->id)->assertNotFound();
});

it('compares scenarios against the first', function (): void {
    $lump = MortgageScenario::factory()->for($this->mortgage, 'mortgage')->withAssumptions([
        ['type' => 'lump_sum', 'part_id' => $this->part->id, 'month' => '2026-09-01', 'amount_minor' => 100000000],
    ])->create(['name' => 'Big lump']);
    $dear = MortgageScenario::factory()->for($this->mortgage, 'mortgage')->withAssumptions([
        ['type' => 'rate_change', 'part_id' => null, 'from_month' => '2026-09-01', 'rate' => '6', 'delta' => null],
    ])->create(['name' => 'Dear']);
    $baseline = $this->mortgage->baseline();

    $response = $this->withHeaders(projectionBearer($this->sam, 'read'))
        ->getJson('/api/v1/mortgage/projection/compare?scenarios[]='.$baseline->id.'&scenarios[]='.$lump->id.'&scenarios[]='.$dear->id)
        ->assertOk()
        ->assertJsonPath('data.currency', 'SEK')
        ->assertJsonPath('data.scenarios.0.scenario.id', $baseline->id)
        ->assertJsonPath('data.scenarios.1.scenario.id', $lump->id)
        ->assertJsonPath('data.scenarios.2.scenario.id', $dear->id)
        ->assertJsonPath('data.scenarios.0.interest_difference.minor', 0)
        ->assertJsonPath('data.scenarios.0.payoff_difference_months', 0)
        ->assertJsonPath('data.next_from', null);

    $data = $response->json('data');
    [$base, $lumped, $pricey] = $data['scenarios'];

    // The baseline pays 4 750 kr a month off 2 470 000 kr: 520 months. The others are measured against it.
    expect($base['payoff_month'])->toBe('2069-11')
        ->and($lumped['payoff_month'])->toBe('2052-05')
        ->and($lumped['payoff_difference_months'])->toBe(-210)
        ->and($lumped['interest_difference']['minor'])->toBeLessThan(0)
        ->and($lumped['interest_difference']['minor'])->toBe($lumped['total_interest']['minor'] - $base['total_interest']['minor'])
        // A dearer rate pays off the same month (the amortisation is the same) and costs more interest.
        ->and($pricey['payoff_month'])->toBe('2069-11')
        ->and($pricey['payoff_difference_months'])->toBe(0)
        ->and($pricey['interest_difference']['minor'])->toBeGreaterThan(0)
        ->and($pricey['interest_difference']['minor'])->toBe($pricey['total_interest']['minor'] - $base['total_interest']['minor'])
        ->and($base['months'])->toHaveCount(520)
        ->and($base['months'][0])->toBe([
            'month' => '2026-08',
            'balance' => ['minor' => 246525000, 'currency' => 'SEK'],
            'payment' => ['minor' => 1082208, 'currency' => 'SEK'],
        ])
        // The lump sum of September is paid first, so the interest is on 1 465 250 kr: 3 602,07 kr.
        ->and($lumped['months'][1]['balance']['minor'])->toBe(146050000)
        ->and($lumped['months'][1]['payment']['minor'])->toBe(360207 + 475000);
});

it('rejects fewer than two or more than six scenarios', function (): void {
    $ids = [$this->mortgage->baseline()->id];

    for ($i = 1; $i <= 6; $i++) {
        $ids[] = MortgageScenario::factory()->for($this->mortgage, 'mortgage')->create(['name' => 'S'.$i])->id;
    }

    $compare = fn (array $scenarios, string $extra = '') => $this->withHeaders(projectionBearer($this->sam, 'read'))
        ->getJson('/api/v1/mortgage/projection/compare?'.http_build_query(['scenarios' => $scenarios]).$extra);

    $compare([$ids[0]])->assertUnprocessable()->assertJsonValidationErrors(['scenarios']);
    $compare([])->assertUnprocessable()->assertJsonValidationErrors(['scenarios']);
    $compare(array_slice($ids, 0, 7))->assertUnprocessable()->assertJsonValidationErrors(['scenarios']);
    $compare([$ids[0], $ids[0]])->assertUnprocessable();
    $compare([$ids[0], '+'.$ids[0]])->assertUnprocessable();
    foreach (['0x5', '1e2', '5.0', '+5', '-5'] as $lookalike) {
        $compare([$ids[0], $lookalike])->assertUnprocessable()->assertJsonValidationErrors(['scenarios.1']);
    }
    $compare([$ids[0], 'abc'])->assertUnprocessable()->assertJsonValidationErrors(['scenarios.1']);
    $compare([$ids[0], 0])->assertUnprocessable()->assertJsonValidationErrors(['scenarios.1']);
    $compare([$ids[0], [5]])->assertUnprocessable();
    $compare([$ids[0], $ids[1]], '&until=2026-13')->assertUnprocessable()->assertJsonValidationErrors(['until']);
    $this->withHeaders(projectionBearer($this->sam, 'read'))->getJson('/api/v1/mortgage/projection/compare')->assertUnprocessable()->assertJsonValidationErrors(['scenarios']);
    $this->withHeaders(projectionBearer($this->sam, 'read'))->getJson('/api/v1/mortgage/projection/compare?scenarios=1,2')->assertUnprocessable()->assertJsonValidationErrors(['scenarios']);

    $compare(array_slice($ids, 0, 2))->assertOk()->assertJsonCount(2, 'data.scenarios');
    $compare(array_slice($ids, 0, 6))->assertOk()->assertJsonCount(6, 'data.scenarios');
});

it('does not compare the scenario of another household', function (): void {
    $this->withHeaders(projectionBearer($this->sam, 'read'))
        ->getJson('/api/v1/mortgage/projection/compare?'.http_build_query(['scenarios' => [$this->mortgage->baseline()->id, $this->foreignScenario->id]]))
        ->assertNotFound();

    $this->withHeaders(projectionBearer($this->sam, 'read'))
        ->getJson('/api/v1/mortgage/projection/compare?'.http_build_query(['scenarios' => [$this->mortgage->baseline()->id, 999999999]]))
        ->assertNotFound();
});

it('bounds a comparison like a projection', function (): void {
    MortgagePartTerm::query()->where('mortgage_part_id', $this->part->id)->update(['rate' => '0', 'monthly_amortisation_minor' => 0]);
    $other = MortgageScenario::factory()->for($this->mortgage, 'mortgage')->create(['name' => 'Same']);

    $response = $this->withHeaders(projectionBearer($this->sam, 'read'))
        ->getJson('/api/v1/mortgage/projection/compare?'.http_build_query(['scenarios' => [$this->mortgage->baseline()->id, $other->id]]))
        ->assertOk()
        ->assertJsonCount(600, 'data.scenarios.0.months')
        ->assertJsonCount(600, 'data.scenarios.1.months')
        ->assertJsonPath('data.next_from', '2076-08')
        ->assertJsonPath('data.scenarios.1.payoff_month', null)
        ->assertJsonPath('data.scenarios.1.payoff_difference_months', null);

    expect($response->json('data.scenarios.1.interest_difference.minor'))->toBe(0);
});

it('requires the read ability', function (): void {
    $this->withHeaders(projectionBearer($this->sam, 'create', 'update', 'delete'))->getJson('/api/v1/mortgage/projection')->assertForbidden();
    $this->withHeaders(projectionBearer($this->sam, 'create', 'update', 'delete'))->getJson('/api/v1/mortgage/projection/compare?scenarios[]=1&scenarios[]=2')->assertForbidden();
    $this->withHeaders(projectionBearer($this->sam, '*'))->getJson('/api/v1/mortgage/projection')->assertForbidden();

    // The headers of the earlier calls stay on the test client until they are flushed.
    $this->flushHeaders();
    resolve('auth')->forgetGuards();
    $this->getJson('/api/v1/mortgage/projection')->assertUnauthorized();
});

it('is exposed as mcp tools', function (): void {
    $manifest = resolve(ToolManifest::class);

    expect($manifest->tool('homechecker_mortgage_projection_show')['route'] ?? null)->toBe('mortgage-projection.show')
        ->and($manifest->tool('homechecker_mortgage_projection_compare')['route'] ?? null)->toBe('mortgage-projection.compare')
        ->and($manifest->tool('homechecker_mortgage_projection_show')['annotations']['readOnlyHint'] ?? null)->toBeTrue()
        ->and($manifest->tool('homechecker_mortgage_projection_compare')['annotations']['readOnlyHint'] ?? null)->toBeTrue()
        ->and(array_keys($manifest->tool('homechecker_mortgage_projection_show')['inputSchema']['properties'] ?? []))->toBe(['scenario', 'until', 'from', 'parts'])
        ->and(array_keys($manifest->tool('homechecker_mortgage_projection_compare')['inputSchema']['properties'] ?? []))->toBe(['scenarios', 'until', 'from'])
        ->and($manifest->tool('homechecker_mortgage_projection_compare')['inputSchema']['required'] ?? null)->toBe(['scenarios'])
        ->and($manifest->tool('homechecker_mortgage_projection_compare')['query'] ?? null)->toBe(['scenarios', 'until', 'from']);
});

it('compares scenarios through the mcp server with a list argument', function (): void {
    $other = MortgageScenario::factory()->for($this->mortgage, 'mortgage')->withAssumptions([
        ['type' => 'lump_sum', 'part_id' => $this->part->id, 'month' => '2026-09-01', 'amount_minor' => 100000000],
    ])->create(['name' => 'Lump']);

    resolve('auth')->forgetGuards();
    $call = fn (array $arguments) => $this->postJson('/mcp', [
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => 'tools/call',
        'params' => ['name' => 'homechecker_mortgage_projection_compare', 'arguments' => $arguments],
    ], [...projectionBearer($this->sam, 'read'), 'Accept' => 'application/json'])->assertOk();

    $result = $call(['scenarios' => [$this->mortgage->baseline()->id, $other->id], 'until' => '2026-12']);

    expect($result->json('result.isError'))->toBeFalse();

    $payload = json_decode((string) $result->json('result.content.0.text'), true, flags: JSON_THROW_ON_ERROR);

    expect($payload['data']['scenarios'])->toHaveCount(2)
        ->and($payload['data']['scenarios'][1]['scenario']['id'])->toBe($other->id);

    // A single id is the API's 422 as a tool result, not a protocol error.
    $one = $call(['scenarios' => [$this->mortgage->baseline()->id]]);

    expect($one->json('result.isError'))->toBeTrue();
});
