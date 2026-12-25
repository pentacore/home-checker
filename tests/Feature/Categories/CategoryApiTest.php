<?php

declare(strict_types=1);

use App\Audit\Audit;
use App\Categories\Category;
use App\Categories\DefaultCategories;
use App\Households\Household;
use App\Mcp\ToolManifest;
use App\Models\User;
use Illuminate\Support\Facades\DB;

beforeEach(function (): void {
    $this->household = Household::factory()->create(['name' => 'Home']);
    $this->sam = User::factory()->inHousehold($this->household)->create(['name' => 'Sam', 'locale' => 'en']);
    $this->kim = User::factory()->inHousehold($this->household)->contributor()->create(['name' => 'Kim', 'locale' => 'en']);
    $this->household->update(['payer_id' => $this->sam->id]);

    $this->otherHousehold = Household::factory()->create(['name' => 'Other']);
    $this->foreign = Category::factory()->for($this->otherHousehold)->create(['name' => 'Secret']);
});

/**
 * @return array<string, string>
 */
function categoryBearer(User $user, string ...$abilities): array
{
    // The test app is reused between requests; forget the user the last token resolved to.
    resolve('auth')->forgetGuards();

    return ['Authorization' => 'Bearer '.$user->createToken('t', array_values($abilities))->plainTextToken];
}

/**
 * The categories of the household as the API lists them, in order: the name, with a minus before one that is removed.
 *
 * @return list<string>
 */
function listedCategories(): array
{
    $rows = test()->withHeaders(categoryBearer(test()->sam, 'read'))->getJson('/api/v1/categories')->assertOk()->json('data');

    return array_map(fn (array $row): string => ($row['removed'] ? '-' : '').$row['name'], $rows);
}

function categoryNamed(string $name): Category
{
    return test()->household->categories()->where('name', $name)->sole();
}

it('gives a household made by add-member the nine categories in order, once', function (): void {
    $this->artisan('homechecker:add-member', ['name' => 'Robin', 'email' => 'robin@example.test'])
        ->expectsQuestion('Password', 'correct-horse-battery')
        ->assertSuccessful();

    $household = User::query()->where('email', 'robin@example.test')->sole()->householdOrFail();
    DefaultCategories::seed($household);
    $categories = $household->categories()->orderBy('sort_order')->get();

    expect(DefaultCategories::NAMES)->toBe(['Boende', 'Mat', 'Transport', 'Hälsa', 'Kläder', 'Nöjen', 'Abonnemang', 'Skulder', 'Övrigt'])
        ->and($categories->pluck('name')->all())->toBe(DefaultCategories::NAMES)
        ->and($categories->pluck('sort_order')->all())->toBe([1, 2, 3, 4, 5, 6, 7, 8, 9])
        // Only the one that new debts look for has a key, so that it can be renamed.
        ->and($categories->pluck('key', 'name')->filter()->all())->toBe(['Skulder' => 'debts']);
});

it('creates, renames and moves categories', function (): void {
    DefaultCategories::seed($this->household);

    $id = $this->withHeaders(categoryBearer($this->sam, 'create'))
        ->postJson('/api/v1/categories', ['name' => 'Resor'])
        ->assertCreated()
        ->assertJsonPath('data.name', 'Resor')
        ->assertJsonPath('data.removed', false)
        ->json('data.id');

    expect(listedCategories())->toBe([...DefaultCategories::NAMES, 'Resor']);

    $this->withHeaders(categoryBearer($this->sam, 'update'))
        ->patchJson('/api/v1/categories/'.$id, ['name' => 'Semester', 'position' => 2])
        ->assertOk()
        ->assertExactJson(['data' => ['id' => $id, 'name' => 'Semester', 'removed' => false]]);

    expect(listedCategories())->toBe(['Boende', 'Semester', 'Mat', 'Transport', 'Hälsa', 'Kläder', 'Nöjen', 'Abonnemang', 'Skulder', 'Övrigt']);

    // Down the list, and past the end of it, which is last.
    $this->patchJson('/api/v1/categories/'.categoryNamed('Boende')->id, ['position' => 3], categoryBearer($this->sam, 'update'))->assertOk();
    $this->patchJson('/api/v1/categories/'.$id, ['position' => 50], categoryBearer($this->sam, 'update'))->assertOk();

    expect(listedCategories())->toBe(['Mat', 'Boende', 'Transport', 'Hälsa', 'Kläder', 'Nöjen', 'Abonnemang', 'Skulder', 'Övrigt', 'Semester']);

    // Its own name in another case is not taken, and nothing sent changes nothing.
    $this->patchJson('/api/v1/categories/'.$id, ['name' => 'SEMESTER'], categoryBearer($this->sam, 'update'))->assertOk()->assertJsonPath('data.name', 'SEMESTER');
    $this->patchJson('/api/v1/categories/'.$id, [], categoryBearer($this->sam, 'update'))->assertOk()->assertJsonPath('data.name', 'SEMESTER');

    $manifest = resolve(ToolManifest::class);

    foreach (['list', 'create', 'update', 'delete'] as $verb) {
        expect($manifest->tool('homechecker_categories_'.$verb))->not->toBeNull();
    }
});

it('removes a category by a mark and lists it last, and brings it back', function (): void {
    DefaultCategories::seed($this->household);
    $food = categoryNamed('Mat');

    $this->deleteJson('/api/v1/categories/'.$food->id, [], categoryBearer($this->sam, 'delete'))->assertNoContent();
    // Again: it is removed already.
    $this->deleteJson('/api/v1/categories/'.$food->id, [], categoryBearer($this->sam, 'delete'))->assertNoContent();

    expect(listedCategories())->toBe(['Boende', 'Transport', 'Hälsa', 'Kläder', 'Nöjen', 'Abonnemang', 'Skulder', 'Övrigt', '-Mat']);

    $this->patchJson('/api/v1/categories/'.$food->id, ['position' => 1], categoryBearer($this->sam, 'update'))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('position');

    $this->patchJson('/api/v1/categories/'.$food->id, ['removed' => false, 'position' => 2], categoryBearer($this->sam, 'update'))
        ->assertOk()
        ->assertExactJson(['data' => ['id' => $food->id, 'name' => 'Mat', 'removed' => false]]);

    expect(listedCategories())->toBe(DefaultCategories::NAMES);

    $this->patchJson('/api/v1/categories/'.$food->id, ['removed' => true], categoryBearer($this->sam, 'update'))
        ->assertOk()
        ->assertJsonPath('data.removed', true);
    $this->patchJson('/api/v1/categories/'.$food->id, ['removed' => false], categoryBearer($this->sam, 'update'))->assertOk();

    expect(listedCategories())->toBe(['Boende', 'Transport', 'Hälsa', 'Kläder', 'Nöjen', 'Abonnemang', 'Skulder', 'Övrigt', 'Mat']);
});

it('brings the old category back when one with its name is created', function (string $removed, string $created): void {
    DefaultCategories::seed($this->household);
    $category = categoryNamed($removed);
    $this->deleteJson('/api/v1/categories/'.$category->id, [], categoryBearer($this->sam, 'delete'))->assertNoContent();

    $this->postJson('/api/v1/categories', ['name' => $created], categoryBearer($this->sam, 'create'))
        ->assertCreated()
        ->assertExactJson(['data' => ['id' => $category->id, 'name' => $removed, 'removed' => false]]);

    expect($this->household->categories()->count())->toBe(9);
})->with([['Mat', 'mat'], ['Övrigt', 'övrigt']]);

it('refuses a name that is in use, whatever its case, and a rename to one that is removed', function (): void {
    DefaultCategories::seed($this->household);
    $food = categoryNamed('Mat');

    foreach (['Mat', 'mAT', ' mat '] as $name) {
        $this->postJson('/api/v1/categories', ['name' => $name], categoryBearer($this->sam, 'create'))->assertUnprocessable()->assertJsonValidationErrors('name');
    }

    $housing = categoryNamed('Boende');
    $this->patchJson('/api/v1/categories/'.$housing->id, ['name' => 'mat'], categoryBearer($this->sam, 'update'))->assertUnprocessable()->assertJsonValidationErrors('name');
    $food->update(['removed_at' => now()]);
    // The refusal takes everything in the request with it.
    $this->patchJson('/api/v1/categories/'.$housing->id, ['removed' => true, 'position' => 4, 'name' => 'mat'], categoryBearer($this->sam, 'update'))->assertUnprocessable()->assertJsonValidationErrors('name');

    expect(listedCategories())->toBe(['Boende', 'Transport', 'Hälsa', 'Kläder', 'Nöjen', 'Abonnemang', 'Skulder', 'Övrigt', '-Mat']);

    // The name another household uses is free.
    $this->postJson('/api/v1/categories', ['name' => 'Secret'], categoryBearer($this->sam, 'create'))->assertCreated();
});

it('requires a name of 1 to 50 characters and a position in the list', function (): void {
    foreach (['', '  ', str_repeat('å', 51), null, ['a']] as $name) {
        $this->postJson('/api/v1/categories', ['name' => $name], categoryBearer($this->sam, 'create'))->assertUnprocessable()->assertJsonValidationErrors('name');
    }

    $id = $this->postJson('/api/v1/categories', ['name' => str_repeat('å', 50)], categoryBearer($this->sam, 'create'))->assertCreated()->json('data.id');

    foreach ([0, 51, 'first', null] as $position) {
        $this->patchJson('/api/v1/categories/'.$id, ['position' => $position], categoryBearer($this->sam, 'update'))->assertUnprocessable()->assertJsonValidationErrors('position');
    }
});

it('takes at most 50 categories, the removed ones not counted', function (): void {
    Category::factory()->for($this->household)->count(49)->create();
    $removed = Category::factory()->for($this->household)->removed()->create(['name' => 'Mat']);
    $this->postJson('/api/v1/categories', ['name' => 'Fifty'], categoryBearer($this->sam, 'create'))->assertCreated();

    $this->postJson('/api/v1/categories', ['name' => 'Fifty-one'], categoryBearer($this->sam, 'create'))
        ->assertUnprocessable()
        ->assertJsonPath('message', 'A household can have at most 50 categories. Remove one you no longer need first.');
    // To bring one back is to have one more.
    $this->postJson('/api/v1/categories', ['name' => 'mat'], categoryBearer($this->sam, 'create'))->assertUnprocessable();
    $this->patchJson('/api/v1/categories/'.$removed->id, ['removed' => false], categoryBearer($this->sam, 'update'))->assertUnprocessable();

    expect($removed->fresh()?->removed_at)->not->toBeNull()
        ->and($this->household->categories()->count())->toBe(51);
});

it('answers 404 for a category of another household and never lists it', function (): void {
    expect(listedCategories())->toBe([]);

    $this->patchJson('/api/v1/categories/'.$this->foreign->id, ['name' => 'Taken over'], categoryBearer($this->sam, 'update'))->assertNotFound();
    $this->deleteJson('/api/v1/categories/'.$this->foreign->id, [], categoryBearer($this->sam, 'delete'))->assertNotFound();

    expect($this->foreign->fresh()?->only(['name', 'removed_at']))->toBe(['name' => 'Secret', 'removed_at' => null]);
});

it('lets a contributor list the names and change nothing', function (): void {
    $food = Category::factory()->for($this->household)->create(['name' => 'Mat']);
    $all = ['read', 'create', 'update', 'delete'];

    $this->getJson('/api/v1/categories', categoryBearer($this->kim, 'read'))
        ->assertOk()
        ->assertExactJson(['data' => [['id' => $food->id, 'name' => 'Mat', 'removed' => false]]]);
    $this->postJson('/api/v1/categories', ['name' => 'Resor'], categoryBearer($this->kim, ...$all))->assertForbidden();
    $this->patchJson('/api/v1/categories/'.$food->id, ['name' => 'Resor'], categoryBearer($this->kim, ...$all))->assertForbidden();
    $this->deleteJson('/api/v1/categories/'.$food->id, [], categoryBearer($this->kim, ...$all))->assertForbidden();

    expect(listedCategories())->toBe(['Mat']);
});

it('writes each change to the history of the household, with the name of the category', function (): void {
    $id = $this->postJson('/api/v1/categories', ['name' => 'Resor'], categoryBearer($this->sam, 'create'))->assertCreated()->json('data.id');
    $this->patchJson('/api/v1/categories/'.$id, ['name' => 'Semester'], categoryBearer($this->sam, 'update'))->assertOk();
    $this->deleteJson('/api/v1/categories/'.$id, [], categoryBearer($this->sam, 'delete'))->assertNoContent();
    $this->patchJson('/api/v1/categories/'.$id, ['removed' => false], categoryBearer($this->sam, 'update'))->assertOk();
    Category::factory()->for($this->household)->create(['name' => 'Mat', 'sort_order' => 2]);
    $this->patchJson('/api/v1/categories/'.$id, ['position' => 2], categoryBearer($this->sam, 'update'))->assertOk();

    $audits = Audit::query()->where('household_id', $this->household->id)->where('auditable_type', 'category')->where('auditable_id', $id)->orderBy('id')->get();

    expect($audits->pluck('event')->all())->toBe(['created', 'updated', 'updated', 'updated', 'updated'])
        ->and($audits->pluck('user_id')->unique()->all())->toBe([$this->sam->id])
        ->and($audits[1]->old_values)->toBe(['name' => 'Resor'])
        ->and($audits[1]->new_values)->toBe(['name' => 'Semester'])
        ->and(array_keys($audits[2]->new_values))->toBe(['removed_at'])
        ->and($audits[3]->new_values)->toMatchArray(['removed_at' => null])
        ->and(array_keys($audits[4]->new_values))->toBe(['sort_order']);

    resolve('auth')->forgetGuards();
    $subjects = collect($this->actingAs($this->sam)->get('/history')->assertOk()->inertiaProps('subjects'));

    expect($subjects->firstWhere('id', $id))->toBe(['type' => 'category', 'id' => $id, 'name' => 'Semester']);
});

it('keeps a removed category as long as something may have it: nothing deletes the row', function (): void {
    $category = Category::factory()->for($this->household)->create();
    $this->deleteJson('/api/v1/categories/'.$category->id, [], categoryBearer($this->sam, 'delete'))->assertNoContent()->assertContent('');

    expect(DB::table('categories')->where('id', $category->id)->exists())->toBeTrue();
});

it('takes a position sent as text', function (): void {
    DefaultCategories::seed($this->household);
    $id = categoryNamed('Mat')->id;

    $this->patchJson('/api/v1/categories/'.$id, ['position' => '1'], categoryBearer($this->sam, 'update'))->assertOk();

    expect(listedCategories()[0])->toBe('Mat');
});
