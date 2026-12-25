<?php

declare(strict_types=1);

use App\Audit\Audit;
use App\Categories\Category;
use App\Households\Household;
use App\Ledger\LedgerEntry;
use App\Models\User;

beforeEach(function (): void {
    $this->travelTo('2026-12-17 10:00:00');

    $this->household = Household::factory()->create(['name' => 'Home']);
    $this->sam = User::factory()->inHousehold($this->household)->create(['name' => 'Sam', 'locale' => 'en']);
    $this->alex = User::factory()->inHousehold($this->household)->create(['name' => 'Alex', 'locale' => 'en']);
    $this->household->update(['payer_id' => $this->sam->id]);

    $this->food = Category::factory()->for($this->household)->create(['name' => 'Mat']);
    $this->fun = Category::factory()->for($this->household)->create(['name' => 'Nöjen']);
    $this->removed = Category::factory()->for($this->household)->removed()->create(['name' => 'Resor']);
    $this->foreign = Category::factory()->create(['name' => 'Secret']);
});

/**
 * The headers of a new token with every ability.
 *
 * @return array<string, string>
 */
function entryCategoryBearer(?User $user = null): array
{
    // The test app is reused between requests; forget the user the last token resolved to.
    resolve('auth')->forgetGuards();

    return ['Authorization' => 'Bearer '.($user ?? test()->sam)->createToken('t', ['read', 'create', 'update', 'delete'])->plainTextToken];
}

/**
 * 600 kr paid by Sam: a dinner for both, or a loan or repayment to Alex.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function entryCategoryBody(array $overrides = [], string $kind = 'expense'): array
{
    $sam = ['party' => ['type' => 'member', 'id' => test()->sam->id]];
    $alex = ['party' => ['type' => 'member', 'id' => test()->alex->id]];

    return [
        'kind' => $kind,
        'occurred_on' => '2026-12-10',
        'description' => 'Dinner',
        'payer' => $sam['party'],
        'total_minor' => 60000,
        'currency' => 'SEK',
        'split' => 'equal',
        'parts' => $kind === 'expense' ? [$sam, $alex] : [$alex],
        ...$overrides,
    ];
}

it('gives an entry a category, keeps it when a PUT leaves it out and takes it away with null', function (string $kind): void {
    $url = '/api/v1/ledger/entries';
    $this->postJson($url, entryCategoryBody(kind: $kind), entryCategoryBearer())->assertCreated()->assertJsonPath('data.category_id', null);
    $url .= '/'.$this->postJson($url, entryCategoryBody(['category_id' => $this->food->id], $kind), entryCategoryBearer())
        ->assertCreated()
        ->assertJsonPath('data.category_id', $this->food->id)
        ->json('data.id');

    $this->putJson($url, entryCategoryBody(['description' => 'Supper'], $kind), entryCategoryBearer())
        ->assertOk()
        ->assertJsonPath('data.description', 'Supper')
        ->assertJsonPath('data.category_id', $this->food->id);
    $this->putJson($url, entryCategoryBody(['category_id' => $this->fun->id], $kind), entryCategoryBearer())->assertOk()->assertJsonPath('data.category_id', $this->fun->id);
    $this->getJson($url, entryCategoryBearer())->assertOk()->assertJsonPath('data.category_id', $this->fun->id);
    $this->getJson('/api/v1/ledger/entries', entryCategoryBearer())->assertOk()->assertJsonPath('data.0.category_id', $this->fun->id);

    expect(Audit::query()->where('auditable_type', 'ledger_entry')->latest('id')->firstOrFail()->new_values)->toMatchArray(['category_id' => $this->fun->id]);

    $this->putJson($url, entryCategoryBody(['category_id' => null], $kind), entryCategoryBearer())->assertOk()->assertJsonPath('data.category_id', null);
})->with(['expense', 'debt', 'payment']);

it('refuses a category that is removed or not of the household', function (): void {
    $entry = LedgerEntry::factory()->for($this->household)->create(['payer_id' => $this->sam->id, 'category_id' => $this->food->id]);
    $url = '/api/v1/ledger/entries/'.$entry->id;

    foreach ([$this->removed->id, $this->foreign->id, 999999, 'food', true] as $id) {
        $this->postJson('/api/v1/ledger/entries', entryCategoryBody(['category_id' => $id]), entryCategoryBearer())->assertUnprocessable()->assertJsonValidationErrors('category_id');
        $this->putJson($url, entryCategoryBody(['category_id' => $id]), entryCategoryBearer())->assertUnprocessable()->assertJsonValidationErrors('category_id');
    }

    expect($entry->fresh()?->category_id)->toBe($this->food->id)
        ->and(LedgerEntry::query()->count())->toBe(1);

    // The one the entry has already is no choice of a new one.
    $entry->update(['category_id' => $this->removed->id]);
    $this->putJson($url, entryCategoryBody(['category_id' => $this->removed->id]), entryCategoryBearer())->assertOk()->assertJsonPath('data.category_id', $this->removed->id);
});

it('tells everyone in the entry its category', function (): void {
    $this->postJson('/api/v1/ledger/entries', entryCategoryBody(['category_id' => $this->food->id]), entryCategoryBearer())->assertCreated();

    foreach ([$this->sam, $this->alex] as $member) {
        $this->getJson('/api/v1/me/ledger/entries', entryCategoryBearer($member))->assertOk()->assertJsonPath('data.0.category_id', $this->food->id);
    }
});

it('has the same balances with and without categories', function (): void {
    $balances = fn (): array => [
        $this->getJson('/api/v1/ledger/balances', entryCategoryBearer())->assertOk()->json('data'),
        $this->getJson('/api/v1/me/ledger/balances', entryCategoryBearer())->assertOk()->json('data'),
    ];
    $id = $this->postJson('/api/v1/ledger/entries', entryCategoryBody(), entryCategoryBearer())->assertCreated()->json('data.id');
    $before = $balances();

    expect($before[1])->toBe([['name' => 'Alex', 'amount' => ['minor' => 30000, 'currency' => 'SEK']]]);

    $this->putJson('/api/v1/ledger/entries/'.$id, entryCategoryBody(['category_id' => $this->food->id]), entryCategoryBearer())->assertOk();

    expect($balances())->toBe($before);
});

it('takes a category id sent as text', function (): void {
    $url = '/api/v1/ledger/entries';
    $url .= '/'.$this->postJson($url, entryCategoryBody(['category_id' => (string) $this->food->id]), entryCategoryBearer())
        ->assertCreated()
        ->assertJsonPath('data.category_id', $this->food->id)
        ->json('data.id');

    $this->putJson($url, entryCategoryBody(['category_id' => (string) $this->fun->id]), entryCategoryBearer())->assertOk()->assertJsonPath('data.category_id', $this->fun->id);
});
