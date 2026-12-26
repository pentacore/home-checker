<?php

declare(strict_types=1);

use App\Costs\LineConverter;
use App\Models\User;
use App\Money\CurrencyMismatch;
use App\Money\Money;
use App\Personal\Debts\CollectedDraft;
use App\Personal\Debts\CollectedTerms;
use App\Personal\Debts\DebtDraft;
use App\Personal\Debts\DebtEditor;
use App\Personal\Debts\DebtForecasts;
use App\Personal\Debts\DebtKind;
use App\Personal\Debts\DebtLoan;
use App\Personal\Debts\DebtLoanBalance;
use App\Personal\Debts\DebtLoanTerms;
use App\Personal\Debts\DebtOutcome;
use App\Personal\Debts\DebtPlan;
use App\Personal\Debts\DebtRate;
use App\Personal\Debts\LoanDraft;
use App\Personal\Debts\LoanEditor;
use App\Personal\Debts\LoanRate;
use App\Personal\Debts\LoanTerms;
use App\Personal\Debts\PaymentWay;
use App\Personal\Debts\PersonalDebt;
use App\Personal\Debts\PersonalDebtBalance;
use App\Personal\Debts\PersonalDebtPlan;
use App\Personal\Debts\PersonalDebtRate;
use App\Personal\Exceptions\PersonalChangeRefused;
use App\Personal\PaymentInterval;
use App\Personal\PersonalMonthEditor;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\PersonalHome;

beforeEach(function (): void {
    $this->travelTo('2027-01-17 10:00:00');

    $this->home = PersonalHome::make();
    $this->sam = $this->home->sam;
    $this->loans = resolve(LoanEditor::class);
    $this->debts = resolve(DebtEditor::class);
});

function minimumsFrom(string $from = '2027-01'): DebtPlan
{
    return PersonalHome::plan($from, 0, way: PaymentWay::Minimum);
}

function loanTermsFrom(string $from, string $percent = '14', int $minimum = 90000): LoanRate
{
    return new LoanRate(PersonalHome::month($from), $percent, $minimum);
}

function loanNamed(PersonalDebt $debt, string $name = 'Lån A'): DebtLoan
{
    return $debt->loans()->where('name', $name)->sole();
}

/**
 * @return list<array{string, int}>
 */
function loanBalances(DebtLoan $loan): array
{
    return $loan->balances()->get()->map(fn (DebtLoanBalance $balance): array => [$balance->month->format('Y-m'), $balance->balance_minor])->all();
}

/**
 * @return list<array{string, string, int}>
 */
function loanTermsOf(DebtLoan $loan): array
{
    return $loan->terms()->get()->map(fn (DebtLoanTerms $terms): array => [$terms->valid_from->format('Y-m'), $terms->percent, $terms->minimum_minor])->all();
}

/**
 * Every row of the loans, and of the debts and their plans.
 *
 * @return array<string, list<array<string, mixed>>>
 */
function loanRows(): array
{
    $tables = ['personal_debts', 'personal_debt_plans', 'personal_debt_loans', 'personal_debt_loan_balances', 'personal_debt_loan_terms'];

    return array_combine($tables, array_map(fn (string $table): array => DB::table($table)->orderBy('id')->get()->map(fn (stdClass $row): array => (array) $row)->all(), $tables));
}

/** What the loan has left after the payment of a month. */
function loanLeft(PersonalDebt $debt, string $month, string $name = 'Lån A'): ?int
{
    return DebtForecasts::for(test()->sam)->loans($debt)->loanIn(loanNamed($debt, $name)->id, PersonalHome::month($month))?->leftMinor;
}

/** Opens the month and either closes it, or enters what was paid in it. */
function settleLoans(string $month, string $settle): void
{
    test()->travelTo($month.'-17 10:00:00');
    $months = resolve(PersonalMonthEditor::class);
    $opened = $months->open(test()->sam, PersonalHome::month($month));

    if ($settle === 'closed') {
        $months->close($opened, true);
    } else {
        $months->setLine($opened->lines()->where('name', 'Samlingslånet')->sole(), Money::of(100000, 'SEK'), null);
    }
}

const NEEDS_MINIMUM = 'A loan would still owe something when the debt is paid by the minimums, but has no minimum then.';
const COLLECTED_HAS_LOANS = 'This debt is made of loans. Enter balances and rates on each loan.';

it('stores a debt with its loans in the order given', function (): void {
    $debt = $this->loans->create($this->sam, new CollectedDraft(
        'Samlingslånet',
        'EUR',
        CarbonImmutable::parse('2027-01-17'),
        [PersonalHome::loan('Lån B', 1500000, '9', 40000, 'EUR'), PersonalHome::loan(currency: 'EUR'), PersonalHome::loan('Lån C', 0, '0.1234', 0, 'EUR')],
        PersonalHome::plan('2027-01', 180000),
        'Tre lån',
        true,
    ));

    $stored = $this->sam->personalDebts()->sole();
    $loans = $stored->loans;
    expect($stored->is($debt))->toBeTrue()
        ->and($stored->only(['name', 'kind', 'currency', 'comment', 'shared', 'ended_from', 'moved_to_id', 'moved_from']))
        ->toBe(['name' => 'Samlingslånet', 'kind' => DebtKind::Collected, 'currency' => 'EUR', 'comment' => 'Tre lån', 'shared' => true, 'ended_from' => null, 'moved_to_id' => null, 'moved_from' => null])
        ->and($loans->map(fn (DebtLoan $loan): array => [$loan->name, $loan->position, $loan->came_with_move])->all())->toBe([['Lån B', 0, false], ['Lån A', 1, false], ['Lån C', 2, false]])
        ->and(Str::isUuid($loans[0]->id, 7))->toBeTrue()
        ->and([$stored->startsFrom()->toDateString(), $stored->firstMonth()->toDateString()])->toBe(['2027-01-01', '2027-01-01'])
        ->and([$stored->balances()->count(), $stored->rates()->count()])->toBe([0, 0])
        ->and($stored->collectedTerms(['2027-01' => 5]))->toEqual(new CollectedTerms(
            'EUR',
            [
                new LoanTerms($loans[0]->id, ['2027-01' => 1500000], [loanTermsFrom('2027-01', '9.0000', 40000)]),
                new LoanTerms($loans[1]->id, ['2027-01' => 4000000], [loanTermsFrom('2027-01', '14.0000')]),
                new LoanTerms($loans[2]->id, ['2027-01' => 0], [loanTermsFrom('2027-01', '0.1234', 0)]),
            ],
            [PersonalHome::plan('2027-01', 180000)],
            ['2027-01' => 5],
        ));
});

it('projects the stored loans as the design says', function (): void {
    $debt = PersonalHome::collected($this->sam);
    $forecasts = DebtForecasts::for($this->sam);

    expect($forecasts->of($debt)->payments())->toBe(37)
        ->and($forecasts->of($debt)->interest())->toBe(1152039)
        ->and($forecasts->of($debt))->toBe($forecasts->loans($debt)->whole)
        ->and($forecasts->lowestPayment($debt)?->minor)->toBe(58000)
        // 2 500 a month instead.
        ->and($forecasts->tried($debt, PersonalHome::plan('2027-01', 250000))->interest())->toBe(756684)
        ->and($forecasts->triedLoans($debt, PersonalHome::plan('2027-01', 250000))->clearedIn(loanNamed($debt)->id)?->format('Y-m'))->toBe('2028-10');

    $trial = $this->debts->tryPlan($debt, PersonalHome::plan('2027-01', 250000));
    expect([$trial->monthsEarlier(), $trial->interestLess()?->minor])->toBe([11, 395355])
        ->and($debt->plans()->sole()->amount_minor)->toBe(180000);
});

it('replaces a payment by the loans', function (): void {
    $payment = PersonalHome::payment($this->sam, 'Lån', 180000);
    PersonalHome::collected($this->sam, replaces: $payment);

    expect($payment->fresh()?->last_month?->toDateString())->toBe('2026-12-01');
});

it('corrects some loans and leaves the others', function (): void {
    $debt = PersonalHome::collected($this->sam);
    $this->loans->setBalances($debt, CarbonImmutable::parse('2027-02-20'), [loanNamed($debt)->id => Money::of(3000000, 'SEK')]);

    expect(loanBalances(loanNamed($debt)))->toBe([['2027-01', 4000000], ['2027-02', 3000000]])
        ->and(loanBalances(loanNamed($debt, 'Lån B')))->toBe([['2027-01', 1500000]])
        // A: 30 000 + 350 - 1 400. B as it was: 14 712,50 + 110,34 - 400.
        ->and([loanLeft($debt, '2027-02'), loanLeft($debt, '2027-02', 'Lån B')])->toBe([2895000, 1442284]);

    $this->loans->setBalances($debt, PersonalHome::month('2027-03'), [loanNamed($debt)->id => Money::zero('SEK'), loanNamed($debt, 'Lån B')->id => Money::of(100, 'SEK')]);
    expect(loanBalances(loanNamed($debt)))->toHaveCount(3)
        ->and(loanBalances(loanNamed($debt, 'Lån B')))->toBe([['2027-01', 1500000], ['2027-03', 100]]);
});

it('stores no balance when one is refused', function (Closure $refused, string $exception): void {
    $debt = PersonalHome::collected($this->sam);
    $this->loans->add($debt, PersonalHome::month('2027-03'), [PersonalHome::loan('Lån C')]);
    settleLoans('2027-01', 'closed');
    [$month, $balances] = $refused($debt);
    $before = loanRows();

    expect(fn () => $this->loans->setBalances($debt, PersonalHome::month($month), [loanNamed($debt)->id => Money::of(100, 'SEK'), ...$balances]))->toThrow($exception)
        ->and(loanRows())->toEqual($before);
})->with([
    "another debt's loan" => [fn (): array => ['2027-02', [loanNamed(PersonalHome::collected(test()->sam, name: 'Andra lån'))->id => Money::of(1, 'SEK')]], ModelNotFoundException::class],
    "another person's loan" => [fn (): array => ['2027-02', [loanNamed(PersonalHome::collected(test()->home->kim))->id => Money::of(1, 'SEK')]], ModelNotFoundException::class],
    'no id at all' => [fn (): array => ['2027-02', ['x' => Money::of(1, 'SEK')]], ModelNotFoundException::class],
    'closed month' => [fn (PersonalDebt $debt): array => ['2027-01', [loanNamed($debt, 'Lån B')->id => Money::of(1, 'SEK')]], PersonalChangeRefused::class],
    'before the loan' => [fn (PersonalDebt $debt): array => ['2027-02', [loanNamed($debt, 'Lån C')->id => Money::of(1, 'SEK')]], PersonalChangeRefused::class],
    'wrong currency' => [fn (PersonalDebt $debt): array => ['2027-02', [loanNamed($debt, 'Lån B')->id => Money::of(1, 'EUR')]], CurrencyMismatch::class],
    'below zero' => [fn (PersonalDebt $debt): array => ['2027-02', [loanNamed($debt, 'Lån B')->id => Money::of(-1, 'SEK')]], InvalidArgumentException::class],
]);

it('replaces a balance of the same month', function (): void {
    $debt = PersonalHome::collected($this->sam);
    $loan = loanNamed($debt);
    $this->loans->setBalances($debt, PersonalHome::month('2027-01'), [$loan->id => Money::of(3000000, 'SEK')]);

    expect(loanBalances($loan))->toBe([['2027-01', 3000000]]);
});

it('keeps earlier terms when new ones start', function (): void {
    $debt = PersonalHome::collected($this->sam);
    $loan = loanNamed($debt);
    $terms = $this->loans->setTerms($loan, new LoanRate(CarbonImmutable::parse('2027-03-20'), '7.5', 50000));

    expect(loanTermsOf($loan))->toBe([['2027-01', '14.0000', 90000], ['2027-03', '7.5000', 50000]])
        ->and($terms->valid_from->toDateString())->toBe('2027-03-01')
        ->and(loanTermsOf(loanNamed($debt, 'Lån B')))->toBe([['2027-01', '9.0000', 40000]]);

    // The same month again replaces them.
    $this->loans->setTerms($loan, loanTermsFrom('2027-03', '6'));
    expect(loanTermsOf($loan))->toBe([['2027-01', '14.0000', 90000], ['2027-03', '6.0000', 90000]]);
});

it('adds loans after those there are', function (): void {
    $debt = PersonalHome::collected($this->sam);
    $added = $this->loans->add($debt, CarbonImmutable::parse('2027-03-09'), [PersonalHome::loan('Lån D', 1000000, '20', 30000), PersonalHome::loan('Lån C', 500000, '5', 0)]);

    expect(array_map(fn (DebtLoan $loan): string => $loan->name, $added))->toBe(['Lån D', 'Lån C'])
        ->and($debt->loans()->pluck('position', 'name')->all())->toBe(['Lån A' => 0, 'Lån B' => 1, 'Lån D' => 2, 'Lån C' => 3])
        ->and(loanBalances($added[0]))->toBe([['2027-03', 1000000]])
        ->and(loanTermsOf($added[0]))->toBe([['2027-03', '20.0000', 30000]])
        // Nothing is owed on it before.
        ->and(loanLeft($debt, '2027-02', 'Lån D'))->toBeNull()
        ->and(loanLeft($debt, '2027-03', 'Lån D'))->toBeGreaterThan(0);
});

it('renames a loan', function (): void {
    $debt = PersonalHome::collected($this->sam);
    $this->loans->rename(loanNamed($debt), 'Lån C');

    expect($debt->loans()->pluck('name')->all())->toBe(['Lån C', 'Lån B']);
});

it('refuses the minimum while a loan has none', function (Closure $change): void {
    $loans = [PersonalHome::loan(), PersonalHome::loan('Lån B', 1500000, '9', 0)];
    $change = $change($loans);
    $before = loanRows();

    expect($change)->toThrow(PersonalChangeRefused::class, NEEDS_MINIMUM)
        ->and(loanRows())->toEqual($before);
})->with([
    'at create' => [fn (array $loans): Closure => fn (): PersonalDebt => PersonalHome::collected(test()->sam, $loans, minimumsFrom())],
    'new plan' => [function (array $loans): Closure {
        $debt = PersonalHome::collected(test()->sam, $loans);

        return fn () => test()->debts->setPlan($debt, minimumsFrom('2027-02'), replaceLater: false);
    }],
    'a plan that is tried' => [function (array $loans): Closure {
        $debt = PersonalHome::collected(test()->sam, $loans);

        return fn () => test()->debts->tryPlan($debt, minimumsFrom('2027-02'));
    }],
    'a plan that is removed' => [function (): Closure {
        $debt = PersonalHome::collected(test()->sam, plan: minimumsFrom());
        $plan = test()->debts->setPlan($debt, PersonalHome::plan('2027-02', 180000), replaceLater: false);
        test()->loans->setTerms(loanNamed($debt), loanTermsFrom('2027-02', minimum: 0));

        return fn () => test()->debts->removePlan($plan);
    }],
    'new terms' => [function (): Closure {
        $debt = PersonalHome::collected(test()->sam, plan: minimumsFrom());

        return fn () => test()->loans->setTerms(loanNamed($debt), loanTermsFrom('2027-02', minimum: 0));
    }],
    'removed terms' => [function (array $loans): Closure {
        $debt = PersonalHome::collected(test()->sam, $loans);
        $terms = test()->loans->setTerms(loanNamed($debt, 'Lån B'), loanTermsFrom('2027-02', '9', 40000));
        test()->debts->setPlan($debt, minimumsFrom('2027-02'), replaceLater: false);

        return fn () => test()->loans->removeTerms($terms);
    }],
    'new loan' => [function (): Closure {
        $debt = PersonalHome::collected(test()->sam, plan: minimumsFrom());

        return fn () => test()->loans->add($debt, PersonalHome::month('2027-02'), [PersonalHome::loan('Lån C', minimum: 0)]);
    }],
    'a cleared loan that owes again' => [function (array $loans): Closure {
        $debt = PersonalHome::collected(test()->sam, $loans);
        $loan = loanNamed($debt, 'Lån B');
        test()->loans->setBalances($debt, PersonalHome::month('2027-02'), [$loan->id => Money::zero('SEK')]);
        test()->debts->setPlan($debt, minimumsFrom('2027-02'), replaceLater: false);

        return fn () => test()->loans->setBalances($debt, PersonalHome::month('2027-03'), [$loan->id => Money::of(100, 'SEK')]);
    }],
]);

it('refuses a change that leaves another loan without a minimum', function (LoanDraft $loan, ?Closure $before, Closure $change): void {
    // Lån B is cleared before June, when the minimums take over, so it needs none.
    $debt = PersonalHome::collected($this->sam, [$loan, PersonalHome::loan('Lån B', 300000, '9', 0)], PersonalHome::plan('2027-01', 150000));
    $before?->__invoke($debt);
    $this->debts->setPlan($debt, minimumsFrom('2027-06'), replaceLater: false);
    $rows = loanRows();

    expect(fn () => $change($debt))->toThrow(PersonalChangeRefused::class, NEEDS_MINIMUM)
        ->and(loanRows())->toEqual($rows)
        ->and(DebtForecasts::for($this->sam)->loansWithoutMinimum($debt, PersonalHome::month('2027-01')))->toBe([]);
})->with([
    'add' => [
        fn (): LoanDraft => PersonalHome::loan(balance: 200000, minimum: 10000),
        null,
        fn (PersonalDebt $debt): array => test()->loans->add($debt, PersonalHome::month('2027-02'), [PersonalHome::loan('Lån C', 5000000, '20')]),
    ],
    'setTerms' => [
        fn (): LoanDraft => PersonalHome::loan(percent: '5', minimum: 50000),
        null,
        fn (PersonalDebt $debt): DebtLoanTerms => test()->loans->setTerms(loanNamed($debt), loanTermsFrom('2027-02')),
    ],
    'setBalances' => [
        fn (): LoanDraft => PersonalHome::loan(balance: 200000, minimum: 10000),
        null,
        fn (PersonalDebt $debt) => test()->loans->setBalances($debt, PersonalHome::month('2027-02'), [loanNamed($debt)->id => Money::of(5000000, 'SEK')]),
    ],
    'removeTerms' => [
        fn (): LoanDraft => PersonalHome::loan(),
        fn (PersonalDebt $debt): DebtLoanTerms => test()->loans->setTerms(loanNamed($debt), loanTermsFrom('2027-02', '5', 50000)),
        fn (PersonalDebt $debt) => test()->loans->removeTerms(loanNamed($debt)->terms()->get()->last()),
    ],
    'removeBalance' => [
        fn (): LoanDraft => PersonalHome::loan(),
        fn (PersonalDebt $debt) => test()->loans->setBalances($debt, PersonalHome::month('2027-02'), [loanNamed($debt)->id => Money::of(200000, 'SEK')]),
        fn (PersonalDebt $debt) => test()->loans->removeBalance(loanNamed($debt)->balances()->get()->last()),
    ],
]);

it('refuses to remove a loan whose minimum pays the interest of others', function (): void {
    // A minimum above the interest covers what the minimum of Lån A lacks of its own.
    $debt = PersonalHome::collected($this->sam, [PersonalHome::loan(balance: 1000000, percent: '24', minimum: 10000), PersonalHome::loan('Lån B', 500000, '0', 100000)], minimumsFrom());
    $this->debts->setPlan($debt, PersonalHome::plan('2027-07', 640000), replaceLater: false);
    $this->debts->setPlan($debt, minimumsFrom('2027-09'), replaceLater: false);
    // Cleared in August, before the minimums take over again.
    $this->loans->add($debt, PersonalHome::month('2027-07'), [PersonalHome::loan('Lån C', 200000, '0', 0)]);
    expect(DebtForecasts::for($this->sam)->of($debt)->outcome)->toBe(DebtOutcome::PaidOff);
    $rows = loanRows();

    expect(fn () => $this->loans->remove(loanNamed($debt, 'Lån B')))->toThrow(PersonalChangeRefused::class, NEEDS_MINIMUM)
        ->and(loanRows())->toEqual($rows);
});

it('allows it when the loan without one is cleared', function (): void {
    $debt = PersonalHome::collected($this->sam, [PersonalHome::loan(), PersonalHome::loan('Lån B', 1500000, '9', 0)]);
    $this->loans->setBalances($debt, PersonalHome::month('2027-02'), [loanNamed($debt, 'Lån B')->id => Money::zero('SEK')]);

    $plan = $this->debts->setPlan($debt, new DebtPlan(PersonalHome::month('2027-02'), PaymentWay::Minimum, 77700, null, PaymentInterval::Month, PersonalHome::month('2027-02'), 0), replaceLater: false);

    // An amount that is not used is not kept.
    expect($plan->only(['way', 'amount_minor']))->toBe(['way' => PaymentWay::Minimum, 'amount_minor' => 0])
        ->and(DebtForecasts::for($this->sam)->lineIn($debt, PersonalHome::month('2027-02'))?->plannedMinor)->toBe(90000);
});

it('lets the loans that lack a minimum get one after the other', function (): void {
    $debt = PersonalHome::collected($this->sam, plan: minimumsFrom());
    // As when a lower payment entered afterwards leaves something on a loan that was to be cleared.
    DB::table('personal_debt_loan_terms')->update(['minimum_minor' => 0]);

    $this->loans->setTerms(loanNamed($debt), loanTermsFrom('2027-01'));
    $this->loans->setTerms(loanNamed($debt, 'Lån B'), loanTermsFrom('2027-01', '9', 40000));

    expect(DebtForecasts::for($this->sam)->of($debt)->payments())->toBe(64);
});

it('refuses the 21st loan', function (): void {
    $message = 'A debt can have at most 20 loans.';
    $loans = fn (int $count): array => array_map(fn (int $number): LoanDraft => PersonalHome::loan('Lån '.$number, 100000), range(1, $count));

    expect(fn (): PersonalDebt => PersonalHome::collected($this->sam, $loans(21)))->toThrow(PersonalChangeRefused::class, $message)
        ->and(PersonalDebt::query()->count())->toBe(0);

    $debt = PersonalHome::collected($this->sam, $loans(19));
    expect(fn () => $this->loans->add($debt, PersonalHome::month('2027-02'), $loans(2)))->toThrow(PersonalChangeRefused::class, $message)
        ->and($debt->loans()->count())->toBe(19);

    $this->loans->add($debt, PersonalHome::month('2027-02'), $loans(1));
    expect($debt->loans()->count())->toBe(LoanEditor::MAX_LOANS);
});

it('refuses to remove the only loan or one that is paid on', function (string $settle): void {
    $only = PersonalHome::collected($this->sam, [PersonalHome::loan()], name: 'Andra lån');
    expect(fn () => $this->loans->remove(loanNamed($only)))->toThrow(PersonalChangeRefused::class, 'It is the only loan of the debt. Delete the debt instead.');

    $debt = PersonalHome::collected($this->sam);
    settleLoans('2027-02', $settle);
    $this->loans->add($debt, PersonalHome::month('2027-03'), [PersonalHome::loan('Lån C')]);

    // Lån A is from January, and February is settled.
    expect(fn () => $this->loans->remove(loanNamed($debt)))->toThrow(PersonalChangeRefused::class, 'Payments have been made on the loan, so it cannot be deleted. If it is paid off, enter 0 as its balance.')
        ->and($debt->loans()->count())->toBe(3);

    $this->loans->remove(loanNamed($debt, 'Lån C'));
    expect($debt->loans()->pluck('name')->all())->toBe(['Lån A', 'Lån B'])
        ->and(DebtLoanBalance::query()->count())->toBe(3)
        ->and(DebtLoanTerms::query()->count())->toBe(3);
})->with(['closed', 'paid']);

it('refuses a change of a loan from a month that is settled', function (string $settle, string $change, bool $refused): void {
    $debt = PersonalHome::collected($this->sam);
    $loan = loanNamed($debt);
    $month = PersonalHome::month('2027-02');
    $this->loans->setBalances($debt, $month, [$loan->id => Money::of(3900000, 'SEK')]);
    $terms = $this->loans->setTerms($loan, loanTermsFrom('2027-02', '12'));
    settleLoans('2027-02', $settle);
    $before = loanRows();

    $write = fn () => match ($change) {
        'setBalances' => $this->loans->setBalances($debt, $month, [$loan->id => Money::of(1, 'SEK')]),
        'removeBalance' => $this->loans->removeBalance($loan->balances()->get()->last()),
        'add' => $this->loans->add($debt, $month, [PersonalHome::loan('Lån C')]),
        'setTerms' => $this->loans->setTerms($loan, loanTermsFrom('2027-02', '7')),
        'removeTerms' => $this->loans->removeTerms($terms),
        'setPlan' => $this->debts->setPlan($debt, PersonalHome::plan('2027-02', 200000), replaceLater: false),
        default => throw new LogicException,
    };

    if ($refused) {
        expect($write)->toThrow(PersonalChangeRefused::class, 'closed or already paid')->and(loanRows())->toEqual($before);
    } else {
        $write();
        expect(loanRows())->not->toEqual($before);
    }
})->with(function (): Generator {
    foreach (['setBalances', 'removeBalance', 'add', 'setTerms', 'removeTerms', 'setPlan'] as $change) {
        yield $change.' when closed' => ['closed', $change, true];
        yield $change.' when paid' => ['paid', $change, in_array($change, ['setTerms', 'removeTerms', 'setPlan'], true)];
    }
});

it('removes what was entered by mistake, but never the first of a loan', function (): void {
    $debt = PersonalHome::collected($this->sam);
    $loan = loanNamed($debt);
    $this->loans->setBalances($debt, PersonalHome::month('2027-02'), [$loan->id => Money::of(100, 'SEK')]);
    $terms = $this->loans->setTerms($loan, loanTermsFrom('2027-02', '7'));
    [$first, $second] = $loan->balances()->get()->all();
    $firstTerms = $loan->terms()->firstOrFail();

    expect(fn () => $this->loans->removeBalance($first))->toThrow(PersonalChangeRefused::class, 'The debt needs this one')
        ->and(fn () => $this->loans->removeTerms($firstTerms))->toThrow(PersonalChangeRefused::class, 'The debt needs this one');

    $this->loans->removeBalance($second);
    $this->loans->removeTerms($terms);

    expect(loanBalances($loan))->toBe([['2027-01', 4000000]])
        ->and(loanTermsOf($loan))->toBe([['2027-01', '14.0000', 90000]])
        ->and(fn () => $this->loans->removeBalance($second))->toThrow(ModelNotFoundException::class)
        ->and(fn () => $this->loans->removeTerms($terms))->toThrow(ModelNotFoundException::class);
});

it('refuses what is before the debt or the loan', function (): void {
    $debt = PersonalHome::collected($this->sam);
    [$later] = $this->loans->add($debt, PersonalHome::month('2027-03'), [PersonalHome::loan('Lån C')]);
    $message = 'The debt is entered from a later month.';

    expect(fn () => $this->loans->add($debt, PersonalHome::month('2026-12'), [PersonalHome::loan('Lån D')]))->toThrow(PersonalChangeRefused::class, $message)
        ->and(fn () => $this->loans->setTerms($later, loanTermsFrom('2027-02')))->toThrow(PersonalChangeRefused::class, $message)
        ->and(fn () => $this->debts->setPlan($debt, PersonalHome::plan('2026-12'), replaceLater: false))->toThrow(PersonalChangeRefused::class, $message)
        ->and($debt->loans()->count())->toBe(3);
});

it('refuses balances and rates on the debt itself', function (): void {
    $debt = PersonalHome::collected($this->sam);
    // As they are never stored: even then they are not the editor's of debts.
    $balance = PersonalDebtBalance::factory()->for($debt, 'debt')->create();
    $rate = PersonalDebtRate::factory()->for($debt, 'debt')->create();
    // What the caller holds does not count, only what is stored.
    $debt->kind = DebtKind::Loan;

    foreach ([
        fn () => $this->debts->setBalance($debt, PersonalHome::month('2027-02'), Money::of(1, 'SEK')),
        fn () => $this->debts->removeBalance($balance),
        fn () => $this->debts->setRate($debt, new DebtRate(PersonalHome::month('2027-02'), '1', 0)),
        fn () => $this->debts->removeRate($rate),
        fn () => $this->debts->create($this->sam, new DebtDraft('Lån', DebtKind::Collected, Money::of(1, 'SEK'), PersonalHome::month('2027-01'), new DebtRate(PersonalHome::month('2027-01'), '1', 0), PersonalHome::plan('2027-01'), null, false)),
    ] as $write) {
        expect($write)->toThrow(PersonalChangeRefused::class, COLLECTED_HAS_LOANS);
    }

    expect([PersonalDebt::query()->count(), PersonalDebtBalance::query()->count(), PersonalDebtRate::query()->count()])->toBe([1, 1, 1]);
});

it('refuses loans on a debt that is not collected', function (): void {
    $debt = PersonalHome::debt($this->sam);
    $message = 'Loans can only be entered on a debt that is made of loans.';

    expect(fn () => $this->loans->add($debt, PersonalHome::month('2027-02'), [PersonalHome::loan()]))->toThrow(PersonalChangeRefused::class, $message)
        ->and(fn () => $this->loans->setBalances($debt, PersonalHome::month('2027-02'), []))->toThrow(PersonalChangeRefused::class, $message)
        ->and(DebtLoan::query()->count())->toBe(0);
});

it('refuses other ways of paying', function (DebtPlan $plan): void {
    $message = 'This way of paying is not for this kind of debt.';
    expect(fn (): PersonalDebt => PersonalHome::collected($this->sam, plan: $plan))->toThrow(PersonalChangeRefused::class, $message)
        ->and(PersonalDebt::query()->count())->toBe(0);

    $debt = PersonalHome::collected($this->sam);
    expect(fn () => $this->debts->setPlan($debt, $plan, replaceLater: false))->toThrow(PersonalChangeRefused::class, $message)
        ->and(fn () => $this->debts->tryPlan($debt, $plan))->toThrow(PersonalChangeRefused::class, $message)
        ->and($debt->plans()->sole()->amount_minor)->toBe(180000);
})->with([
    'straight amortisation' => fn (): DebtPlan => PersonalHome::plan('2027-01', way: PaymentWay::Straight),
    'a whole bill' => fn (): DebtPlan => PersonalHome::plan('2027-01', way: PaymentWay::Full),
    'a lowest amount' => fn (): DebtPlan => new DebtPlan(PersonalHome::month('2027-01'), PaymentWay::Lowest, 100, '3', PaymentInterval::Month, PersonalHome::month('2027-01'), 0),
    'every quarter' => fn (): DebtPlan => PersonalHome::plan('2027-01', interval: PaymentInterval::Quarter),
    'due later' => fn (): DebtPlan => PersonalHome::plan('2027-01', dueFrom: '2027-02'),
    'with purchases' => fn (): DebtPlan => PersonalHome::plan('2027-01', purchases: 1),
]);

it('refuses the minimum on a debt that is not collected', function (): void {
    $debt = PersonalHome::debt($this->sam);

    expect(fn () => $this->debts->setPlan($debt, minimumsFrom('2027-02'), replaceLater: false))->toThrow(PersonalChangeRefused::class, 'This way of paying is not for this kind of debt.');
});

it('refuses rows the database checks do not allow', function (string $table, array $values, string $constraint): void {
    $debt = PersonalHome::collected($this->sam);
    $loan = loanNamed($debt)->id;
    $row = [
        'personal_debts' => ['user_id' => $this->sam->id, 'name' => 'Soffan', 'kind' => 'instalment', 'currency' => 'SEK', 'moved_to_id' => $debt->id, 'moved_from' => '2027-05-01'],
        'personal_debt_plans' => ['personal_debt_id' => $debt->id, 'valid_from' => '2027-05-01', 'way' => 'minimum', 'amount_minor' => 0, 'interval' => 'month', 'due_from' => '2027-05-01', 'purchases_minor' => 0],
        'personal_debt_loan_balances' => ['loan_id' => $loan, 'month' => '2027-05-01', 'balance_minor' => 0],
        'personal_debt_loan_terms' => ['loan_id' => $loan, 'valid_from' => '2027-05-01', 'percent' => '100', 'minimum_minor' => 0],
    ][$table];

    expect(fn () => DB::transaction(fn () => DB::table($table)->insert(['id' => Str::uuid7(), ...$row, ...$values])))->toThrow(QueryException::class, $constraint);

    // The row itself is fine, so it was the changed value that was refused.
    expect(DB::table($table)->insert(['id' => Str::uuid7(), ...$row]))->toBeTrue();
})->with([
    'an unknown kind' => ['personal_debts', ['kind' => 'mortgage'], 'personal_debts_kind_known'],
    'a move without a month' => ['personal_debts', ['moved_from' => null], 'personal_debts_move_is_whole'],
    'a month without a move' => ['personal_debts', ['moved_to_id' => null], 'personal_debts_move_is_whole'],
    'a move on another day' => ['personal_debts', ['moved_from' => '2027-05-02'], 'personal_debts_moved_from_first_of_month'],
    'collected loans that move' => ['personal_debts', ['kind' => 'collected'], 'personal_debts_collected_not_moved'],
    'an unknown way' => ['personal_debt_plans', ['way' => 'some'], 'personal_debt_plans_way_known'],
    'the minimum with a percent' => ['personal_debt_plans', ['percent' => '3'], 'personal_debt_plans_percent_only_for_lowest'],
    'a balance below zero' => ['personal_debt_loan_balances', ['balance_minor' => -1], 'personal_debt_loan_balances_balance_not_negative'],
    'a balance on another day' => ['personal_debt_loan_balances', ['month' => '2027-05-31'], 'personal_debt_loan_balances_first_of_month'],
    'a second balance in a month' => ['personal_debt_loan_balances', ['month' => '2027-01-01'], 'personal_debt_loan_balances_loan_id_month_unique'],
    'a percent below zero' => ['personal_debt_loan_terms', ['percent' => '-0.0001'], 'personal_debt_loan_terms_percent_in_range'],
    'a percent above a hundred' => ['personal_debt_loan_terms', ['percent' => '100.0001'], 'personal_debt_loan_terms_percent_in_range'],
    'a minimum below zero' => ['personal_debt_loan_terms', ['minimum_minor' => -1], 'personal_debt_loan_terms_minimum_not_negative'],
    'terms from another day' => ['personal_debt_loan_terms', ['valid_from' => '2027-05-02'], 'personal_debt_loan_terms_valid_from_first_of_month'],
    'second terms in a month' => ['personal_debt_loan_terms', ['valid_from' => '2027-01-01'], 'personal_debt_loan_terms_loan_id_valid_from_unique'],
]);

it('does not let a debt move to itself or to one that is gone', function (): void {
    $debt = PersonalHome::debt($this->sam);
    $collected = PersonalHome::collected($this->sam);

    expect(fn () => DB::transaction(fn () => DB::table('personal_debts')->where('id', $debt->id)->update(['moved_to_id' => $debt->id, 'moved_from' => '2027-05-01'])))
        ->toThrow(QueryException::class, 'personal_debts_not_moved_to_itself');

    $debt->update(['moved_to_id' => $collected->id, 'moved_from' => '2027-05-01']);
    expect($debt->fresh()?->movedTo?->is($collected))->toBeTrue()
        ->and(fn () => DB::transaction(function () use ($collected): void {
            $collected->delete();
            DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
        }))->toThrow(QueryException::class, 'personal_debts_moved_to_id_foreign');

    // Both go with their owner.
    $this->home->household->update(['payer_id' => $this->home->kim->id]);
    $this->sam->delete();
    DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
    expect([PersonalDebt::query()->count(), DebtLoan::query()->count(), DebtLoanBalance::query()->count(), DebtLoanTerms::query()->count()])->toBe([0, 0, 0, 0]);
});

it('ends a debt before the month it moves', function (): void {
    $debt = PersonalHome::debt($this->sam);
    $card = PersonalHome::debt($this->sam, 'Kreditkort', DebtKind::Card);
    $collected = PersonalHome::collected($this->sam);
    // From its first month: it has no month at all.
    $whole = PersonalHome::debt($this->sam, 'Soffan', DebtKind::Instalment);
    // Grown past what can be counted before it moved.
    $grown = PersonalHome::debt($this->sam, 'Billån', balance: LineConverter::MAX_BASE_MINOR, plan: PersonalHome::plan(minor: 100));

    foreach ([[$debt, '2027-03-01'], [$card, '2027-03-01'], [$whole, '2026-12-01'], [$grown, '2027-03-01']] as [$moved, $from]) {
        $moved->update(['moved_to_id' => $collected->id, 'moved_from' => $from]);
    }

    $forecasts = DebtForecasts::for($this->sam);
    $unknown = fn (PersonalDebt $debt, string $month): bool => $forecasts->isUnknownIn($debt, PersonalHome::month($month));

    expect($forecasts->of($debt)->outcome)->toBe(DebtOutcome::Moved)
        ->and($forecasts->of($debt)->rows())->toHaveCount(3)
        ->and([$unknown($debt, '2027-02'), $unknown($debt, '2027-03'), $unknown($debt, '2030-01'), $unknown($card, '2027-03'), $unknown($whole, '2027-01')])->toBe([false, false, false, false, false])
        ->and([$unknown($grown, '2027-02'), $unknown($grown, '2027-03')])->toBe([true, false])
        ->and($forecasts->lineIn($card, PersonalHome::month('2027-03')))->toBeNull();

    $stored = $card->refresh();
    expect([$stored->isCardInUseIn(CarbonImmutable::parse('2027-02-28')), $stored->isCardInUseIn(CarbonImmutable::parse('2027-03-01'))])->toBe([true, false]);
});

it('takes a loan that came with a move only with the debt that moves', function (): void {
    $marked = new LoanDraft('Lån C', Money::of(100, 'SEK'), '1', 0, cameWithMove: true);
    $debt = PersonalHome::collected($this->sam);
    $moves = [PersonalHome::debt($this->sam)];
    $before = loanRows();
    $refused = 'Choose both the debts that move here and which of the loans came from them.';

    expect(fn (): PersonalDebt => PersonalHome::collected($this->sam, [$marked]))->toThrow(PersonalChangeRefused::class, $refused)
        ->and(fn () => $this->loans->add($debt, PersonalHome::month('2027-02'), [$marked]))->toThrow(PersonalChangeRefused::class, $refused)
        ->and(fn (): PersonalDebt => PersonalHome::collected($this->sam, moves: $moves))->toThrow(PersonalChangeRefused::class, $refused)
        ->and(fn () => $this->loans->add($debt, PersonalHome::month('2027-02'), [PersonalHome::loan('Lån C')], $moves))->toThrow(PersonalChangeRefused::class, $refused)
        ->and(loanRows())->toEqual($before);
});

it('refuses loans that together are more than can be counted', function (Closure $write): void {
    $half = intdiv(LineConverter::MAX_BASE_MINOR, 2);
    $debt = PersonalHome::collected($this->sam, [PersonalHome::loan(balance: $half, percent: '0', minimum: 0), PersonalHome::loan('Lån B', $half, '0', 0)], PersonalHome::plan('2027-01', 0));
    $before = loanRows();

    expect(fn () => $write($debt, $half))->toThrow(PersonalChangeRefused::class, 'The loans are too large together.')
        ->and(loanRows())->toEqual($before);
})->with([
    'create' => [fn (PersonalDebt $debt, int $half): PersonalDebt => PersonalHome::collected(test()->sam, [PersonalHome::loan(balance: $half), PersonalHome::loan(balance: $half + 1)])],
    'add' => [fn (PersonalDebt $debt): array => test()->loans->add($debt, PersonalHome::month('2027-02'), [PersonalHome::loan(balance: 1)])],
    'setBalances of one' => [fn (PersonalDebt $debt, int $half) => test()->loans->setBalances($debt, PersonalHome::month('2027-02'), [loanNamed($debt)->id => Money::of($half + 1, 'SEK')])],
    'a balance that is too much with a later one' => [function (PersonalDebt $debt, int $half): void {
        DB::transaction(function () use ($debt, $half): void {
            test()->loans->setBalances($debt, PersonalHome::month('2027-02'), [loanNamed($debt)->id => Money::zero('SEK')]);
            test()->loans->setBalances($debt, PersonalHome::month('2027-04'), [loanNamed($debt, 'Lån B')->id => Money::of(2 * $half, 'SEK')]);
            test()->loans->setBalances($debt, PersonalHome::month('2027-03'), [loanNamed($debt)->id => Money::of(1, 'SEK')]);
        });
    }],
]);

it('refuses to remove a balance when the loans together are then more than can be counted', function (): void {
    $half = intdiv(LineConverter::MAX_BASE_MINOR, 2);
    $debt = PersonalHome::collected($this->sam, [PersonalHome::loan(balance: $half, percent: '0', minimum: 0), PersonalHome::loan('Lån B', $half, '0', 0)], PersonalHome::plan('2027-01', 0));
    $this->loans->setBalances($debt, PersonalHome::month('2027-02'), [loanNamed($debt)->id => Money::zero('SEK')]);
    $this->loans->setBalances($debt, PersonalHome::month('2027-03'), [loanNamed($debt, 'Lån B')->id => Money::of($half + 1, 'SEK')]);

    expect(fn () => $this->loans->removeBalance(loanNamed($debt)->balances()->get()->last()))->toThrow(PersonalChangeRefused::class, 'The loans are too large together.')
        ->and(loanBalances(loanNamed($debt)))->toBe([['2027-01', $half], ['2027-02', 0]]);
});

it('lets loans that have outgrown what can be counted be corrected', function (): void {
    $debt = PersonalHome::collected($this->sam, [PersonalHome::loan(balance: LineConverter::MAX_BASE_MINOR - 1, minimum: 0), PersonalHome::loan('Lån B', 1, '9', 0)], PersonalHome::plan('2027-01', 0));
    $this->loans->setBalances($debt, PersonalHome::month('2027-03'), [loanNamed($debt)->id => Money::of(100, 'SEK')]);

    expect(loanBalances(loanNamed($debt)))->toHaveCount(2);
});

it('refuses values the columns are not for without repeating them', function (Closure $write): void {
    $debt = PersonalHome::collected($this->sam);
    $before = loanRows();
    $caught = null;

    try {
        $write($this->loans, $debt);
    } catch (Throwable $throwable) {
        $caught = $throwable;
    }

    expect($caught)->toBeInstanceOf(InvalidArgumentException::class)
        // One at a time: given together, only all of them would fail.
        ->and($caught?->getMessage())->not->toContain('Hemlig')->not->toContain('1000000000001')->not->toContain('77')
        ->and(loanRows())->toEqual($before);
})->with([
    'a long name of a loan' => [fn (): PersonalDebt => PersonalHome::collected(test()->sam, [PersonalHome::loan('Hemlig'.str_repeat('ö', 95))])],
    'a long new name' => [fn (LoanEditor $editor, PersonalDebt $debt) => $editor->rename(loanNamed($debt), 'Hemlig'.str_repeat('ö', 95))],
    'a long name of the debt' => [fn (): PersonalDebt => PersonalHome::collected(test()->sam, name: 'Hemlig'.str_repeat('ö', 95))],
    'an unknown currency' => [fn (): PersonalDebt => PersonalHome::collected(test()->sam, [PersonalHome::loan(currency: 'XYZ')], currency: 'XYZ')],
    'a plan from another month' => [fn (): PersonalDebt => PersonalHome::collected(test()->sam, plan: PersonalHome::plan('2027-02'))],
    'no loans' => [fn (): PersonalDebt => PersonalHome::collected(test()->sam, [])],
    'a month before 1900' => [fn (): PersonalDebt => PersonalHome::collected(test()->sam, from: '1899-12')],
    'a loan after 2100' => [fn (LoanEditor $editor, PersonalDebt $debt): array => $editor->add($debt, PersonalHome::month('2101-01'), [PersonalHome::loan()])],
    'a balance after 2100' => [fn (LoanEditor $editor, PersonalDebt $debt): bool => $editor->setBalances($debt, PersonalHome::month('2101-01'), [])],
    'a percent with five decimals' => [fn (LoanEditor $editor, PersonalDebt $debt): DebtLoanTerms => $editor->setTerms(loanNamed($debt), loanTermsFrom('2027-02', '0.77777'))],
    'a percent above a hundred' => [fn (LoanEditor $editor, PersonalDebt $debt): array => $editor->add($debt, PersonalHome::month('2027-02'), [PersonalHome::loan(percent: '177')])],
    'a minimum below zero' => [fn (LoanEditor $editor, PersonalDebt $debt): DebtLoanTerms => $editor->setTerms(loanNamed($debt), loanTermsFrom('2027-02', minimum: -77))],
    'terms after 2100' => [fn (LoanEditor $editor, PersonalDebt $debt): DebtLoanTerms => $editor->setTerms(loanNamed($debt), loanTermsFrom('2101-01'))],
]);

it('takes a loan only in the currency of the debt', function (): void {
    $debt = PersonalHome::collected($this->sam);

    expect(fn (): PersonalDebt => PersonalHome::collected($this->sam, [PersonalHome::loan(currency: 'EUR')]))->toThrow(CurrencyMismatch::class)
        ->and(fn () => $this->loans->add($debt, PersonalHome::month('2027-02'), [PersonalHome::loan(currency: 'EUR')]))->toThrow(CurrencyMismatch::class)
        ->and(DebtLoan::query()->count())->toBe(2);
});

it('compares the currencies of a new debt before anything is stored', function (string $currency): void {
    $queries = 0;
    DB::listen(function () use (&$queries): void {
        $queries++;
    });

    expect(fn (): PersonalDebt => PersonalHome::collected($this->sam, currency: $currency))->toThrow(CurrencyMismatch::class)
        ->and($queries)->toBe(0);
})->with(['another one' => 'EUR', 'one there is no room for' => 'KRONOR']);

it('changes and deletes a collected debt as any other', function (): void {
    $debt = PersonalHome::collected($this->sam);
    $kept = PersonalHome::collected($this->home->kim);
    $this->debts->change($debt, ['name' => 'Mina lån', 'shared' => true]);

    expect($debt->fresh()?->only(['name', 'shared']))->toBe(['name' => 'Mina lån', 'shared' => true])
        ->and(fn () => $this->debts->end($debt, PersonalHome::month('2027-02')))->toThrow(PersonalChangeRefused::class, 'Only a card can be ended.');

    $this->debts->delete($debt);
    expect(DebtLoan::query()->pluck('personal_debt_id')->unique()->all())->toBe([$kept->id])
        ->and([DebtLoanBalance::query()->count(), DebtLoanTerms::query()->count(), PersonalDebtPlan::query()->count()])->toBe([2, 2, 1]);
});

it('counts a collected debt among the 50', function (): void {
    PersonalDebt::factory()->for($this->sam)->count(DebtEditor::MAX_DEBTS)->create();

    expect(fn (): PersonalDebt => PersonalHome::collected($this->sam))->toThrow(PersonalChangeRefused::class, 'You can have at most 50 debts.');
});

it('refuses to change the loans of someone who is gone', function (): void {
    $robin = User::factory()->create(['name' => 'Robin']);
    $debt = PersonalHome::collected($robin);
    $loan = loanNamed($debt);
    [$balance, $terms] = [$loan->balances()->sole(), $loan->terms()->sole()];
    $robin->delete();

    foreach ([
        fn (): PersonalDebt => PersonalHome::collected($robin),
        fn () => $this->loans->add($debt, PersonalHome::month('2027-02'), [PersonalHome::loan()]),
        fn () => $this->loans->rename($loan, 'Lån C'),
        fn () => $this->loans->remove($loan),
        fn () => $this->loans->setTerms($loan, loanTermsFrom('2027-02')),
        fn () => $this->loans->removeTerms($terms),
        fn () => $this->loans->setBalances($debt, PersonalHome::month('2027-02'), [$loan->id => Money::zero('SEK')]),
        fn () => $this->loans->removeBalance($balance),
    ] as $write) {
        expect($write)->toThrow(ModelNotFoundException::class);
    }
});

it('locks the row of the owner before anything else, and no household table', function (Closure $write): void {
    $debt = PersonalHome::collected($this->sam);
    $loan = loanNamed($debt);
    $this->loans->setBalances($debt, PersonalHome::month('2027-02'), [$loan->id => Money::of(100, 'SEK')]);
    $this->loans->setTerms($loan, loanTermsFrom('2027-02'));

    $write = $write($this->loans, $debt, $loan);

    $statements = [];
    DB::listen(function (QueryExecuted $query) use (&$statements): void {
        $statements[] = $query->sql;
    });
    $write();

    expect($statements[0])->toStartWith('select * from "users" where')->toEndWith('for no key update');

    foreach ($statements as $sql) {
        expect($sql)->toMatch('/^(select|(insert into|update|delete from) "personal_(debts|debt_plans|debt_loans|debt_loan_balances|debt_loan_terms|month_lines)")/');
    }

    $locks = array_values(array_filter($statements, fn (string $sql): bool => preg_match('/ for (update|no key update|share|key share)$/', $sql) === 1));
    expect($locks)->toHaveCount(2)
        ->and($locks[1])->toStartWith('select * from "personal_months" where')->toEndWith('order by "month" asc for update');
})->with([
    'create' => [fn (): Closure => fn (): PersonalDebt => PersonalHome::collected(test()->sam)],
    'add' => [fn (LoanEditor $editor, PersonalDebt $debt): Closure => fn (): array => $editor->add($debt, PersonalHome::month('2027-02'), [PersonalHome::loan()])],
    'rename' => [fn (LoanEditor $editor, PersonalDebt $debt, DebtLoan $loan): Closure => fn () => $editor->rename($loan, 'Lån C')],
    'remove' => [fn (LoanEditor $editor, PersonalDebt $debt, DebtLoan $loan): Closure => fn () => $editor->remove($loan)],
    'setTerms' => [fn (LoanEditor $editor, PersonalDebt $debt, DebtLoan $loan): Closure => fn (): DebtLoanTerms => $editor->setTerms($loan, loanTermsFrom('2027-03'))],
    'removeTerms' => [function (LoanEditor $editor, PersonalDebt $debt, DebtLoan $loan): Closure {
        $terms = $loan->terms()->get()->last();

        return fn () => $editor->removeTerms($terms);
    }],
    'setBalances' => [fn (LoanEditor $editor, PersonalDebt $debt, DebtLoan $loan): Closure => fn (): bool => $editor->setBalances($debt, PersonalHome::month('2027-03'), [$loan->id => Money::zero('SEK')])],
    'removeBalance' => [function (LoanEditor $editor, PersonalDebt $debt, DebtLoan $loan): Closure {
        $balance = $loan->balances()->get()->last();

        return fn () => $editor->removeBalance($balance);
    }],
]);

it('writes nothing to the audit trail', function (): void {
    $this->actingAs($this->sam);
    $before = DB::table('audits')->count();

    $debt = PersonalHome::collected($this->sam);
    $loan = loanNamed($debt);
    [$added] = $this->loans->add($debt, PersonalHome::month('2027-02'), [PersonalHome::loan('Lån C')]);
    $this->loans->rename($loan, 'Lån D');
    $this->loans->setBalances($debt, PersonalHome::month('2027-02'), [$loan->id => Money::zero('SEK')]);
    $this->loans->removeBalance($loan->balances()->get()->last());
    $this->loans->removeTerms($this->loans->setTerms($loan, loanTermsFrom('2027-02')));
    $this->loans->remove($added);

    $this->debts->delete($debt);

    expect(DB::table('audits')->count())->toBe($before);

    // The trail does record a change of the household, so the count means something.
    $this->home->household->update(['name' => 'Our home']);
    expect(DB::table('audits')->count())->toBe($before + 1);
});

it('reads any number of loans in the same queries', function (): void {
    $count = function (): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $forecasts = DebtForecasts::for($this->sam);
        array_map($forecasts->of(...), $forecasts->debts());
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
    PersonalHome::debt($this->sam);
    $without = $count();
    PersonalHome::collected($this->sam, [PersonalHome::loan()]);
    $one = $count();
    PersonalHome::collected($this->sam);
    $debt = PersonalHome::collected($this->sam);
    $this->loans->add($debt, PersonalHome::month('2027-02'), [PersonalHome::loan('Lån C'), PersonalHome::loan('Lån D')]);

    expect($count())->toBe($one)
        ->and($one)->toBeLessThanOrEqual($without + 3);
});

it('keeps the texts and amounts of a failed change out of the log', function (string $method, string $table, Closure $write): void {
    $debt = PersonalHome::collected($this->sam);
    $loan = loanNamed($debt);
    // The write itself fails in the database, as it would for a reason nobody foresaw.
    // By a trigger, as the message of a check repeats the row.
    DB::unprepared(<<<SQL
        CREATE FUNCTION takes_nothing() RETURNS trigger LANGUAGE plpgsql AS \$\$ BEGIN RAISE EXCEPTION 'Nothing is taken.'; END \$\$;
        CREATE TRIGGER takes_nothing BEFORE INSERT OR UPDATE ON {$table} FOR EACH ROW EXECUTE FUNCTION takes_nothing();
        SQL);
    $caught = null;

    $log = loggedDuring(function () use ($write, $debt, $loan, &$caught): void {
        try {
            $write($this->loans, $debt, $loan);
        } catch (QueryException $queryException) {
            $caught = $queryException;
            report($queryException);
        }
    });

    expect($log)->toContain('Nothing is taken.', "LoanEditor->{$method}(Object(App\\", 'Object(SensitiveParameterValue)')
        // One at a time: given together, only all of them would fail.
        ->not->toContain('Hemlig')
        ->not->toContain('7654321')
        ->not->toContain('77.77');

    $arguments = collect($caught?->getTrace())
        ->filter(fn (array $frame): bool => str_starts_with($frame['class'] ?? '', 'App\\Personal\\'))
        ->flatMap(fn (array $frame): array => $frame['args'] ?? []);

    expect($arguments)->not->toBeEmpty()
        ->and($arguments->filter(fn (mixed $argument): bool => $argument instanceof Money || $argument instanceof LoanRate || $argument instanceof LoanDraft || $argument instanceof CollectedDraft || $argument instanceof DebtPlan)->all())->toBe([]);
})->with([
    'create' => ['create', 'personal_debt_loans', fn (LoanEditor $editor): PersonalDebt => $editor->create(test()->sam, new CollectedDraft('Hemligt', 'SEK', PersonalHome::month('2027-01'), [PersonalHome::loan('Hemligt lån', 7654321, '77.77')], PersonalHome::plan('2027-01'), 'Hemlig text', false))],
    'add' => ['add', 'personal_debt_loan_terms', fn (LoanEditor $editor, PersonalDebt $debt): array => $editor->add($debt, PersonalHome::month('2027-02'), [PersonalHome::loan('Hemligt lån', 7654321, '77.77')])],
    'rename' => ['rename', 'personal_debt_loans', fn (LoanEditor $editor, PersonalDebt $debt, DebtLoan $loan) => $editor->rename($loan, 'Hemligt lån')],
    'setTerms' => ['setTerms', 'personal_debt_loan_terms', fn (LoanEditor $editor, PersonalDebt $debt, DebtLoan $loan): DebtLoanTerms => $editor->setTerms($loan, loanTermsFrom('2027-02', '77.77', 7654321))],
    'setBalances' => ['setBalances', 'personal_debt_loan_balances', fn (LoanEditor $editor, PersonalDebt $debt, DebtLoan $loan): bool => $editor->setBalances($debt, PersonalHome::month('2027-02'), [$loan->id => Money::of(7654321, 'SEK')])],
]);

it('tells a refusal in the language of the caller, without a name or an amount', function (string $method, string $swedish): void {
    app()->setLocale('en');
    $english = PersonalChangeRefused::{$method}()->getMessage();
    app()->setLocale('sv');

    expect(PersonalChangeRefused::{$method}()->getMessage())->toBe($swedish)->not->toBe($english);
})->with([
    ['tooManyLoans', 'En skuld kan ha högst 20 lån.'],
    ['loanNeedsMinimum', 'Ett lån skulle ha något kvar att betala när skulden betalas med lånens minsta belopp, men har inget minsta belopp då. Det kan vara ett annat lån än det du ändrar. Ange ett minsta belopp över 0 för det.'],
    ['loanIsPaid', 'Betalningar har gjorts på lånet, så det kan inte tas bort. Är det slutbetalt anger du 0 som saldo.'],
    ['notCollected', 'Lån kan bara läggas in på en skuld som består av lån.'],
    ['collectedHasLoans', 'Den här skulden består av lån. Lägg in saldon och räntor på varje lån.'],
    ['onlyLoan', 'Det är skuldens enda lån. Ta bort skulden i stället.'],
]);
