<?php

declare(strict_types=1);

use App\Costs\LineConverter;
use App\Money\CurrencyMismatch;
use App\Money\Money;
use App\Personal\Debts\DebtDraft;
use App\Personal\Debts\DebtEditor;
use App\Personal\Debts\DebtForecasts;
use App\Personal\Debts\DebtKind;
use App\Personal\Debts\DebtLoan;
use App\Personal\Debts\DebtMoves;
use App\Personal\Debts\DebtRate;
use App\Personal\Debts\LoanDraft;
use App\Personal\Debts\LoanEditor;
use App\Personal\Debts\OlderBalance;
use App\Personal\Debts\OlderBalances;
use App\Personal\Debts\PersonalDebt;
use App\Personal\Debts\PersonalDebtBalance;
use App\Personal\Exceptions\PersonalChangeRefused;
use App\Personal\PersonalMonth;
use App\Personal\PersonalMonthEditor;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Support\PersonalHome;

/*
 * Billånet is 20 000 at 12 % from December 2026. Samlingslånet is Lån A, 40 000, and Lån B, 15 000, from January 2027.
 */
beforeEach(function (): void {
    $this->travelTo('2027-01-17 10:00:00');

    $this->home = PersonalHome::make();
    $this->sam = $this->home->sam;
    $this->debts = resolve(DebtEditor::class);
    $this->loans = resolve(LoanEditor::class);
    $this->older = resolve(OlderBalances::class);
});

const NEW_HAS_NO_OLDER = 'The debt is marked as new, so it has no older balances.';
const OLDER_IS_NOT_NEW = 'Older balances are entered, so it cannot be a new debt.';
const NOTHING_BORROWED_HERE = 'New borrowing cannot be entered on a card';

function historyLoan(string $name = 'Lån A', bool $cameWithMove = false, bool $isNew = false): LoanDraft
{
    return new LoanDraft($name, wholeMoney(40000), '14', 90000, $cameWithMove, $isNew);
}

function wholeMoney(int $kronor, string $currency = 'SEK'): Money
{
    return Money::of($kronor * 100, $currency);
}

function historyLoanOf(PersonalDebt $debt, string $name = 'Lån A'): DebtLoan
{
    return $debt->loans()->where('name', $name)->sole();
}

/**
 * @return array<string, int>
 */
function olderOf(PersonalDebt $debt): array
{
    return $debt->olderBalances()->get()->mapWithKeys(fn (OlderBalance $balance): array => [$balance->month->format('Y-m') => $balance->balance_minor])->all();
}

/**
 * What was borrowed with each balance of a debt or a loan.
 *
 * @return array<string, int>
 */
function borrowedOn(PersonalDebt|DebtLoan $entered): array
{
    return $entered->balances()->get()->mapWithKeys(fn ($balance): array => [$balance->month->format('Y-m') => $balance->borrowed_minor])->all();
}

/**
 * Every row of the tables, whole.
 *
 * @return array<string, list<array<string, mixed>>>
 */
function historyRows(string ...$tables): array
{
    return array_combine($tables, array_map(fn (string $table): array => DB::table($table)->orderBy('id')->get()->map(fn (stdClass $row): array => (array) $row)->all(), $tables));
}

it('stores whether a debt or a loan is new', function (): void {
    $month = PersonalHome::month('2027-01');
    $draft = fn (string $name, bool ...$isNew): DebtDraft => new DebtDraft($name, DebtKind::Loan, wholeMoney(20000), $month, new DebtRate($month, '12', 0), PersonalHome::plan('2027-01'), null, false, ...$isNew);
    $new = $this->debts->create($this->sam, $draft('Billånet', isNew: true));
    $old = $this->debts->create($this->sam, $draft('Privatlån'));
    $collected = PersonalHome::collected($this->sam, [historyLoan(isNew: true), historyLoan('Lån B')]);
    $this->loans->add($collected, PersonalHome::month('2027-02'), [historyLoan('Lån C', isNew: true)]);

    expect([$new->fresh()?->is_new, $old->fresh()?->is_new, $collected->fresh()?->is_new])->toBe([true, false, false])
        ->and($collected->loans()->pluck('is_new', 'name')->all())->toBe(['Lån A' => true, 'Lån B' => false, 'Lån C' => true]);
});

it('changes whether a debt or a loan is new, also when it is paid and closed', function (): void {
    $debt = PersonalHome::debt($this->sam, 'Billånet');
    $collected = PersonalHome::collected($this->sam);
    $loan = historyLoanOf($collected);
    $months = resolve(PersonalMonthEditor::class);
    $months->close($months->open($this->sam, PersonalHome::month('2027-01')), true);

    foreach ([true, true, false] as $isNew) {
        $this->debts->change($debt, ['is_new' => $isNew]);
        $this->loans->mark($loan, $isNew);

        expect([$debt->fresh()?->is_new, $loan->fresh()?->is_new])->toBe([$isNew, $isNew]);
    }

    // What is left out stays.
    $this->debts->change($debt, ['is_new' => true]);
    $this->debts->change($debt, ['name' => 'Bilen']);
    expect($debt->fresh()?->only(['name', 'is_new']))->toBe(['name' => 'Bilen', 'is_new' => true])
        ->and(historyLoanOf($collected, 'Lån B')->is_new)->toBeFalse();
});

it('tells of each loan and not of the collected debt whether it is new', function (): void {
    $collected = PersonalHome::collected($this->sam);
    $this->debts->change($collected, ['is_new' => false]);

    expect(fn () => $this->debts->change($collected, ['is_new' => true, 'name' => 'Lånen']))->toThrow(PersonalChangeRefused::class, 'Say for each loan whether it is new.')
        ->and($collected->fresh()?->only(['name', 'is_new']))->toBe(['name' => 'Samlingslånet', 'is_new' => false]);
});

it('never takes a loan that came with a move as new', function (): void {
    $debt = PersonalHome::debt($this->sam, 'Billånet');
    $refusal = 'The loan was part of a debt that was moved here, so it cannot be new.';

    expect(fn (): PersonalDebt => PersonalHome::collected($this->sam, [historyLoan(cameWithMove: true, isNew: true)], moves: [$debt]))->toThrow(PersonalChangeRefused::class, $refusal);

    $collected = PersonalHome::collected($this->sam, [historyLoan(cameWithMove: true), historyLoan('Lån B')], moves: [$debt]);
    $other = PersonalHome::debt($this->sam);
    expect(fn () => $this->loans->mark(historyLoanOf($collected), true))->toThrow(PersonalChangeRefused::class, $refusal)
        ->and(fn (): array => $this->loans->add($collected, PersonalHome::month('2027-02'), [historyLoan('Lån C', cameWithMove: true, isNew: true)], [$other]))->toThrow(PersonalChangeRefused::class, $refusal)
        ->and($collected->loans()->pluck('is_new', 'name')->all())->toBe(['Lån A' => false, 'Lån B' => false]);
});

it('stores what was borrowed with a balance, until another balance takes its place', function (): void {
    $debt = PersonalHome::debt($this->sam, 'Billånet');
    $february = PersonalHome::month('2027-02');

    expect($this->debts->setBalance($debt, $february, wholeMoney(25000), wholeMoney(25000))->borrowed_minor)->toBe(2500000)
        ->and($this->debts->setBalance($debt, $february, wholeMoney(24000), wholeMoney(3000))->borrowed_minor)->toBe(300000)
        ->and(borrowedOn($debt))->toBe(['2026-12' => 0, '2027-02' => 300000]);

    $this->debts->setBalance($debt, $february, wholeMoney(24000));
    expect(borrowedOn($debt))->toBe(['2026-12' => 0, '2027-02' => 0]);
});

it('stores what was borrowed on each loan, until another balance takes its place', function (): void {
    $debt = PersonalHome::collected($this->sam);
    [$a, $b] = [historyLoanOf($debt), historyLoanOf($debt, 'Lån B')];
    $february = PersonalHome::month('2027-02');

    $this->loans->setBalances($debt, $february, [$a->id => wholeMoney(45000), $b->id => wholeMoney(15000)], [$a->id => wholeMoney(5000)]);
    expect([borrowedOn($a), borrowedOn($b)])->toBe([['2027-01' => 0, '2027-02' => 500000], ['2027-01' => 0, '2027-02' => 0]]);

    // The loan left out keeps its own.
    $this->loans->setBalances($debt, $february, [$b->id => wholeMoney(16000)], [$b->id => wholeMoney(1000)]);
    expect([borrowedOn($a), borrowedOn($b)])->toBe([['2027-01' => 0, '2027-02' => 500000], ['2027-01' => 0, '2027-02' => 100000]]);

    $this->loans->setBalances($debt, $february, [$a->id => wholeMoney(45000)]);
    expect([borrowedOn($a), borrowedOn($b)])->toBe([['2027-01' => 0, '2027-02' => 0], ['2027-01' => 0, '2027-02' => 100000]]);
});

it('refuses borrowing where there can be none', function (Closure $write): void {
    $debt = PersonalHome::debt($this->sam, 'Billånet');
    $card = PersonalHome::debt($this->sam, 'Kreditkort', DebtKind::Card);
    $collected = PersonalHome::collected($this->sam);
    $tables = ['personal_debt_balances', 'personal_debt_loan_balances', 'personal_month_lines'];
    $before = historyRows(...$tables);

    expect(fn () => $write($debt, $card, $collected))->toThrow(PersonalChangeRefused::class, NOTHING_BORROWED_HERE)
        ->and(historyRows(...$tables))->toBe($before);
})->with([
    'on a card' => [fn (PersonalDebt $debt, PersonalDebt $card): PersonalDebtBalance => test()->debts->setBalance($card, PersonalHome::month('2027-02'), wholeMoney(25000), wholeMoney(100))],
    'with the first balance' => [fn (PersonalDebt $debt): PersonalDebtBalance => test()->debts->setBalance($debt, PersonalHome::month('2026-12'), wholeMoney(25000), wholeMoney(100))],
    'more than the balance' => [fn (PersonalDebt $debt): PersonalDebtBalance => test()->debts->setBalance($debt, PersonalHome::month('2027-02'), wholeMoney(100), Money::of(10001, 'SEK'))],
    'with the first balance of a loan' => [fn (PersonalDebt $debt, PersonalDebt $card, PersonalDebt $collected): bool => test()->loans->setBalances($collected, PersonalHome::month('2027-01'), [historyLoanOf($collected)->id => wholeMoney(25000)], [historyLoanOf($collected)->id => wholeMoney(100)])],
    'more than the balance of the second loan' => [fn (PersonalDebt $debt, PersonalDebt $card, PersonalDebt $collected): bool => test()->loans->setBalances(
        $collected,
        PersonalHome::month('2027-02'),
        [historyLoanOf($collected)->id => wholeMoney(25000), historyLoanOf($collected, 'Lån B')->id => wholeMoney(100)],
        [historyLoanOf($collected)->id => wholeMoney(100), historyLoanOf($collected, 'Lån B')->id => wholeMoney(101)],
    )],
]);

it('takes nothing borrowed as nothing, wherever a balance can be entered', function (): void {
    $debt = PersonalHome::debt($this->sam, 'Billånet');
    $card = PersonalHome::debt($this->sam, 'Kreditkort', DebtKind::Card);
    $this->debts->setBalance($debt, PersonalHome::month('2026-12'), wholeMoney(21000), wholeMoney(0));
    $this->debts->setBalance($card, PersonalHome::month('2027-01'), wholeMoney(3000), wholeMoney(0));

    expect([borrowedOn($debt), borrowedOn($card)])->toBe([['2026-12' => 0], ['2026-12' => 0, '2027-01' => 0]]);
});

it('replaces the first balance of a new debt, which stays new', function (): void {
    $debt = PersonalHome::debt($this->sam, 'Billånet');
    $this->debts->change($debt, ['is_new' => true]);
    $this->debts->setBalance($debt, PersonalHome::month('2026-12'), wholeMoney(21000));

    expect(fn (): PersonalDebtBalance => $this->debts->setBalance($debt, PersonalHome::month('2026-12'), wholeMoney(22000), wholeMoney(1000)))->toThrow(PersonalChangeRefused::class, NOTHING_BORROWED_HERE)
        ->and($debt->fresh()?->is_new)->toBeTrue()
        ->and($debt->balances()->sole()->balance_minor)->toBe(2100000);
});

it('has nothing borrowed on a balance that becomes the first', function (): void {
    $debt = PersonalHome::debt($this->sam, 'Billånet');
    $this->debts->setBalance($debt, PersonalHome::month('2027-01'), wholeMoney(25000), wholeMoney(5000));
    $this->debts->setBalance($debt, PersonalHome::month('2027-02'), wholeMoney(26000), wholeMoney(2000));
    $this->debts->removeBalance($debt->balances()->firstOrFail());

    expect(borrowedOn($debt))->toBe(['2027-01' => 0, '2027-02' => 200000]);
});

it('stops amounts that are not for the balance', function (): void {
    $debt = PersonalHome::debt($this->sam, 'Billånet');
    $collected = PersonalHome::collected($this->sam);
    [$a, $b] = [historyLoanOf($collected)->id, historyLoanOf($collected, 'Lån B')->id];
    $february = PersonalHome::month('2027-02');

    expect(fn (): PersonalDebtBalance => $this->debts->setBalance($debt, $february, wholeMoney(25000), wholeMoney(100, 'EUR')))->toThrow(CurrencyMismatch::class)
        ->and(fn (): bool => $this->loans->setBalances($collected, $february, [$a => wholeMoney(25000)], [$a => wholeMoney(100, 'EUR')]))->toThrow(CurrencyMismatch::class)
        ->and(fn (): PersonalDebtBalance => $this->debts->setBalance($debt, $february, wholeMoney(25000), wholeMoney(-1)))->toThrow(InvalidArgumentException::class, 'The amount is below zero or too large.')
        ->and(fn (): bool => $this->loans->setBalances($collected, $february, [$a => wholeMoney(25000)], [$a => wholeMoney(-1)]))->toThrow(InvalidArgumentException::class, 'The amount is below zero or too large.')
        ->and(fn (): bool => $this->loans->setBalances($collected, $february, [$a => wholeMoney(25000)], [$b => wholeMoney(1)]))->toThrow(InvalidArgumentException::class, 'What is borrowed is part of a balance.')
        ->and($debt->balances()->count())->toBe(1)
        ->and(historyLoanOf($collected)->balances()->count())->toBe(1);
});

it('stores older balances in place of those of the same month', function (): void {
    $debt = PersonalHome::debt($this->sam, 'Billånet');
    $this->older->put($debt, ['2026-06' => wholeMoney(24000), '2026-01' => wholeMoney(28000)]);
    $id = $debt->olderBalances()->firstOrFail()->id;
    $this->older->put($debt, ['2026-01' => wholeMoney(27000), '2026-11' => wholeMoney(0)]);

    expect(olderOf($debt))->toBe(['2026-01' => 2700000, '2026-06' => 2400000, '2026-11' => 0])
        ->and($debt->olderBalances()->firstOrFail()->id)->toBe($id)
        ->and(Str::isUuid($id, 7))->toBeTrue();

    $this->older->remove($debt->olderBalances()->firstOrFail());
    expect(olderOf($debt))->toBe(['2026-06' => 2400000, '2026-11' => 0]);
});

it('takes older balances from ten years back up to the month before the debt', function (): void {
    $debt = PersonalHome::debt($this->sam, 'Billånet');
    $this->older->put($debt, ['2017-01' => wholeMoney(1), '2026-11' => wholeMoney(2)]);

    expect(OlderBalances::MOST_MONTHS_BACK)->toBe(120)
        ->and(olderOf($debt))->toBe(['2017-01' => 100, '2026-11' => 200]);

    // By the first month of the debt, not by its first balance: that can be entered again.
    $this->debts->setBalance($debt, PersonalHome::month('2027-01'), wholeMoney(19000));
    $this->debts->removeBalance($debt->balances()->firstOrFail());

    expect(fn () => $this->older->put($debt, ['2026-12' => wholeMoney(1)]))->toThrow(PersonalChangeRefused::class, 'before the first month of the debt');
});

it('stores all older balances or none', function (string $month, Closure $amount, string $exception, string $message): void {
    $debt = PersonalHome::debt($this->sam, 'Billånet');
    $this->older->put($debt, ['2026-06' => wholeMoney(24000)]);

    expect(fn () => $this->older->put($debt, ['2026-05' => wholeMoney(25000), '2026-06' => wholeMoney(23000), $month => $amount()]))->toThrow($exception, $message)
        ->and(olderOf($debt))->toBe(['2026-06' => 2400000]);
})->with([
    'the first month of the debt' => ['2026-12', fn (): Money => wholeMoney(1), PersonalChangeRefused::class, 'An older balance must be from a month before the first month of the debt.'],
    'a later month' => ['2027-03', fn (): Money => wholeMoney(1), PersonalChangeRefused::class, 'An older balance must be from a month before the first month of the debt.'],
    'more than ten years back' => ['2016-12', fn (): Money => wholeMoney(1), PersonalChangeRefused::class, 'An older balance can be from at most 10 years back.'],
    'another currency' => ['2026-07', fn (): Money => wholeMoney(1, 'EUR'), CurrencyMismatch::class, ''],
    'below zero' => ['2026-07', fn (): Money => wholeMoney(-1), InvalidArgumentException::class, 'The amount is below zero or too large.'],
    'too large' => ['2026-07', fn (): Money => Money::of(LineConverter::MAX_BASE_MINOR + 1, 'SEK'), InvalidArgumentException::class, 'The amount is below zero or too large.'],
    'no month' => ['2026-13', fn (): Money => wholeMoney(1), InvalidArgumentException::class, 'is not a month'],
]);

it('has either older balances or a new debt', function (): void {
    $debt = PersonalHome::debt($this->sam, 'Billånet');
    $this->older->put($debt, ['2026-06' => wholeMoney(24000)]);

    expect(fn () => $this->debts->change($debt, ['is_new' => true, 'name' => 'Bilen']))->toThrow(PersonalChangeRefused::class, OLDER_IS_NOT_NEW)
        ->and($debt->fresh()?->only(['name', 'is_new']))->toBe(['name' => 'Billånet', 'is_new' => false]);

    $this->older->remove($debt->olderBalances()->sole());
    $this->debts->change($debt, ['is_new' => true]);

    expect(fn () => $this->older->put($debt, ['2026-06' => wholeMoney(24000)]))->toThrow(PersonalChangeRefused::class, NEW_HAS_NO_OLDER)
        ->and(olderOf($debt))->toBe([]);

    $this->debts->change($debt, ['is_new' => false]);
    $this->older->put($debt, ['2026-06' => wholeMoney(24000)]);
    expect(olderOf($debt))->toBe(['2026-06' => 2400000]);
});

it('has either older balances or new loans that the debt began with', function (): void {
    $debt = PersonalHome::collected($this->sam);
    [$a, $b] = [historyLoanOf($debt), historyLoanOf($debt, 'Lån B')];
    $this->older->put($debt, ['2026-06' => wholeMoney(60000)]);

    // They are the sum of both loans, so neither can be new.
    foreach ([$a, $b] as $loan) {
        expect(fn () => $this->loans->mark($loan, true))->toThrow(PersonalChangeRefused::class, OLDER_IS_NOT_NEW);
    }

    // One that is added later was never in them.
    [$later] = $this->loans->add($debt, PersonalHome::month('2027-02'), [historyLoan('Lån C')]);
    $this->loans->mark($later, true);
    expect($debt->loans()->pluck('is_new', 'name')->all())->toBe(['Lån A' => false, 'Lån B' => false, 'Lån C' => true]);

    $this->older->remove($debt->olderBalances()->sole());
    $this->loans->mark($a, true);
    // What was owed on the other one can still be entered.
    $this->older->put($debt, ['2026-06' => wholeMoney(16000)]);
    $this->older->remove($debt->olderBalances()->sole());

    $this->loans->mark($b, true);
    $this->loans->mark($later, false);

    expect(fn () => $this->older->put($debt, ['2026-06' => wholeMoney(16000)]))->toThrow(PersonalChangeRefused::class, NEW_HAS_NO_OLDER);

    $this->loans->mark($b, false);
    $this->older->put($debt, ['2026-06' => wholeMoney(16000)]);
    expect(olderOf($debt))->toBe(['2026-06' => 1600000]);
});

it('takes older balances on a moved debt, and on a collected one for the loans that did not come with it', function (): void {
    $debt = PersonalHome::debt($this->sam, 'Billånet');
    $this->older->put($debt, ['2026-06' => wholeMoney(24000)]);
    $moved = PersonalHome::collected($this->sam, [historyLoan(cameWithMove: true)], moves: [$debt]);
    $this->loans->add($moved, PersonalHome::month('2027-02'), [historyLoan('Lån B')]);
    $mixed = PersonalHome::collected($this->sam, [historyLoan(cameWithMove: true), historyLoan('Lån B')], moves: [PersonalHome::debt($this->sam)]);

    $this->older->put($debt->refresh(), ['2026-07' => wholeMoney(23000)]);
    $this->older->put($mixed, ['2026-06' => wholeMoney(41000)]);

    expect($debt->isMoved())->toBeTrue()
        ->and(olderOf($debt))->toBe(['2026-06' => 2400000, '2026-07' => 2300000])
        ->and(olderOf($mixed))->toBe(['2026-06' => 4100000])
        ->and(fn () => $this->older->put($moved, ['2026-06' => wholeMoney(24000)]))->toThrow(PersonalChangeRefused::class, 'This debt has no loan of its own from its first month')
        ->and(olderOf($moved))->toBe([]);
});

it('keeps the last loan that the older balances are about', function (Closure $begin): void {
    $debt = $begin();
    $loan = historyLoanOf($debt, 'Lån B');
    $this->loans->add($debt, PersonalHome::month('2027-02'), [historyLoan('Lån C')]);
    $this->older->put($debt, ['2026-06' => wholeMoney(16000), '2026-07' => wholeMoney(15500)]);
    $tables = ['personal_debts', 'personal_debt_loans', 'personal_debt_loan_balances', 'personal_debt_loan_terms', 'personal_debt_older_balances', 'personal_month_lines'];
    $before = historyRows(...$tables);

    expect(fn () => $this->loans->remove($loan))->toThrow(PersonalChangeRefused::class, 'The older balances of the debt are what was owed on this loan.')
        ->and(historyRows(...$tables))->toBe($before);

    $debt->olderBalances()->get()->each($this->older->remove(...));
    $this->loans->remove($loan);
    expect($debt->loans()->pluck('name')->all())->toBe(['Lån A', 'Lån C']);
})->with([
    'beside one that was moved here' => [fn (): PersonalDebt => PersonalHome::collected(test()->sam, [historyLoan(cameWithMove: true), historyLoan('Lån B')], moves: [PersonalHome::debt(test()->sam)])],
    'beside a new one' => [fn (): PersonalDebt => PersonalHome::collected(test()->sam, [historyLoan(isNew: true), historyLoan('Lån B')])],
]);

it('removes a loan while the older balances are about another', function (): void {
    $debt = PersonalHome::collected($this->sam);
    $this->loans->add($debt, PersonalHome::month('2027-02'), [historyLoan('Lån C')]);
    $this->older->put($debt, ['2026-06' => wholeMoney(60000)]);
    $this->loans->remove(historyLoanOf($debt, 'Lån C'));
    $this->loans->remove(historyLoanOf($debt, 'Lån B'));

    expect($debt->loans()->pluck('name')->all())->toBe(['Lån A'])
        ->and(olderOf($debt))->toBe(['2026-06' => 6000000]);
});

it('keeps older balances when a move is undone, and takes none when no first loan is left', function (): void {
    $january = PersonalHome::month('2027-01');
    $moves = resolve(DebtMoves::class);
    $mixed = PersonalHome::collected($this->sam, [historyLoan(cameWithMove: true), historyLoan('Lån B')], moves: [PersonalHome::debt($this->sam)]);
    $this->older->put($mixed, ['2026-06' => wholeMoney(41000)]);
    $moves->undo($mixed, $january);

    $moved = PersonalHome::collected($this->sam, [historyLoan(cameWithMove: true)], moves: [PersonalHome::debt($this->sam)]);
    $this->loans->add($moved, PersonalHome::month('2027-02'), [historyLoan('Lån B')]);
    $moves->undo($moved, $january);

    expect($mixed->loans()->pluck('name')->all())->toBe(['Lån B'])
        ->and(olderOf($mixed))->toBe(['2026-06' => 4100000])
        ->and($moved->loans()->pluck('name')->all())->toBe(['Lån B'])
        ->and(fn () => $this->older->put($moved, ['2026-06' => wholeMoney(1)]))->toThrow(PersonalChangeRefused::class, 'This debt has no loan of its own from its first month');
});

it('changes no month, forecast or line', function (): void {
    PersonalHome::pay($this->sam, 3000000);
    $debt = PersonalHome::debt($this->sam, 'Billånet');
    $card = PersonalHome::debt($this->sam, 'Kreditkort', DebtKind::Card, 500000);
    $moved = PersonalHome::debt($this->sam);
    $collected = PersonalHome::collected($this->sam, [historyLoan(cameWithMove: true), historyLoan('Lån B')], from: '2027-02', moves: [$moved]);
    $loan = historyLoanOf($collected);
    $months = resolve(PersonalMonthEditor::class);
    $months->close($months->open($this->sam, PersonalHome::month('2027-01')), true);
    $this->travelTo('2027-02-17 10:00:00');
    $months->open($this->sam, PersonalHome::month('2027-02'));
    $this->debts->setBalance($debt, PersonalHome::month('2027-02'), wholeMoney(21000));
    $this->loans->add($collected, PersonalHome::month('2027-03'), [historyLoan('Lån C')]);
    $this->loans->setBalances($collected, PersonalHome::month('2027-03'), [$loan->id => wholeMoney(42000)]);

    $all = [$debt, $card, $moved, $collected];

    $headers = ['Authorization' => 'Bearer '.$this->sam->createToken('t', ['read', 'personal'])->plainTextToken];

    $answers = function () use ($all, $headers): array {
        $paths = ['/months', '/months/2027-01', '/months/2027-02', '/coming', '/debts', '/expenses?month=2027-02', '/payments', '/overview', ...array_map(fn (PersonalDebt $debt): string => '/debts/'.$debt->id, $all)];

        return [
            // But for what was entered itself.
            'answers' => array_combine($paths, array_map(fn (string $path): string => (string) preg_replace('/"is_new":\w+|"borrowed":\{"minor":\d+/', '', (string) $this->getJson('/api/v1/me/personal'.$path, $headers)->assertOk()->getContent()), $paths)),
            'forecasts' => array_map(fn (PersonalDebt $debt): string => json_encode(DebtForecasts::for($this->sam)->of($debt->fresh())->rows(), JSON_THROW_ON_ERROR), $all),
            'rows' => historyRows('personal_months', 'personal_month_lines'),
        ];
    };
    $before = $answers();
    expect($before['rows']['personal_month_lines'])->toHaveCount(6);

    // A row that is written again would have a new time.
    $this->travelTo('2027-02-17 10:01:00');
    $this->older->put($debt, ['2026-06' => wholeMoney(24000), '2026-07' => wholeMoney(23000)]);
    $this->older->put($moved, ['2026-06' => wholeMoney(24000)]);
    $this->older->put($collected, ['2026-06' => wholeMoney(41000)]);
    $this->older->remove($debt->olderBalances()->firstOrFail());

    $this->debts->change($card, ['is_new' => true]);
    $this->loans->mark(historyLoanOf($collected, 'Lån C'), true);
    $this->debts->setBalance($debt, PersonalHome::month('2027-02'), wholeMoney(21000), wholeMoney(1000));
    $this->loans->setBalances($collected, PersonalHome::month('2027-03'), [$loan->id => wholeMoney(42000)], [$loan->id => wholeMoney(2000)]);

    expect($answers())->toBe($before)
        ->and(borrowedOn($debt))->toBe(['2026-12' => 0, '2027-02' => 100000])
        ->and(OlderBalance::query()->count())->toBe(3);
});

it('leaves other people out', function (): void {
    $kim = $this->home->kim;
    $theirs = PersonalHome::debt($kim, 'Billånet');
    $collected = PersonalHome::collected($kim);
    $this->older->put($theirs, ['2026-06' => wholeMoney(24000)]);
    $this->debts->setBalance($theirs, PersonalHome::month('2027-02'), wholeMoney(25000), wholeMoney(5000));
    $this->loans->mark(historyLoanOf($collected), true);
    $tables = ['personal_debts', 'personal_debt_balances', 'personal_debt_loans', 'personal_debt_loan_balances', 'personal_debt_older_balances'];
    $before = historyRows(...$tables);

    $mine = PersonalHome::debt($this->sam, 'Billånet');
    $myLoans = PersonalHome::collected($this->sam);
    $this->older->put($mine, ['2026-06' => wholeMoney(1000)]);
    $this->older->put($myLoans, ['2026-06' => wholeMoney(1000)]);
    $this->older->remove($myLoans->olderBalances()->sole());

    $this->loans->mark(historyLoanOf($myLoans), true);
    $this->debts->setBalance($mine, PersonalHome::month('2027-02'), wholeMoney(20000), wholeMoney(1000));

    // A loan of someone else is no loan of the debt.
    $foreign = historyLoanOf($collected)->id;
    expect(fn (): bool => $this->loans->setBalances($myLoans, PersonalHome::month('2027-02'), [$foreign => wholeMoney(2)], [$foreign => wholeMoney(1)]))->toThrow(ModelNotFoundException::class);

    // Their older balances go with the debt, and with it alone.
    $this->debts->delete($mine);
    $this->debts->delete($myLoans);

    expect(historyRows(...$tables))->toBe($before);
});

it('refuses to change what is gone', function (): void {
    $debt = PersonalHome::debt($this->sam, 'Billånet');
    $collected = PersonalHome::collected($this->sam);
    $loan = historyLoanOf($collected);
    $this->older->put($debt, ['2026-06' => wholeMoney(24000)]);
    $older = $debt->olderBalances()->sole();
    $this->debts->delete($debt);
    $this->debts->delete($collected);

    expect(fn () => $this->older->put($debt, ['2026-06' => wholeMoney(24000)]))->toThrow(ModelNotFoundException::class)
        ->and(fn () => $this->older->remove($older))->toThrow(ModelNotFoundException::class)
        ->and(fn () => $this->loans->mark($loan, true))->toThrow(ModelNotFoundException::class);
});

it('locks the owner first and no month', function (Closure $write): void {
    $debt = PersonalHome::debt($this->sam, 'Billånet');
    $loan = historyLoanOf(PersonalHome::collected($this->sam));
    $this->older->put($debt, ['2026-06' => wholeMoney(24000)]);
    $older = $debt->olderBalances()->sole();
    $card = PersonalHome::debt($this->sam, 'Kreditkort', DebtKind::Card);
    $statements = [];
    DB::listen(function (QueryExecuted $query) use (&$statements): void {
        $statements[] = $query->sql;
    });
    $write($debt, $loan, $older, $card);

    expect($statements[0])->toStartWith('select * from "users" where')->toEndWith('for no key update')
        ->and(array_filter($statements, fn (string $sql): bool => str_contains($sql, '"personal_month')))->toBe([])
        ->and(array_filter($statements, fn (string $sql): bool => preg_match('/^(insert|update|delete)/', $sql) === 1))->toHaveCount(1);
})->with([
    'put' => [fn (PersonalDebt $debt) => test()->older->put($debt, ['2026-05' => wholeMoney(1), '2026-06' => wholeMoney(2)])],
    'remove' => [fn (PersonalDebt $debt, DebtLoan $loan, OlderBalance $older) => test()->older->remove($older)],
    'mark' => [fn (PersonalDebt $debt, DebtLoan $loan) => test()->loans->mark($loan, true)],
    'change' => [fn (PersonalDebt $debt, DebtLoan $loan, OlderBalance $older, PersonalDebt $card) => test()->debts->change($card, ['is_new' => true])],
]);

it('writes nothing to the audit trail', function (): void {
    $this->actingAs($this->sam);
    $before = DB::table('audits')->count();
    $debt = PersonalHome::debt($this->sam, 'Billånet');
    $this->older->put($debt, ['2026-06' => wholeMoney(24000)]);
    $this->older->remove($debt->olderBalances()->sole());

    $this->debts->change($debt, ['is_new' => true]);
    $this->loans->mark(historyLoanOf(PersonalHome::collected($this->sam)), true);

    expect(DB::table('audits')->count())->toBe($before);
});

it('keeps the amounts of a failed change out of the log', function (string $call, string $table, Closure $write): void {
    $debt = PersonalHome::debt($this->sam, 'Billånet');
    $collected = PersonalHome::collected($this->sam);
    // By a trigger, as the message of a check repeats the row.
    DB::unprepared(<<<SQL
        CREATE FUNCTION takes_nothing() RETURNS trigger LANGUAGE plpgsql AS \$\$ BEGIN RAISE EXCEPTION 'Nothing is taken.'; END \$\$;
        CREATE TRIGGER takes_nothing BEFORE INSERT OR UPDATE ON {$table} FOR EACH ROW EXECUTE FUNCTION takes_nothing();
        SQL);
    $caught = null;

    $log = loggedDuring(function () use ($write, $debt, $collected, &$caught): void {
        try {
            $write($debt, $collected);
        } catch (QueryException $queryException) {
            $caught = $queryException;
            report($queryException);
        }
    });

    expect($log)->toContain('Nothing is taken.', $call.'(Object(App\\', 'Object(SensitiveParameterValue)')
        ->not->toContain('7654321');

    $arguments = collect($caught?->getTrace())
        ->filter(fn (array $frame): bool => str_starts_with($frame['class'] ?? '', 'App\\Personal\\'))
        ->flatMap(fn (array $frame): array => $frame['args'] ?? []);

    expect($arguments)->not->toBeEmpty()
        ->and($arguments->filter(fn (mixed $argument): bool => $argument instanceof Money || is_array($argument))->all())->toBe([]);
})->with([
    'older balances' => ['OlderBalances->put', 'personal_debt_older_balances', fn (PersonalDebt $debt) => test()->older->put($debt, ['2026-06' => Money::of(7654321, 'SEK')])],
    'borrowed' => ['DebtEditor->setBalance', 'personal_debt_balances', fn (PersonalDebt $debt): PersonalDebtBalance => test()->debts->setBalance($debt, PersonalHome::month('2027-02'), wholeMoney(90000), Money::of(7654321, 'SEK'))],
    'borrowed on a loan' => ['LoanEditor->setBalances', 'personal_debt_loan_balances', fn (PersonalDebt $debt, PersonalDebt $collected): bool => test()->loans->setBalances($collected, PersonalHome::month('2027-02'), [historyLoanOf($collected)->id => wholeMoney(90000)], [historyLoanOf($collected)->id => Money::of(7654321, 'SEK')])],
]);

it('refuses rows the database checks do not allow', function (string $table, array $values, string $constraint): void {
    $debt = PersonalHome::debt($this->sam, 'Billånet');
    $this->older->put($debt, ['2026-06' => wholeMoney(24000)]);
    $loan = historyLoanOf(PersonalHome::collected($this->sam));
    $row = [
        'personal_debt_balances' => ['personal_debt_id' => $debt->id, 'month' => '2027-05-01', 'balance_minor' => 0],
        'personal_debt_loan_balances' => ['loan_id' => $loan->id, 'month' => '2027-05-01', 'balance_minor' => 0],
        'personal_debt_older_balances' => ['personal_debt_id' => $debt->id, 'month' => '2026-05-01', 'balance_minor' => 0],
    ][$table];

    expect(fn () => DB::transaction(fn () => DB::table($table)->insert(['id' => Str::uuid7(), ...$row, ...$values])))->toThrow(QueryException::class, $constraint);

    // The row itself is fine, so it was the changed value that was refused.
    expect(DB::table($table)->insert(['id' => Str::uuid7(), ...$row]))->toBeTrue();
})->with([
    'borrowed below zero' => ['personal_debt_balances', ['borrowed_minor' => -1], 'personal_debt_balances_borrowed_not_negative'],
    'borrowed below zero on a loan' => ['personal_debt_loan_balances', ['borrowed_minor' => -1], 'personal_debt_loan_balances_borrowed_not_negative'],
    'an older balance below zero' => ['personal_debt_older_balances', ['balance_minor' => -1], 'personal_debt_older_balances_balance_not_negative'],
    'an older balance on another day' => ['personal_debt_older_balances', ['month' => '2026-05-02'], 'personal_debt_older_balances_first_of_month'],
    'a second older balance in a month' => ['personal_debt_older_balances', ['month' => '2026-06-01'], 'personal_debt_older_balances_personal_debt_id_month_unique'],
]);

it('tells a refusal in the language of the caller, with its field', function (Closure $refusal, string $swedish, ?string $field): void {
    app()->setLocale('en');
    $english = $refusal()->getMessage();
    app()->setLocale('sv');

    expect($refusal()->getMessage())->toBe($swedish)->not->toBe($english)
        ->and($refusal()->field)->toBe($field);
})->with([
    [fn (): PersonalChangeRefused => PersonalChangeRefused::newDebtHasOlder(), 'Skulden är markerad som ny, så den har inga äldre saldon. Ändra det först.', 'balances'],
    [fn (): PersonalChangeRefused => PersonalChangeRefused::newDebtHasOlder(isMarked: true), 'Äldre saldon är inlagda, så det kan inte vara en ny skuld. Ta bort dem först.', 'is_new'],
    [fn (): PersonalChangeRefused => PersonalChangeRefused::olderNotBefore(0), 'Ett äldre saldo måste vara från en månad före skuldens första månad.', 'balances.0.month'],
    [fn (): PersonalChangeRefused => PersonalChangeRefused::olderTooFarBack(2), 'Ett äldre saldo kan vara från högst 10 år tillbaka.', 'balances.2.month'],
    [PersonalChangeRefused::collectedIsNotNew(...), 'Den här skulden består av lån. Ange för varje lån om det är nytt.', 'is_new'],
    [PersonalChangeRefused::nothingOlderHere(...), 'Skulden har inget eget lån från sin första månad, så den tar inga äldre saldon. Vad du var skyldig på en skuld som har flyttats hit lägger du in på den skulden.', 'balances'],
    [PersonalChangeRefused::borrowedNotHere(...), 'Vad du har lånat mer kan inte anges på ett kort, vid det första saldot eller som mer än saldot.', 'borrowed_minor'],
    [PersonalChangeRefused::loanHasOlder(...), 'Skuldens äldre saldon är vad du var skyldig på det här lånet. Ta bort dem innan du tar bort lånet.', null],
    [PersonalChangeRefused::loanCameWithMoveIsNotNew(...), 'Lånet var en del av en skuld som flyttades hit, så det kan inte vara nytt.', 'is_new'],
]);

it('takes the debts there are as they were, up, down and up again', function (): void {
    $debt = PersonalHome::debt($this->sam, 'Billånet');
    PersonalHome::debt($this->sam, 'Kreditkort', DebtKind::Card, 500000);
    $collected = PersonalHome::collected($this->sam, [historyLoan(cameWithMove: true), historyLoan('Lån B')], from: '2027-02', moves: [PersonalHome::debt($this->sam)]);
    resolve(PersonalMonthEditor::class)->open($this->sam, PersonalHome::month('2027-01'));
    // What the commits would have checked. They wait until the commit again, as in a migration of its own.
    DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
    DB::statement('SET CONSTRAINTS ALL DEFERRED');

    $tables = ['personal_debts', 'personal_debt_balances', 'personal_debt_rates', 'personal_debt_plans', 'personal_debt_loans', 'personal_debt_loan_balances', 'personal_debt_loan_terms', 'personal_months', 'personal_month_lines'];
    $added = ['personal_debts' => 'is_new', 'personal_debt_loans' => 'is_new', 'personal_debt_balances' => 'borrowed_minor', 'personal_debt_loan_balances' => 'borrowed_minor'];
    $old = fn (): array => array_map(fn (array $rows): array => array_map(fn (array $row): array => array_diff_key($row, ['is_new' => true, 'borrowed_minor' => true]), $rows), historyRows(...$tables));
    $before = $old();
    expect(PersonalMonth::query()->sole()->lines()->count())->toBeGreaterThan(0);

    // Something of all that is new, which goes.
    $loan = historyLoanOf($collected, 'Lån B');
    DB::table('personal_debts')->where('id', $debt->id)->update(['is_new' => true]);
    DB::table('personal_debt_loans')->where('id', $loan->id)->update(['is_new' => true]);
    DB::table('personal_debt_balances')->update(['borrowed_minor' => 1]);
    DB::table('personal_debt_loan_balances')->update(['borrowed_minor' => 1]);
    OlderBalance::factory()->for($debt, 'debt')->create();
    DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
    DB::statement('SET CONSTRAINTS ALL DEFERRED');

    $migration = require database_path('migrations/2026_12_30_100000_add_history_to_personal_debts.php');
    $migration->down();

    // Every row and column of the version before, and none of this one.
    expect(historyRows(...$tables))->toBe($before)
        ->and(Schema::hasTable('personal_debt_older_balances'))->toBeFalse();

    $migration->up();

    expect($old())->toBe($before)
        ->and(OlderBalance::query()->count())->toBe(0);

    foreach ($added as $table => $column) {
        expect(DB::table($table)->count())->toBeGreaterThan(0)
            ->and(DB::table($table)->distinct()->pluck($column)->all())->toBe([$column === 'is_new' ? false : 0], $table);
    }
});
