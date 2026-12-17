<?php

declare(strict_types=1);

use App\Audit\Audit;
use App\Households\Household;
use App\Models\User;
use Illuminate\Support\Facades\Date;

beforeEach(function (): void {
    // The setup writes its audit rows at this frozen time; the test rows below are pinned later than it.
    $this->travelTo('2026-06-01 12:00:00');

    $this->household = Household::factory()->create(['name' => 'Home']);
    $this->sam = User::factory()->inHousehold($this->household)->create(['name' => 'Sam']);

    $this->otherHousehold = Household::factory()->create(['name' => 'Other']);
    $this->stranger = User::factory()->inHousehold($this->otherHousehold)->create(['name' => 'Stranger']);
});

/**
 * @return array<string, string>
 */
function auditBearer(User $user, string ...$abilities): array
{
    // The test app is reused between requests; forget the user the last token resolved to.
    resolve('auth')->forgetGuards();

    return ['Authorization' => 'Bearer '.$user->createToken('t', array_values($abilities))->plainTextToken];
}

/**
 * An audit row of a household at a fixed time, later than the frozen time the setup writes its rows at, so it always sorts first.
 *
 * @param  array<string, mixed>  $attributes
 */
function auditRow(Household $household, string $at, array $attributes = []): Audit
{
    return Audit::factory()->create([
        'household_id' => $household->id,
        'created_at' => Date::parse($at),
        ...$attributes,
    ]);
}

it('lists only the households audit rows newest first', function (): void {
    $middle = auditRow($this->household, '2027-01-02 10:00:00');
    $oldest = auditRow($this->household, '2027-01-01 10:00:00');
    $newest = auditRow($this->household, '2027-01-03 10:00:00');
    $foreign = auditRow($this->otherHousehold, '2027-01-04 10:00:00');

    $response = $this->withHeaders(auditBearer($this->sam, 'read'))
        ->getJson('/api/v1/audit')
        ->assertOk();

    $ids = collect($response->json('data'))->pluck('id');

    expect($ids->take(3)->all())->toBe([$newest->id, $middle->id, $oldest->id])
        ->and($ids)->not->toContain($foreign->id)
        ->and($response->json('data.0'))->toHaveKeys(['id', 'event', 'channel', 'tool', 'call_id', 'user_id', 'token_id', 'auditable_type', 'auditable_id', 'old_values', 'new_values', 'created_at']);
});

it('filters by auditable type, id and channel', function (): void {
    $income = auditRow($this->household, '2027-02-01 10:00:00', ['auditable_type' => 'member_income', 'auditable_id' => 9001, 'channel' => 'web']);
    $otherIncome = auditRow($this->household, '2027-02-02 10:00:00', ['auditable_type' => 'member_income', 'auditable_id' => 9002, 'channel' => 'mcp']);
    $household = auditRow($this->household, '2027-02-03 10:00:00', ['auditable_type' => 'household', 'auditable_id' => 9001, 'channel' => 'mcp']);
    $headers = auditBearer($this->sam, 'read');

    $ids = fn (string $query): array => collect($this->withHeaders($headers)->getJson('/api/v1/audit?'.$query)->assertOk()->json('data'))->pluck('id')->all();

    expect($ids('auditable_type=member_income&auditable_id=9001'))->toBe([$income->id])
        ->and($ids('auditable_type=member_income&channel=mcp'))->toBe([$otherIncome->id])
        ->and($ids('auditable_id=9001'))->toBe([$household->id, $income->id])
        ->and($ids('channel=mcp&from=2027-02-02&to=2027-02-02'))->toBe([$otherIncome->id])
        ->and($ids('channel=mcp&from=2027-02-02&to=2027-02-03'))->toBe([$household->id, $otherIncome->id])
        ->and($ids('channel=mcp&from=2027-02-03'))->toBe([$household->id])
        ->and($ids('channel=web&to=2027-02-01'))->toBe([$income->id]);
});

it('rejects an unknown channel and a malformed date', function (): void {
    $this->withHeaders(auditBearer($this->sam, 'read'))
        ->getJson('/api/v1/audit?channel=carrier-pigeon&from=yesterday')
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['channel', 'from']);
});

it('pages with a cursor', function (): void {
    Audit::factory()->count(51)->sequence(fn ($sequence): array => [
        'household_id' => $this->household->id,
        'created_at' => Date::parse('2027-03-01 10:00:00')->addMinutes($sequence->index),
    ])->create();

    $headers = auditBearer($this->sam, 'read');

    $first = $this->withHeaders($headers)->getJson('/api/v1/audit')->assertOk();

    expect($first->json('data'))->toHaveCount(50)
        ->and($first->json('meta.next_cursor'))->not->toBeNull();

    $second = $this->withHeaders($headers)
        ->getJson('/api/v1/audit?cursor='.$first->json('meta.next_cursor'))
        ->assertOk();

    $seen = collect($first->json('data'))->pluck('id')->merge(collect($second->json('data'))->pluck('id'));

    expect($second->json('meta.next_cursor'))->toBeNull()
        ->and($seen->unique())->toHaveCount($seen->count())
        ->and($seen->count())->toBe(Audit::query()->where('household_id', $this->household->id)->count());
});

it('requires the read ability', function (): void {
    $this->withHeaders(auditBearer($this->sam, 'create'))
        ->getJson('/api/v1/audit')
        ->assertForbidden();
});

it('is exposed as an mcp tool', function (): void {
    $row = auditRow($this->household, '2027-04-01 10:00:00', ['auditable_type' => 'household', 'auditable_id' => $this->household->id, 'channel' => 'web', 'event' => 'updated']);
    $headers = auditBearer($this->sam, 'read');

    $tools = collect($this->withHeaders($headers)->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])->assertOk()->json('result.tools'))->keyBy('name');

    expect($tools)->toHaveKey('homechecker_audit_list')
        ->and($tools['homechecker_audit_list']['annotations']['readOnlyHint'])->toBeTrue();

    $call = $this->withHeaders($headers)->postJson('/mcp', [
        'jsonrpc' => '2.0',
        'id' => 2,
        'method' => 'tools/call',
        'params' => ['name' => 'homechecker_audit_list', 'arguments' => ['auditable_type' => 'household', 'auditable_id' => $this->household->id, 'channel' => 'web']],
    ])->assertOk();

    $payload = json_decode((string) $call->json('result.content.0.text'), true);

    expect($call->json('result.isError'))->toBeFalse()
        ->and($payload['data'][0]['id'])->toBe($row->id);
});

it('answers 422, not 500, to a day that is before 2000 or has no year', function (string $parameter): void {
    $this->withHeaders(auditBearer($this->sam, 'read'))
        ->getJson('/api/v1/audit?'.$parameter.'=0000-01-01')
        ->assertUnprocessable()
        ->assertJsonValidationErrors([$parameter]);

    $this->actingAs($this->sam)->get('/history?'.$parameter.'=0000-01-01')->assertRedirect('/history');
})->with(['from', 'to']);

it('answers 422, not 500, to a cursor the paginator did not write', function (array|string $payload): void {
    $cursor = str_replace(['+', '/', '='], ['-', '_', ''], base64_encode(is_string($payload) ? $payload : json_encode($payload, JSON_THROW_ON_ERROR)));

    $this->withHeaders(auditBearer($this->sam, 'read'))
        ->getJson('/api/v1/audit?cursor='.urlencode($cursor))
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['cursor']);

    $this->actingAs($this->sam)->get('/history?cursor='.urlencode($cursor))->assertRedirect('/history');
})->with([
    'text that is not base64 json' => ['not a cursor!'],
    'an object without any key' => [['_pointsToNextItems' => true]],
    'an extra key' => [['created_at' => '2027-01-01 10:00:00', 'id' => 3, 'event' => 'x', '_pointsToNextItems' => true]],
    'a time that is not a time' => [['created_at' => 'x', 'id' => 3, '_pointsToNextItems' => true]],
    'a time in year 0' => [['created_at' => '0000-01-01 00:00:00', 'id' => 3, '_pointsToNextItems' => true]],
    'an id that is text' => [['created_at' => '2027-01-01 10:00:00', 'id' => 'abc', '_pointsToNextItems' => true]],
    'a direction that is text' => [['created_at' => '2027-01-01 10:00:00', 'id' => 3, '_pointsToNextItems' => 'yes']],
]);

it('pages through the trail with the cursor it hands out', function (): void {
    foreach (range(1, 52) as $n) {
        auditRow($this->household, '2027-01-01 10:00:00');
    }

    $first = $this->withHeaders(auditBearer($this->sam, 'read'))->getJson('/api/v1/audit')->assertOk();
    $second = $this->withHeaders(auditBearer($this->sam, 'read'))->getJson('/api/v1/audit?cursor='.$first->json('meta.next_cursor'))->assertOk();

    expect($first->json('data'))->toHaveCount(50)
        ->and($second->json('data'))->not->toBeEmpty()
        ->and($second->json('meta.prev_cursor'))->toBeString();
});
