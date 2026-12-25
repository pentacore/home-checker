<?php

declare(strict_types=1);

use App\Audit\Audit;
use App\Categories\Category;
use App\Categories\CategoryEditor;
use App\Categories\DefaultCategories;
use App\Costs\Exceptions\MonthIsClosed;
use App\Households\Household;
use App\Ledger\LedgerEntry;
use App\Models\User;
use App\Money\Money;
use App\Personal\Debts\DebtDraft;
use App\Personal\Debts\DebtEditor;
use App\Personal\Debts\DebtKind;
use App\Personal\Debts\DebtRate;
use App\Personal\Debts\PersonalDebt;
use App\Personal\Exceptions\PersonalChangeRefused;
use App\Personal\Expenses\CardMark;
use App\Personal\Expenses\PersonalExpense;
use App\Personal\PaymentDirection;
use App\Personal\PaymentEditor;
use App\Personal\PaymentInterval;
use App\Personal\PaymentPrice;
use App\Personal\PersonalLineView;
use App\Personal\PersonalMonth;
use App\Personal\PersonalMonthEditor;
use App\Personal\PersonalMonthLine;
use App\Personal\PersonalMonths;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\PersonalHome;

beforeEach(function (): void {
    $this->travelTo('2026-12-17 10:00:00');

    $this->home = PersonalHome::make();
    $this->sam = $this->home->sam;
    DefaultCategories::seed($this->home->household);
    $this->categories = $this->home->household->categories()->pluck('id', 'name')->all();
    $this->payments = resolve(PaymentEditor::class);
    $this->debts = resolve(DebtEditor::class);
    $this->months = resolve(PersonalMonthEditor::class);
});

function labelledDebt(mixed ...$category): PersonalDebt
{
    $month = PersonalHome::month('2026-12');

    return test()->debts->create(test()->sam, new DebtDraft('Lån', DebtKind::Loan, Money::of(100000, 'SEK'), $month, new DebtRate($month, '0', 0), PersonalHome::plan(minor: 10000), null, false, ...$category));
}

/**
 * The categories of the lines in a month as it is shown, by name.
 *
 * @return array<string, int|null>
 */
function lineCategories(string $month = '2026-12'): array
{
    return collect(PersonalMonths::showOrFail(test()->sam, PersonalHome::month($month))->lines)->mapWithKeys(fn (PersonalLineView $line): array => [$line->name => $line->categoryId])->all();
}

function categoryRefused(Closure $change): void
{
    expect($change)->toThrow(function (PersonalChangeRefused $refused): void {
        expect($refused->field)->toBe('category_id');
    });
}

it('gives a payment a category, and changes it alone', function (): void {
    $payment = $this->payments->create($this->sam, 'Gym', PaymentDirection::Out, new PaymentPrice(PersonalHome::month('2026-12'), Money::of(30000, 'SEK'), PaymentInterval::Month), null, false, null, $this->categories['Hälsa']);
    expect($payment->category_id)->toBe($this->categories['Hälsa']);

    $this->payments->change($payment, ['name' => 'Gymmet']);
    expect($payment->fresh()?->category_id)->toBe($this->categories['Hälsa']);

    $this->payments->change($payment, ['category_id' => $this->categories['Nöjen']]);
    expect($payment->fresh()?->only(['name', 'category_id']))->toBe(['name' => 'Gymmet', 'category_id' => $this->categories['Nöjen']]);

    $this->payments->change($payment, ['category_id' => null]);
    expect($payment->fresh()?->category_id)->toBeNull()
        ->and(PersonalHome::payment($this->sam, 'Mobil', 100)->category_id)->toBeNull();
});

it('refuses a category that cannot be chosen, unless it is there already', function (): void {
    $payment = PersonalHome::payment($this->sam, 'Gym', 30000);
    $debt = labelledDebt();
    $line = $this->months->addLine($this->months->open($this->sam, PersonalHome::month('2026-12')), 'Present', PaymentDirection::Out, Money::of(100, 'SEK'), null, $this->categories['Mat']);
    $this->payments->change($payment, ['category_id' => $this->categories['Mat']]);
    $this->debts->change($debt, ['category_id' => $this->categories['Mat']]);
    resolve(CategoryEditor::class)->remove(Category::query()->findOrFail($this->categories['Mat']));

    foreach ([
        fn (int $id) => $this->payments->change($payment, ['name' => 'Ny', 'category_id' => $id]),
        fn (int $id) => $this->debts->change($debt, ['name' => 'Ny', 'category_id' => $id]),
        fn (int $id) => $this->months->changeLine($line, ['note' => 'Ny', 'category_id' => $id]),
    ] as $change) {
        $change($this->categories['Mat']);
        categoryRefused(fn () => $change(Category::factory()->create()->id));
    }

    categoryRefused(fn (): PersonalDebt => labelledDebt(categoryId: $this->categories['Mat'], choosesCategory: true));
    categoryRefused(fn () => $this->months->addLine($line->month, 'Present', PaymentDirection::Out, Money::of(100, 'SEK'), null, $this->categories['Mat']));
    categoryRefused(fn () => $this->payments->create($this->sam, 'Gym', PaymentDirection::Out, new PaymentPrice(PersonalHome::month('2026-12'), Money::of(30000, 'SEK'), PaymentInterval::Month), null, false, null, $this->categories['Mat']));
});

it('gives a new debt the category of debts, whatever it is called', function (): void {
    $category = Category::query()->findOrFail($this->categories['Skulder']);
    resolve(CategoryEditor::class)->rename($category, 'Lån och kort');
    expect(labelledDebt()->category_id)->toBe($category->id)
        ->and(labelledDebt(categoryId: $this->categories['Boende'], choosesCategory: true)->category_id)->toBe($this->categories['Boende'])
        ->and(labelledDebt(categoryId: null, choosesCategory: true)->category_id)->toBeNull();

    resolve(CategoryEditor::class)->remove($category);
    expect(labelledDebt()->category_id)->toBeNull();
});

it('takes no category of a debt that is not said to be chosen', function (): void {
    expect(fn (): PersonalDebt => labelledDebt(categoryId: $this->categories['Boende']))->toThrow(InvalidArgumentException::class)
        ->and(PersonalDebt::query()->count())->toBe(0);
});

it('changes the category of a debt and leaves it when it is not mentioned', function (): void {
    $debt = labelledDebt();
    $this->debts->change($debt, ['name' => 'Lånet']);
    expect($debt->fresh()?->category_id)->toBe($this->categories['Skulder']);
    $this->debts->change($debt, ['category_id' => null]);
    expect($debt->fresh()?->only(['name', 'category_id']))->toBe(['name' => 'Lånet', 'category_id' => null]);
});

it('shows on a line the category its payment or debt has today, in every kind of month', function (): void {
    $payment = PersonalHome::payment($this->sam, 'Gym', 30000);
    $debt = labelledDebt();
    expect(lineCategories())->toBe(['Gym' => null, 'Lån' => $this->categories['Skulder']]);

    $month = $this->months->open($this->sam, PersonalHome::month('2026-12'));
    $this->months->addLine($month, 'Present', PaymentDirection::Out, Money::of(100, 'SEK'), null, $this->categories['Övrigt']);
    $this->payments->change($payment, ['category_id' => $this->categories['Hälsa']]);
    $expected = ['Gym' => $this->categories['Hälsa'], 'Lån' => $this->categories['Skulder'], 'Present' => $this->categories['Övrigt']];
    expect(lineCategories())->toBe($expected);

    $this->months->close($month, true);
    expect(lineCategories())->toBe($expected);

    $this->debts->change($debt, ['category_id' => null]);
    expect(lineCategories())->toBe([...$expected, 'Lån' => null]);
});

it('changes the category of a line of its own alone in a closed month, and nothing else', function (): void {
    $month = $this->months->open($this->sam, PersonalHome::month('2026-12'));
    $line = $this->months->addLine($month, 'Present', PaymentDirection::Out, Money::of(100, 'SEK'), 'Till Alex');
    $this->months->close($month, true);
    $frozen = $month->fresh()?->toArray();

    $this->months->changeLine($line, ['category_id' => $this->categories['Mat']]);

    expect($line->fresh()?->only(['category_id', 'note', 'actual_minor', 'base_minor']))->toBe(['category_id' => $this->categories['Mat'], 'note' => 'Till Alex', 'actual_minor' => null, 'base_minor' => 100])
        ->and($month->fresh()?->toArray())->toBe($frozen)
        ->and(fn () => $this->months->changeLine($line, ['category_id' => null, 'note' => 'Till Kim']))->toThrow(MonthIsClosed::class)
        ->and($line->fresh()?->category_id)->toBe($this->categories['Mat']);

    $this->months->changeLine($line, ['category_id' => null]);
    expect($line->fresh()?->category_id)->toBeNull();
});

it('gives no category to the line of a payment or a debt', function (): void {
    PersonalHome::payment($this->sam, 'Gym', 30000);
    labelledDebt();
    $lines = $this->months->open($this->sam, PersonalHome::month('2026-12'))->lines()->get();
    expect($lines)->toHaveCount(2);

    foreach ($lines as $line) {
        categoryRefused(fn () => $this->months->changeLine($line, ['category_id' => $this->categories['Mat'], 'note' => 'Ny']));
        $this->months->changeLine($line, ['category_id' => null]);

        expect(fn () => DB::transaction(fn () => DB::table('personal_month_lines')->where('id', $line->id)->update(['category_id' => $this->categories['Mat']])))
            ->toThrow(QueryException::class, 'personal_month_lines_own_category_only');
    }

    expect(PersonalMonthLine::query()->whereNotNull('note')->count())->toBe(0);
});

it('tells the history of the household nothing', function (): void {
    $audits = Audit::query()->count();
    $payment = PersonalHome::payment($this->sam, 'Gym', 30000);
    $this->payments->change($payment, ['category_id' => $this->categories['Mat']]);
    $this->debts->change(labelledDebt(), ['category_id' => $this->categories['Mat']]);

    expect(Audit::query()->count())->toBe($audits);
});

it('does not keep a household from being deleted', function (): void {
    // Without a trail, which would keep the household.
    [$id, $sam] = Household::withoutEvents(function (): array {
        $household = Household::factory()->create();

        return [$household->id, User::factory()->create(['household_id' => $household->id])];
    });
    $category = DB::table('categories')->insertGetId(['household_id' => $id, 'name' => 'Mat']);
    $debt = PersonalDebt::factory()->for($sam)->create(['kind' => DebtKind::Card, 'category_id' => $category]);
    $expense = PersonalExpense::factory()->for($sam)->create(['category_id' => $category, 'personal_debt_id' => $debt->id]);
    $entry = LedgerEntry::withoutEvents(fn (): LedgerEntry => LedgerEntry::factory()->create(['household_id' => $id, 'payer_id' => $sam->id]));
    CardMark::factory()->create(['user_id' => $sam->id, 'ledger_entry_id' => $entry->id, 'personal_debt_id' => $debt->id]);

    DB::table('households')->where('id', $id)->delete();
    DB::statement('SET CONSTRAINTS ALL IMMEDIATE');

    expect($expense->fresh()?->category_id)->toBeNull()
        ->and($debt->fresh())->not->toBeNull()
        ->and(CardMark::query()->count())->toBe(0);
});

it('upgrades a database with rows, down and up again, and changes nothing but the category of debts', function (): void {
    $migration = require database_path('migrations/2026_12_28_110000_create_personal_expenses_tables.php');
    PersonalHome::payment($this->sam, 'Gym', 30000);
    labelledDebt();
    $kims = PersonalHome::debt($this->home->kim);
    $other = PersonalHome::make();
    $theirs = PersonalHome::debt($other->sam);
    DefaultCategories::seed($other->household);
    $month = $this->months->open($this->sam, PersonalHome::month('2026-12'));
    $line = $this->months->addLine($month, 'Present', PaymentDirection::Out, Money::of(100, 'SEK'), null, $this->categories['Mat']);
    $this->months->close($month, true);
    $this->months->open($this->home->kim, PersonalHome::month('2026-12'));
    PersonalExpense::factory()->for($this->sam)->create();

    // What the commits would have checked.
    DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
    $rows = fn (): array => collect(Schema::getTableListing(schemaQualified: false))->diff(['personal_expenses', 'personal_card_marks'])->sort()->mapWithKeys(fn (string $table): array => [
        $table => DB::table($table)->get()->map(fn (object $row): array => str_starts_with($table, 'personal_') ? array_diff_key((array) $row, ['category_id' => true]) : (array) $row)
            ->sortBy(fn (array $row): string => (string) json_encode($row))->values()->all(),
    ])->all();
    $before = $rows();

    $migration->down();
    expect(Schema::hasTable('personal_expenses'))->toBeFalse()
        ->and(Schema::hasTable('personal_card_marks'))->toBeFalse()
        ->and(Schema::hasColumn('personal_debts', 'category_id'))->toBeFalse()
        ->and($rows())->toEqual($before);

    $migration->up();
    $migration->down();
    $migration->up();

    $key = fn (Household $household): int => $household->categories()->where('key', DefaultCategories::DEBTS)->sole()->id;
    expect($rows())->toEqual($before)
        ->and(PersonalDebt::query()->where('user_id', $this->sam->id)->pluck('category_id')->all())->toBe([$this->categories['Skulder']])
        ->and($kims->fresh()?->category_id)->toBe($key($this->home->household))
        ->and($theirs->fresh()?->category_id)->toBe($key($other->household))
        ->and($line->fresh()?->category_id)->toBeNull()
        ->and(DB::table('personal_payments')->whereNotNull('category_id')->count())->toBe(0)
        ->and(PersonalExpense::query()->count())->toBe(0)
        ->and(PersonalMonth::query()->count())->toBe(2);
});
