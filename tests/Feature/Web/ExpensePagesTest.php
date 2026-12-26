<?php

declare(strict_types=1);

use App\Categories\Category;
use App\Categories\CategoryEditor;
use App\Categories\DefaultCategories;
use App\Ledger\EntryKind;
use App\Ledger\EntryRecorder;
use App\Models\User;
use App\Personal\Debts\DebtEditor;
use App\Personal\Expenses\CategorySuggestions;
use App\Personal\Expenses\PersonalExpense;
use App\Personal\Expenses\SamePurchases;
use App\Personal\PersonalMonth;
use App\Personal\PersonalShare;
use App\Personal\PersonalShares;
use App\Personal\ShareLevel;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\PersonalHome;
use Tests\Support\SpendingHome;

/*
 * The page for expenses: what the owner, a contributor and someone it is shared with get in its props.
 */

beforeEach(function (): void {
    $this->travelTo('2026-12-17 10:00:00');

    $this->home = SpendingHome::make();
    $this->sam = $this->home->sam;
    $this->alex = $this->home->alex;
    $this->kim = User::factory()->inHousehold($this->home->household)->contributor()->create(['name' => 'Kim', 'locale' => 'en']);
    $this->kim->contributions()->delete();
    $this->food = Category::factory()->for($this->home->household)->create(['name' => 'Mat', 'sort_order' => 1])->id;
    $this->fun = Category::factory()->for($this->home->household)->create(['name' => 'Nöjen', 'sort_order' => 2])->id;
});

/**
 * The props of a page as someone gets them.
 *
 * @return array<string, mixed>
 */
function propsFor(User $user, string $path): array
{
    $props = [];
    test()->actingAs($user)->get($path)->assertOk()->assertInertia(function (Assert $page) use (&$props): Assert {
        $props = $page->toArray()['props'];

        return $page;
    });

    return $props;
}

/** What the API answers the owner with. */
function ownApi(User $user, string $path): mixed
{
    resolve('auth')->forgetGuards();

    return test()->getJson('/api/v1/me/personal'.$path, ['Authorization' => 'Bearer '.$user->createToken('t', ['read', 'personal'])->plainTextToken])->assertOk()->json('data');
}

function categorised(PersonalExpense $expense, ?int $category): PersonalExpense
{
    $expense->update(['category_id' => $category]);

    return $expense;
}

it('gives a manager the month, what is to come and all the form needs', function (): void {
    $this->home->withExample();
    $card = $this->home->card();
    PersonalHome::debt($this->sam, 'Billånet');
    categorised($this->home->expense(20000, '2027-02-03', 'Konsert'), $this->fun);
    $this->home->entry($this->sam);
    $this->home->open();

    $removed = Category::factory()->for($this->home->household)->create(['name' => 'Resor']);
    resolve(CategoryEditor::class)->remove($removed);

    $props = propsFor($this->sam, '/personal/expenses');

    expect($props)->toMatchArray([
        'month' => '2026-12', 'currentMonth' => '2026-12', 'today' => '2026-12-17', 'readOnly' => false, 'owner' => null,
        'canStart' => false, 'closed' => false, 'unanswered' => [], 'samePurchases' => [],
        'overview' => ['data' => ownApi($this->sam, '/overview')],
        'expenses' => ['data' => ownApi($this->sam, '/expenses')],
        'coming' => ['data' => ownApi($this->sam, '/expenses/coming')],
        // A loan is no card.
        'cards' => [['id' => $card->id, 'name' => 'Kortet', 'from' => '2026-01', 'until' => null]],
        'ledgerReaders' => [$this->alex->id],
        'suggestions' => [['description' => 'Konsert', 'category_id' => $this->fun]],
    ])
        ->and(array_column($props['categories'], 'removed', 'name'))->toBe(['Mat' => false, 'Nöjen' => false, 'Resor' => true])
        ->and(array_column($props['parties'], 'name'))->toBe(['Alex', 'Kim', 'Sam'])
        ->and($props['coming']['data']['expenses'])->toHaveCount(1);
});

it('offers a card up to the month it is ended or moved, whichever is first', function (?string $ended, ?string $moved, ?string $until): void {
    $card = $this->home->card();

    if ($ended !== null) {
        resolve(DebtEditor::class)->end($card, PersonalHome::month($ended));
    }

    if ($moved !== null) {
        PersonalHome::collected($this->sam, [PersonalHome::loan(cameWithMove: true)], from: $moved, moves: [$card]);
    }

    expect(propsFor($this->sam, '/personal/expenses')['cards'])->toBe([['id' => $card->id, 'name' => 'Kortet', 'from' => '2026-01', 'until' => $until]]);
})->with([
    'moved' => [null, '2027-02', '2027-02'],
    'moved before it ends' => ['2027-04', '2027-02', '2027-02'],
    'ended before it moves' => ['2027-02', '2027-04', '2027-02'],
    'neither' => [null, null, null],
]);

it('gives a contributor no one to share an expense with', function (): void {
    $this->home->expense(5000, owner: $this->kim);

    $props = propsFor($this->kim, '/personal/expenses');

    expect($props['parties'])->toBeNull()
        ->and($props['ledgerReaders'])->toBe([])
        ->and($props['canStart'])->toBeTrue()
        ->and($props['expenses']['data']['expenses'])->toHaveCount(1)
        ->and(array_column($props['categories'], 'name'))->toBe(['Mat', 'Nöjen']);
});

it('shows the expenses of someone who has not started, and stores nothing', function (): void {
    $this->home->expense(5000);

    $props = propsFor($this->sam, '/personal/expenses/2026-12');

    expect($props['canStart'])->toBeTrue()
        ->and($props['closed'])->toBeFalse()
        ->and(array_last($props['overview']['data']['months']))->toMatchArray(['total' => null, 'missing' => ['before_start']])
        ->and($props['expenses']['data']['expenses'])->toHaveCount(1)
        ->and(PersonalMonth::query()->count())->toBe(0);
});

it('shows any month there can be an expense in, and what is to come with the present one alone', function (): void {
    $this->home->open();

    expect(propsFor($this->sam, '/personal/expenses/2026-03'))->toMatchArray(['month' => '2026-03', 'coming' => null])
        ->and(propsFor($this->sam, '/personal/expenses/2027-12'))->toMatchArray(['month' => '2027-12', 'coming' => null]);
    $this->get('/personal/expenses/2028-01')->assertNotFound();
    $this->get('/personal/expenses/1899-12')->assertNotFound();
    $this->get('/personal/expenses/2026-13')->assertNotFound();
});

it('says when the month is closed', function (): void {
    $this->home->close();

    expect(propsFor($this->sam, '/personal/expenses/2026-12')['closed'])->toBeTrue()
        ->and(propsFor($this->sam, '/personal/expenses/2027-01')['closed'])->toBeFalse();
});

it('names those who share is not answered for', function (): void {
    PersonalShares::set($this->sam, $this->alex, ShareLevel::All, true);
    PersonalShares::set($this->sam, $this->kim, ShareLevel::All, true);
    PersonalShare::query()->where('recipient_id', $this->kim->id)->update(['includes_expenses' => null]);

    expect(propsFor($this->sam, '/personal/expenses')['unanswered'])->toBe([['member_id' => $this->kim->id, 'name' => 'Kim']]);
});

it('gives nothing of the expenses to others before the owner has said yes', function (?bool $answer): void {
    $this->home->withExample();
    $this->home->open();
    PersonalShares::set($this->sam, $this->alex, ShareLevel::All, true);
    PersonalShare::query()->update(['includes_expenses' => $answer]);

    $this->actingAs($this->alex)->get("/personal/shared/{$this->sam->id}/expenses")->assertNotFound();

    foreach (['/months', '/payments', '/debts'] as $path) {
        expect(propsFor($this->alex, "/personal/shared/{$this->sam->id}{$path}")['owner'])->toBe(['id' => $this->sam->id, 'name' => 'Sam', 'expenses' => false]);
    }
})->with(['unanswered' => null, 'no' => false]);

it('gives nothing of the expenses with picked payments, or with nothing shared', function (): void {
    $this->actingAs($this->alex)->get("/personal/shared/{$this->sam->id}/expenses")->assertNotFound();
    PersonalShares::set($this->sam, $this->alex, ShareLevel::Picked);
    $this->get("/personal/shared/{$this->sam->id}/expenses")->assertNotFound();
});

it('gives a reader what SharedExpenses gives and nothing else', function (string $reader): void {
    $this->home->withExample();
    $card = $this->home->card();
    $this->home->expense(70000, '2026-12-20', 'Hemlig resa', card: $card);
    $this->home->entry($this->alex, 70000, '2026-12-20');
    $this->home->entry($this->sam, 30000, '2026-12-14', card: $card);
    $this->home->expense(5000, '2027-01-04', 'Hemlig biljett');
    // Things of the reader's own are not taken for the owner's.
    $this->home->expense(1111, description: 'Eget', owner: $this->{$reader});
    PersonalShares::set($this->sam, $this->alex, ShareLevel::All, true);
    PersonalShares::set($this->sam, $this->kim, ShareLevel::All, true);
    PersonalShares::set($this->{$reader}, $this->sam, ShareLevel::All, true);
    PersonalShare::query()->where('owner_id', $this->{$reader}->id)->update(['includes_expenses' => null]);
    $this->home->close();
    $api = '/shared/'.$this->sam->id;
    [$overview, $expenses] = [ownApi($this->{$reader}, $api.'/overview'), ownApi($this->{$reader}, $api.'/expenses')];

    $props = propsFor($this->{$reader}, "/personal/shared/{$this->sam->id}/expenses");
    $own = array_diff_key($props, propsFor($this->{$reader}, '/personal/shared'));

    expect($own)->toBe([
        'month' => '2026-12',
        'overview' => ['data' => $overview],
        'expenses' => ['data' => $expenses],
        'coming' => null,
        'categories' => ownCategories($this->{$reader}),
        'cards' => [],
        'parties' => null,
        'ledgerReaders' => [],
        'uncountedMonths' => [],
        'suggestions' => [],
        'samePurchases' => [],
        'unanswered' => [],
        'canStart' => false,
        'closed' => false,
        'today' => '2026-12-17',
        'currentMonth' => '2026-12',
        'baseCurrency' => 'SEK',
        'readOnly' => true,
        'owner' => ['id' => $this->sam->id, 'name' => 'Sam', 'expenses' => true],
    ]);
})->with(['a manager' => 'alex', 'a contributor' => 'kim']);

/**
 * The categories as the API lists them for anyone in the household.
 *
 * @return list<array{id: int, name: string, removed: bool}>
 */
function ownCategories(User $user): array
{
    resolve('auth')->forgetGuards();

    return test()->getJson('/api/v1/categories', ['Authorization' => 'Bearer '.$user->createToken('t', ['read'])->plainTextToken])->assertOk()->json('data');
}

it("gives the form to one's own month, and the categories to the payments and the debts", function (): void {
    $card = $this->home->card();
    categorised($this->home->expense(5000), $this->food);
    $this->home->open();

    $names = fn (array $props): array => array_column($props['categories'], 'name');
    $month = propsFor($this->sam, '/personal/months');

    expect($month['cards'][0]['id'])->toBe($card->id)
        ->and($month['suggestions'])->toBe([['description' => 'Bio', 'category_id' => $this->food]])
        ->and(array_column($month['parties'], 'name'))->toBe(['Alex', 'Kim', 'Sam'])
        ->and($month['ledgerReaders'])->toBe([$this->alex->id])
        ->and($month['today'])->toBe('2026-12-17')
        ->and($names($month))->toBe(['Mat', 'Nöjen'])
        ->and($names(propsFor($this->sam, '/personal/payments')))->toBe(['Mat', 'Nöjen'])
        ->and($names(propsFor($this->sam, '/personal/debts')))->toBe(['Mat', 'Nöjen'])
        ->and($names(propsFor($this->sam, '/personal/debts/'.$card->id)))->toBe(['Mat', 'Nöjen']);
});

it('starts a new debt in the category of debts, as the API does, and tells a reader nothing of it', function (): void {
    expect(propsFor($this->sam, '/personal/debts')['newDebtCategory'])->toBeNull();

    $debts = Category::factory()->for($this->home->household)->create(['name' => 'Skulder', 'key' => DefaultCategories::DEBTS]);
    PersonalHome::debt($this->sam);
    PersonalShares::set($this->sam, $this->alex, ShareLevel::All, true);
    $shared = propsFor($this->alex, "/personal/shared/{$this->sam->id}/debts");

    expect(propsFor($this->sam, '/personal/debts')['newDebtCategory'])->toBe($debts->id)
        ->and($shared['newDebtCategory'])->toBeNull()
        ->and($shared['categories'])->toBe([]);
});

it('gives a reader of the month nothing for the form', function (): void {
    $this->home->card();
    categorised($this->home->expense(5000), $this->food);
    $this->home->open();
    PersonalShares::set($this->sam, $this->alex, ShareLevel::All, true);

    expect(propsFor($this->alex, "/personal/shared/{$this->sam->id}/months"))
        ->toMatchArray(['cards' => [], 'suggestions' => [], 'parties' => null, 'ledgerReaders' => [], 'categories' => []]);
});

describe('suggestions', function (): void {
    it('gives the newest category of each text, however it is written', function (): void {
        categorised($this->home->expense(5000, '2026-12-01', 'Bio'), $this->food);
        categorised($this->home->expense(5000, '2026-12-03', ' bio '), $this->fun);
        // An earlier day, entered later, is not the newest.
        categorised($this->home->expense(5000, '2026-11-03', 'BIO'), $this->food);
        // Without a category it says nothing.
        $this->home->expense(5000, '2026-12-09', 'Bio');

        expect(CategorySuggestions::for($this->sam))->toBe([['description' => 'bio', 'category_id' => $this->fun]]);
    });

    it('never takes them from what someone else bought for themselves', function (): void {
        categorised($this->home->expense(5000, description: 'Present till Sam', owner: $this->alex), $this->fun);

        expect(CategorySuggestions::for($this->sam))->toBe([])
            ->and(json_encode(propsFor($this->sam, '/personal/expenses')))->not->toContain('Present till Sam');
    });

    it('takes from the ledger what the person can see', function (): void {
        // An entry between the managers: every manager sees it, and a contributor does not.
        $this->home->entry($this->alex, categoryId: $this->food);

        expect(CategorySuggestions::for($this->sam))->toBe([['description' => 'Middag', 'category_id' => $this->food]])
            ->and(CategorySuggestions::for($this->kim))->toBe([]);

        // One the contributor has a part in.
        $input = $this->home->input($this->alex, categoryId: $this->fun);
        resolve(EntryRecorder::class)->record($this->home->household, $this->alex, [...$input, 'description' => 'Taxi', 'parts' => [['party' => SpendingHome::party($this->kim)]]]);

        expect(CategorySuggestions::for($this->kim))->toBe([['description' => 'Taxi', 'category_id' => $this->fun]]);
    });

    it('leaves out a category that can no longer be chosen', function (): void {
        categorised($this->home->expense(5000, '2026-12-01'), $this->food);
        categorised($this->home->expense(5000, '2026-12-05'), $this->fun);
        resolve(CategoryEditor::class)->remove(Category::query()->findOrFail($this->fun));

        expect(CategorySuggestions::for($this->sam))->toBe([['description' => 'Bio', 'category_id' => $this->food]]);
    });

    it('stops at two hundred, the newest first', function (): void {
        foreach (range(1, 205) as $number) {
            PersonalExpense::factory()->for($this->sam)->create(['description' => 'Vara '.$number, 'spent_on' => PersonalHome::month('2026-01')->addDays($number), 'category_id' => $this->food]);
        }

        $suggestions = CategorySuggestions::for($this->sam);

        expect($suggestions)->toHaveCount(200)
            ->and($suggestions[0]['description'])->toBe('Vara 205');
    });
});

describe('the same purchase twice', function (): void {
    $pairs = fn (User $user, string $month = '2026-12'): array => SamePurchases::for($user, PersonalHome::month($month));

    it('finds an own expense and an entry the person paid of the same amount within three days', function (string $day, bool $found) use ($pairs): void {
        $expense = $this->home->expense(60000, $day);
        $entry = $this->home->entry($this->sam, 60000, '2026-12-12');

        expect($pairs($this->sam))->toBe($found ? [['expense_id' => $expense->id, 'entry_id' => $entry->id]] : [])
            // The other one is never told.
            ->and($pairs($this->alex))->toBe([])
            ->and(propsFor($this->alex, '/personal/expenses')['samePurchases'])->toBe([]);
    })->with([
        'four days before' => ['2026-12-08', false],
        'three days before' => ['2026-12-09', true],
        'the same day' => ['2026-12-12', true],
        'three days after' => ['2026-12-15', true],
        'four days after' => ['2026-12-16', false],
    ]);

    it('asks nothing about another amount, what someone else paid or a loan', function () use ($pairs): void {
        $this->home->expense(60000, '2026-12-12');
        $this->home->entry($this->sam, 60001);
        $this->home->entry($this->alex, 60000);
        $this->home->entry($this->sam, 60000, kind: EntryKind::Debt);

        expect($pairs($this->sam))->toBe([]);
    });

    it('compares what they are worth in the currency of the household', function () use ($pairs): void {
        $expense = $this->home->expense(1000, '2026-12-12', currency: 'EUR', rate: '11');
        $entry = $this->home->entry($this->sam, 11000, '2026-12-12');

        expect($pairs($this->sam))->toBe([['expense_id' => $expense->id, 'entry_id' => $entry->id]]);
    });

    it('finds them on both sides of the turn of a month, in both', function () use ($pairs): void {
        $expense = $this->home->expense(60000, '2026-11-30');
        $entry = $this->home->entry($this->sam, 60000, '2026-12-01');
        $pair = [['expense_id' => $expense->id, 'entry_id' => $entry->id]];

        expect($pairs($this->sam, '2026-11'))->toBe($pair)
            ->and($pairs($this->sam))->toBe($pair)
            ->and($pairs($this->sam, '2027-01'))->toBe([]);
    });

    it('asks nothing about an expense that cannot be taken away, its month being closed', function () use ($pairs): void {
        $this->home->expense(60000, '2026-12-12');
        $this->home->close();
        $this->home->entry($this->sam, 60000, '2026-12-12');

        expect($pairs($this->sam))->toBe([]);
    });
});

it('asks the database no more often the more there is', function (): void {
    $this->home->open();
    $count = function (): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        propsFor($this->sam, '/personal/expenses');
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
    $fill = function (): void {
        categorised($this->home->expense(5000), $this->food);
        $this->home->entry($this->sam, 5000, categoryId: $this->food);
        $this->home->card(name: 'Kort '.PersonalExpense::query()->count());
    };
    $fill();
    $few = $count();

    foreach (range(1, 5) as $_) {
        $fill();
    }

    expect($count())->toBeLessThanOrEqual($few);
});
