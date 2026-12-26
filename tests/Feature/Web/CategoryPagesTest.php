<?php

declare(strict_types=1);

use App\Categories\Category;
use App\Categories\CategoryEditor;
use App\Costs\CostItem;
use App\Costs\CostMonthLine;
use App\Http\RouteAccess;
use App\Models\User;
use App\Personal\Expenses\CardMarks;
use App\Personal\PaymentDirection;
use App\Personal\PersonalMonthEditor;
use App\Personal\PersonalMonthLine;
use App\Personal\PersonalShare;
use App\Personal\PersonalShares;
use App\Personal\ShareLevel;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\PersonalHome;
use Tests\Support\SpendingHome;
use Tests\Support\StatisticsFixtures;

/*
 * Choosing categories, the household's list of them, and its picture by category: who is given what.
 */

beforeEach(function (): void {
    $this->travelTo('2026-12-17 10:00:00');

    $this->home = SpendingHome::make();
    $this->household = $this->home->household;
    $this->sam = $this->home->sam;
    $this->alex = $this->home->alex;
    $this->kim = User::factory()->inHousehold($this->household)->contributor()->create(['name' => 'Kim', 'locale' => 'en']);
    $this->kim->contributions()->delete();
    $this->food = Category::factory()->for($this->household)->create(['name' => 'Mat', 'sort_order' => 1])->id;
    $this->fun = Category::factory()->for($this->household)->create(['name' => 'Nöjen', 'sort_order' => 2])->id;
});

/**
 * @return array<string, mixed>
 */
function categoryProps(User $user, string $path): array
{
    $props = [];
    test()->actingAs($user)->get($path)->assertOk()->assertInertia(function (Assert $page) use (&$props): Assert {
        $props = $page->toArray()['props'];

        return $page;
    });

    return $props;
}

/** What someone has of their own: a payment, an income, a debt, a line of money out and one of money in, all named after them. */
function ownThings(User $owner, string $name): void
{
    PersonalHome::payment($owner, $name.' Abonnemang', 64000);
    PersonalHome::payment($owner, $name.' Barnbidrag', 125000, direction: PaymentDirection::In);
    PersonalHome::debt($owner, $name.' Privatlån');
    test()->home->expense(20000, description: $name.' Bio', owner: $owner);
}

function ownLine(User $owner, string $name, string $month = '2026-12', PaymentDirection $direction = PaymentDirection::Out): PersonalMonthLine
{
    $stored = resolve(PersonalMonthEditor::class)->open($owner, PersonalHome::month($month));

    return PersonalMonthLine::factory()->for($stored, 'month')->create(['name' => $name, 'direction' => $direction, 'personal_payment_id' => null]);
}

/** The names of rows, in their order. */
function namesOf(array $rows): array
{
    return array_column($rows, 'name');
}

it('gives a contributor their own payments, debts and lines, and nothing of the household', function (): void {
    ownThings($this->kim, 'Kim');
    ownThings($this->sam, 'Sam');
    $present = ownLine($this->kim, 'Kim Present');
    ownLine($this->kim, 'Kim Lotteri', direction: PaymentDirection::In);
    ownLine($this->sam, 'Sam Present');

    $props = categoryProps($this->kim, '/personal/categories');

    expect(namesOf($props['payments']))->toBe(['Kim Abonnemang'])
        ->and(namesOf($props['debts']))->toBe(['Kim Privatlån'])
        ->and($props['lines'])->toBe([['id' => $present->id, 'name' => 'Kim Present', 'month' => '2026-12', 'category_id' => null]])
        ->and($props['household'])->toBeNull()
        ->and(array_column($props['categories'], 'name'))->toBe(['Mat', 'Nöjen'])
        ->and(json_encode($props))->not->toContain('Sam ')
        ->not->toContain('Avgift')
        ->not->toContain('Kim Bio');
});

it("gives a manager the costs of the household too, and nothing of what is someone else's", function (): void {
    ownThings($this->sam, 'Sam');
    ownThings($this->alex, 'Alex');
    ownLine($this->alex, 'Alex Present');
    PersonalShares::set($this->alex, $this->sam, ShareLevel::All, true);
    $this->home->entry($this->sam);
    $other = SpendingHome::make();
    CostItem::query()->where('household_id', $other->household->id)->update(['name' => 'Secret']);

    $month = StatisticsFixtures::month($this->household, '2026-11', [['name' => 'Målning', 'group' => 'Hem', 'base' => 500000], ['name' => 'Av regeln', 'group' => 'Hem', 'base' => 1, 'item' => $this->household->costItems()->sole()]]);
    $props = categoryProps($this->sam, '/personal/categories');
    $cost = $this->household->costItems()->with('group')->sole();

    expect(namesOf($props['payments']))->toBe(['Sam Abonnemang'])
        ->and(PersonalShare::query()->count())->toBe(1)
        ->and($props['household'])->toBe([
            'costs' => [['id' => $cost->id, 'name' => $cost->name, 'group' => $cost->group->name, 'category_id' => null]],
            'lines' => [['id' => CostMonthLine::query()->where('cost_month_id', $month->id)->whereNull('cost_item_id')->sole()->id, 'name' => 'Målning', 'month' => '2026-11', 'category_id' => null]],
        ])
        ->and(json_encode($props))->not->toContain('Alex Abonnemang')
        ->not->toContain('Alex Privatlån')
        ->not->toContain('Alex Present')
        ->not->toContain('Secret')
        ->not->toContain('Middag')
        ->not->toContain('Bio');
});

it('puts what has no category first, then by name, and lines by month', function (): void {
    foreach (['Bredband' => null, 'Akademi' => $this->food, 'Dans' => null, 'Cykel' => $this->fun] as $name => $category) {
        PersonalHome::payment($this->sam, $name, 10000)->update(['category_id' => $category]);
    }

    // Only the first month a person opens can be any; the others follow it.
    $this->travelTo('2026-10-05 10:00:00');
    ownLine($this->sam, 'Äldst', '2026-10');
    $this->travelTo('2026-12-17 10:00:00');
    ownLine($this->sam, 'Vald', '2026-11')->update(['category_id' => $this->food]);
    ownLine($this->sam, 'Yngst');
    $props = categoryProps($this->sam, '/personal/categories');

    expect(namesOf($props['payments']))->toBe(['Bredband', 'Dans', 'Akademi', 'Cykel'])
        ->and(namesOf($props['lines']))->toBe(['Yngst', 'Äldst', 'Vald']);
});

it('asks the database no more often the more there is', function (): void {
    $count = function (): int {
        $queries = 0;
        DB::listen(function () use (&$queries): void {
            $queries++;
        });
        categoryProps($this->sam, '/personal/categories');

        return $queries;
    };
    ownThings($this->sam, 'Ett');
    ownLine($this->sam, 'Rad');
    categoryProps($this->sam, '/personal/categories');
    $few = $count();

    foreach (range(1, 5) as $number) {
        ownThings($this->sam, 'Nummer '.$number);
        ownLine($this->sam, 'Rad '.$number);
        PersonalHome::cost($this->household, 1000);
    }

    // The listener of the first count hears the second too, but counts for itself.
    expect($count())->toBe($few);
});

it('has the list of categories for managers alone', function (): void {
    resolve(CategoryEditor::class)->remove(Category::query()->findOrFail($this->fun));
    $props = categoryProps($this->sam, '/settings/categories');

    expect($props['categories'])->toBe([['id' => $this->food, 'name' => 'Mat', 'removed' => false], ['id' => $this->fun, 'name' => 'Nöjen', 'removed' => true]])
        ->and(RouteAccess::isOpenToContributors('category-settings.edit'))->toBeFalse()
        ->and(RouteAccess::isOpenToContributors('personal-pages.categories'))->toBeTrue();

    $this->actingAs($this->kim)->get('/settings/categories')->assertForbidden();
    $this->actingAs(User::factory()->create(['household_id' => null]))->get('/personal/categories')->assertNotFound();
});

it('shows the figures of the API by category, without an own expense or a card mark', function (): void {
    $this->household->costItems()->update(['category_id' => $this->food]);
    StatisticsFixtures::month($this->household, '2026-11', [['name' => 'Avgift', 'group' => 'Hem', 'base' => 800000, 'savings' => 100000, 'item' => $this->household->costItems()->sole()], ['name' => 'Målning', 'group' => 'Hem', 'base' => 500000]]);
    StatisticsFixtures::month($this->household, '2026-12', [['name' => 'Avgift', 'group' => 'Hem', 'base' => 800000, 'item' => $this->household->costItems()->sole()]], ['open' => true]);
    $entry = $this->home->entry($this->sam, categoryId: $this->fun);

    $shown = function (string $query = ''): array {
        $props = [];
        $this->actingAs($this->sam)->get('/statistics?tab=categories'.$query)->assertOk()->assertInertia(function (Assert $page) use (&$props): Assert {
            $props = $page->missing('categories')->toArray()['props'];

            return $page->loadDeferredProps(function (Assert $reload) use (&$props): Assert {
                $props['categories'] = $reload->toArray()['props']['categories'];

                return $reload;
            });
        });

        return $props;
    };
    $api = function (string $query = ''): array {
        resolve('auth')->forgetGuards();

        return $this->getJson('/api/v1/statistics/categories'.$query, ['Authorization' => 'Bearer '.$this->sam->createToken('t', ['read'])->plainTextToken])->assertOk()->json();
    };

    $before = $shown();
    expect($before['categories'])->toBe($api())
        ->and([$before['from'], $before['to'], $before['currentMonth']])->toBe(['2026-01', '2026-12', '2026-12'])
        ->and(array_column($before['categories']['data']['months'], 'month'))->toBe(['2026-11', '2026-12'])
        ->and(array_column($before['categoryNames'], 'id'))->toBe([$this->food, $this->fun])
        ->and($shown('&from=2026-11&to=2026-11')['categories'])->toBe($api('?from=2026-11&to=2026-11'));

    $card = $this->home->card();
    $this->home->expense(99900, description: 'Hemlig', card: $card)->update(['category_id' => $this->fun]);
    resolve(CardMarks::class)->set($this->sam, $entry, $card);

    expect($shown()['categories'])->toBe($before['categories']);
    $this->actingAs($this->kim)->get('/statistics?tab=categories')->assertForbidden();
});

it('gives the categories to the forms of the ledger, the costs and the month', function (string $path): void {
    expect(array_column(categoryProps($this->sam, $path)['categories'], 'id'))->toBe([$this->food, $this->fun]);
})->with(['/ledger', '/costs', '/months/2026-12']);
