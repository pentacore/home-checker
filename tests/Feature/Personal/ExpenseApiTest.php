<?php

declare(strict_types=1);

use App\Audit\Audit;
use App\Categories\Category;
use App\Categories\CategoryEditor;
use App\Http\RouteAccess;
use App\Ledger\EntryKind;
use App\Ledger\LedgerEntry;
use App\Models\User;
use App\Personal\Debts\DebtEditor;
use App\Personal\Expenses\CardMark;
use App\Personal\Expenses\PersonalExpense;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\PersonalHome;
use Tests\Support\SpendingHome;

beforeEach(function (): void {
    $this->travelTo('2026-12-17 10:00:00');

    $this->home = SpendingHome::make();
    $this->sam = $this->home->sam;
    $this->alex = $this->home->alex;
    $this->kim = User::factory()->inHousehold($this->home->household)->contributor()->create(['name' => 'Kim', 'locale' => 'en']);
    // Someone who pays nothing to the household, so that the parts of Sam and Alex are those of the example.
    $this->kim->contributions()->delete();
    $this->food = Category::factory()->for($this->home->household)->create(['name' => 'Mat'])->id;
});

/**
 * @param  array<string, mixed>  $body
 * @param  list<string>  $abilities
 */
function expenseCall(User $user, string $method, string $path, array $body = [], array $abilities = ['read', 'create', 'update', 'delete', 'personal'], string $prefix = '/api/v1/me/personal'): TestResponse
{
    resolve('auth')->forgetGuards();

    return test()->json($method, $prefix.$path, $body, ['Authorization' => 'Bearer '.$user->createToken('t', $abilities)->plainTextToken]);
}

/**
 * @return array{minor: int, currency: string}
 */
function crowns(int $minor): array
{
    return ['minor' => $minor, 'currency' => 'SEK'];
}

/**
 * @return array<string, mixed>
 */
function expenseBody(mixed ...$changes): array
{
    return ['spent_on' => '2026-12-05', 'description' => 'Bio', 'total_minor' => 30000, 'currency' => 'SEK', ...$changes];
}

/**
 * The body of an entry of the ledger that Sam paid and shares equally with someone.
 *
 * @return array<string, mixed>
 */
function dinnerBody(mixed ...$changes): array
{
    $party = fn (User $member): array => ['type' => 'member', 'id' => $member->id];

    return [
        'kind' => 'expense', 'occurred_on' => '2026-12-12', 'description' => 'Middag', 'payer' => $party(test()->sam), 'total_minor' => 60000, 'currency' => 'SEK',
        'split' => 'equal', 'parts' => [['party' => $party(test()->sam)], ['party' => $party(test()->alex)]], ...$changes,
    ];
}

it('adds, lists, changes and deletes an expense', function (string $who): void {
    $user = $this->{$who};
    $added = expenseCall($user, 'POST', '/expenses', expenseBody(category_id: $this->food))->assertCreated();
    $id = $added->json('data.id');
    $expense = [
        'id' => $id, 'spent_on' => '2026-12-05', 'description' => 'Bio', 'total' => crowns(30000), 'base' => crowns(30000),
        'rate' => null, 'rate_date' => null, 'rate_overridden' => false, 'category_id' => $this->food, 'card' => null, 'upcoming' => false,
    ];
    $added->assertExactJson(['data' => $expense]);

    expenseCall($user, 'GET', '/expenses?month=2026-12')->assertOk()
        ->assertExactJson(['data' => ['month' => '2026-12', 'base_currency' => 'SEK', 'expenses' => [$expense], 'shared' => [], 'counts_ledger' => true]]);
    expenseCall($user, 'GET', '/expenses?month=2026-11')->assertOk()->assertJsonPath('data.expenses', []);

    // Only what is sent changes, and null takes the category away.
    expenseCall($user, 'PATCH', '/expenses/'.$id, ['total_minor' => 35000])->assertOk()->assertExactJson(['data' => [...$expense, 'total' => crowns(35000), 'base' => crowns(35000)]]);
    expenseCall($user, 'PATCH', '/expenses/'.$id, ['category_id' => null, 'description' => 'Teater', 'spent_on' => '2026-12-20'])
        ->assertOk()->assertJsonPath('data.category_id', null)->assertJsonPath('data.description', 'Teater')->assertJsonPath('data.upcoming', true)->assertJsonPath('data.total', crowns(35000));

    expenseCall($user, 'DELETE', '/expenses/'.$id)->assertNoContent();
    expect(PersonalExpense::query()->count())->toBe(0);
})->with(['a manager' => 'sam', 'a contributor' => 'kim']);

it('takes today for the day and the present month when none is given', function (): void {
    expenseCall($this->sam, 'POST', '/expenses', ['description' => 'Bio', 'total_minor' => 30000, 'currency' => 'SEK'])->assertCreated()->assertJsonPath('data.spent_on', '2026-12-17');
    expenseCall($this->sam, 'GET', '/expenses')->assertOk()->assertJsonPath('data.month', '2026-12')->assertJsonCount(1, 'data.expenses');
});

it('tells the owner which card paid, of an expense and of an entry', function (): void {
    $card = $this->home->card();
    $told = ['id' => $card->id, 'name' => 'Kortet'];
    $id = expenseCall($this->sam, 'POST', '/expenses', expenseBody(debt_id: $card->id))->assertCreated()->assertJsonPath('data.card', $told)->json('data.id');
    $entry = $this->home->entry($this->sam, categoryId: $this->food);
    $theirs = $this->home->entry($this->alex, 40000, '2026-12-13');
    // Loans and repayments are no expenses.
    $this->home->entry($this->sam, 5000, kind: EntryKind::Payment);

    expenseCall($this->sam, 'PUT', '/ledger-entries/'.$entry->id.'/card', ['debt_id' => $card->id])->assertOk()->assertExactJson(['data' => ['entry_id' => $entry->id, 'card' => $told]]);

    $row = ['id' => $entry->id, 'occurred_on' => '2026-12-12', 'description' => 'Middag', 'category_id' => $this->food, 'paid' => true, 'share' => crowns(30000), 'total' => crowns(60000), 'card' => $told, 'upcoming' => false, 'counts' => true];
    expenseCall($this->sam, 'GET', '/expenses')->assertJsonPath('data.expenses.0.card', $told)->assertJsonPath('data.shared', [
        $row,
        // What someone else paid in all is not told, as in one's own ledger.
        [...$row, 'id' => $theirs->id, 'occurred_on' => '2026-12-13', 'category_id' => null, 'paid' => false, 'share' => crowns(20000), 'total' => null, 'card' => null],
    ]);

    expenseCall($this->sam, 'PUT', '/ledger-entries/'.$entry->id.'/card', ['debt_id' => null])->assertOk()->assertJsonPath('data.card', null);
    expenseCall($this->sam, 'PATCH', '/expenses/'.$id, ['debt_id' => null])->assertOk()->assertJsonPath('data.card', null);
    expect(CardMark::query()->count())->toBe(0);
});

it('lists what is still to come in the next twelve months', function (): void {
    foreach (['2026-12-17', '2026-12-18', '2027-12-17'] as $day) {
        $this->home->expense(10000, $day);
    }

    $this->home->entry($this->sam, day: '2027-02-01');
    $this->home->entry($this->sam);

    $coming = expenseCall($this->sam, 'GET', '/expenses/coming')->assertOk()->assertJsonPath('data.month', null)->json('data');
    expect(array_column($coming['expenses'], 'spent_on'))->toBe(['2026-12-18', '2027-12-17'])
        ->and(array_column($coming['shared'], 'occurred_on'))->toBe(['2027-02-01'])
        ->and(array_unique(array_column([...$coming['expenses'], ...$coming['shared']], 'upcoming')))->toBe([true]);
});

it('converts at the rate of the day or the one that is typed', function (): void {
    PersonalHome::euro('2026-12-05', '11.0');
    $id = expenseCall($this->sam, 'POST', '/expenses', expenseBody(total_minor: 1000, currency: 'EUR'))->assertCreated()
        ->assertJsonPath('data.base', crowns(11000))->assertJsonPath('data.rate_date', '2026-12-05')->assertJsonPath('data.rate_overridden', false)->json('data.id');
    expenseCall($this->sam, 'PATCH', '/expenses/'.$id, ['rate' => '12.5'])->assertOk()->assertJsonPath('data.base', crowns(12500))->assertJsonPath('data.rate_overridden', true);
    // Without a word of the rate or the currency they stay.
    expenseCall($this->sam, 'PATCH', '/expenses/'.$id, ['total_minor' => 2000])->assertOk()->assertJsonPath('data.base', crowns(25000))->assertJsonPath('data.total.currency', 'EUR');
    expenseCall($this->sam, 'PATCH', '/expenses/'.$id, ['rate' => null])->assertOk()->assertJsonPath('data.base', crowns(22000));

    Http::fake(['*' => Http::response(status: 404)]);
    expenseCall($this->sam, 'POST', '/expenses', expenseBody(spent_on: '2026-12-06', currency: 'EUR'))->assertUnprocessable()->assertJsonValidationErrors(['rate']);
});

it('refuses what is not valid with a 422 and never repeats it', function (string $method, array $body, string $field): void {
    $card = $this->home->card(name: 'Hemliga kortet');
    $loan = PersonalHome::debt($this->sam);
    $expense = $this->home->expense(10000, '2026-12-01');
    $removed = Category::factory()->for($this->home->household)->removed()->create()->id;
    $foreign = Category::factory()->create()->id;
    $body = array_map(fn (mixed $value): mixed => match ($value) {
        '{loan}' => $loan->id, '{card}' => $card->id, '{removed}' => $removed, '{foreign}' => $foreign, default => $value,
    }, $body);

    $response = expenseCall($this->sam, $method, $method === 'POST' ? '/expenses' : '/expenses/'.$expense->id, $method === 'POST' ? expenseBody(...$body) : $body)
        ->assertUnprocessable()->assertJsonValidationErrors([$field]);
    expect((string) $response->getContent())->not->toContain('Hemlig')
        ->not->toContain('7654321')
        ->and(PersonalExpense::query()->sole()->only(['description', 'total_minor']))->toBe(['description' => 'Bio', 'total_minor' => 10000]);
})->with(['POST', 'PATCH'])->with([
    'a day before 2000' => [['spent_on' => '1999-12-31'], 'spent_on'],
    'a day more than a year ahead' => [['spent_on' => '2027-12-18'], 'spent_on'],
    'a day that is none' => [['spent_on' => '2026-02-30'], 'spent_on'],
    'a day that is a list' => [['spent_on' => ['2026-12-01']], 'spent_on'],
    'no text' => [['description' => ''], 'description'],
    'a text that is too long' => [['description' => str_repeat('Hemlig', 20)], 'description'],
    'a text that is a list' => [['description' => ['Hemlig']], 'description'],
    'nothing' => [['total_minor' => 0], 'total_minor'],
    'less than nothing' => [['total_minor' => -7654321], 'total_minor'],
    'too much' => [['total_minor' => 100_000_000_000], 'total_minor'],
    'far too much' => [['total_minor' => '99999999999999999999'], 'total_minor'],
    'a part of an öre' => [['total_minor' => 1.5], 'total_minor'],
    'no such currency' => [['total_minor' => 100, 'currency' => 'XXQ'], 'currency'],
    'a rate for the base currency' => [['rate' => '1.5'], 'rate'],
    'a rate of nothing' => [['total_minor' => 100, 'currency' => 'EUR', 'rate' => '0.00'], 'rate'],
    'a rate that is no number' => [['total_minor' => 100, 'currency' => 'EUR', 'rate' => 'Hemlig'], 'rate'],
    'a rate that makes it too large' => [['total_minor' => 99_999_999_999, 'currency' => 'EUR', 'rate' => '9999999999'], 'total_minor'],
    'a category of another household' => [['category_id' => '{foreign}'], 'category_id'],
    'a removed category' => [['category_id' => '{removed}'], 'category_id'],
    'a category that is no id' => [['category_id' => '99999999999999999999'], 'category_id'],
    'a loan for a card' => [['debt_id' => '{loan}'], 'debt_id'],
    'a card that is not in use' => [['debt_id' => '{card}', 'spent_on' => '2025-12-01'], 'debt_id'],
    'a card that is no id' => [['debt_id' => 'Hemlig'], 'debt_id'],
]);

it('takes numbers that are sent as text', function (): void {
    $id = expenseCall($this->sam, 'POST', '/expenses', expenseBody(total_minor: '30000', category_id: (string) $this->food))->assertCreated()->assertJsonPath('data.category_id', $this->food)->json('data.id');
    expenseCall($this->sam, 'PATCH', '/expenses/'.$id, ['total_minor' => '40000', 'category_id' => (string) $this->food])->assertOk()->assertJsonPath('data.total', crowns(40000));
    expenseCall($this->sam, 'POST', '/expenses/'.$id.'/share', dinnerBody(total_minor: '40000', category_id: (string) $this->food))->assertCreated()->assertJsonPath('data.category_id', $this->food);
});

it('keeps a category that has been removed since', function (): void {
    $expense = $this->home->expense(10000);
    expenseCall($this->sam, 'PATCH', '/expenses/'.$expense->id, ['category_id' => $this->food])->assertOk();
    resolve(CategoryEditor::class)->remove(Category::query()->findOrFail($this->food));

    expenseCall($this->sam, 'PATCH', '/expenses/'.$expense->id, ['category_id' => $this->food, 'description' => 'Teater'])->assertOk()->assertJsonPath('data.category_id', $this->food);
    expenseCall($this->sam, 'POST', '/expenses/'.$expense->id.'/share', dinnerBody(category_id: $this->food))->assertCreated()->assertJsonPath('data.category_id', $this->food);
});

it('refuses a month that is none or too far ahead', function (string $path, string $month): void {
    expenseCall($this->sam, 'GET', $path.'?month='.$month)->assertUnprocessable()->assertJsonValidationErrors(['month']);
})->with(['/expenses', '/overview'])->with(['2026-13', '2026-12-01', 'december', '1899-12', '2028-01', '2100-12', '202612']);

it('answers a month up to twelve ahead', function (string $path): void {
    expenseCall($this->sam, 'GET', $path.'?month=2027-12')->assertOk();
})->with(['/expenses', '/overview']);

it("answers 404 for what is someone else's, in the words for what nobody has", function (): void {
    $theirs = $this->home->expense(7654321, description: 'Hemlig', owner: $this->alex);
    $card = $this->home->card($this->alex, 'Hemliga kortet');
    $own = $this->home->expense(10000);
    $paidBySam = $this->home->entry($this->sam);

    foreach ([$theirs->id, (string) Str::uuid7(), '1', 'word'] as $id) {
        foreach ([['PATCH', '', ['description' => 'x']], ['DELETE', '', []], ['POST', '/share', dinnerBody()]] as [$method, $path, $body]) {
            expenseCall($this->sam, $method, '/expenses/'.$id.$path, $body)->assertNotFound()->assertExactJson(['message' => 'Not found.']);
        }
    }

    foreach ([$card->id, (string) Str::uuid7()] as $id) {
        expenseCall($this->sam, 'POST', '/expenses', expenseBody(debt_id: $id))->assertNotFound()->assertExactJson(['message' => 'Not found.']);
        expenseCall($this->sam, 'PATCH', '/expenses/'.$own->id, ['debt_id' => $id])->assertNotFound()->assertExactJson(['message' => 'Not found.']);
        expenseCall($this->sam, 'PUT', '/ledger-entries/'.$paidBySam->id.'/card', ['debt_id' => $id])->assertNotFound()->assertExactJson(['message' => 'Not found.']);
    }

    expect($theirs->fresh()?->description)->toBe('Hemlig');
});

it('does not tell from the card of an entry whether there is such an entry', function (string $who): void {
    $entry = $this->home->entry($this->alex);
    $user = $this->{$who};
    $last = $entry->id + 1000;

    foreach ([['debt_id' => null], ['debt_id' => (string) Str::uuid7()], ['debt_id' => 'none'], []] as $body) {
        $answers = array_map(fn (int $id): array => [($answer = expenseCall($user, 'PUT', '/ledger-entries/'.$id.'/card', $body))->getStatusCode(), $answer->getContent()], [$entry->id, $last]);

        expect($answers[0])->toBe([404, '{"message":"Not found."}'])->and($answers[1])->toBe($answers[0]);
    }
})->with(['who has a share' => 'sam', 'a contributor' => 'kim']);

it("says what is wrong with a card for an entry of one's own", function (): void {
    $entry = $this->home->entry($this->sam);
    $loan = PersonalHome::debt($this->sam);

    foreach ([[], ['debt_id' => 'none'], ['debt_id' => $loan->id]] as $body) {
        expenseCall($this->sam, 'PUT', '/ledger-entries/'.$entry->id.'/card', $body)->assertUnprocessable()->assertJsonValidationErrors(['debt_id']);
    }
});

it('needs personal and its own ability for each route, and both to create and to delete for sharing', function (): void {
    $expense = $this->home->expense(10000);
    $entry = $this->home->entry($this->sam);
    $all = ['read', 'create', 'update', 'delete', 'personal'];
    $routes = [
        ['GET', '/expenses', ['read']], ['GET', '/expenses/coming', ['read']], ['GET', '/overview', ['read']],
        ['GET', '/shared/'.$this->alex->id.'/expenses', ['read']], ['GET', '/shared/'.$this->alex->id.'/overview', ['read']],
        ['POST', '/expenses', ['create']], ['PATCH', '/expenses/'.$expense->id, ['update']], ['DELETE', '/expenses/'.$expense->id, ['delete']],
        ['PUT', '/ledger-entries/'.$entry->id.'/card', ['update']], ['POST', '/expenses/'.$expense->id.'/share', ['create', 'delete']],
    ];

    foreach ($routes as [$method, $path, $needs]) {
        foreach (['personal', ...$needs] as $lacks) {
            expenseCall($this->sam, $method, $path, abilities: array_values(array_diff($all, [$lacks])))
                ->assertForbidden()->assertExactJson(['message' => 'This token does not have the "'.$lacks.'" ability.']);
        }

        expect(expenseCall($this->sam, $method, $path, abilities: [...$needs, 'personal'])->getStatusCode())->not->toBe(403, $method.' '.$path);
    }

    expect($expense->fresh())->toBeNull();
});

it('makes an own expense a shared one, for managers', function (): void {
    $card = $this->home->card();
    $expense = $this->home->expense(60000, card: $card);
    $expense->forceFill(['category_id' => $this->food])->save();

    $answer = expenseCall($this->sam, 'POST', '/expenses/'.$expense->id.'/share', dinnerBody())->assertCreated();
    $entry = LedgerEntry::query()->sole();
    // The answer is the entry as everyone is given it: nothing of the card.
    $plain = expenseCall($this->alex, 'GET', '/ledger/entries/'.$entry->id, prefix: '/api/v1');
    expect($answer->getContent())->toBe($plain->getContent())
        ->and($answer->json('data.category_id'))->toBe($this->food)
        ->and(PersonalExpense::query()->count())->toBe(0)
        ->and(CardMark::query()->sole()->personal_debt_id)->toBe($card->id);

    expenseCall($this->sam, 'POST', '/expenses/'.$expense->id.'/share', dinnerBody())->assertNotFound();
    expect(LedgerEntry::query()->count())->toBe(1);
});

it('shares an expense with the card the request says, and with that of the expense when it says none', function (): void {
    $card = $this->home->card();
    resolve(DebtEditor::class)->end($card, PersonalHome::month('2027-02'));
    $expense = $this->home->expense(60000, card: $card);
    $path = '/expenses/'.$expense->id.'/share';

    // Moved to a month where the card is not in use.
    expenseCall($this->sam, 'POST', $path, dinnerBody(occurred_on: '2027-02-02'))->assertUnprocessable()->assertJsonValidationErrors('debt_id');
    expenseCall($this->sam, 'POST', $path, dinnerBody(debt_id: 'x'))->assertUnprocessable()->assertJsonValidationErrors('debt_id');
    expenseCall($this->sam, 'POST', $path, dinnerBody(debt_id: (string) Str::uuid7()))->assertNotFound();
    expect($expense->fresh())->not->toBeNull()->and(LedgerEntry::query()->count())->toBe(0);

    $answer = expenseCall($this->sam, 'POST', $path, dinnerBody(occurred_on: '2027-02-02', debt_id: null))->assertCreated();
    expect($answer->getContent())->not->toContain('debt_id')->and(CardMark::query()->count())->toBe(0)->and($expense->fresh())->toBeNull();

    $other = $this->home->expense(60000);
    expenseCall($this->sam, 'POST', '/expenses/'.$other->id.'/share', dinnerBody(debt_id: $card->id))->assertCreated();
    expect(CardMark::query()->sole()->personal_debt_id)->toBe($card->id);
});

it('lets no contributor share an expense', function (): void {
    $expense = $this->home->expense(60000, owner: $this->kim);
    expenseCall($this->kim, 'POST', '/expenses/'.$expense->id.'/share', dinnerBody())->assertForbidden();

    expect(RouteAccess::isOpenToContributors('personal-expenses.share'))->toBeFalse()
        ->and($expense->fresh())->not->toBeNull()
        ->and(LedgerEntry::query()->count())->toBe(0);
});

it('leaves the expense as it is when it cannot be shared, and tells no log of it', function (array $changes, int $status): void {
    $expense = $this->home->expense(7654321, description: 'Hemlig');
    $body = dinnerBody(...array_map(fn (mixed $value): mixed => $value === '{alex}' ? ['type' => 'member', 'id' => $this->alex->id] : $value, $changes));
    $before = Audit::query()->count();
    $log = loggedDuring(function () use ($expense, $body, $status): void {
        $content = (string) expenseCall($this->sam, 'POST', '/expenses/'.$expense->id.'/share', $body)->assertStatus($status)->getContent();
        expect($content)->not->toContain('Hemlig')
            ->not->toContain('7654321');
    });

    expect($log)->toBe('')
        ->and($expense->fresh()?->description)->toBe('Hemlig')
        ->and(LedgerEntry::query()->count())->toBe(0)
        ->and(Audit::query()->count())->toBe($before);
})->with([
    'paid by someone else' => [['payer' => '{alex}'], 422],
    'a loan' => [['kind' => 'debt'], 422],
    'a text that is too long' => [['description' => str_repeat('Hemlig', 50)], 422],
    'too much' => [['total_minor' => 765432100000000], 422],
    'nobody to share with' => [['parts' => []], 422],
    'a rate for the base currency' => [['rate' => '7.654321'], 422],
    'too much once converted' => [['currency' => 'EUR', 'total_minor' => 99_999_999_999, 'rate' => '9999999999'], 422],
]);

it('tells no log of the texts when the database fails', function (string $method, string $path, string $table): void {
    $expense = $this->home->expense(10000);
    DB::statement("ALTER TABLE {$table} RENAME COLUMN description TO renamed");
    $body = $path === '/share' ? dinnerBody(description: 'Hemlig middag', total_minor: 7654321) : expenseBody(description: 'Hemlig middag', total_minor: 7654321);
    $status = null;
    $log = loggedDuring(function () use ($expense, $method, $path, $body, &$status): void {
        $status = expenseCall($this->sam, $method, '/expenses'.($method === 'POST' && $path === '' ? '' : '/'.$expense->id).$path, $body)->getStatusCode();
    });

    expect($status)->toBe(500)->and($log)->not->toBe('')->not->toContain('Hemlig')
        ->not->toContain('7654321');
})->with([
    'added' => ['POST', '', 'personal_expenses'],
    'changed' => ['PATCH', '', 'personal_expenses'],
    'shared' => ['POST', '/share', 'ledger_entries'],
]);

it('refuses a change of a closed month but for the category', function (): void {
    $expense = $this->home->expense(10000);
    $entry = $this->home->entry($this->sam);
    $card = $this->home->card();
    $this->home->close();

    expenseCall($this->sam, 'POST', '/expenses', expenseBody())->assertConflict();
    expenseCall($this->sam, 'PATCH', '/expenses/'.$expense->id, ['total_minor' => 1])->assertConflict();
    expenseCall($this->sam, 'PATCH', '/expenses/'.$expense->id, ['spent_on' => '2026-11-01'])->assertConflict();
    expenseCall($this->sam, 'DELETE', '/expenses/'.$expense->id)->assertConflict();
    expenseCall($this->sam, 'POST', '/expenses/'.$expense->id.'/share', dinnerBody())->assertConflict();
    expenseCall($this->sam, 'PUT', '/ledger-entries/'.$entry->id.'/card', ['debt_id' => $card->id])->assertConflict();
    expenseCall($this->sam, 'PATCH', '/expenses/'.$expense->id, ['category_id' => $this->food])->assertOk()->assertJsonPath('data.category_id', $this->food);
});

it('answers everyone else about the ledger the same with a card mark and without', function (string $who): void {
    $entry = $this->home->entry($this->sam);
    $card = $this->home->card();
    $read = fn (): array => array_map(fn (string $path): string => (string) expenseCall($this->{$who}, 'GET', $path, prefix: '/api/v1')->getContent(), [
        '/ledger/entries', '/ledger/entries/'.$entry->id, '/ledger/balances', '/me/ledger/entries', '/me/ledger/balances', '/audit', '/statistics/categories',
    ]);
    $write = function (string $method, array $body) use ($entry, $who): array {
        DB::beginTransaction();
        $answer = expenseCall($this->{$who}, $method, '/ledger/entries/'.$entry->id, $body, prefix: '/api/v1');
        DB::rollBack();

        return [$answer->getStatusCode(), $answer->getContent()];
    };
    $all = fn (): array => [$read(), $write('PUT', dinnerBody(total_minor: 70000)), $write('DELETE', [])];
    $before = $all();
    expenseCall($this->sam, 'PUT', '/ledger-entries/'.$entry->id.'/card', ['debt_id' => $card->id])->assertOk();

    expect($all())->toBe($before)->and($before[1][0])->toBe(200)->and($before[2][0])->toBe(204);
})->with(['who has a share' => 'alex', 'the owner too' => 'sam']);

it('answers every write to the ledger the same whether the month of the payer is closed or not', function (): void {
    $entry = $this->home->entry($this->sam, card: $this->home->card());
    $this->home->open();
    $writes = [
        ['POST', '', dinnerBody()], ['POST', '', dinnerBody(kind: 'payment', parts: [['party' => ['type' => 'member', 'id' => $this->alex->id]]])],
        ['PUT', '/'.$entry->id, dinnerBody(total_minor: 90000)], ['PUT', '/'.$entry->id, dinnerBody(occurred_on: '2026-11-12')],
        ['PUT', '/'.$entry->id, dinnerBody(payer: ['type' => 'member', 'id' => $this->alex->id])], ['PUT', '/'.$entry->id, dinnerBody(total_minor: 0)], ['DELETE', '/'.$entry->id, []],
    ];
    $answers = fn (): array => array_map(function (array $write): array {
        DB::beginTransaction();
        $answer = expenseCall($this->alex, $write[0], '/ledger/entries'.$write[1], $write[2], prefix: '/api/v1');
        DB::rollBack();

        // The sequence of the ids goes on after a rollback.
        return [$answer->getStatusCode(), $write[0] === 'POST' ? preg_replace('/"id":\d+/', '"id":0', (string) $answer->getContent(), 1) : $answer->getContent()];
    }, $writes);
    $open = $answers();
    $this->home->close();

    expect($answers())->toBe($open)->and(array_column($open, 0))->toBe([201, 201, 200, 200, 200, 422, 204]);
});

it('reads and writes the category of payments, debts and lines', function (): void {
    $payment = ['name' => 'Gym', 'direction' => 'out', 'amount_minor' => 30000, 'currency' => 'SEK', 'interval' => 'month', 'first_month' => '2026-01'];
    $debt = ['name' => 'Lån', 'kind' => 'loan', 'currency' => 'SEK', 'month' => '2026-12', 'balance_minor' => 2000000, 'percent' => '12', 'way' => 'same', 'amount_minor' => 100000, 'interval' => 'month', 'due_from' => '2026-12'];
    $debts = Category::factory()->for($this->home->household)->create(['name' => 'Skulder', 'key' => 'debts'])->id;
    $removed = Category::factory()->for($this->home->household)->removed()->create()->id;

    $gym = expenseCall($this->sam, 'POST', '/payments', [...$payment, 'category_id' => (string) $this->food])->assertCreated()->assertJsonPath('data.category_id', $this->food)->json('data.id');
    // A debt has the category of debts unless something else is said, also nothing.
    expenseCall($this->sam, 'POST', '/debts', [...$debt, 'category_id' => null])->assertCreated()->assertJsonPath('data.category_id', null);
    $loan = expenseCall($this->sam, 'POST', '/debts', $debt)->assertCreated()->assertJsonPath('data.category_id', $debts)->json('data.id');
    $this->home->open();
    $line = expenseCall($this->sam, 'POST', '/months/2026-12/lines', ['name' => 'Present', 'direction' => 'out', 'amount_minor' => 100, 'currency' => 'SEK', 'category_id' => $this->food])->assertCreated()->assertJsonPath('data.category_id', $this->food)->json('data.id');
    $lines = fn (): array => array_column(expenseCall($this->sam, 'GET', '/months/2026-12')->json('data.lines'), 'category_id', 'name');
    expect($lines())->toEqual(['Gym' => $this->food, 'Lån' => $debts, 'Present' => $this->food]);

    foreach (['/payments/'.$gym => 'name', '/debts/'.$loan => 'name', '/months/2026-12/lines/'.$line => 'note'] as $path => $other) {
        // Left out it stays.
        expenseCall($this->sam, 'PATCH', $path, [$other => 'Annat'])->assertOk();
        expenseCall($this->sam, 'PATCH', $path, ['category_id' => $removed])->assertUnprocessable()->assertJsonValidationErrors(['category_id']);
    }

    expect($lines())->toEqual(['Annat' => $debts, 'Lån' => null, 'Present' => $this->food]);
    expenseCall($this->sam, 'GET', '/payments')->assertJsonPath('data.0.category_id', $this->food);
    expenseCall($this->sam, 'PATCH', '/payments/'.$gym, ['category_id' => null])->assertOk()->assertJsonPath('data.category_id', null);
    expenseCall($this->sam, 'PATCH', '/debts/'.$loan, ['category_id' => (string) $this->food])->assertOk()->assertJsonPath('data.category_id', $this->food);
    expenseCall($this->sam, 'GET', '/debts')->assertJsonPath('data.debts.1.category_id', $this->food);

    // The line of a payment has that of the payment, and one's own can be changed in a closed month too.
    $ofGym = expenseCall($this->sam, 'GET', '/months/2026-12')->json('data.lines.0.id');
    expenseCall($this->sam, 'PATCH', '/months/2026-12/lines/'.$ofGym, ['category_id' => $this->food])->assertUnprocessable()->assertJsonValidationErrors(['category_id']);
    $this->home->close();
    expenseCall($this->sam, 'PATCH', '/months/2026-12/lines/'.$line, ['category_id' => null])->assertOk();
    expect($lines()['Present'])->toBeNull();
});

it('tells the owner in the month what was spent, lent and paid by card', function (): void {
    $card = $this->home->card();
    $this->home->withExample();
    $this->home->entry($this->sam);
    $this->home->entry($this->sam, 50000, kind: EntryKind::Debt);
    $this->home->entry($this->alex, 20000, kind: EntryKind::Payment);
    $this->home->expense(120000, '2026-12-20');
    $this->home->expense(500000, '2026-12-21', card: $card);

    $sums = ['left' => crowns(2500000 - 600000 - 64000 - 100000 - 405000 - 60000 - 120000 - 30000), 'expenses' => crowns(585000), 'upcoming' => crowns(120000), 'on_card' => crowns(500000), 'moves' => crowns(-30000), 'moves_out' => crowns(50000), 'ledger_change' => null];
    $told = fn (): array => array_intersect_key(expenseCall($this->sam, 'GET', '/months/2026-12')->json('data'), $sums);
    expect($told())->toEqual($sums);

    $this->home->open();
    expenseCall($this->sam, 'POST', '/months/2026-12/close')->assertUnprocessable();
    $closed = expenseCall($this->sam, 'POST', '/months/2026-12/close', ['confirmed' => true])->assertOk()->json('data');
    expect(array_intersect_key($closed, $sums))->toEqual([...$sums, 'upcoming' => crowns(0)]);

    // Another dinner afterwards: the month stands, and the owner is told by how much.
    $this->home->entry($this->sam, 10000);
    expect($told())->toEqual([...$sums, 'upcoming' => crowns(0), 'ledger_change' => crowns(-10000)]);
});
