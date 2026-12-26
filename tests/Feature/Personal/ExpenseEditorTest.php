<?php

declare(strict_types=1);

use App\Audit\Audit;
use App\Categories\Category;
use App\Categories\DefaultCategories;
use App\Costs\Exceptions\MonthIsClosed;
use App\Money\Money;
use App\Personal\Debts\DebtEditor;
use App\Personal\Debts\DebtKind;
use App\Personal\Debts\PaymentWay;
use App\Personal\Debts\PersonalDebt;
use App\Personal\Exceptions\PersonalChangeRefused;
use App\Personal\Expenses\CardMark;
use App\Personal\Expenses\ExpenseDraft;
use App\Personal\Expenses\ExpenseEditor;
use App\Personal\Expenses\PersonalExpense;
use App\Personal\PersonalMonthEditor;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Support\PersonalHome;

beforeEach(function (): void {
    $this->travelTo('2026-12-17 10:00:00');

    $this->home = PersonalHome::make();
    $this->sam = $this->home->sam;
    DefaultCategories::seed($this->home->household);
    $this->food = $this->home->household->categories()->where('name', 'Mat')->sole();
    $this->editor = resolve(ExpenseEditor::class);
    $this->months = resolve(PersonalMonthEditor::class);
});

function spentDraft(string $day = '2026-12-05', string $description = 'Bio', int $minor = 30000, string $currency = 'SEK', ?string $rate = null, ?int $categoryId = null, ?PersonalDebt $card = null): ExpenseDraft
{
    return new ExpenseDraft(CarbonImmutable::parse($day), $description, Money::of($minor, $currency), $rate, $categoryId, $card);
}

function spend(mixed ...$values): PersonalExpense
{
    return test()->editor->create(test()->sam, spentDraft(...$values));
}

function spentCard(string $from = '2026-11'): PersonalDebt
{
    return PersonalHome::debt(test()->sam, 'Kortet', DebtKind::Card, 0, $from, PersonalHome::plan($from, 0, way: PaymentWay::Full));
}

/**
 * Closes a month of Sam's, opened when it was the current one.
 */
function closeSams(string $month): void
{
    $now = CarbonImmutable::now();
    test()->travelTo($month.'-17 10:00:00');
    test()->months->close(test()->months->open(test()->sam, PersonalHome::month($month)), true);
    test()->travelTo($now);
}

/**
 * @return array<string, mixed>
 */
function spentRow(PersonalExpense $expense): array
{
    return (array) DB::table('personal_expenses')->where('id', $expense->id)->sole();
}

it('stores an expense in the base currency, in a month that is not opened', function (): void {
    $expense = spend(categoryId: $this->food->id);

    expect(spentRow($expense))->toMatchArray([
        'user_id' => $this->sam->id, 'spent_on' => '2026-12-05', 'description' => 'Bio', 'total_minor' => 30000, 'currency' => 'SEK',
        'rate' => null, 'rate_date' => null, 'rate_overridden' => false, 'base_minor' => 30000, 'category_id' => $this->food->id, 'personal_debt_id' => null,
    ])->and($this->sam->personalMonths()->count())->toBe(0);
});

it('stores one in another currency at the rate of its day', function (): void {
    PersonalHome::euro('2026-12-05', '11.50');

    expect(spentRow(spend(minor: 10000, currency: 'EUR')))->toMatchArray([
        'total_minor' => 10000, 'currency' => 'EUR', 'rate' => '11.50000000', 'rate_date' => '2026-12-05', 'rate_overridden' => false, 'base_minor' => 115000,
    ]);
});

it('takes the rate of today for a day ahead', function (): void {
    Http::fake(['*' => Http::response('{"base":"EUR","date":"2026-12-17","rates":{"SEK":11.5}}')]);

    expect(spentRow(spend('2027-02-01', minor: 10000, currency: 'EUR')))->toMatchArray(['base_minor' => 115000, 'rate_date' => '2026-12-17']);
});

it('refuses a rate that cannot be had, writes and logs nothing, and takes one by hand', function (): void {
    Http::fake(['*' => Http::response('', 404)]);
    $refusal = null;

    $log = loggedDuring(function () use (&$refusal): void {
        try {
            spend('2026-12-06', 'Hemligt', 98765, 'EUR');
        } catch (PersonalChangeRefused $personalChangeRefused) {
            $refusal = $personalChangeRefused;
            report($personalChangeRefused);
        }
    });

    expect($refusal?->field)->toBe('rate')
        ->and($refusal?->getMessage())->not->toContain('2026')
        ->not->toContain('98765')
        ->not->toContain('Hemligt')
        ->and($log)->toBe('')
        ->and(PersonalExpense::query()->count())->toBe(0)
        ->and(spentRow(spend('2026-12-06', minor: 10000, currency: 'EUR', rate: '11.5')))
        ->toMatchArray(['rate' => '11.50000000', 'rate_date' => '2026-12-06', 'rate_overridden' => true, 'base_minor' => 115000]);
});

it('refuses what cannot be counted, by the field it is about', function (array $values, string $field): void {
    expect(fn (): PersonalExpense => spend(...$values))->toThrow(function (PersonalChangeRefused $refused) use ($field): void {
        expect($refused->field)->toBe($field);
    })
        ->and(PersonalExpense::query()->count())->toBe(0);
})->with([
    'a rate for the base currency' => [['rate' => '1.5'], 'rate'],
    'a rate that is none' => [['currency' => 'EUR', 'rate' => 'elva'], 'rate'],
    'a rate of zero' => [['currency' => 'EUR', 'rate' => '0'], 'rate'],
    'nothing in the base currency' => [['minor' => 1, 'currency' => 'EUR', 'rate' => '0.01'], 'total_minor'],
    'too much in the base currency' => [['minor' => 99_999_999_999, 'currency' => 'EUR', 'rate' => '11'], 'total_minor'],
    'more than fits an integer' => [['minor' => 99_999_999_999, 'currency' => 'EUR', 'rate' => '9999999999'], 'total_minor'],
]);

it('takes a day from 2000 to a year ahead', function (string $day, bool $taken): void {
    $spend = fn (): PersonalExpense => spend($day);

    $taken
        ? expect($spend()->spent_on->toDateString())->toBe($day)
        : expect($spend)->toThrow(InvalidArgumentException::class);
})->with([['1999-12-31', false], ['2000-01-01', true], ['2027-12-17', true], ['2027-12-18', false]]);

it('stops what the table is not for before the database, without telling it', function (array $values): void {
    $draft = spentDraft(...$values);
    $log = loggedDuring(function () use ($draft): void {
        try {
            $this->editor->create($this->sam, $draft);
        } catch (InvalidArgumentException $invalidArgumentException) {
            report($invalidArgumentException);
        }
    });

    expect($log)->toContain('InvalidArgumentException')->not->toContain('Hemlig')
        ->and(PersonalExpense::query()->count())->toBe(0);
})->with([
    'no text' => [['description' => '']],
    'a long text' => [['description' => 'Hemlig'.str_repeat('ö', 95)]],
    'nothing' => [['minor' => 0]],
    'too much' => [['minor' => 100_000_000_000]],
    'no currency' => [['currency' => 'XYZ', 'rate' => '1']],
]);

it('changes what is given and leaves the rest', function (): void {
    $expense = spend(categoryId: $this->food->id);

    $this->editor->change($expense, ['description' => 'Teater']);
    $this->editor->change($expense, ['total' => Money::of(45000, 'SEK'), 'spent_on' => CarbonImmutable::parse('2027-01-02')]);

    expect(spentRow($expense))->toMatchArray(['description' => 'Teater', 'total_minor' => 45000, 'base_minor' => 45000, 'spent_on' => '2027-01-02', 'category_id' => $this->food->id]);

    $this->editor->change($expense, ['category_id' => null]);

    expect(spentRow($expense)['category_id'])->toBeNull();
});

it('goes on with the rate it has as long as that fits', function (array $changes, array $expected): void {
    PersonalHome::euro('2026-12-05', '11.50');
    PersonalHome::euro('2026-12-08', '12');
    $byHand = $changes['by_hand'] ?? false;
    unset($changes['by_hand']);
    $expense = spend(minor: 10000, currency: 'EUR', rate: $byHand ? '10' : null);
    // A new rate of the first day would show that it was asked for again.
    PersonalHome::euro('2026-12-05', '99');

    $this->editor->change($expense, $changes);

    expect(array_values(array_intersect_key(spentRow($expense), ['rate' => 1, 'rate_date' => 1, 'rate_overridden' => 1, 'base_minor' => 1])))->toBe($expected);
})->with([
    'fetched, another amount' => [fn (): array => ['total' => Money::of(20000, 'EUR')], ['11.50000000', '2026-12-05', false, 230000]],
    'fetched, sent again as none' => [['rate' => null], ['11.50000000', '2026-12-05', false, 115000]],
    'fetched, another day' => [fn (): array => ['spent_on' => CarbonImmutable::parse('2026-12-08')], ['12.00000000', '2026-12-08', false, 120000]],
    'fetched, then by hand' => [['rate' => '9'], ['9.00000000', '2026-12-05', true, 90000]],
    'by hand, another day' => [fn (): array => ['by_hand' => true, 'spent_on' => CarbonImmutable::parse('2026-12-08')], ['10.00000000', '2026-12-08', true, 100000]],
    'by hand, taken away' => [['by_hand' => true, 'rate' => null], ['99.00000000', '2026-12-05', false, 990000]],
    'by hand, another currency' => [fn (): array => ['by_hand' => true, 'total' => Money::of(20000, 'SEK')], [null, null, false, 20000]],
]);

it('works the amount out again when the expense changes while a rate is fetched', function (): void {
    PersonalHome::euro('2026-12-05', '11.50');
    $expense = spend(minor: 10000, currency: 'EUR');
    Http::fake(['*' => function (Request $request) use ($expense) {
        DB::table('personal_expenses')->where('id', $expense->id)->update(['total_minor' => 20000]);

        return Http::response('{"base":"EUR","date":"2026-12-08","rates":{"SEK":12}}');
    }]);

    $this->editor->change($expense, ['spent_on' => CarbonImmutable::parse('2026-12-08')]);

    expect(spentRow($expense))->toMatchArray(['total_minor' => 20000, 'base_minor' => 240000]);
});

it('fetches the rate before anything is locked', function (): void {
    $order = [];
    DB::listen(function ($query) use (&$order): void {
        if (str_contains($query->sql, 'for no key update')) {
            $order[] = 'lock';
        }
    });
    Http::fake(['*' => function () use (&$order) {
        $order[] = 'rate';

        return Http::response('{"base":"EUR","date":"2026-12-08","rates":{"SEK":12}}');
    }]);

    $expense = spend('2026-12-08', minor: 10000, currency: 'EUR');
    expect($order)->toBe(['rate', 'lock']);

    DB::table('exchange_rates')->delete();
    $order = [];
    $this->editor->change($expense, ['spent_on' => CarbonImmutable::parse('2026-12-09')]);
    expect($order)->toBe(['rate', 'lock']);
});

it('refuses every change in a closed month but that of the category', function (): void {
    $card = spentCard();
    $inside = spend('2026-11-05', categoryId: $this->food->id);
    $outside = spend('2026-12-05');
    closeSams('2026-11');
    $before = [spentRow($inside), spentRow($outside)];

    foreach ([
        fn (): PersonalExpense => spend('2026-11-30'),
        fn () => $this->editor->change($inside, ['spent_on' => CarbonImmutable::parse('2026-11-06')]),
        fn () => $this->editor->change($inside, ['total' => Money::of(1, 'SEK')]),
        fn () => $this->editor->change($inside, ['description' => 'Teater']),
        fn () => $this->editor->change($inside, ['card' => $card]),
        fn () => $this->editor->change($inside, ['spent_on' => CarbonImmutable::parse('2026-12-06')]),
        fn () => $this->editor->change($outside, ['spent_on' => CarbonImmutable::parse('2026-11-06')]),
        fn () => $this->editor->change($inside, ['category_id' => null, 'description' => 'Teater']),
        fn () => $this->editor->delete($inside),
    ] as $change) {
        expect($change)->toThrow(MonthIsClosed::class);
    }

    expect([spentRow($inside), spentRow($outside)])->toBe($before);

    // What is sent again as it was is no change.
    $this->editor->change($inside, ['category_id' => null, 'description' => 'Bio', 'total' => Money::of(30000, 'SEK'), 'rate' => null, 'card' => null, 'spent_on' => CarbonImmutable::parse('2026-11-05')]);
    expect(spentRow($inside)['category_id'])->toBeNull();

    $this->months->reopen($this->sam->personalMonths()->sole());
    $this->editor->delete($inside);
    expect(PersonalExpense::query()->pluck('id')->all())->toBe([$outside->id]);
});

it('changes the category alone of one in another currency in a closed month', function (?string $rate): void {
    PersonalHome::euro('2026-11-05', '11.50');
    $expense = spend('2026-11-05', minor: 10000, currency: 'EUR', rate: $rate);
    closeSams('2026-11');
    // Neither asked for again nor taken from what is stored now.
    PersonalHome::euro('2026-11-05', '99');
    $before = spentRow($expense);

    $this->editor->change($expense, ['category_id' => $this->food->id]);

    expect(array_diff_key(spentRow($expense), ['updated_at' => 1]))->toBe(array_diff_key([...$before, 'category_id' => $this->food->id], ['updated_at' => 1]));
})->with(['a fetched rate' => null, 'one typed by hand' => '10']);

it('takes a thousand expenses in a month and no more', function (): void {
    $rows = array_map(fn (): array => [...PersonalExpense::factory()->raw(['user_id' => $this->sam->id, 'spent_on' => '2026-12-31', 'base_minor' => 10000]), 'id' => Str::uuid7()->toString()], range(1, 999));
    DB::table('personal_expenses')->insert($rows);
    $january = spend('2027-01-01');
    $last = spend('2026-12-01');

    expect(ExpenseEditor::LIMIT)->toBe(1000)
        ->and(fn (): PersonalExpense => spend('2026-12-15'))->toThrow(PersonalChangeRefused::class)
        ->and(fn () => $this->editor->change($january, ['spent_on' => CarbonImmutable::parse('2026-12-15')]))->toThrow(PersonalChangeRefused::class);

    // One that is there already can be changed, and there is room for others' and in other months.
    $this->editor->change($last, ['spent_on' => CarbonImmutable::parse('2026-12-02')]);
    $this->editor->create($this->home->kim, spentDraft('2026-12-15'));
    spend('2026-11-30');
    expect(PersonalExpense::query()->count())->toBe(1003);
});

it('refuses a category that cannot be chosen, unless the expense has it already', function (): void {
    $kept = spend(categoryId: $this->food->id);
    $this->food->update(['removed_at' => now()]);
    $foreign = Category::factory()->create();

    foreach ([$this->food->id, $foreign->id, 0] as $id) {
        expect(fn (): PersonalExpense => spend(categoryId: $id))->toThrow(function (PersonalChangeRefused $refused): void {
            expect($refused->field)->toBe('category_id')
                ->and($refused->getMessage())->toBe('The category does not exist or has been removed.');
        });
    }

    $this->editor->change($kept, ['category_id' => $this->food->id, 'description' => 'Middag']);
    expect(spentRow($kept))->toMatchArray(['category_id' => $this->food->id, 'description' => 'Middag'])
        ->and(fn () => $this->editor->change($kept, ['category_id' => $foreign->id]))->toThrow(PersonalChangeRefused::class);
});

it('takes a card of ones own that is in use in the month', function (): void {
    $card = spentCard();
    resolve(DebtEditor::class)->end($card, PersonalHome::month('2027-02'));
    $loan = PersonalHome::debt($this->sam);
    $kims = PersonalHome::debt($this->home->kim, 'Kims kort', DebtKind::Card, 0, plan: PersonalHome::plan(minor: 0, way: PaymentWay::Full));

    expect(fn (): PersonalExpense => spend('2026-10-31', card: $card))->toThrow(PersonalChangeRefused::class, 'The card is not in use that month.')
        ->and(fn (): PersonalExpense => spend('2027-02-01', card: $card))->toThrow(PersonalChangeRefused::class, 'The card is not in use that month.')
        ->and(fn (): PersonalExpense => spend(card: $loan))->toThrow(PersonalChangeRefused::class)
        ->and(fn (): PersonalExpense => spend(card: $kims))->toThrow(ModelNotFoundException::class)
        ->and(PersonalExpense::query()->count())->toBe(0);

    $expense = spend('2027-01-31', card: $card);
    expect($expense->personal_debt_id)->toBe($card->id)
        ->and(fn () => $this->editor->change($expense, ['spent_on' => CarbonImmutable::parse('2027-02-01')]))->toThrow(PersonalChangeRefused::class);

    $this->editor->change($expense, ['spent_on' => CarbonImmutable::parse('2027-02-01'), 'card' => null]);
    expect(spentRow($expense))->toMatchArray(['personal_debt_id' => null, 'spent_on' => '2027-02-01']);
});

it('answers one that is gone, for a change and a delete', function (): void {
    $expense = spend();
    $this->editor->delete($expense);

    expect(fn () => $this->editor->change($expense, ['description' => 'Teater']))->toThrow(ModelNotFoundException::class)
        ->and(fn () => $this->editor->delete($expense))->toThrow(ModelNotFoundException::class);
});

it('leaves nothing in the history of the household', function (): void {
    $audits = Audit::query()->count();
    $card = spentCard();
    $expense = spend(card: $card, categoryId: $this->food->id);
    $this->editor->change($expense, ['description' => 'Teater', 'card' => null]);
    $this->editor->delete($expense);

    expect(Audit::query()->count())->toBe($audits);
});

it('goes with its owner, cards and marks included', function (): void {
    $card = PersonalHome::debt($this->home->kim, 'Kortet', DebtKind::Card, 0, plan: PersonalHome::plan(minor: 0, way: PaymentWay::Full));
    $this->editor->create($this->home->kim, spentDraft(categoryId: $this->food->id, card: $card));
    CardMark::factory()->create(['user_id' => $this->home->kim->id, 'personal_debt_id' => $card->id]);
    spend();

    $this->home->kim->delete();
    DB::statement('SET CONSTRAINTS ALL IMMEDIATE');

    expect(PersonalExpense::query()->pluck('user_id')->all())->toBe([$this->sam->id])->and(CardMark::query()->count())->toBe(0);
});

it('keeps in the database what the rules say', function (array $values, string $constraint): void {
    $expense = spend();

    expect(fn () => DB::transaction(fn () => DB::table('personal_expenses')->where('id', $expense->id)->update($values)))->toThrow(QueryException::class, $constraint);
})->with([
    [['description' => ''], 'personal_expenses_description_not_empty'],
    [['total_minor' => 0], 'personal_expenses_amounts_positive'],
    [['base_minor' => 0], 'personal_expenses_amounts_positive'],
    [['rate' => '1'], 'personal_expenses_rate_complete'],
    [['rate_overridden' => true], 'personal_expenses_override_with_rate'],
]);

it('tells a refusal in Swedish', function (string $refusal, string $swedish): void {
    app()->setLocale('sv');

    expect(PersonalChangeRefused::{$refusal}()->getMessage())->toBe($swedish);
})->with([
    ['expenseRateUnavailable', 'Det går inte att hämta någon växelkurs just nu. Ange en kurs själv eller försök igen senare.'],
    ['rateNotUsable', 'Kursen ska vara ett tal över noll.'],
    ['rateForBaseCurrency', 'En kurs kan inte anges för ett belopp i basvalutan.'],
    ['expenseTooSmall', 'Beloppet blir noll i hushållets valuta.'],
    ['expenseTooLarge', 'Beloppet är för stort i hushållets valuta.'],
    ['tooManyExpenses', 'Du kan ha högst 1 000 utgifter i en månad.'],
    ['cardNotInUse', 'Kortet används inte den månaden. Välj ett annat kort eller inget.'],
    ['cardHasPurchases', 'Kortet har köp som är markerade med det, så det kan inte tas bort. Avsluta det i stället.'],
    ['cardEndsBeforePurchase', 'Kortet kan inte avslutas från den månaden: det finns köp som är markerade med det då eller senare.'],
    ['categoryOfLine', 'Raden hör till en betalning eller en skuld. Välj kategorin där.'],
    ['onlyOwnExpensesAreShared', 'Bara en utgift som du själv har betalat kan göras gemensam.'],
]);
