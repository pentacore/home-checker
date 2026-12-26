<?php

declare(strict_types=1);

use App\Models\User;
use App\Money\Money;
use App\Personal\Debts\DebtEditor;
use App\Personal\Debts\DebtForecasts;
use App\Personal\Debts\DebtKind;
use App\Personal\Debts\DebtLoan;
use App\Personal\Debts\LoanEditor;
use App\Personal\Debts\LoanMonth;
use App\Personal\Debts\LoanRate;
use App\Personal\Debts\PaymentWay;
use App\Personal\Debts\PersonalDebt;
use App\Personal\Exceptions\PersonalChangeRefused;
use App\Personal\PersonalLineView;
use App\Personal\PersonalMonth;
use App\Personal\PersonalMonthEditor;
use App\Personal\PersonalMonths;
use App\Personal\PersonalMonthView;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Support\PersonalHome;

/*
 * Sam is paid 30 000 and the household takes 10 958,30, so 19 041,70 is left before anything else. Lån A is 40 000 at 14 % and
 * Lån B 15 000 at 9 %, paid with 1 800 together from January 2027.
 */
beforeEach(function (): void {
    $this->travelTo('2027-01-17 10:00:00');

    $this->home = PersonalHome::make();
    $this->sam = $this->home->sam;
    PersonalHome::pay($this->sam, 3000000);
    $this->months = resolve(PersonalMonthEditor::class);
    $this->loans = resolve(LoanEditor::class);
    $this->debts = resolve(DebtEditor::class);
});

/** Opens the months one after the other, each when it comes. */
function openLoanMonths(string ...$months): void
{
    foreach ($months as $month) {
        test()->travelTo($month.'-17 10:00:00');
        test()->months->open(test()->sam, PersonalHome::month($month));
    }
}

function openedLoanMonth(string $month): PersonalMonth
{
    return PersonalMonth::query()->where('user_id', test()->sam->id)->where('month', $month.'-01')->sole();
}

function loanMonthView(string $month, ?User $owner = null): PersonalMonthView
{
    return PersonalMonths::show(User::query()->findOrFail(($owner ?? test()->sam)->id), PersonalHome::month($month)) ?? throw new LogicException('The month is not shown.');
}

/** The lines of a month in short: planned, actual and what is left of the debt.
 *
 * @return list<array{int, int|null, int|null}>
 */
function loanLines(string $month): array
{
    return array_map(fn (PersonalLineView $line): array => [$line->planned->minor, $line->actual?->minor, $line->debtLeft?->minor], loanMonthView($month)->lines);
}

function payLoans(string $month, ?int $minor): void
{
    test()->months->setLine(openedLoanMonth($month)->lines()->where('name', 'Samlingslånet')->sole(), $minor === null ? null : Money::of($minor, 'SEK'), null);
}

function setLoanBalance(PersonalDebt $debt, string $month, int $minor, string $name = 'Lån A'): void
{
    test()->loans->setBalances($debt, PersonalHome::month($month), [$debt->loans()->where('name', $name)->sole()->id => Money::of($minor, 'SEK')]);
}

/** What each loan is paid and has left in a month, by its name.
 *
 * @return array<string, array{int, int}|null>
 */
function loanShares(PersonalDebt $debt, string $month): array
{
    $loans = DebtForecasts::for(test()->sam)->loans($debt);

    return $debt->loans()->get()->mapWithKeys(function (DebtLoan $loan) use ($loans, $month): array {
        $row = $loans->loanIn($loan->id, PersonalHome::month($month));

        return [$loan->name => $row instanceof LoanMonth ? [$row->paidMinor, $row->leftMinor] : null];
    })->all();
}

it('adds one line for all loans', function (): void {
    openLoanMonths('2027-01');
    $debt = PersonalHome::collected($this->sam);

    expect(openedLoanMonth('2027-01')->lines()->sole()->only(['name', 'personal_debt_id', 'planned_minor', 'currency', 'due']))
        ->toBe(['name' => 'Samlingslånet', 'personal_debt_id' => $debt->id, 'planned_minor' => 180000, 'currency' => 'SEK', 'due' => true])
        // 39 066,67 and 14 712,50.
        ->and(loanLines('2027-01'))->toBe([[180000, null, 5377917]])
        ->and(loanMonthView('2027-01')->left?->minor)->toBe(1904170 - 180000)
        ->and(loanMonthView('2027-01')->spread?->minor)->toBe(1904170 - 180000);
});

it('lets later months follow a corrected loan', function (): void {
    $debt = PersonalHome::collected($this->sam);
    openLoanMonths('2027-01', '2027-02', '2027-03');
    // 53 779,17 + 455,78 + 110,34 - 1 800.
    expect(loanLines('2027-02'))->toBe([[180000, null, 5254529]]);

    setLoanBalance($debt, '2027-02', 3000000);

    expect(loanLines('2027-01'))->toBe([[180000, null, 5377917]])
        // 30 000 + 350 - 1 400 = 28 950, and 14 712,50 + 110,34 - 400 = 14 422,84.
        ->and(loanLines('2027-02'))->toBe([[180000, null, 4337284]])
        // 43 372,84 + 337,75 + 108,17 - 1 800.
        ->and(loanLines('2027-03'))->toBe([[180000, null, 4201876]]);

    // So little that it is all paid in February: 500 + 5,83 and 600 + 4,50.
    setLoanBalance($debt, '2027-02', 50000);
    setLoanBalance($debt, '2027-02', 60000, 'Lån B');
    expect(loanLines('2027-02'))->toBe([[111033, null, 0]])
        ->and(loanLines('2027-03'))->toBe([]);
});

it('divides a paid amount anew when a balance is corrected', function (): void {
    $debt = PersonalHome::collected($this->sam);
    openLoanMonths('2027-01', '2027-02');
    payLoans('2027-01', 100000);
    expect(loanShares($debt, '2027-01'))->toBe(['Lån A' => [88750, 3957917], 'Lån B' => [11250, 1500000]]);

    setLoanBalance($debt, '2027-01', 3000000);

    expect(loanShares($debt, '2027-01'))->toBe(['Lån A' => [88750, 2946250], 'Lån B' => [11250, 1500000]])
        ->and(loanLines('2027-01'))->toBe([[180000, 100000, 4446250]])
        // 44 462,50 + 343,73 + 112,50 - 1 800.
        ->and(loanLines('2027-02'))->toBe([[180000, null, 4311873]]);
});

it('lowers the line when a loan is cleared', function (): void {
    PersonalHome::collected($this->sam, plan: PersonalHome::plan('2027-01', 0, way: PaymentWay::Minimum));
    openLoanMonths('2030-08', '2030-09', '2030-10');

    // The 45th payment is the last of Lån B.
    expect(array_map(fn (string $month): int => loanLines($month)[0][0], ['2030-08', '2030-09', '2030-10']))->toBe([130000, 97908, 90000]);
});

it('makes no line once all is cleared, and one again after a new loan', function (): void {
    $debt = PersonalHome::collected($this->sam);
    openLoanMonths('2027-01', '2027-02', '2027-03', '2027-04');
    $this->loans->setBalances($debt, PersonalHome::month('2027-02'), $debt->loans()->get()->mapWithKeys(fn (DebtLoan $loan): array => [$loan->id => Money::zero('SEK')])->all());

    expect(array_map(loanLines(...), ['2027-01', '2027-02', '2027-03', '2027-04']))->toBe([[[180000, null, 5377917]], [], [], []])
        ->and(loanMonthView('2027-02')->left?->minor)->toBe(1904170);

    $this->loans->add($debt, PersonalHome::month('2027-03'), [PersonalHome::loan('Lån C', 1000000, '12', 0)]);

    // 10 000 + 100 - 1 800 = 8 300; + 83 - 1 800 = 6 583.
    expect(array_map(loanLines(...), ['2027-02', '2027-03', '2027-04']))->toBe([[], [[180000, null, 830000]], [[180000, null, 658300]]]);
});

it('never changes a closed month', function (Closure $change): void {
    $debt = PersonalHome::collected($this->sam);
    openLoanMonths('2027-01', '2027-02', '2027-03');
    $this->months->close(openedLoanMonth('2027-02'), true);
    $february = openedLoanMonth('2027-02')->id;
    $rows = fn (): array => [
        DB::table('personal_months')->where('id', $february)->get()->all(),
        DB::table('personal_month_lines')->where('personal_month_id', $february)->get()->all(),
        loanMonthView('2027-02'),
    ];
    [$before, $march] = [$rows(), loanLines('2027-03')];

    $change($debt);

    expect($rows())->toEqual($before)
        ->and(loanLines('2027-02'))->toBe([[180000, null, 5254529]])
        ->and(loanLines('2027-03'))->not->toBe($march);
})->with([
    'balance' => [fn (PersonalDebt $debt) => setLoanBalance($debt, '2027-01', 3000000)],
    'terms' => [fn (PersonalDebt $debt) => test()->loans->setTerms($debt->loans()->firstOrFail(), new LoanRate(PersonalHome::month('2027-01'), '1', 0))],
    'new loan' => [fn (PersonalDebt $debt) => test()->loans->add($debt, PersonalHome::month('2027-01'), [PersonalHome::loan('Lån C')])],
    'plan' => [fn (PersonalDebt $debt) => test()->debts->setPlan($debt, PersonalHome::plan('2027-01', 250000), replaceLater: false)],
    'paid in an earlier month' => [fn () => payLoans('2027-01', 0)],
]);

it('counts what is paid beyond the debt in Kvar', function (): void {
    $debt = PersonalHome::collected($this->sam, [PersonalHome::loan(balance: 100000, percent: '12'), PersonalHome::loan('Lån B', 50000, '6', 0)]);
    openLoanMonths('2027-01', '2027-02');
    // 1 000 + 10 and 500 + 2,50.
    expect(loanLines('2027-01'))->toBe([[151250, null, 0]]);

    payLoans('2027-01', 500000);

    expect(loanLines('2027-01'))->toBe([[151250, 500000, 0]])
        ->and(loanMonthView('2027-01')->left?->minor)->toBe(1904170 - 500000)
        ->and(loanShares($debt, '2027-01'))->toBe(['Lån A' => [101000, 0], 'Lån B' => [50250, 0]])
        ->and(loanLines('2027-02'))->toBe([]);
});

it('renames nothing in the months but the debt', function (): void {
    $debt = PersonalHome::collected($this->sam);
    openLoanMonths('2027-01');
    $this->loans->rename($debt->loans()->firstOrFail(), 'Lån C');
    expect(openedLoanMonth('2027-01')->lines()->sole()->name)->toBe('Samlingslånet');

    $this->debts->change($debt, ['name' => 'Mina lån']);
    expect(openedLoanMonth('2027-01')->lines()->sole()->name)->toBe('Mina lån');
});

it('deletes a collected debt with its lines only while nothing is paid on it', function (): void {
    $debt = PersonalHome::collected($this->sam);
    openLoanMonths('2027-01');
    payLoans('2027-01', 180000);
    expect(fn () => $this->debts->delete($debt))->toThrow(PersonalChangeRefused::class, 'The debt has been used in a month');

    payLoans('2027-01', null);
    $this->debts->delete($debt);
    expect(loanLines('2027-01'))->toBe([]);
});

it('changes nothing for a person with other debts', function (): void {
    foreach ([$this->sam, $this->home->kim] as $member) {
        PersonalHome::debt($member);
        PersonalHome::debt($member, 'Kreditkort', DebtKind::Card, 500000);
        $this->months->open($member, PersonalHome::month('2027-01'));
    }

    $others = fn (): array => [
        DB::table('personal_month_lines')->whereIn('name', ['Privatlån', 'Kreditkort'])->orderBy('id')->get()->all(),
        array_map(fn (User $member): array => array_map(
            fn (PersonalDebt $debt): array => DebtForecasts::for($member)->of($debt)->rows(),
            $member->personalDebts()->where('kind', '<>', DebtKind::Collected)->orderBy('id')->get()->all(),
        ), [$this->sam, $this->home->kim]),
        loanMonthView('2027-01', $this->home->kim),
    ];
    $before = $others();

    $debt = PersonalHome::collected($this->sam);
    setLoanBalance($debt, '2027-01', 3000000);
    $this->loans->remove($debt->loans()->firstOrFail());

    expect($others())->toEqual($before)
        ->and(loanMonthView('2027-01')->lines)->toHaveCount(3);
});

it('goes back to the version without loans, and forward again', function (): void {
    $loan = PersonalHome::debt($this->sam);
    $collected = PersonalHome::collected($this->sam, plan: PersonalHome::plan('2027-01', 0, way: PaymentWay::Minimum));
    openLoanMonths('2027-01', '2027-02');
    $this->months->close(openedLoanMonth('2027-01'), true);
    $loan->update(['moved_to_id' => $collected->id, 'moved_from' => '2027-03-01']);
    // What the commits would have checked. They wait until the commit again, as in a migration of its own.
    DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
    DB::statement('SET CONSTRAINTS ALL DEFERRED');

    $migration = require database_path('migrations/2026_12_29_100000_create_personal_debt_loans_tables.php');
    // It adds columns to the tables of this one, so it goes back first.
    $later = require database_path('migrations/2026_12_30_100000_add_history_to_personal_debts.php');
    $rows = fn (string $table): array => DB::table($table)->orderBy('id')->get()->map(fn (stdClass $row): array => array_diff_key((array) $row, ['moved_to_id' => true, 'moved_from' => true, 'is_new' => true]))->all();
    $others = fn (): array => [
        array_values(array_filter($rows('personal_debts'), fn (array $row): bool => $row['id'] !== $collected->id)),
        array_values(array_filter($rows('personal_debt_plans'), fn (array $row): bool => $row['personal_debt_id'] !== $collected->id)),
        array_values(array_filter($rows('personal_month_lines'), fn (array $row): bool => $row['personal_debt_id'] !== $collected->id)),
        $rows('personal_months'),
    ];
    $before = $others();
    expect($before[2])->toHaveCount(2);

    $later->down();
    $migration->down();

    expect([$rows('personal_debts'), $rows('personal_debt_plans'), $rows('personal_month_lines'), $rows('personal_months')])->toEqual($before)
        ->and(Schema::hasColumns('personal_debts', ['moved_to_id']))->toBeFalse()
        ->and(Schema::hasColumns('personal_debts', ['moved_from']))->toBeFalse()
        ->and(array_map(Schema::hasTable(...), ['personal_debt_loans', 'personal_debt_loan_balances', 'personal_debt_loan_terms']))->toBe([false, false, false])
        ->and(fn () => DB::transaction(fn () => DB::table('personal_debts')->insert(['id' => Str::uuid7(), 'user_id' => $this->sam->id, 'name' => 'Lån', 'kind' => 'collected', 'currency' => 'SEK'])))
        ->toThrow(QueryException::class, 'personal_debts_kind_known')
        ->and(fn () => DB::transaction(fn () => DB::table('personal_debt_plans')->update(['way' => 'minimum'])))
        ->toThrow(QueryException::class, 'personal_debt_plans_way_known');

    $migration->up();
    $later->up();

    expect($others())->toEqual($before)
        ->and($loan->fresh()?->only(['moved_to_id', 'moved_from']))->toBe(['moved_to_id' => null, 'moved_from' => null])
        ->and(PersonalHome::collected($this->sam)->loans()->count())->toBe(2);
});
