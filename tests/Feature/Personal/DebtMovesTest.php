<?php

declare(strict_types=1);

use App\Ledger\EntryKind;
use App\Ledger\EntryRecorder;
use App\Ledger\SplitMode;
use App\Models\User;
use App\Money\Money;
use App\Personal\Debts\DebtEditor;
use App\Personal\Debts\DebtForecasts;
use App\Personal\Debts\DebtKind;
use App\Personal\Debts\DebtLoan;
use App\Personal\Debts\DebtMoves;
use App\Personal\Debts\DebtOutcome;
use App\Personal\Debts\DebtOverview;
use App\Personal\Debts\DebtPlan;
use App\Personal\Debts\DebtRate;
use App\Personal\Debts\DebtView;
use App\Personal\Debts\LoanEditor;
use App\Personal\Debts\LoanRate;
use App\Personal\Debts\PaymentWay;
use App\Personal\Debts\PersonalDebt;
use App\Personal\Exceptions\PersonalChangeRefused;
use App\Personal\Expenses\CardMarks;
use App\Personal\Expenses\ExpenseDraft;
use App\Personal\Expenses\ExpenseEditor;
use App\Personal\PaymentInterval;
use App\Personal\PersonalLineView;
use App\Personal\PersonalMonth;
use App\Personal\PersonalMonthEditor;
use App\Personal\PersonalMonthLine;
use App\Personal\PersonalMonths;
use App\Personal\PersonalMonthView;
use App\Personal\SharedPayments;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Tests\Support\PersonalHome;
use Tests\Support\SpendingHome;

/*
 * Sam is paid 30 000 and the household takes 10 958,30, so 19 041,70 is left before anything else. Privatlån is 20 000 at 12 %
 * from December 2026, paid with 1 000 a month. The collected debt is 55 000, paid with 1 800.
 */
beforeEach(function (): void {
    $this->travelTo('2027-01-17 10:00:00');

    $this->home = PersonalHome::make();
    $this->sam = $this->home->sam;
    PersonalHome::pay($this->sam, 3000000);
    $this->months = resolve(PersonalMonthEditor::class);
    $this->loans = resolve(LoanEditor::class);
    $this->debts = resolve(DebtEditor::class);
    $this->moves = resolve(DebtMoves::class);
});

const DEBT_IS_MOVED = 'The debt has been moved to another one';
const DEBT_CANNOT_MOVE = 'A debt cannot be moved if it is in another currency';

/** A debt of Lån A, which came with the move, and Lån B. */
function collectedFrom(string $month, PersonalDebt ...$moves): PersonalDebt
{
    return PersonalHome::collected(test()->sam, [PersonalHome::loan(cameWithMove: true), PersonalHome::loan('Lån B', 1500000, '9', 40000)], from: $month, moves: array_values($moves));
}

/** Opens the months one after the other, each when it comes. */
function openMoveMonths(string ...$months): void
{
    foreach ($months as $month) {
        test()->travelTo($month.'-17 10:00:00');
        test()->months->open(test()->sam, PersonalHome::month($month));
    }
}

function moveLine(PersonalDebt $debt, string $month): ?PersonalMonthLine
{
    return PersonalMonth::query()->where('user_id', test()->sam->id)->where('month', $month.'-01')->sole()->lines()->where('personal_debt_id', $debt->id)->first();
}

/**
 * What a month has of the debts that counts, by name, and what is left in it.
 *
 * @return array{array<string, int>, int|null}
 */
function moveFigures(PersonalMonthView $view): array
{
    $lines = array_filter($view->lines, fn (PersonalLineView $line): bool => $line->counts());

    return [array_column(array_map(fn (PersonalLineView $line): array => [$line->name, $line->planned->minor], $lines), 1, 0), $view->left?->minor];
}

/**
 * Every row about the debts and in the months, without the times it was written.
 *
 * @return array<string, list<array<string, mixed>>>
 */
function moveRows(): array
{
    $tables = ['personal_debts', 'personal_debt_balances', 'personal_debt_rates', 'personal_debt_plans', 'personal_debt_loans', 'personal_debt_loan_balances', 'personal_debt_loan_terms', 'personal_expenses', 'personal_card_marks', 'personal_months', 'personal_month_lines'];

    return array_combine($tables, array_map(fn (string $table): array => DB::table($table)->orderBy('id')->get()
        ->map(fn (stdClass $row): array => array_diff_key((array) $row, ['created_at' => true, 'updated_at' => true]))->all(), $tables));
}

function moveCard(int $balance = 500000, ?CarbonImmutable $ended = null): PersonalDebt
{
    $card = PersonalHome::debt(test()->sam, 'Kreditkort', DebtKind::Card, $balance, plan: PersonalHome::plan(way: PaymentWay::Full));

    if ($ended instanceof CarbonImmutable) {
        test()->debts->end($card, $ended);
    }

    return $card->refresh();
}

it('counts a moved debt once in every month', function (string $now): void {
    $debt = PersonalHome::debt($this->sam);
    openMoveMonths('2026-12', '2027-01', ...($now === '2027-02' ? ['2027-02'] : []));
    $collected = collectedFrom('2027-02', $debt);

    $sam = User::query()->findOrFail($this->sam->id);
    $months = PersonalMonths::coming($sam);
    $old = [['Privatlån' => 100000], 1904170 - 100000];
    $new = [['Samlingslånet' => 180000], 1904170 - 180000];

    foreach (['2026-12' => $old, '2027-01' => $old, ...($now === '2027-02' ? ['2027-02' => $new] : [])] as $month => $expected) {
        expect(moveFigures(PersonalMonths::showOrFail($sam, PersonalHome::month($month))))->toBe($expected, $month);
    }

    expect($months)->toHaveCount(12)
        ->and(array_map(moveFigures(...), $months))->toBe(array_fill(0, 12, $new))
        ->and($debt->refresh()->only(['moved_to_id']))->toBe(['moved_to_id' => $collected->id])
        ->and($debt->moved_from?->toDateString())->toBe('2027-02-01');
})->with(['from the present month' => '2027-02', 'from the next month' => '2027-01']);

it('counts it once in what is left', function (string $from, int $thisMonth, string $free): void {
    $debt = PersonalHome::debt($this->sam);
    $card = moveCard();
    openMoveMonths('2027-01');

    if ($from === '2027-02') {
        $this->months->setLine(moveLine($debt, '2027-01'), Money::of(100000, 'SEK'), null);
        $this->months->setLine(moveLine($card, '2027-01'), Money::of(20000, 'SEK'), null);
    }

    collectedFrom($from, $debt, $card);
    $overview = DebtOverview::of($this->sam);
    $names = fn (array $views): array => array_map(fn (DebtView $view): string => $view->debt->name, $views);

    expect($names($overview->debts))->toBe(['Samlingslånet'])
        ->and($names($overview->paidOff))->toBe(['Privatlån', 'Kreditkort'])
        ->and($overview->left?->minor)->toBe(5500000)
        ->and($overview->thisMonth?->minor)->toBe($thisMonth)
        ->and([$overview->never, $overview->inUse])->toBe([[], []])
        ->and($overview->debtFreeMonth?->format('Y-m'))->toBe($free);

    foreach ($overview->paidOff as $view) {
        expect([$view->left()->minor, $view->forecast->after12()['owed'], $view->nextPayment(), $view->isInUse(), $view->isWithoutPurchases(), $view->lowestPayment()])->toBe([0, 0, null, false, false, null])
            ->and($view->forecast->outcome)->toBe(DebtOutcome::Moved);
    }
})->with([
    'moved this month' => ['2027-01', 180000, '2030-01'],
    'moved next month after this payment' => ['2027-02', 120000, '2030-02'],
]);

it('counts a loan that starts later in what is left of the debt it is added to', function (string $from, bool $moves, bool $paid, int $left): void {
    $debt = PersonalHome::debt($this->sam);
    $collected = PersonalHome::collected($this->sam);
    openMoveMonths('2027-01');
    $this->months->setLine(moveLine($debt, '2027-01'), Money::of(100000, 'SEK'), null);

    if ($paid) {
        $this->months->setLine(moveLine($collected, '2027-01'), Money::of(180000, 'SEK'), null);
    }

    $lefts = fn (): array => [DebtView::find($this->sam, $collected->id)->left()->minor, DebtOverview::of($this->sam)->left?->minor];
    $before = $paid ? 5377917 : 5500000;
    // Privatlån owes 18 392 after January's payment.
    expect($lefts())->toBe([$before, $before + 1839200]);

    $this->loans->add($collected, PersonalHome::month($from), [PersonalHome::loan('Lån C', 1910000, cameWithMove: $moves)], $moves ? [$debt] : []);

    expect($lefts())->toBe([$left, $left + ($moves ? 0 : 1839200)]);
})->with([
    'a debt that moves next month' => ['2027-02', true],
    'a debt that moves later' => ['2027-04', true],
    'a new loan next month' => ['2027-02', false],
])->with([
    'before the payment of this month' => [false, 7410000],
    'after the payment of this month' => [true, 7287917],
]);

it('counts each loan of a new debt that starts next month once', function (): void {
    $collected = PersonalHome::collected($this->sam, from: '2027-02');
    $this->loans->add($collected, PersonalHome::month('2027-03'), [PersonalHome::loan('Lån C', 1910000)]);

    expect(DebtView::find($this->sam, $collected->id)->left()->minor)->toBe(7410000);

    // A later balance of a loan that has started is no new loan.
    $this->loans->setBalances($collected, PersonalHome::month('2027-03'), [$collected->loans()->firstOrFail()->id => Money::of(100, 'SEK')]);
    expect(DebtView::find($this->sam, $collected->id)->left()->minor)->toBe(7410000);
});

it('spreads the last payment of a quarterly debt over its quarter when it moves in the middle', function (): void {
    $debt = PersonalHome::debt($this->sam, plan: PersonalHome::plan('2026-12', 300000, PaymentInterval::Quarter, '2027-01'));
    openMoveMonths('2027-01', '2027-02');
    $this->months->setLine(moveLine($debt, '2027-01'), Money::of(300000, 'SEK'), null);
    collectedFrom('2027-02', $debt);
    [$march, $april] = PersonalMonths::coming($this->sam);
    $figures = fn (PersonalMonthView $view): array => [$view->left?->minor, $view->spread?->minor];

    expect($figures(PersonalMonths::showOrFail($this->sam, PersonalHome::month('2027-01'))))->toBe([1904170 - 300000, 1904170 - 100000])
        // The payment of January is one of 1 000 in each of its three months, beside the 1 800 of the collected debt.
        ->and($figures(PersonalMonths::showOrFail($this->sam, PersonalHome::month('2027-02'))))->toBe([1904170 - 180000, 1904170 - 180000 - 100000])
        ->and($figures($march))->toBe([1904170 - 180000, 1904170 - 180000 - 100000])
        ->and($figures($april))->toBe([1904170 - 180000, 1904170 - 180000]);
});

it('is over from when the move is entered, whatever this month has left to pay', function (): void {
    $debt = PersonalHome::debt($this->sam);
    collectedFrom('2027-02', $debt);
    $overview = DebtOverview::of($this->sam);

    expect($overview->left?->minor)->toBe(5500000)
        // Its last payment is still to be made.
        ->and($overview->thisMonth?->minor)->toBe(100000)
        ->and($overview->paidOff[0]->isOver())->toBeTrue()
        ->and($overview->paidOff[0]->nextPayment()?->month->toDateString())->toBe('2027-01-01');
});

it('shows the last payment of a shared debt until it moves', function (): void {
    $debt = PersonalHome::debt($this->sam);
    $this->debts->change($debt, ['shared' => true]);
    $before = SharedPayments::of($this->sam);
    collectedFrom('2027-02', $debt);

    expect($before['payments'])->toHaveCount(1)
        ->and(SharedPayments::of($this->sam))->toEqual($before);

    $this->travelTo('2027-02-17 10:00:00');
    expect(SharedPayments::of($this->sam)['payments'])->toBe([]);
});

it('divides one debt into three loans and adds a fourth', function (): void {
    $debt = PersonalHome::debt($this->sam);
    $collected = PersonalHome::collected($this->sam, [
        PersonalHome::loan('Lån A', 1000000, cameWithMove: true),
        PersonalHome::loan('Lån B', 600000, cameWithMove: true),
        PersonalHome::loan('Lån C', 300000, cameWithMove: true),
        PersonalHome::loan('Lån D', 500000),
    ], moves: [$debt]);

    $moves = $this->moves->in($collected);

    expect($collected->loans()->pluck('came_with_move', 'name')->all())->toBe(['Lån A' => true, 'Lån B' => true, 'Lån C' => true, 'Lån D' => false])
        ->and($moves)->toHaveCount(1)
        ->and($moves[0]['month']->toDateString())->toBe('2027-01-01')
        ->and(array_column($moves[0]['debts'], 'id'))->toBe([$debt->id])
        ->and(array_column($moves[0]['loans'], 'name'))->toBe(['Lån A', 'Lån B', 'Lån C'])
        ->and(DebtOverview::of($this->sam)->left?->minor)->toBe(2400000);
});

it('moves two debts into one loan', function (): void {
    [$one, $other] = [PersonalHome::debt($this->sam), PersonalHome::debt($this->sam, 'Soffan', DebtKind::Instalment)];
    $collected = PersonalHome::collected($this->sam);
    [$added] = $this->loans->add($collected, PersonalHome::month('2027-02'), [PersonalHome::loan('Lån C', cameWithMove: true)], [$other, $one, $one]);

    $moves = $this->moves->in($collected);

    expect($moves)->toHaveCount(1)
        ->and(array_column($moves[0]['debts'], 'id'))->toBe([$one->id, $other->id])
        ->and(array_column($moves[0]['loans'], 'id'))->toBe([$added->id])
        ->and($moves[0]['month']->toDateString())->toBe('2027-02-01');
});

it('lists the moves of each month apart', function (): void {
    [$one, $other] = [PersonalHome::debt($this->sam), PersonalHome::debt($this->sam, 'Soffan')];
    $collected = collectedFrom('2027-02', $other);
    $this->loans->add($collected, PersonalHome::month('2027-04'), [PersonalHome::loan('Lån C', cameWithMove: true)], [$one]);

    expect(array_map(fn (array $move): array => [$move['month']->format('Y-m'), array_column($move['debts'], 'name'), array_column($move['loans'], 'name')], $this->moves->in($collected)))
        ->toBe([['2027-02', ['Soffan'], ['Lån A']], ['2027-04', ['Privatlån'], ['Lån C']]])
        ->and($this->moves->in(PersonalHome::collected($this->sam)))->toBe([]);
});

it('asks the database the same number of times however many months have a move', function (): void {
    $count = function (PersonalDebt $debt): int {
        $view = DebtView::find($this->sam, $debt->id);
        DB::flushQueryLog();
        DB::enableQueryLog();
        $moves = $view->moves();
        DB::disableQueryLog();
        expect($moves)->toHaveCount($debt->loans()->where('came_with_move', true)->count());

        return count(DB::getQueryLog());
    };
    $collected = collectedFrom('2027-02', PersonalHome::debt($this->sam));
    $one = $count($collected);

    foreach (['2027-03' => 'Lån C', '2027-04' => 'Lån D'] as $month => $name) {
        $this->loans->add($collected, PersonalHome::month($month), [PersonalHome::loan($name, cameWithMove: true)], [PersonalHome::debt($this->sam, $name)]);
    }

    expect($count($collected))->toBe($one);
});

it('refuses a debt that cannot move', function (Closure $arrange): void {
    $into = PersonalHome::collected($this->sam);
    $debt = $arrange();
    $before = moveRows();

    expect(fn (): PersonalDebt => collectedFrom('2027-02', $debt))->toThrow(PersonalChangeRefused::class, DEBT_CANNOT_MOVE)
        ->and(fn () => $this->loans->add($into, PersonalHome::month('2027-02'), [PersonalHome::loan('Lån C', cameWithMove: true)], [$debt]))->toThrow(PersonalChangeRefused::class, DEBT_CANNOT_MOVE)
        ->and(moveRows())->toBe($before);
})->with([
    'closed line in a later month' => [function (): PersonalDebt {
        $debt = PersonalHome::debt(test()->sam);
        // A later one, so that the debt it would be added to is not closed in the month either.
        openMoveMonths('2027-03');
        test()->months->close(PersonalMonth::query()->sole(), true);

        return $debt;
    }],
    'actual amount in a later month' => [function (): PersonalDebt {
        $debt = PersonalHome::debt(test()->sam);
        openMoveMonths('2027-02', '2027-03');
        test()->months->setLine(moveLine($debt, '2027-03'), Money::zero('SEK'), null);

        return $debt;
    }],
    'balance in the month' => [fn (): PersonalDebt => PersonalHome::debt(test()->sam, from: '2027-02')],
    'later balance' => [function (): PersonalDebt {
        $debt = PersonalHome::debt(test()->sam);
        test()->debts->setBalance($debt, PersonalHome::month('2027-03'), Money::of(1, 'SEK'));

        return $debt;
    }],
    'marked purchase' => [function (): PersonalDebt {
        $card = moveCard();
        resolve(ExpenseEditor::class)->create(test()->sam, new ExpenseDraft(CarbonImmutable::parse('2027-02-01'), 'Bio', Money::of(100, 'SEK'), null, null, $card));

        return $card;
    }],
    'marked entry of the ledger' => [function (): PersonalDebt {
        $card = moveCard();
        $home = test()->home;
        $entry = resolve(EntryRecorder::class)->record($home->household, $home->sam, [
            'kind' => EntryKind::Expense, 'occurred_on' => '2027-03-01', 'description' => 'Middag', 'payer' => SpendingHome::party($home->sam), 'total_minor' => 60000, 'currency' => 'SEK', 'rate' => null,
            'split' => SplitMode::Equal, 'parts' => array_map(fn (User $member): array => ['party' => SpendingHome::party($member)], [$home->sam, $home->kim]), 'category_id' => null,
        ]);
        resolve(CardMarks::class)->set($home->sam, $entry, $card);

        return $card;
    }],
    'other currency' => [fn (): PersonalDebt => PersonalHome::debt(test()->sam, currency: 'EUR')],
    'collected' => [fn (): PersonalDebt => PersonalHome::collected(test()->sam, from: '2026-12')],
    'already moved' => [function (): PersonalDebt {
        $debt = PersonalHome::debt(test()->sam);
        collectedFrom('2027-03', $debt);

        return $debt;
    }],
]);

it('knows the first month a debt can move from', function (Closure $arrange, string $from): void {
    $debt = $arrange();
    $first = PersonalHome::month($from);

    expect(array_map(fn (array $one): array => [$one['debt']->id, $one['from']->format('Y-m')], $this->moves->movable([$debt->refresh()])))->toBe([[$debt->id, $from]])
        ->and(fn (): PersonalDebt => collectedFrom($first->subMonth()->format('Y-m'), $debt))->toThrow(PersonalChangeRefused::class, DEBT_CANNOT_MOVE)
        ->and(collectedFrom($from, $debt)->exists)->toBeTrue();
})->with([
    'after its balance' => [fn (): PersonalDebt => PersonalHome::debt(test()->sam), '2027-01'],
    'after its latest balance' => [function (): PersonalDebt {
        $debt = PersonalHome::debt(test()->sam);
        test()->debts->setBalance($debt, PersonalHome::month('2027-03'), Money::of(1, 'SEK'));

        return $debt;
    }, '2027-04'],
    'after its latest payment' => [function (): PersonalDebt {
        $debt = PersonalHome::debt(test()->sam);
        openMoveMonths('2027-01', '2027-02');
        test()->months->setLine(moveLine($debt, '2027-01'), Money::of(100000, 'SEK'), null);

        return $debt;
    }, '2027-02'],
    'after its latest closed month' => [function (): PersonalDebt {
        $debt = PersonalHome::debt(test()->sam);
        openMoveMonths('2027-02');
        test()->months->close(PersonalMonth::query()->sole(), true);

        return $debt;
    }, '2027-03'],
    'after its latest purchase' => [function (): PersonalDebt {
        $card = moveCard();
        resolve(ExpenseEditor::class)->create(test()->sam, new ExpenseDraft(CarbonImmutable::parse('2027-02-28'), 'Bio', Money::of(100, 'SEK'), null, null, $card));

        return $card;
    }, '2027-03'],
    'after the latest entry of the ledger marked with it' => [function (): PersonalDebt {
        $card = moveCard();
        $home = test()->home;
        $entry = resolve(EntryRecorder::class)->record($home->household, $home->sam, [
            'kind' => EntryKind::Expense, 'occurred_on' => '2027-03-01', 'description' => 'Middag', 'payer' => SpendingHome::party($home->sam), 'total_minor' => 60000, 'currency' => 'SEK', 'rate' => null,
            'split' => SplitMode::Equal, 'parts' => array_map(fn (User $member): array => ['party' => SpendingHome::party($member)], [$home->sam, $home->kim]), 'category_id' => null,
        ]);
        resolve(CardMarks::class)->set($home->sam, $entry, $card);

        return $card;
    }, '2027-04'],
]);

it('has no month for a debt that never can move', function (): void {
    $moved = PersonalHome::debt($this->sam);
    $collected = collectedFrom('2027-02', $moved);

    expect($this->moves->movable([$moved->refresh(), $collected->refresh()]))->toBe([]);
});

it('does not find a debt of another person', function (): void {
    $debt = PersonalHome::debt($this->home->kim);
    $into = PersonalHome::collected($this->sam);
    $before = moveRows();

    expect(fn (): PersonalDebt => collectedFrom('2027-02', $debt))->toThrow(ModelNotFoundException::class)
        ->and(fn () => $this->loans->add($into, PersonalHome::month('2027-02'), [PersonalHome::loan('Lån C', cameWithMove: true)], [PersonalHome::debt($this->sam), $debt]))->toThrow(ModelNotFoundException::class)
        ->and(moveRows()['personal_debt_loans'])->toBe($before['personal_debt_loans'])
        ->and($debt->refresh()->moved_to_id)->toBeNull();
});

it('moves a card that still owes', function (): void {
    $card = moveCard();
    openMoveMonths('2026-12', '2027-01');
    // Of the bill of 5 000 1 000 is paid, and in January the rest of it with the interest is to be paid in full.
    $this->months->setLine(moveLine($card, '2026-12'), Money::of(100000, 'SEK'), null);
    expect(moveLine($card, '2027-01')?->planned_minor)->toBe(404000);

    $collected = collectedFrom('2027-01', $card);

    expect(moveLine($card, '2027-01'))->toBeNull()
        ->and(moveLine($card, '2026-12')?->actual_minor)->toBe(100000)
        ->and(moveLine($collected, '2027-01')?->planned_minor)->toBe(180000)
        ->and($card->refresh()->isCardInUseIn(CarbonImmutable::parse('2027-01-01')))->toBeFalse()
        ->and(DebtForecasts::for($this->sam)->of($card)->outcome)->toBe(DebtOutcome::Moved);
});

it('keeps a note on a line of the month', function (): void {
    $debt = PersonalHome::debt($this->sam);
    openMoveMonths('2027-01');
    $this->months->setLine(moveLine($debt, '2027-01'), null, 'Fråga banken');
    $collected = collectedFrom('2027-01', $debt);

    expect(moveLine($debt, '2027-01')?->only(['note', 'due', 'planned_minor']))->toBe(['note' => 'Fråga banken', 'due' => false, 'planned_minor' => 100000])
        ->and(moveFigures(PersonalMonths::showOrFail($this->sam, PersonalHome::month('2027-01'))))->toBe([['Samlingslånet' => 180000], 1904170 - 180000])
        // What is paid is paid on the other debt.
        ->and(fn () => $this->months->setLine(moveLine($debt, '2027-01'), Money::of(100, 'SEK'), 'Fråga banken'))->toThrow(PersonalChangeRefused::class, DEBT_IS_MOVED);

    $this->moves->undo($collected, PersonalHome::month('2027-01'));
    expect(moveLine($debt, '2027-01')?->only(['note', 'due', 'planned_minor']))->toBe(['note' => 'Fråga banken', 'due' => true, 'planned_minor' => 100000]);

    collectedFrom('2027-01', $debt);
    $this->months->setLine(moveLine($debt, '2027-01'), null, null);
    expect(moveLine($debt, '2027-01'))->toBeNull();
});

it('refuses changes from the month of the move', function (Closure $change): void {
    $card = moveCard();
    $this->debts->setRate($card, new DebtRate(PersonalHome::month('2027-05'), '20', 0));
    $this->debts->setPlan($card, PersonalHome::plan('2027-05'), replaceLater: false);
    openMoveMonths('2027-03');
    collectedFrom('2027-03', $card);
    $before = moveRows();

    expect(fn () => $change($card))->toThrow(PersonalChangeRefused::class, DEBT_IS_MOVED)
        ->and(moveRows())->toBe($before);
})->with([
    'balance' => [fn (PersonalDebt $debt) => test()->debts->setBalance($debt, PersonalHome::month('2027-03'), Money::of(1, 'SEK'))],
    'rate' => [fn (PersonalDebt $debt) => test()->debts->setRate($debt, new DebtRate(PersonalHome::month('2027-04'), '1', 0))],
    'removed rate' => [fn (PersonalDebt $debt) => test()->debts->removeRate($debt->rates()->get()->last())],
    'plan' => [fn (PersonalDebt $debt) => test()->debts->setPlan($debt, PersonalHome::plan('2027-03'), replaceLater: false)],
    'plan in place of one after the move' => [fn (PersonalDebt $debt) => test()->debts->setPlan($debt, PersonalHome::plan('2027-01'), replaceLater: true)],
    'removed plan' => [fn (PersonalDebt $debt) => test()->debts->removePlan($debt->plans()->get()->last())],
    'trial' => [fn (PersonalDebt $debt) => test()->debts->tryPlan($debt, PersonalHome::plan('2027-01'))],
    'end' => [fn (PersonalDebt $debt) => test()->debts->end($debt, PersonalHome::month('2027-02'))],
    'resume' => [fn (PersonalDebt $debt) => test()->debts->resume($debt)],
    'delete' => [fn (PersonalDebt $debt) => test()->debts->delete($debt)],
    'extra payment' => [fn (PersonalDebt $debt) => test()->months->addDebtPayment(PersonalMonth::query()->sole(), $debt, Money::of(100, 'SEK'), null)],
]);

it('can be changed as before up to the move', function (): void {
    // It is ended after the move, by when it would have been paid.
    $card = moveCard(ended: PersonalHome::month('2027-06'));
    openMoveMonths('2027-01');
    $collected = collectedFrom('2027-03', $card);

    $this->debts->change($card, ['name' => 'Gamla kortet', 'comment' => 'Flyttat']);
    $this->debts->setBalance($card, PersonalHome::month('2027-01'), Money::of(300000, 'SEK'));
    $this->debts->setRate($card, new DebtRate(PersonalHome::month('2027-02'), '20', 0));
    $this->debts->setPlan($card, PersonalHome::plan('2027-02', 200000), replaceLater: false);

    $this->months->setLine(moveLine($card, '2027-01'), Money::of(100000, 'SEK'), null);

    expect(moveLine($card, '2027-01')?->only(['name', 'planned_minor', 'actual_minor']))->toBe(['name' => 'Gamla kortet', 'planned_minor' => 300000, 'actual_minor' => 100000])
        // The ended card would owe if the move was undone.
        ->and(fn () => $this->debts->setPlan($card, PersonalHome::plan('2027-02', 100), replaceLater: false))->toThrow(PersonalChangeRefused::class, 'The card is ended, and something would still be owed on it.');

    $this->moves->undo($collected, PersonalHome::month('2027-03'));
    expect(DebtForecasts::for($this->sam)->of($card->refresh())->outcome)->toBe(DebtOutcome::PaidOff);
});

it('brings the debt back as it was', function (bool $created): void {
    PersonalHome::payment($this->sam, 'Gym', 30000);
    $collected = $created ? null : PersonalHome::collected($this->sam);
    $debt = PersonalHome::debt($this->sam);
    $card = moveCard();
    openMoveMonths('2026-12', '2027-01', '2027-02');
    $this->months->setLine(moveLine($debt, '2027-02'), null, 'Fråga banken');
    $before = moveRows();

    if ($created) {
        $collected = PersonalHome::collected($this->sam, [PersonalHome::loan(cameWithMove: true)], from: '2027-02', moves: [$debt, $card]);
    } else {
        $this->loans->add($collected, PersonalHome::month('2027-02'), [PersonalHome::loan('Lån C', cameWithMove: true)], [$debt, $card]);
    }

    expect(moveRows())->not->toEqual($before);
    $left = $this->moves->undo($collected, CarbonImmutable::parse('2027-02-17'));
    $after = moveRows();

    // The line of the card was taken away and is made anew, last in the month and with an id of its own.
    $withoutId = function (array $rows): array {
        $rows['personal_month_lines'] = collect($rows['personal_month_lines'])->map(fn (array $row): array => array_diff_key($row, ['id' => true]))
            ->sortBy([['personal_month_id', 'asc'], ['sort_order', 'asc']])->values()->all();

        return $rows;
    };

    expect($withoutId($after))->toBe($withoutId($before))
        ->and($left?->id)->toBe($created ? null : $collected->id);
})->with(['with the collected debt' => true, 'and leaves its other loans' => false]);

it('undoes the move of one month alone', function (): void {
    [$one, $other] = [PersonalHome::debt($this->sam), PersonalHome::debt($this->sam, 'Soffan')];
    $collected = collectedFrom('2027-02', $one);
    $this->loans->add($collected, PersonalHome::month('2027-04'), [PersonalHome::loan('Lån C', cameWithMove: true)], [$other]);

    expect(fn () => $this->moves->undo($collected, PersonalHome::month('2027-03')))->toThrow(ModelNotFoundException::class);
    $this->moves->undo($collected, PersonalHome::month('2027-04'));

    expect([$one->refresh()->moved_to_id, $other->refresh()->moved_to_id])->toBe([$collected->id, null])
        ->and($other->moved_from)->toBeNull()
        ->and($collected->loans()->pluck('name')->all())->toBe(['Lån A', 'Lån B']);
});

it('refuses to undo a move that is paid on', function (Closure $settle): void {
    $debt = PersonalHome::debt($this->sam);
    $collected = collectedFrom('2027-01', $debt);
    openMoveMonths('2027-01', '2027-02');
    $settle($collected);
    $before = moveRows();

    expect(fn () => $this->moves->undo($collected, PersonalHome::month('2027-01')))->toThrow(PersonalChangeRefused::class, 'so the move cannot be undone')
        ->and(moveRows())->toBe($before);
})->with([
    'closed' => [fn () => test()->months->close(PersonalMonth::query()->where('month', '2027-01-01')->sole(), true)],
    'paid in a later month' => [fn (PersonalDebt $debt) => test()->months->setLine(moveLine($debt, '2027-02'), Money::zero('SEK'), null)],
]);

it('says what to do about a move that cannot be undone, and undoes it then', function (): void {
    $collected = PersonalHome::collected($this->sam);
    $debt = PersonalHome::debt($this->sam);
    openMoveMonths('2027-01');
    $this->months->setLine(moveLine($collected, '2027-01'), Money::of(180000, 'SEK'), null);
    // Only the collected debt is paid that month, so the other one can still move.
    $this->loans->add($collected, PersonalHome::month('2027-01'), [PersonalHome::loan('Lån C', cameWithMove: true)], [$debt]);
    $undo = fn (): ?PersonalDebt => $this->moves->undo($collected, PersonalHome::month('2027-01'));
    $advice = 'so the move cannot be undone. Take away the actual amount or reopen the month first.';

    expect($undo)->toThrow(PersonalChangeRefused::class, $advice);
    $this->months->setLine(moveLine($collected, '2027-01'), null, null);
    $january = PersonalMonth::query()->where('month', '2027-01-01')->sole();
    $this->months->close($january, true);

    expect($undo)->toThrow(PersonalChangeRefused::class, $advice);
    $this->months->reopen($january->refresh());

    expect($undo()?->id)->toBe($collected->id)
        ->and($debt->refresh()->isMoved())->toBeFalse()
        ->and($collected->loans()->pluck('name')->all())->toBe(['Lån A', 'Lån B']);
});

it('undoes a move when only an earlier month is paid', function (): void {
    $collected = PersonalHome::collected($this->sam);
    $debt = PersonalHome::debt($this->sam);
    openMoveMonths('2027-01', '2027-02');
    $this->months->setLine(moveLine($collected, '2027-01'), Money::of(180000, 'SEK'), null);
    $this->loans->add($collected, PersonalHome::month('2027-02'), [PersonalHome::loan('Lån C', cameWithMove: true)], [$debt]);

    expect($this->moves->undo($collected, PersonalHome::month('2027-02'))?->id)->toBe($collected->id)
        ->and($debt->refresh()->moved_to_id)->toBeNull();
});

it('does not throw away a note on the collected debt when a move is undone', function (): void {
    $debt = PersonalHome::debt($this->sam);
    $collected = PersonalHome::collected($this->sam, [PersonalHome::loan(cameWithMove: true)], moves: [$debt]);
    openMoveMonths('2027-01');
    $this->months->setLine(moveLine($collected, '2027-01'), null, 'Fråga banken');
    $before = moveRows();

    expect(fn () => $this->moves->undo($collected, PersonalHome::month('2027-01')))->toThrow(PersonalChangeRefused::class, 'The debt has been used in a month, so it cannot be deleted.')
        ->and(moveRows())->toBe($before);

    $this->months->setLine(moveLine($collected, '2027-01'), null, null);
    expect($this->moves->undo($collected, PersonalHome::month('2027-01')))->toBeNull();
});

it('refuses to undo a move that leaves a loan without a minimum, until it has one', function (): void {
    // The minimum of Lån B covers what that of Lån A lacks of its interest, so that Lån C is cleared before the minimums take over again.
    $minimums = fn (string $from): DebtPlan => PersonalHome::plan($from, 0, way: PaymentWay::Minimum);
    $debt = PersonalHome::debt($this->sam);
    $collected = PersonalHome::collected($this->sam, [PersonalHome::loan(balance: 1000000, percent: '24', minimum: 10000), PersonalHome::loan('Lån B', 500000, '0', 100000, cameWithMove: true)], $minimums('2027-01'), moves: [$debt]);
    $this->debts->setPlan($collected, PersonalHome::plan('2027-07', 640000), replaceLater: false);
    $this->debts->setPlan($collected, $minimums('2027-09'), replaceLater: false);
    [$loan] = $this->loans->add($collected, PersonalHome::month('2027-07'), [PersonalHome::loan('Lån C', 200000, '0', 0)]);
    $before = moveRows();

    expect(fn () => $this->moves->undo($collected, PersonalHome::month('2027-01')))->toThrow(PersonalChangeRefused::class, 'but has no minimum then')
        ->and(moveRows())->toBe($before);

    $this->loans->setTerms($loan, new LoanRate(PersonalHome::month('2027-07'), '0', 10000));
    $this->moves->undo($collected, PersonalHome::month('2027-01'));
    expect($debt->refresh()->moved_to_id)->toBeNull()
        ->and($collected->loans()->pluck('name')->all())->toBe(['Lån A', 'Lån C']);
});

it('deletes the last loan of a move only with the move', function (): void {
    $debt = PersonalHome::debt($this->sam);
    $collected = PersonalHome::collected($this->sam, [PersonalHome::loan(cameWithMove: true), PersonalHome::loan('Lån B', cameWithMove: true)], moves: [$debt]);
    $loans = $collected->loans()->get();
    $this->loans->remove($loans[0]);

    expect(fn () => $this->loans->remove($loans[1]))->toThrow(PersonalChangeRefused::class, 'It is the last loan that came from a debt that was moved here.');

    $this->loans->add($collected, PersonalHome::month('2027-02'), [PersonalHome::loan('Lån C', cameWithMove: true)], [PersonalHome::debt($this->sam, 'Soffan')]);
    // Another one that is marked is of another move.
    expect(fn () => $this->loans->remove($loans[1]))->toThrow(PersonalChangeRefused::class, 'It is the last loan that came from a debt that was moved here.')
        ->and($collected->loans()->get()->map(fn (DebtLoan $loan): string => $loan->name)->all())->toBe(['Lån B', 'Lån C']);
});

it('deletes the collected debt and brings the others back', function (): void {
    [$one, $other] = [PersonalHome::debt($this->sam), PersonalHome::debt($this->sam, 'Soffan')];
    openMoveMonths('2027-01', '2027-02');
    $collected = collectedFrom('2027-01', $one);
    $this->loans->add($collected, PersonalHome::month('2027-02'), [PersonalHome::loan('Lån C', cameWithMove: true)], [$other]);
    $this->months->setLine(moveLine($collected, '2027-01'), Money::of(180000, 'SEK'), null);
    expect(fn () => $this->debts->delete($collected))->toThrow(PersonalChangeRefused::class, 'The debt has been used in a month')
        ->and($one->refresh()->moved_to_id)->toBe($collected->id);

    $this->months->setLine(moveLine($collected, '2027-01'), null, null);
    $this->debts->delete($collected);
    DB::statement('SET CONSTRAINTS ALL IMMEDIATE');

    expect(PersonalDebt::query()->pluck('name')->sort()->values()->all())->toBe(['Privatlån', 'Soffan'])
        ->and(PersonalDebt::query()->whereNotNull('moved_from')->exists())->toBeFalse()
        ->and(array_map(fn (string $month): array => moveFigures(PersonalMonths::showOrFail($this->sam, PersonalHome::month($month)))[0], ['2027-01', '2027-02']))
        ->toEqual([['Privatlån' => 100000, 'Soffan' => 100000], ['Privatlån' => 100000, 'Soffan' => 100000]]);
});
