<?php

declare(strict_types=1);

use App\Households\Household;
use App\Mcp\ToolCatalog;
use App\Mcp\ToolMap;
use App\Models\User;
use Illuminate\Testing\TestResponse;
use Tests\Support\PersonalHome;

beforeEach(function (): void {
    $this->user = User::factory()->inHousehold(Household::factory()->create())->create();
    $this->headers = ['Authorization' => 'Bearer '.$this->user->createToken('t', ['read'])->plainTextToken];
});

/**
 * @param  array<string, mixed>  $params
 * @return array<string, mixed>
 */
function rpc(string $method, array $params = []): array
{
    return ['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, ...($params === [] ? [] : ['params' => $params])];
}

it('answers initialize with the server info and the instructions', function (): void {
    $response = $this->postJson('/mcp', rpc('initialize', [
        'protocolVersion' => '2025-06-18',
        'capabilities' => new stdClass,
        'clientInfo' => ['name' => 'pest', 'version' => '1.0.0'],
    ]), $this->headers)->assertOk()
        ->assertJsonPath('result.serverInfo.name', 'HomeChecker');

    expect($response->json('result.instructions'))->toContain('homechecker_<group>_<verb>')->toContain('403')
        ->toContain('one household of one or more people')
        ->toContain('`personal`')->toContain('homechecker_personal_*')->toContain('private')
        ->toContain('homechecker_personal_debts_history')->toContain('older balances')
        ->toContain("A balance is what is owed before that month's payment, without interest not yet paid")->toContain('stores nothing')
        ->toContain('one payment for all')->toContain('the lender may do it in another way');
});

it('lists the tools without ever loading the api document generator', function (): void {
    $this->app->bind(ToolCatalog::class, fn (): never => throw new LogicException('ToolCatalog must not be resolved on a /mcp request.'));

    $this->postJson('/mcp', rpc('tools/list'), $this->headers)->assertOk()
        ->assertJsonCount(count(ToolMap::NAMES), 'result.tools')
        ->assertJsonMissingPath('result.nextCursor');
    $this->postJson('/mcp', rpc('tools/call', ['name' => 'homechecker_me_show', 'arguments' => new stdClass]), $this->headers)->assertOk()
        ->assertJsonPath('result.isError', false);
});

it('lists every tool with its schema, title and hints', function (): void {
    $tools = collect($this->postJson('/mcp', rpc('tools/list'), $this->headers)->assertOk()->json('result.tools'))->keyBy('name');

    expect($tools['homechecker_member_incomes_create']['title'])->toBe('Add Member Income')
        ->and($tools['homechecker_member_incomes_create']['inputSchema']['required'])->toBe(['member', 'body'])
        ->and($tools['homechecker_member_incomes_create']['inputSchema']['properties']['body']['properties'])->toHaveKey('amount_minor')
        ->and($tools['homechecker_household_show']['annotations']['readOnlyHint'])->toBeTrue()
        ->and($tools['homechecker_household_show']['inputSchema']['properties'])->toBeEmpty()
        ->and($tools->every(fn (array $tool): bool => $tool['inputSchema']['additionalProperties'] === false))->toBeTrue();
});

it('serves the full body schema of a tool as a resource', function (): void {
    $response = $this->postJson('/mcp', rpc('resources/read', ['uri' => 'homechecker://schema/tools/homechecker_member_incomes_create']), $this->headers)->assertOk();

    expect(json_decode((string) $response->json('result.contents.0.text'), true)['required'])->toBe(['amount_minor', 'currency', 'valid_from']);

    $this->postJson('/mcp', rpc('resources/read', ['uri' => 'homechecker://schema/tools/homechecker_household_show']), $this->headers)->assertJsonPath('error.code', -32602);
});

it('refuses a contributors token through mcp', function (): void {
    $contributor = User::factory()->inHousehold($this->user->householdOrFail())->contributor()->create(['locale' => 'en']);
    $headers = ['Authorization' => 'Bearer '.$contributor->createToken('t', ['read', 'create', 'update', 'delete'])->plainTextToken];
    $call = fn (string $tool, array $arguments = []): TestResponse => $this->postJson('/mcp', rpc('tools/call', [
        'name' => $tool,
        'arguments' => $arguments === [] ? new stdClass : $arguments,
    ]), $headers)->assertOk();

    foreach ([
        'homechecker_household_show' => [],
        'homechecker_months_list' => [],
        'homechecker_mortgage_show' => [],
        'homechecker_audit_list' => [],
        'homechecker_member_incomes_list' => ['member' => (string) $contributor->id],
        'homechecker_member_contributions_update' => ['member' => (string) $contributor->id, 'month' => '2027-01', 'body' => ['kind' => 'none']],
    ] as $tool => $arguments) {
        $response = $call($tool, $arguments)->assertJsonPath('result.isError', true);

        expect(json_decode((string) $response->json('result.content.0.text'), true))
            ->toBe(['status' => 403, 'message' => 'This part of the app is only for managers.'], $tool);
    }

    foreach (['homechecker_me_show', 'homechecker_my_contributions_list', 'homechecker_my_transfers_list', 'homechecker_my_ledger_entries_list', 'homechecker_my_ledger_balances_list'] as $tool) {
        $call($tool)->assertJsonPath('result.isError', false);
    }
});

it('opens the personal tools only to a token with the personal ability, contributors included', function (): void {
    $contributor = User::factory()->inHousehold($this->user->householdOrFail())->contributor()->create(['locale' => 'en']);
    $call = function (array $abilities, string $tool, array $arguments = []) use ($contributor): TestResponse {
        resolve('auth')->forgetGuards();

        return $this->postJson('/mcp', rpc('tools/call', ['name' => $tool, 'arguments' => $arguments === [] ? new stdClass : $arguments]), [
            'Authorization' => 'Bearer '.$contributor->createToken('t', $abilities)->plainTextToken,
        ])->assertOk();
    };
    $gym = ['body' => ['name' => 'Gym', 'direction' => 'out', 'amount_minor' => 30000, 'currency' => 'SEK', 'interval' => 'month', 'first_month' => '2026-01']];

    $refused = $call(['read', 'create', 'update', 'delete'], 'homechecker_personal_payments_create', $gym)->assertJsonPath('result.isError', true);
    expect(json_decode((string) $refused->json('result.content.0.text'), true))->toBe(['status' => 403, 'message' => 'This token does not have the "personal" ability.']);

    $call(['create', 'personal'], 'homechecker_personal_payments_create', $gym)->assertJsonPath('result.isError', false);
    $listed = $call(['read', 'personal'], 'homechecker_personal_payments_list')->assertJsonPath('result.isError', false);
    expect(json_decode((string) $listed->json('result.content.0.text'), true)['data'][0]['name'])->toBe('Gym');
});

it('says what a balance is where one is entered or read, and that a try stores nothing', function (): void {
    $tools = collect($this->postJson('/mcp', rpc('tools/list'), $this->headers)->assertOk()->json('result.tools'))->pluck('description', 'name');

    foreach (['homechecker_personal_debts_create', 'homechecker_personal_debts_show', 'homechecker_personal_debt_balances_create', 'homechecker_personal_shared_debt', 'homechecker_personal_collected_debts_create', 'homechecker_personal_debt_loans_create', 'homechecker_personal_debt_loan_balances_create'] as $tool) {
        expect($tools[$tool])->toContain("what is owed before that month's payment")->toContain('without interest not yet paid');
    }

    expect($tools['homechecker_personal_debts_try'])->toContain('stores nothing')
        ->and($tools['homechecker_personal_debt_instalment_show'])->toContain('stores nothing');
});

it('tries a payment through mcp', function (): void {
    $this->travelTo('2026-12-17 10:00:00');
    $debt = PersonalHome::debt($this->user);
    $headers = ['Authorization' => 'Bearer '.$this->user->createToken('t', ['read', 'personal'])->plainTextToken];
    $body = ['from' => '2026-12', 'way' => 'same', 'amount_minor' => 150000, 'interval' => 'month', 'due_from' => '2026-12'];

    $answer = $this->postJson('/mcp', rpc('tools/call', ['name' => 'homechecker_personal_debts_try', 'arguments' => ['debt' => $debt->id, 'body' => $body]]), $headers)->assertOk()->assertJsonPath('result.isError', false);

    expect(json_decode((string) $answer->json('result.content.0.text'), true)['data']['months_earlier'])->toBe(8)
        ->and($debt->plans()->sole()->amount_minor)->toBe(100000);
});

it('adds collected loans and undoes a move through mcp', function (): void {
    $this->travelTo('2027-01-17 10:00:00');
    $moved = PersonalHome::debt($this->user);
    $headers = ['Authorization' => 'Bearer '.$this->user->createToken('t', ['create', 'delete', 'personal'])->plainTextToken];
    $call = fn (string $tool, array $arguments): TestResponse => $this->postJson('/mcp', rpc('tools/call', ['name' => 'homechecker_personal_'.$tool, 'arguments' => $arguments]), $headers)->assertOk()->assertJsonPath('result.isError', false);
    $loans = [
        ['name' => 'Lån A', 'balance_minor' => 4000000, 'percent' => '14', 'minimum_minor' => 90000, 'came_with_move' => true],
        ['name' => 'Lån B', 'balance_minor' => 1500000, 'percent' => '9', 'minimum_minor' => 40000],
    ];

    $answer = $call('collected_debts_create', ['body' => ['name' => 'Samlingslånet', 'currency' => 'SEK', 'month' => '2027-01', 'way' => 'minimum', 'loans' => $loans, 'move_debt_ids' => [$moved->id]]]);
    $debt = json_decode((string) $answer->json('result.content.0.text'), true)['data'];
    expect($debt['minimums']['minor'])->toBe(130000)->and($moved->fresh()?->moved_to_id)->toBe($debt['id']);

    $call('debt_moves_delete', ['debt' => $debt['id'], 'moveMonth' => '2027-01']);
    expect($moved->fresh()?->moved_to_id)->toBeNull();
});

it('says in every personal tool that it is private and needs the personal ability', function (): void {
    $tools = collect($this->postJson('/mcp', rpc('tools/list'), $this->headers)->assertOk()->json('result.tools'))
        ->filter(fn (array $tool): bool => str_starts_with((string) $tool['name'], 'homechecker_personal_'));

    expect($tools)->toHaveCount(68)
        ->and($tools->reject(fn (array $tool): bool => str_contains((string) $tool['description'], '`personal` abilities') && str_contains(mb_strtolower((string) $tool['description']), 'private'))->pluck('name')->all())->toBe([]);
});
