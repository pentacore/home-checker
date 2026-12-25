<?php

declare(strict_types=1);

use App\Audit\Audit;
use App\Households\Household;
use App\Households\MemberIncome;
use App\Models\User;
use App\Money\Money;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

beforeEach(function (): void {
    $this->household = Household::factory()->create(['name' => 'Home']);
    $this->sam = User::factory()->inHousehold($this->household)->create(['name' => 'Sam']);
    $this->alex = User::factory()->inHousehold($this->household)->create(['name' => 'Alex']);
    $this->household->update(['payer_id' => $this->sam->id]);
});

/**
 * The newest audit row of one record type.
 */
function latestAudit(string $type): Audit
{
    return Audit::query()->where('auditable_type', $type)->latest('id')->firstOrFail();
}

it('records who changed an income through the api', function (): void {
    resolve('auth')->forgetGuards();
    $token = $this->sam->createToken('t', ['create']);

    $this->withToken($token->plainTextToken)
        ->postJson('/api/v1/members/'.$this->alex->id.'/incomes', ['amount_minor' => 3100000, 'currency' => 'SEK', 'valid_from' => '2026-08-01'])
        ->assertCreated();

    $audit = latestAudit('member_income');

    expect($audit->event)->toBe('created')
        ->and($audit->channel)->toBe('api')
        ->and($audit->household_id)->toBe($this->household->id)
        ->and($audit->user_id)->toBe($this->sam->id)
        ->and($audit->token_id)->toBe($token->accessToken->id)
        ->and($audit->tool)->toBeNull()
        ->and($audit->call_id)->toBeNull()
        ->and($audit->old_values)->toBe([])
        ->and($audit->new_values)->toMatchArray(['user_id' => $this->alex->id, 'amount_minor' => 3100000, 'currency' => 'SEK', 'valid_from' => '2026-08-01']);
});

it('records a web session change as web', function (): void {
    $this->actingAs($this->alex)
        ->withSession(['_token' => 'csrf-token'])
        ->withHeaders(['Origin' => 'http://localhost', 'Referer' => 'http://localhost/settings/household', 'X-CSRF-TOKEN' => 'csrf-token'])
        ->patchJson('/api/v1/household', ['transfer_rounding_minor' => 5000])
        ->assertOk();

    $audit = latestAudit('household');

    expect($audit->channel)->toBe('web')
        ->and($audit->user_id)->toBe($this->alex->id)
        ->and($audit->token_id)->toBeNull();
});

it('records an mcp tool call with its tool name and call id', function (): void {
    resolve('auth')->forgetGuards();
    $token = $this->sam->createToken('t', ['create'])->plainTextToken;

    $this->withToken($token)->postJson('/mcp', [
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => 'tools/call',
        'params' => [
            'name' => 'homechecker_member_incomes_create',
            'arguments' => ['member' => (string) $this->sam->id, 'body' => ['amount_minor' => 3640000, 'currency' => 'SEK', 'valid_from' => '2026-08-01']],
        ],
    ])->assertOk()->assertJsonPath('result.isError', false);

    $mcp = latestAudit('member_income');

    expect($mcp->channel)->toBe('mcp')
        ->and($mcp->tool)->toBe('homechecker_member_incomes_create')
        ->and(Str::isUuid((string) $mcp->call_id))->toBeTrue()
        ->and($mcp->user_id)->toBe($this->sam->id)
        ->and($mcp->token_id)->not->toBeNull();

    $this->withToken($token)
        ->postJson('/api/v1/members/'.$this->sam->id.'/incomes', ['amount_minor' => 3900000, 'currency' => 'SEK', 'valid_from' => '2026-09-01'])
        ->assertCreated();

    $api = latestAudit('member_income');

    expect($api->id)->not->toBe($mcp->id)
        ->and($api->channel)->toBe('api')
        ->and($api->tool)->toBeNull()
        ->and($api->call_id)->toBeNull();
});

it('records a console change as cli', function (): void {
    $this->household->update(['payer_id' => $this->alex->id]);

    $audit = latestAudit('household');

    expect($audit->event)->toBe('updated')
        ->and($audit->channel)->toBe('cli')
        ->and($audit->user_id)->toBeNull()
        ->and($audit->token_id)->toBeNull();
});

it('records old and new values of an update', function (): void {
    $this->household->update(['payer_id' => $this->alex->id, 'name' => 'Our home']);

    $audit = latestAudit('household');

    expect($audit->auditable_id)->toBe($this->household->id)
        ->and($audit->old_values)->toBe(['name' => 'Home', 'payer_id' => $this->sam->id])
        ->and($audit->new_values)->toBe(['name' => 'Our home', 'payer_id' => $this->alex->id]);
});

it('does not record a save that changes nothing', function (): void {
    $before = Audit::query()->count();

    $this->household->update(['name' => 'Home']);
    $this->household->touch();

    expect(Audit::query()->count())->toBe($before);
});

it('records a deletion with the values the record had', function (): void {
    $income = MemberIncome::factory()->create(['user_id' => $this->sam->id, 'amount' => Money::of(100, 'SEK'), 'valid_from' => '2026-01-01']);
    $income->delete();

    $audit = latestAudit('member_income');

    expect($audit->event)->toBe('deleted')
        ->and($audit->auditable_id)->toBe($income->id)
        ->and($audit->old_values)->toMatchArray(['user_id' => $this->sam->id, 'amount_minor' => 100, 'currency' => 'SEK'])
        ->and($audit->new_values)->toBe([]);
});

it('leaves no audit row behind when the write is rolled back', function (): void {
    $before = Audit::query()->count();

    expect(fn () => DB::transaction(function (): void {
        $this->household->update(['name' => 'Gone']);

        throw new RuntimeException('rolled back');
    }))->toThrow(RuntimeException::class);

    expect(Audit::query()->count())->toBe($before)
        ->and($this->household->fresh()->name)->toBe('Home');
});

it('refuses to update or delete an audit row', function (): void {
    $audit = latestAudit('household');

    expect(fn () => DB::transaction(fn () => $audit->update(['event' => 'edited'])))
        ->toThrow(QueryException::class, 'append-only')
        ->and(fn () => DB::transaction(fn () => $audit->delete()))
        ->toThrow(QueryException::class, 'append-only');
});

it('does not audit a model without a household', function (): void {
    $loner = User::factory()->create();
    $before = Audit::query()->count();

    MemberIncome::factory()->create(['user_id' => $loner->id]);

    expect(Audit::query()->count())->toBe($before);
});

it('records an event that is not a model change', function (): void {
    $audit = Audit::record($this->household, 'exported', ['rows' => 1], ['rows' => 2]);

    expect($audit->event)->toBe('exported')
        ->and($audit->auditable_type)->toBe('household')
        ->and($audit->auditable_id)->toBe($this->household->id)
        ->and($audit->old_values)->toBe(['rows' => 1])
        ->and($audit->new_values)->toBe(['rows' => 2]);
});
