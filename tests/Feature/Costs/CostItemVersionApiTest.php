<?php

declare(strict_types=1);

use App\Audit\Audit;
use App\Costs\CostGroup;
use App\Costs\CostItem;
use App\Costs\CostItemVersion;
use App\Costs\CostMonth;
use App\Costs\Events\CostRulesChanged;
use App\Costs\SplitRule;
use App\Households\Household;
use App\Mcp\ToolManifest;
use App\Models\User;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Event;

beforeEach(function (): void {
    $this->household = Household::factory()->create(['name' => 'Home']);
    $this->sam = User::factory()->inHousehold($this->household)->create(['name' => 'Sam', 'locale' => 'en']);
    $this->alex = User::factory()->inHousehold($this->household)->create(['name' => 'Alex']);
    $this->household->update(['payer_id' => $this->sam->id]);
    $this->housing = CostGroup::factory()->for($this->household)->create(['name' => 'Boende', 'default_split_rule' => SplitRule::IncomeShare]);
    $this->utilities = CostGroup::factory()->for($this->household)->create(['name' => 'El & vatten', 'default_split_rule' => SplitRule::Equal]);
    $this->rent = CostItem::factory()->for($this->household)->for($this->housing, 'group')->create(['name' => 'Hyra']);
    $this->electricity = CostItem::factory()->for($this->household)->for($this->utilities, 'group')->electricity()->create(['name' => 'El']);

    $this->otherHousehold = Household::factory()->create(['name' => 'Other']);
    $this->stranger = User::factory()->inHousehold($this->otherHousehold)->create(['name' => 'Stranger']);
    $this->foreignGroup = CostGroup::factory()->for($this->otherHousehold)->create(['name' => 'Foreign']);
    $this->foreignItem = CostItem::factory()->for($this->otherHousehold)->for($this->foreignGroup, 'group')->create(['name' => 'Secret']);
    $this->foreignVersion = CostItemVersion::factory()->for($this->foreignItem, 'item')->create(['amount_minor' => 777700]);
});

/**
 * @return array<string, string>
 */
function versionBearer(User $user, string ...$abilities): array
{
    // The test app is reused between requests; forget the user the last token resolved to.
    resolve('auth')->forgetGuards();

    return ['Authorization' => 'Bearer '.$user->createToken('t', array_values($abilities))->plainTextToken];
}

it('adds a version and never edits an old one', function (): void {
    $this->withHeaders(versionBearer($this->sam, 'create'))
        ->postJson('/api/v1/cost-items/'.$this->rent->id.'/versions', ['amount_minor' => 1000000, 'split_rule' => 'income_share', 'valid_from' => '2026-08-01'])
        ->assertCreated()
        ->assertJsonPath('data.cost_item_id', $this->rent->id)
        ->assertJsonPath('data.amount.minor', 1000000)
        ->assertJsonPath('data.amount.currency', 'SEK')
        ->assertJsonPath('data.split_rule', 'income_share')
        ->assertJsonPath('data.valid_from', '2026-08-01');

    $this->withHeaders(versionBearer($this->alex, 'create'))
        ->postJson('/api/v1/cost-items/'.$this->rent->id.'/versions', ['amount_minor' => 1100000, 'split_rule' => 'equal', 'valid_from' => '2026-11-01'])
        ->assertCreated();

    $versions = $this->rent->versions()->orderBy('valid_from')->get();

    expect($versions)->toHaveCount(2)
        ->and($versions[0]->amount_minor)->toBe(1000000)
        ->and($versions[0]->split_rule)->toBe(SplitRule::IncomeShare)
        ->and($versions[1]->amount_minor)->toBe(1100000)
        ->and($versions[1]->split_rule)->toBe(SplitRule::Equal);

    $this->withHeaders(versionBearer($this->alex, 'read'))
        ->getJson('/api/v1/cost-items/'.$this->rent->id.'/versions')
        ->assertOk()
        ->assertExactJson(['data' => [
            ['id' => $versions[1]->id, 'cost_item_id' => $this->rent->id, 'amount' => ['minor' => 1100000, 'currency' => 'SEK'], 'split_rule' => 'equal', 'valid_from' => '2026-11-01'],
            ['id' => $versions[0]->id, 'cost_item_id' => $this->rent->id, 'amount' => ['minor' => 1000000, 'currency' => 'SEK'], 'split_rule' => 'income_share', 'valid_from' => '2026-08-01'],
        ]]);

    // There is no way to change a version: only add and delete exist.
    $this->withHeaders(versionBearer($this->sam, 'update'))
        ->patchJson('/api/v1/cost-items/'.$this->rent->id.'/versions/'.$versions[0]->id, ['amount_minor' => 1])
        ->assertStatus(405);

    $manifest = resolve(ToolManifest::class);

    foreach (['list', 'create', 'delete'] as $verb) {
        expect($manifest->tool('homechecker_cost_item_versions_'.$verb))->not->toBeNull();
    }
});

it('takes the currency of the item, never the body', function (): void {
    $euro = CostItem::factory()->for($this->household)->for($this->housing, 'group')->create(['name' => 'Euro', 'currency' => 'EUR']);

    $this->withHeaders(versionBearer($this->sam, 'create'))
        ->postJson('/api/v1/cost-items/'.$euro->id.'/versions', ['amount_minor' => 5000, 'currency' => 'SEK', 'split_rule' => 'equal', 'valid_from' => '2026-08-01'])
        ->assertCreated()
        ->assertJsonPath('data.amount.currency', 'EUR');

    expect($euro->versions()->firstOrFail()->currency)->toBe('EUR');
});

it('rejects a second version for the same month', function (): void {
    CostItemVersion::factory()->for($this->rent, 'item')->create(['valid_from' => '2026-08-01']);

    $this->withHeaders(versionBearer($this->sam, 'create'))
        ->postJson('/api/v1/cost-items/'.$this->rent->id.'/versions', ['amount_minor' => 1, 'split_rule' => 'equal', 'valid_from' => '2026-08-01'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['valid_from']);

    // The same month on another item is fine.
    $this->withHeaders(versionBearer($this->sam, 'create'))
        ->postJson('/api/v1/cost-items/'.$this->electricity->id.'/versions', ['split_rule' => 'equal', 'valid_from' => '2026-08-01'])
        ->assertCreated();

    expect($this->rent->versions()->count())->toBe(1);
});

it('rejects an amount on a utility item and requires one on others', function (): void {
    $url = fn (CostItem $item): string => '/api/v1/cost-items/'.$item->id.'/versions';
    $headers = versionBearer($this->sam, 'create');

    $this->withHeaders($headers)
        ->postJson($url($this->electricity), ['amount_minor' => 120000, 'split_rule' => 'equal', 'valid_from' => '2026-08-01'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['amount_minor']);

    $this->withHeaders($headers)
        ->postJson($url($this->rent), ['split_rule' => 'equal', 'valid_from' => '2026-08-01'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['amount_minor']);

    $this->withHeaders($headers)
        ->postJson($url($this->rent), ['amount_minor' => null, 'split_rule' => 'equal', 'valid_from' => '2026-08-01'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['amount_minor']);

    expect(CostItemVersion::query()->whereIn('cost_item_id', [$this->rent->id, $this->electricity->id])->count())->toBe(0);

    // A utility item takes no amount: absent or null.
    $this->withHeaders($headers)
        ->postJson($url($this->electricity), ['split_rule' => 'equal', 'valid_from' => '2026-08-01'])
        ->assertCreated()
        ->assertJsonPath('data.amount', null);

    $this->withHeaders($headers)
        ->postJson($url($this->electricity), ['amount_minor' => null, 'split_rule' => 'equal', 'valid_from' => '2026-09-01'])
        ->assertCreated()
        ->assertJsonPath('data.amount', null);

    $version = $this->electricity->versions()->orderBy('valid_from')->firstOrFail();

    expect($version->amount_minor)->toBeNull()
        ->and($version->currency)->toBe('SEK');
});

it('validates the amount, the split rule and the date of a version', function (): void {
    $post = fn (array $body) => $this->withHeaders(versionBearer($this->sam, 'create'))
        ->postJson('/api/v1/cost-items/'.$this->rent->id.'/versions', $body);
    $valid = ['amount_minor' => 1000, 'split_rule' => 'equal', 'valid_from' => '2026-08-01'];

    $post([...$valid, 'amount_minor' => -1])->assertUnprocessable()->assertJsonValidationErrors(['amount_minor']);
    $post([...$valid, 'amount_minor' => 12.5])->assertUnprocessable()->assertJsonValidationErrors(['amount_minor']);
    $post([...$valid, 'amount_minor' => '12'.'ab'])->assertUnprocessable()->assertJsonValidationErrors(['amount_minor']);
    $post([...$valid, 'amount_minor' => 9223372036854775808])->assertUnprocessable()->assertJsonValidationErrors(['amount_minor']);
    $post([...$valid, 'split_rule' => 'thirds'])->assertUnprocessable()->assertJsonValidationErrors(['split_rule']);
    $post(['amount_minor' => 1000, 'valid_from' => '2026-08-01'])->assertUnprocessable()->assertJsonValidationErrors(['split_rule']);
    $post(['amount_minor' => 1000, 'split_rule' => 'equal'])->assertUnprocessable()->assertJsonValidationErrors(['valid_from']);
    $post([...$valid, 'valid_from' => 'soon'])->assertUnprocessable()->assertJsonValidationErrors(['valid_from']);

    expect($this->rent->versions()->count())->toBe(0);

    $post([...$valid, 'amount_minor' => 0])->assertCreated();
    $post([...$valid, 'amount_minor' => PHP_INT_MAX, 'valid_from' => '2026-09-01'])->assertCreated()->assertJsonPath('data.amount.minor', PHP_INT_MAX);
});

it('answers 422, not 500, to a version starting in the year 0000', function (): void {
    $this->withHeaders(versionBearer($this->sam, 'create'))
        ->postJson('/api/v1/cost-items/'.$this->rent->id.'/versions', ['amount_minor' => 1000, 'split_rule' => 'equal', 'valid_from' => '0000-01-01'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['valid_from']);

    expect($this->rent->versions()->count())->toBe(0);
});

it('rejects a valid_from that is not the first of a month', function (): void {
    foreach (['2026-08-02', '2026-08-31', '2026-02-28', '2026-08-1'] as $date) {
        $this->withHeaders(versionBearer($this->sam, 'create'))
            ->postJson('/api/v1/cost-items/'.$this->rent->id.'/versions', ['amount_minor' => 1000, 'split_rule' => 'equal', 'valid_from' => $date])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['valid_from']);
    }

    expect($this->rent->versions()->count())->toBe(0);
});

it('creates the first version with the item and defaults its split rule to the groups', function (): void {
    $response = $this->withHeaders(versionBearer($this->sam, 'create'))
        ->postJson('/api/v1/cost-items', ['name' => 'Bredband', 'cost_group_id' => $this->utilities->id, 'currency' => 'SEK', 'amount_minor' => 39900, 'valid_from' => '2026-08-01'])
        ->assertCreated()
        ->assertJsonPath('data.name', 'Bredband')
        ->assertJsonPath('data.versions.0.amount.minor', 39900)
        ->assertJsonPath('data.versions.0.split_rule', 'equal')
        ->assertJsonPath('data.versions.0.valid_from', '2026-08-01');

    $item = CostItem::query()->findOrFail($response->json('data.id'));
    $version = $item->versions()->firstOrFail();

    expect($version->amount_minor)->toBe(39900)
        ->and($version->currency)->toBe('SEK')
        ->and($version->split_rule)->toBe(SplitRule::Equal)
        ->and($version->valid_from->toDateString())->toBe('2026-08-01');

    // A split rule in the body wins over the group's.
    $this->withHeaders(versionBearer($this->sam, 'create'))
        ->postJson('/api/v1/cost-items', ['name' => 'Försäkring', 'cost_group_id' => $this->housing->id, 'currency' => 'EUR', 'amount_minor' => 1500, 'split_rule' => 'equal', 'valid_from' => '2026-09-01'])
        ->assertCreated()
        ->assertJsonPath('data.versions.0.split_rule', 'equal')
        ->assertJsonPath('data.versions.0.amount.currency', 'EUR');

    $this->withHeaders(versionBearer($this->sam, 'create'))
        ->postJson('/api/v1/cost-items', ['name' => 'Lån', 'cost_group_id' => $this->housing->id, 'currency' => 'SEK', 'amount_minor' => 1500, 'valid_from' => '2026-09-01'])
        ->assertCreated()
        ->assertJsonPath('data.versions.0.split_rule', 'income_share');
});

it('creates a utility item whose first version has no amount, and refuses an amount for it', function (): void {
    $this->withHeaders(versionBearer($this->sam, 'create'))
        ->postJson('/api/v1/cost-items', ['name' => 'Vatten', 'cost_group_id' => $this->utilities->id, 'currency' => 'SEK', 'utility_kind' => 'metered', 'utility_unit' => 'm³', 'amount_minor' => 5000, 'valid_from' => '2026-08-01'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['amount_minor']);

    $this->withHeaders(versionBearer($this->sam, 'create'))
        ->postJson('/api/v1/cost-items', ['name' => 'Vatten', 'cost_group_id' => $this->utilities->id, 'currency' => 'SEK', 'utility_kind' => 'metered', 'utility_unit' => 'm³', 'valid_from' => '2026-08-01'])
        ->assertCreated()
        ->assertJsonPath('data.versions.0.amount', null)
        ->assertJsonPath('data.versions.0.split_rule', 'equal');

    $this->withHeaders(versionBearer($this->sam, 'create'))
        ->postJson('/api/v1/cost-items', ['name' => 'Bredband', 'cost_group_id' => $this->utilities->id, 'currency' => 'SEK', 'valid_from' => '2026-08-01'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['amount_minor']);

    $this->withHeaders(versionBearer($this->sam, 'create'))
        ->postJson('/api/v1/cost-items', ['name' => 'Bredband', 'cost_group_id' => $this->utilities->id, 'currency' => 'SEK', 'amount_minor' => 100, 'valid_from' => '2026-08-15'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['valid_from']);

    expect(CostItem::query()->where('name', 'Bredband')->exists())->toBeFalse();
});

it('creates no item when its first version cannot be saved', function (): void {
    CostItemVersion::creating(function (): void {
        throw new RuntimeException('disk full');
    });

    $this->withHeaders(versionBearer($this->sam, 'create'))
        ->postJson('/api/v1/cost-items', ['name' => 'Bredband', 'cost_group_id' => $this->utilities->id, 'currency' => 'SEK', 'amount_minor' => 100, 'valid_from' => '2026-08-01'])
        ->assertServerError();

    expect(CostItem::query()->where('name', 'Bredband')->exists())->toBeFalse();
});

it('deletes a future version', function (): void {
    $keep = CostItemVersion::factory()->for($this->rent, 'item')->create(['valid_from' => '2026-08-01']);
    $future = CostItemVersion::factory()->for($this->rent, 'item')->create(['valid_from' => '2027-03-01']);

    $this->withHeaders(versionBearer($this->sam, 'delete'))
        ->deleteJson('/api/v1/cost-items/'.$this->rent->id.'/versions/'.$future->id)
        ->assertNoContent();

    expect($this->rent->versions()->pluck('id')->all())->toBe([$keep->id]);
});

it('dispatches CostRulesChanged with the month', function (): void {
    Event::fake([CostRulesChanged::class]);

    $this->withHeaders(versionBearer($this->sam, 'create'))
        ->postJson('/api/v1/cost-items/'.$this->rent->id.'/versions', ['amount_minor' => 1000, 'split_rule' => 'equal', 'valid_from' => '2026-11-01'])
        ->assertCreated();

    Event::assertDispatchedTimes(CostRulesChanged::class, 1);
    Event::assertDispatched(fn (CostRulesChanged $event): bool => $event->household->is($this->household) && $event->fromMonth->toDateString() === '2026-11-01');

    $version = $this->rent->versions()->firstOrFail();

    $this->withHeaders(versionBearer($this->sam, 'delete'))
        ->deleteJson('/api/v1/cost-items/'.$this->rent->id.'/versions/'.$version->id)
        ->assertNoContent();

    Event::assertDispatchedTimes(CostRulesChanged::class, 2);

    // A refused request announces nothing.
    $this->withHeaders(versionBearer($this->sam, 'create'))
        ->postJson('/api/v1/cost-items/'.$this->rent->id.'/versions', ['amount_minor' => 1000, 'split_rule' => 'equal', 'valid_from' => '2026-11-15'])
        ->assertUnprocessable();

    Event::assertDispatchedTimes(CostRulesChanged::class, 2);
});

it('announces the first version of a new item', function (): void {
    Event::fake([CostRulesChanged::class]);

    $this->withHeaders(versionBearer($this->sam, 'create'))
        ->postJson('/api/v1/cost-items', ['name' => 'Bredband', 'cost_group_id' => $this->utilities->id, 'currency' => 'SEK', 'amount_minor' => 100, 'valid_from' => '2026-09-01'])
        ->assertCreated();

    Event::assertDispatchedTimes(CostRulesChanged::class, 1);
    Event::assertDispatched(fn (CostRulesChanged $event): bool => $event->fromMonth->toDateString() === '2026-09-01');
});

it('does not show or touch another households versions', function (): void {
    $mine = CostItemVersion::factory()->for($this->rent, 'item')->create(['amount_minor' => 123400]);

    $this->withHeaders(versionBearer($this->sam, 'read'))
        ->getJson('/api/v1/cost-items/'.$this->foreignItem->id.'/versions')
        ->assertNotFound();

    $this->withHeaders(versionBearer($this->sam, 'create'))
        ->postJson('/api/v1/cost-items/'.$this->foreignItem->id.'/versions', ['amount_minor' => 1, 'split_rule' => 'equal', 'valid_from' => '2027-01-01'])
        ->assertNotFound();

    $this->withHeaders(versionBearer($this->sam, 'delete'))
        ->deleteJson('/api/v1/cost-items/'.$this->foreignItem->id.'/versions/'.$this->foreignVersion->id)
        ->assertNotFound();

    // A version of the household's own item that belongs to another item is not found either.
    $this->withHeaders(versionBearer($this->sam, 'delete'))
        ->deleteJson('/api/v1/cost-items/'.$this->electricity->id.'/versions/'.$mine->id)
        ->assertNotFound();

    // A foreign version under the household's own item.
    $this->withHeaders(versionBearer($this->sam, 'delete'))
        ->deleteJson('/api/v1/cost-items/'.$this->rent->id.'/versions/'.$this->foreignVersion->id)
        ->assertNotFound();

    $this->withHeaders(versionBearer($this->sam, 'delete'))
        ->deleteJson('/api/v1/cost-items/'.$this->rent->id.'/versions/999999999')
        ->assertNotFound();

    $response = $this->withHeaders(versionBearer($this->sam, 'read'))
        ->getJson('/api/v1/cost-items/'.$this->rent->id.'/versions')
        ->assertOk();

    expect(collect($response->json('data'))->pluck('id')->all())->toBe([$mine->id])
        ->and($response->getContent())->not->toContain('777700')
        ->and(CostItemVersion::query()->whereKey($this->foreignVersion->id)->exists())->toBeTrue()
        ->and($this->foreignItem->versions()->count())->toBe(1);
});

it('answers 403 before 404 to a token without the ability', function (): void {
    $version = CostItemVersion::factory()->for($this->rent, 'item')->create();
    $versions = '/api/v1/cost-items/%s/versions';

    // A token with no matching ability learns nothing about which ids exist.
    $this->withHeaders(versionBearer($this->sam, 'read'))
        ->postJson(sprintf($versions, '999999999'), ['amount_minor' => 1, 'split_rule' => 'equal', 'valid_from' => '2027-01-01'])
        ->assertForbidden();

    $this->withHeaders(versionBearer($this->sam, 'read', 'create', 'update'))
        ->deleteJson(sprintf($versions, $this->rent->id).'/'.$version->id)
        ->assertForbidden();

    $this->withHeaders(versionBearer($this->sam, 'read', 'create', 'update'))
        ->deleteJson(sprintf($versions, $this->rent->id).'/999999999')
        ->assertForbidden();

    $this->withHeaders(versionBearer($this->sam, 'create'))
        ->getJson(sprintf($versions, $this->foreignItem->id))
        ->assertForbidden();

    $this->withHeaders(versionBearer($this->sam, 'read'))
        ->postJson(sprintf($versions, $this->foreignItem->id), [])
        ->assertForbidden();

    expect($version->fresh())->not->toBeNull();
});

it('answers 404 to ids that are not plain digits', function (): void {
    $this->withHeaders(versionBearer($this->sam, 'delete'))
        ->deleteJson('/api/v1/cost-items/'.$this->rent->id.'/versions/1e3')
        ->assertNotFound();

    $this->withHeaders(versionBearer($this->sam, 'delete'))
        ->deleteJson('/api/v1/cost-items/'.$this->rent->id.'/versions/'.str_repeat('9', 19))
        ->assertNotFound();
});

it('is audited', function (): void {
    $this->withHeaders(versionBearer($this->sam, 'create'))
        ->postJson('/api/v1/cost-items/'.$this->rent->id.'/versions', ['amount_minor' => 1000000, 'split_rule' => 'income_share', 'valid_from' => '2026-08-01'])
        ->assertCreated();

    $created = Audit::query()->where('auditable_type', 'cost_item_version')->latest('id')->firstOrFail();

    expect($created->event)->toBe('created')
        ->and($created->channel)->toBe('api')
        ->and($created->household_id)->toBe($this->household->id)
        ->and($created->user_id)->toBe($this->sam->id)
        ->and($created->token_id)->not->toBeNull()
        ->and($created->new_values)->toMatchArray([
            'cost_item_id' => $this->rent->id,
            'amount_minor' => 1000000,
            'currency' => 'SEK',
            'split_rule' => 'income_share',
            'valid_from' => '2026-08-01',
        ]);

    $version = $this->rent->versions()->firstOrFail();

    $this->withHeaders(versionBearer($this->sam, 'delete'))
        ->deleteJson('/api/v1/cost-items/'.$this->rent->id.'/versions/'.$version->id)
        ->assertNoContent();

    $deleted = Audit::query()->where('auditable_type', 'cost_item_version')->latest('id')->firstOrFail();

    expect($deleted->event)->toBe('deleted')
        ->and($deleted->household_id)->toBe($this->household->id)
        ->and($deleted->old_values)->toMatchArray(['amount_minor' => 1000000, 'valid_from' => '2026-08-01']);
});

it('writes valid_from to the audit as a plain date whichever way it was set', function (): void {
    $version = CostItemVersion::factory()->for($this->rent, 'item')->create(['valid_from' => '2026-08-01']);
    $audit = Audit::query()->where('auditable_type', 'cost_item_version')->where('auditable_id', $version->id)->firstOrFail();

    expect($audit->new_values['valid_from'])->toBe('2026-08-01')
        ->and($version->valid_from)->toBeInstanceOf(DateTimeImmutable::class);

    $other = new CostItemVersion(['amount_minor' => 5, 'currency' => 'SEK', 'split_rule' => 'equal', 'valid_from' => Date::parse('2026-09-01 13:45:00')]);
    $other->cost_item_id = $this->rent->id;
    $other->save();

    $audit = Audit::query()->where('auditable_type', 'cost_item_version')->where('auditable_id', $other->id)->firstOrFail();

    expect($audit->new_values['valid_from'])->toBe('2026-09-01');
});

it('is deletable until a month exists, and then only after the latest stored month', function (): void {
    $version = CostItemVersion::factory()->for($this->rent, 'item')->create(['valid_from' => '2026-08-01']);
    $later = CostItemVersion::factory()->for($this->rent, 'item')->create(['valid_from' => '2026-10-01']);

    expect($version->isDeletable())->toBeTrue()
        ->and($later->isDeletable())->toBeTrue();

    CostMonth::factory()->for($this->household)->create(['month' => '2026-09-01']);

    expect($version->isDeletable())->toBeFalse()
        ->and($later->isDeletable())->toBeTrue();
});

it('never edits a version', function (): void {
    $version = CostItemVersion::factory()->for($this->rent, 'item')->create(['amount_minor' => 1000000, 'valid_from' => '2026-08-01']);
    $audits = Audit::query()->where('auditable_type', 'cost_item_version')->count();

    expect(fn () => $version->update(['amount_minor' => 1]))->toThrow(LogicException::class, 'never edited');
    expect(fn () => $version->update(['valid_from' => '2026-09-01']))->toThrow(LogicException::class);

    $fresh = $version->fresh();

    expect($fresh->amount_minor)->toBe(1000000)
        ->and($fresh->valid_from->toDateString())->toBe('2026-08-01')
        ->and(Audit::query()->where('auditable_type', 'cost_item_version')->count())->toBe($audits);

    // Saving a version that did not change is not an edit.
    expect($fresh->save())->toBeTrue();
});

it('audits every version of an item that is deleted, and announces it once', function (): void {
    $first = CostItemVersion::factory()->for($this->rent, 'item')->create(['valid_from' => '2026-08-01']);
    $second = CostItemVersion::factory()->for($this->rent, 'item')->create(['valid_from' => '2026-11-01']);
    $survivor = CostItemVersion::factory()->for($this->electricity, 'item')->create(['valid_from' => '2026-08-01']);
    Event::fake([CostRulesChanged::class]);

    $this->withHeaders(versionBearer($this->sam, 'delete'))
        ->deleteJson('/api/v1/cost-items/'.$this->rent->id)
        ->assertNoContent();

    $deleted = Audit::query()->where('auditable_type', 'cost_item_version')->where('event', 'deleted')->get();

    expect($deleted->pluck('auditable_id')->sort()->values()->all())->toBe([$first->id, $second->id])
        ->and($deleted->pluck('channel')->unique()->all())->toBe(['api'])
        ->and($deleted->pluck('household_id')->unique()->all())->toBe([$this->household->id])
        ->and($deleted->pluck('user_id')->unique()->all())->toBe([$this->sam->id])
        ->and(CostItemVersion::query()->whereKey($survivor->id)->exists())->toBeTrue()
        ->and(CostItem::query()->whereKey($this->rent->id)->exists())->toBeFalse();

    Event::assertDispatchedTimes(CostRulesChanged::class, 1);
    Event::assertDispatched(fn (CostRulesChanged $event): bool => $event->household->is($this->household) && $event->fromMonth->toDateString() === '2026-08-01');
});
