<?php

declare(strict_types=1);

use App\Audit\Audit;
use App\Costs\CostGroup;
use App\Costs\CostItem;
use App\Costs\SplitRule;
use App\Households\Household;
use App\Mcp\ToolManifest;
use App\Models\User;
use Illuminate\Support\Facades\DB;

beforeEach(function (): void {
    $this->household = Household::factory()->create(['name' => 'Home']);
    $this->sam = User::factory()->inHousehold($this->household)->create(['name' => 'Sam', 'locale' => 'en']);
    $this->alex = User::factory()->inHousehold($this->household)->create(['name' => 'Alex']);
    $this->household->update(['payer_id' => $this->sam->id]);

    $this->otherHousehold = Household::factory()->create(['name' => 'Other']);
    $this->stranger = User::factory()->inHousehold($this->otherHousehold)->create(['name' => 'Stranger']);
});

/**
 * @return array<string, string>
 */
function groupBearer(User $user, string ...$abilities): array
{
    // The test app is reused between requests; forget the user the last token resolved to.
    resolve('auth')->forgetGuards();

    return ['Authorization' => 'Bearer '.$user->createToken('t', array_values($abilities))->plainTextToken];
}

it('lists, creates, renames and reorders groups', function (): void {
    $housing = CostGroup::factory()->for($this->household)->create(['name' => 'Boende', 'sort_order' => 1, 'default_split_rule' => SplitRule::IncomeShare]);
    $other = CostGroup::factory()->for($this->household)->create(['name' => 'Övrigt', 'sort_order' => 2, 'default_split_rule' => SplitRule::Equal]);

    $this->withHeaders(groupBearer($this->sam, 'read'))
        ->getJson('/api/v1/cost-groups')
        ->assertOk()
        ->assertExactJson(['data' => [
            ['id' => $housing->id, 'name' => 'Boende', 'sort_order' => 1, 'default_split_rule' => 'income_share'],
            ['id' => $other->id, 'name' => 'Övrigt', 'sort_order' => 2, 'default_split_rule' => 'equal'],
        ]]);

    $created = $this->withHeaders(groupBearer($this->alex, 'create'))
        ->postJson('/api/v1/cost-groups', ['name' => 'Bil', 'default_split_rule' => 'equal'])
        ->assertCreated()
        ->assertJsonPath('data.name', 'Bil')
        ->assertJsonPath('data.default_split_rule', 'equal')
        ->assertJsonPath('data.sort_order', 3);
    $carId = $created->json('data.id');

    $this->withHeaders(groupBearer($this->sam, 'update'))
        ->patchJson('/api/v1/cost-groups/'.$carId, ['name' => 'Bilen', 'sort_order' => 0, 'default_split_rule' => 'income_share'])
        ->assertOk()
        ->assertJsonPath('data.name', 'Bilen')
        ->assertJsonPath('data.sort_order', 0)
        ->assertJsonPath('data.default_split_rule', 'income_share');

    $this->withHeaders(groupBearer($this->sam, 'update'))
        ->patchJson('/api/v1/cost-groups/'.$other->id, ['sort_order' => 9])
        ->assertOk()
        ->assertJsonPath('data.name', 'Övrigt');

    $ids = collect($this->withHeaders(groupBearer($this->sam, 'read'))->getJson('/api/v1/cost-groups')->assertOk()->json('data'))->pluck('id')->all();

    expect($ids)->toBe([$carId, $housing->id, $other->id])
        ->and(CostGroup::query()->whereKey($other->id)->value('default_split_rule'))->toBe(SplitRule::Equal);

    $manifest = resolve(ToolManifest::class);

    expect($manifest->tool('homechecker_cost_groups_list'))->not->toBeNull()
        ->and($manifest->tool('homechecker_cost_groups_create'))->not->toBeNull()
        ->and($manifest->tool('homechecker_cost_groups_update'))->not->toBeNull()
        ->and($manifest->tool('homechecker_cost_groups_delete'))->not->toBeNull();
});

it('requires a name and a known split rule', function (): void {
    $this->withHeaders(groupBearer($this->sam, 'create'))
        ->postJson('/api/v1/cost-groups', ['name' => '', 'default_split_rule' => 'by_weight'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['name', 'default_split_rule']);

    expect(CostGroup::query()->count())->toBe(0);
});

it('refuses a duplicate group name', function (): void {
    $group = CostGroup::factory()->for($this->household)->create(['name' => 'Boende']);
    $other = CostGroup::factory()->for($this->household)->create(['name' => 'Lån']);
    // The same name in another household is fine.
    CostGroup::factory()->for($this->otherHousehold)->create(['name' => 'Bil']);

    $this->withHeaders(groupBearer($this->sam, 'create'))
        ->postJson('/api/v1/cost-groups', ['name' => 'Boende', 'default_split_rule' => 'equal'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['name']);

    $this->withHeaders(groupBearer($this->sam, 'update'))
        ->patchJson('/api/v1/cost-groups/'.$other->id, ['name' => 'Boende'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['name']);

    // Keeping its own name is not a duplicate.
    $this->withHeaders(groupBearer($this->sam, 'update'))
        ->patchJson('/api/v1/cost-groups/'.$group->id, ['name' => 'Boende', 'sort_order' => 5])
        ->assertOk();

    $this->withHeaders(groupBearer($this->sam, 'create'))
        ->postJson('/api/v1/cost-groups', ['name' => 'Bil', 'default_split_rule' => 'equal'])
        ->assertCreated();

    expect(CostGroup::query()->where('household_id', $this->household->id)->count())->toBe(3);
});

it('answers 409 when a group is inserted by a concurrent request after validation', function (): void {
    // The validation rule passes; a second request then wins the unique index (household_id, name) before the insert.
    CostGroup::creating(function (CostGroup $group): void {
        DB::table('cost_groups')->insert([
            'household_id' => $group->household_id,
            'name' => $group->name,
            'sort_order' => 0,
            'default_split_rule' => 'equal',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    });

    $response = $this->withHeaders(groupBearer($this->sam, 'create'))
        ->postJson('/api/v1/cost-groups', ['name' => 'Bil', 'default_split_rule' => 'equal'])
        ->assertStatus(409)
        ->assertExactJson(['message' => 'This entry already exists.']);

    expect($response->getContent())->not->toContain('SQLSTATE')->not->toContain('cost_groups');
});

it('deletes a group without items and refuses to delete one that has items', function (): void {
    $empty = CostGroup::factory()->for($this->household)->create(['name' => 'Tom']);
    $used = CostGroup::factory()->for($this->household)->create(['name' => 'Boende']);
    CostItem::factory()->for($this->household)->for($used, 'group')->create(['name' => 'Hyra']);

    $this->withHeaders(groupBearer($this->sam, 'read'))
        ->deleteJson('/api/v1/cost-groups/'.$used->id)
        ->assertForbidden();

    $this->withHeaders(groupBearer($this->sam, 'delete'))
        ->deleteJson('/api/v1/cost-groups/'.$used->id)
        ->assertConflict()
        ->assertJsonStructure(['message']);

    $this->withHeaders(groupBearer($this->sam, 'delete'))
        ->deleteJson('/api/v1/cost-groups/'.$empty->id)
        ->assertNoContent();

    expect(CostGroup::query()->whereKey($used->id)->exists())->toBeTrue()
        ->and(CostGroup::query()->whereKey($empty->id)->exists())->toBeFalse();
});

it('does not show another households groups', function (): void {
    $mine = CostGroup::factory()->for($this->household)->create(['name' => 'Boende']);
    $foreign = CostGroup::factory()->for($this->otherHousehold)->create(['name' => 'Secret']);

    $response = $this->withHeaders(groupBearer($this->sam, 'read'))
        ->getJson('/api/v1/cost-groups')
        ->assertOk();

    expect(collect($response->json('data'))->pluck('id')->all())->toBe([$mine->id])
        ->and($response->getContent())->not->toContain('Secret');

    $this->withHeaders(groupBearer($this->sam, 'update'))
        ->patchJson('/api/v1/cost-groups/'.$foreign->id, ['name' => 'Taken over'])
        ->assertNotFound();
    $this->withHeaders(groupBearer($this->sam, 'delete'))
        ->deleteJson('/api/v1/cost-groups/'.$foreign->id)
        ->assertNotFound();

    expect($foreign->fresh()->name)->toBe('Secret');
});

it('is audited with the channel', function (): void {
    $this->withHeaders(groupBearer($this->sam, 'create'))
        ->postJson('/api/v1/cost-groups', ['name' => 'Bil', 'default_split_rule' => 'equal'])
        ->assertCreated();

    $audit = Audit::query()->where('auditable_type', 'cost_group')->latest('id')->firstOrFail();

    expect($audit->event)->toBe('created')
        ->and($audit->channel)->toBe('api')
        ->and($audit->household_id)->toBe($this->household->id)
        ->and($audit->user_id)->toBe($this->sam->id)
        ->and($audit->new_values)->toMatchArray(['name' => 'Bil', 'default_split_rule' => 'equal']);
});
