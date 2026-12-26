<?php

declare(strict_types=1);

use App\Costs\Forecast;
use App\Costs\LineConverter;
use App\Costs\MonthStatus;
use App\Households\HouseholdParts;
use App\Households\OwnTransfers;
use App\Models\User;
use App\Money\Money;
use App\Personal\Debts\DebtEditor;
use App\Personal\Debts\DebtForecasts;
use App\Personal\Debts\DebtKind;
use App\Personal\Debts\DebtOutcome;
use App\Personal\Debts\DebtRate;
use App\Personal\Debts\PaymentWay;
use App\Personal\Debts\PersonalDebt;
use App\Personal\Debts\PersonalDebtBalance;
use App\Personal\Debts\PersonalDebtPlan;
use App\Personal\Debts\PersonalDebtRate;
use App\Personal\Exceptions\PersonalChangeRefused;
use App\Personal\PaymentDirection;
use App\Personal\PaymentInterval;
use App\Personal\PersonalLineView;
use App\Personal\PersonalMonth;
use App\Personal\PersonalMonthEditor;
use App\Personal\PersonalMonthLine;
use App\Personal\PersonalMonths;
use App\Personal\PersonalMonthView;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Support\PersonalHome;

/*
 * Sam is paid 30 000 and the household takes 10 958,30, so 19 041,70 is left before anything else. The loan is 20 000 at 12 %,
 * 1 % a month, paid with 1 000: 19 200 is left after December, 18 392 after January and 17 575,92 after February.
 */
beforeEach(function (): void {
    $this->travelTo('2026-12-17 10:00:00');

    $this->home = PersonalHome::make();
    $this->sam = $this->home->sam;
    PersonalHome::pay($this->sam, 3000000);
    $this->months = resolve(PersonalMonthEditor::class);
    $this->debts = resolve(DebtEditor::class);
});

/** Opens the months one after the other, each when it comes. */
function openDebtMonths(string ...$months): void
{
    foreach ($months as $month) {
        test()->travelTo($month.'-17 10:00:00');
        test()->months->open(test()->sam, PersonalHome::month($month));
    }
}

function storedDebtMonth(string $month): PersonalMonth
{
    return PersonalMonth::query()->where('user_id', test()->sam->id)->where('month', $month.'-01')->sole();
}

function debtMonthView(string $month): PersonalMonthView
{
    return PersonalMonths::show(User::query()->findOrFail(test()->sam->id), PersonalHome::month($month)) ?? throw new LogicException('The month is not shown.');
}

function debtLine(string $month, string $name = 'Privatlån'): PersonalMonthLine
{
    return storedDebtMonth($month)->lines()->where('name', $name)->sole();
}

/** What is left and the spread figure of a month, less than the 19 041,70 there is without debts, in öre.
 *
 * @return array{int|null, int|null}
 */
function takenFrom(PersonalMonthView $view): array
{
    return [
        $view->left instanceof Money ? 1904170 - $view->left->minor : null,
        $view->spread instanceof Money ? 1904170 - $view->spread->minor : null,
    ];
}

/** The lines of a month in short: planned, actual, due and what is left of the debt.
 *
 * @return list<array{int, int|null, bool, int|null}>
 */
function debtLines(PersonalMonthView $view): array
{
    return array_map(fn (PersonalLineView $line): array => [$line->planned->minor, $line->actual?->minor, $line->due, $line->debtLeft?->minor], $view->lines);
}

function payDebt(string $month, ?int $minor, ?string $note = null, string $name = 'Privatlån'): void
{
    test()->months->setLine(debtLine($month, $name), $minor === null ? null : Money::of($minor, 'SEK'), $note);
}

const MONTH_IS_SETTLED = 'The debt has a line that month which is closed or already paid.';

it('adds the payment of a debt to every open month', function (): void {
    openDebtMonths('2026-11', '2026-12', '2027-01');
    $debt = PersonalHome::debt($this->sam, comment: 'Hos banken');

    // Nothing before its first month.
    expect(storedDebtMonth('2026-11')->lines()->count())->toBe(0)
        ->and(debtLine('2026-12')->only(['personal_payment_id', 'personal_debt_id', 'payment_comment', 'direction', 'interval', 'planned_minor', 'currency', 'actual_minor', 'due', 'debt_left_minor', 'sort_order']))->toBe([
            'personal_payment_id' => null, 'personal_debt_id' => $debt->id, 'payment_comment' => 'Hos banken', 'direction' => PaymentDirection::Out, 'interval' => PaymentInterval::Month,
            'planned_minor' => 100000, 'currency' => 'SEK', 'actual_minor' => null, 'due' => true, 'debt_left_minor' => null, 'sort_order' => 0,
        ])
        ->and(debtLines(debtMonthView('2026-12')))->toBe([[100000, null, true, 1920000]])
        ->and(debtLines(debtMonthView('2027-01')))->toBe([[100000, null, true, 1839200]])
        ->and([debtMonthView('2026-12')->lines[0]->debtId, debtMonthView('2026-12')->lines[0]->paymentId, debtMonthView('2026-12')->lines[0]->asksForBill])->toBe([$debt->id, null, false])
        ->and(array_map(fn (string $month): array => takenFrom(debtMonthView($month)), ['2026-11', '2026-12', '2027-01']))->toBe([[0, 0], [100000, 100000], [100000, 100000]]);

    // A new name and comment are on the lines too.
    $this->debts->change($debt, ['name' => 'Billån', 'comment' => null]);
    expect(storedDebtMonth('2026-12')->lines()->sole()->only(['name', 'payment_comment']))->toBe(['name' => 'Billån', 'payment_comment' => null]);
});

it('shows the same before a month is opened as after', function (): void {
    PersonalHome::payment($this->sam, 'Gym', 30000);
    PersonalHome::debt($this->sam);
    PersonalHome::debt($this->sam, 'Kreditkort', DebtKind::Card, 0);

    foreach ([MonthStatus::Planned, MonthStatus::Open] as $status) {
        $view = debtMonthView('2026-12');
        expect($view->status)->toBe($status)
            ->and(array_map(fn (PersonalLineView $line): array => [$line->name, $line->planned->minor, $line->debtLeft?->minor], $view->lines))
            ->toBe([['Gym', 30000, null], ['Privatlån', 100000, 1920000], ['Kreditkort', 0, 0]])
            ->and(takenFrom($view))->toBe([130000, 130000]);

        $opened = $this->months->open($this->sam, PersonalHome::month('2026-12'));
        expect($opened->lines->pluck('name')->all())->toBe(['Gym', 'Privatlån', 'Kreditkort']);
    }
});

it('lets later open months follow what was paid in an earlier one', function (): void {
    PersonalHome::debt($this->sam);
    openDebtMonths('2026-12', '2027-01');
    expect(debtLines(debtMonthView('2027-01')))->toBe([[100000, null, true, 1839200]]);

    // 20 000 + 200 - 3 000 = 17 200, and 17 200 + 172 - 1 000 = 16 372.
    payDebt('2026-12', 300000);
    expect(debtLines(debtMonthView('2026-12')))->toBe([[100000, 300000, true, 1720000]])
        ->and(debtLines(debtMonthView('2027-01')))->toBe([[100000, null, true, 1637200]])
        ->and(takenFrom(debtMonthView('2026-12')))->toBe([300000, 300000])
        ->and(takenFrom(debtMonthView('2027-01')))->toBe([100000, 100000])
        // 16 372 + 163,72 - 1 000 = 15 535,72.
        ->and(debtLines(PersonalMonths::coming($this->sam)[0]))->toBe([[100000, null, true, 1553572]]);

    // Nothing paid: 20 200, and 20 200 + 202 - 1 000 = 19 402.
    payDebt('2026-12', 0);
    expect(debtLines(debtMonthView('2027-01')))->toBe([[100000, null, true, 1940200]])
        ->and(takenFrom(debtMonthView('2026-12')))->toBe([0, 0]);

    // All of it: January has nothing left to pay, and so no line.
    payDebt('2026-12', 2020000);
    expect(debtLines(debtMonthView('2027-01')))->toBe([]);

    payDebt('2026-12', null);
    expect(debtLines(debtMonthView('2027-01')))->toBe([[100000, null, true, 1839200]])
        ->and(debtLines(debtMonthView('2026-12')))->toBe([[100000, null, true, 1920000]]);
});

it('counts the last payment only as what is left', function (): void {
    PersonalHome::debt($this->sam, balance: 250000);
    openDebtMonths('2026-12', '2027-01', '2027-02', '2027-03');

    // 2 500 + 25 - 1 000 = 1 525; + 15,25 - 1 000 = 540,25; + 5,40 = 545,65.
    expect(array_map(fn (string $month): array => debtLines(debtMonthView($month)), ['2026-12', '2027-01', '2027-02', '2027-03']))
        ->toBe([[[100000, null, true, 152500]], [[100000, null, true, 54025]], [[54565, null, true, 0]], []])
        ->and(takenFrom(debtMonthView('2027-02')))->toBe([54565, 54565]);
});

it('gives more left after the last payment in the coming months', function (): void {
    PersonalHome::debt($this->sam, balance: 250000);
    openDebtMonths('2026-12');

    expect(array_map(takenFrom(...), array_slice(PersonalMonths::coming($this->sam), 0, 4)))
        ->toBe([[100000, 100000], [54565, 54565], [0, 0], [0, 0]]);
});

it('keeps a card without a bill in the month and asks for it', function (): void {
    $card = PersonalHome::debt($this->sam, 'Kreditkort', DebtKind::Card, 0, plan: PersonalHome::plan(minor: 0, way: PaymentWay::Full));
    openDebtMonths('2026-12', '2027-01');
    $asks = fn (string $month): bool => debtMonthView($month)->lines[0]->asksForBill;

    expect(debtLines(debtMonthView('2026-12')))->toBe([[0, null, true, 0]])
        ->and(debtLines(debtMonthView('2027-01')))->toBe([[0, null, true, 0]])
        ->and([$asks('2026-12'), $asks('2027-01')])->toBe([false, true])
        // A line of 0 says nothing about the months to come.
        ->and(PersonalMonths::coming($this->sam)[0]->lines)->toBe([]);

    $this->debts->setBalance($card, PersonalHome::month('2027-01'), Money::of(450000, 'SEK'));
    expect(debtLines(debtMonthView('2027-01')))->toBe([[450000, null, true, 0]])
        ->and($asks('2027-01'))->toBeFalse()
        ->and(takenFrom(debtMonthView('2027-01')))->toBe([450000, 450000]);

    // Paid in full, and the next month asks again, also before it is opened.
    $this->travelTo('2027-02-17 10:00:00');
    expect([debtLines(debtMonthView('2027-02')), $asks('2027-02')])->toBe([[[0, null, true, 0]], true]);
    openDebtMonths('2027-02');
    expect([debtLines(debtMonthView('2027-02')), $asks('2027-02')])->toBe([[[0, null, true, 0]], true]);

    // Ended, it has no line and asks for nothing.
    $this->debts->end($card, PersonalHome::month('2027-02'));
    expect(debtMonthView('2027-02')->lines)->toBe([]);
    $this->debts->resume($card);
    expect($asks('2027-02'))->toBeTrue();
});

it('names the cards that are counted without purchases', function (): void {
    PersonalHome::debt($this->sam);
    $card = PersonalHome::debt($this->sam, 'Kreditkort', DebtKind::Card, 1000000, plan: PersonalHome::plan(minor: 50000));
    PersonalHome::debt($this->sam, 'Matkort', DebtKind::Card, 0, plan: PersonalHome::plan(minor: 0, way: PaymentWay::Full, purchases: 100000));
    $ended = PersonalHome::debt($this->sam, 'Gammalt kort', DebtKind::Card, 0);
    $this->debts->end($ended, PersonalHome::month('2027-02'));
    openDebtMonths('2026-12');

    $named = fn (): array => array_map(fn (PersonalMonthView $view): array => $view->cardsWithoutPurchases, array_slice(PersonalMonths::coming($this->sam), 0, 3));
    expect($named())->toBe([['Kreditkort', 'Gammalt kort'], ['Kreditkort'], ['Kreditkort']])
        ->and(debtMonthView('2026-12')->cardsWithoutPurchases)->toBe([]);

    $this->debts->setPlan($card, PersonalHome::plan('2027-03', 50000, purchases: 20000), replaceLater: false);
    expect($named())->toBe([['Kreditkort', 'Gammalt kort'], ['Kreditkort'], []]);
});

it('adds an extra payment in a month without a line', function (): void {
    $debt = PersonalHome::debt($this->sam, plan: PersonalHome::plan(minor: 300000, interval: PaymentInterval::Quarter), comment: 'Hos banken');
    openDebtMonths('2026-12', '2027-01', '2027-02', '2027-03');

    // 20 000 + 200 - 3 000 = 17 200. In March 3 x 172 = 516 is due: 17 200 + 516 - 3 000 = 14 716.
    expect(debtLines(debtMonthView('2027-03')))->toBe([[300000, null, true, 1471600]]);

    $line = $this->months->addDebtPayment(storedDebtMonth('2027-01'), $debt, Money::of(200000, 'SEK'), 'Skatteåterbäring');
    expect($line->only(['personal_debt_id', 'name', 'payment_comment', 'interval', 'planned_minor', 'actual_minor', 'actual_currency', 'note', 'due']))->toBe([
        'personal_debt_id' => $debt->id, 'name' => 'Privatlån', 'payment_comment' => 'Hos banken', 'interval' => PaymentInterval::Once,
        'planned_minor' => 0, 'actual_minor' => 200000, 'actual_currency' => 'SEK', 'note' => 'Skatteåterbäring', 'due' => false,
    ])
        ->and(debtLines(debtMonthView('2027-01')))->toBe([[0, 200000, false, 1520000]])
        // All of it in both, and a third of December's 3 000 beside it.
        ->and(takenFrom(debtMonthView('2027-01')))->toBe([200000, 300000])
        ->and(takenFrom(debtMonthView('2027-02')))->toBe([0, 100000])
        // 172 for January, 152 each for February and March: 15 200 + 476 - 3 000 = 12 676.
        ->and(debtLines(debtMonthView('2027-03')))->toBe([[300000, null, true, 1267600]])
        ->and(fn () => $this->months->addDebtPayment(storedDebtMonth('2027-01'), $debt, Money::of(1, 'SEK'), null))->toThrow(PersonalChangeRefused::class, 'The debt already has a line that month. Enter what was really paid on it.')
        ->and(fn () => $this->months->addDebtPayment(storedDebtMonth('2026-12'), $debt, Money::of(1, 'SEK'), null))->toThrow(PersonalChangeRefused::class);

    // It can be taken away, and the forecast goes back.
    $this->months->removeLine($line);
    expect(debtLines(debtMonthView('2027-01')))->toBe([])
        ->and(debtLines(debtMonthView('2027-03')))->toBe([[300000, null, true, 1471600]]);

    // So can its amount, and with it the line.
    $line = $this->months->addDebtPayment(storedDebtMonth('2027-01'), $debt, Money::of(200000, 'SEK'), null);
    $this->months->setLine($line, null, null);
    expect(storedDebtMonth('2027-01')->lines()->count())->toBe(0);
});

it('makes an extra payment an ordinary one when the debt comes due that month', function (): void {
    $debt = PersonalHome::debt($this->sam, plan: PersonalHome::plan(minor: 300000, interval: PaymentInterval::Quarter, dueFrom: '2027-02'));
    openDebtMonths('2026-12', '2027-01');
    $this->months->addDebtPayment(storedDebtMonth('2027-01'), $debt, Money::of(200000, 'SEK'), null);

    // 1 000 a month from December: 19 200 left, and 19 200 + 192 - 2 000 = 17 392.
    $this->debts->setPlan($debt, PersonalHome::plan(), replaceLater: false);
    expect(debtLine('2027-01')->interval)->toBe(PaymentInterval::Month)
        ->and(debtLines(debtMonthView('2027-01')))->toBe([[100000, 200000, true, 1739200]])
        ->and(takenFrom(debtMonthView('2027-01')))->toBe([200000, 200000]);

    // And back to an extra one, which counts in full.
    $this->debts->setPlan($debt, PersonalHome::plan(minor: 300000, interval: PaymentInterval::Quarter), replaceLater: false);
    expect(debtLine('2027-01')->only(['due', 'interval', 'actual_minor']))->toBe(['due' => false, 'interval' => PaymentInterval::Once, 'actual_minor' => 200000])
        ->and(takenFrom(debtMonthView('2027-01')))->toBe([200000, 300000]);
});

it('takes no extra payment outside the debt, in another currency or for the debt of someone else', function (): void {
    $debt = PersonalHome::debt($this->sam, from: '2026-12', plan: PersonalHome::plan(minor: 300000, interval: PaymentInterval::Quarter, dueFrom: '2027-02'));
    $other = PersonalHome::debt($this->home->kim, plan: PersonalHome::plan(minor: 300000, interval: PaymentInterval::Quarter, dueFrom: '2027-02'));
    openDebtMonths('2026-11', '2026-12');
    $add = fn (string $month, PersonalDebt $debt, string $currency = 'SEK'): Closure => fn () => $this->months->addDebtPayment(storedDebtMonth($month), $debt, Money::of(100, $currency), null);

    expect($add('2026-11', $debt))->toThrow(PersonalChangeRefused::class, 'The month is outside the debt.')
        ->and($add('2026-12', $debt, 'EUR'))->toThrow(PersonalChangeRefused::class, 'Enter the amount in the currency of the debt.')
        ->and($add('2026-12', $other))->toThrow(ModelNotFoundException::class)
        ->and(PersonalMonthLine::query()->count())->toBe(0);
});

it('counts a third of a quarterly payment in the months between', function (): void {
    PersonalHome::debt($this->sam, plan: PersonalHome::plan(minor: 300000, interval: PaymentInterval::Quarter));
    openDebtMonths('2026-12', '2027-01');

    expect(array_map(takenFrom(...), [debtMonthView('2026-12'), debtMonthView('2027-01'), ...array_slice(PersonalMonths::coming($this->sam), 0, 3)]))
        ->toBe([[300000, 100000], [0, 100000], [0, 100000], [300000, 100000], [0, 100000]]);

    // 4 500 paid is 1 500 a month until the next payment.
    payDebt('2026-12', 450000);
    expect(array_map(takenFrom(...), [debtMonthView('2026-12'), debtMonthView('2027-01'), ...array_slice(PersonalMonths::coming($this->sam), 0, 2)]))
        ->toBe([[450000, 150000], [0, 150000], [0, 150000], [300000, 100000]]);
});

it('gives a dash when the rate of a foreign debt is missing', function (): void {
    Http::fake(['api.frankfurter.dev/*' => Http::response('', 404)]);
    PersonalHome::debt($this->sam, plan: PersonalHome::plan(minor: 10000, interval: PaymentInterval::Quarter), currency: 'EUR');
    openDebtMonths('2026-12', '2027-01');

    expect(takenFrom(debtMonthView('2026-12')))->toBe([null, null])
        ->and([debtMonthView('2026-12')->lines[0]->base, debtMonthView('2026-12')->lines[0]->planned->currency, debtMonthView('2026-12')->lines[0]->debtLeft?->currency])->toBe([null, 'EUR', 'EUR'])
        // Not due in January, it is only in the spread figure.
        ->and(takenFrom(debtMonthView('2027-01')))->toBe([0, null])
        ->and(fn () => $this->months->close(storedDebtMonth('2026-12'), true))->toThrow(PersonalChangeRefused::class, 'an exchange rate is not available')
        ->and(fn () => $this->months->close(storedDebtMonth('2027-01'), true))->toThrow(PersonalChangeRefused::class, 'an exchange rate is not available')
        // What was paid changes what is left, so it is in the currency of the debt.
        ->and(fn () => payDebt('2026-12', 110000))->toThrow(PersonalChangeRefused::class, 'Enter the amount in the currency of the debt.');

    // 100 euro is 1 100 and 1 200 kronor, a third of it 366,67 and 400.
    PersonalHome::euro('2026-12-01', '11');
    PersonalHome::euro('2027-01-01', '12');
    expect(takenFrom(debtMonthView('2026-12')))->toBe([110000, 36667])
        ->and(takenFrom(debtMonthView('2027-01')))->toBe([0, 40000]);
});

it('needs no rate for a line of nothing', function (): void {
    Http::fake(['*' => Http::response(status: 500)]);
    PersonalHome::debt($this->sam, 'Kreditkort', DebtKind::Card, 0, currency: 'EUR');
    PersonalHome::debt($this->sam, plan: PersonalHome::plan(minor: 10000, interval: PaymentInterval::Quarter), currency: 'EUR');
    PersonalHome::payment($this->sam, 'Prova gratis', 0, currency: 'EUR');
    // Before the month is opened too, but for the payment of the loan.
    expect(array_map(fn (PersonalLineView $line): ?int => $line->base?->minor, debtMonthView('2026-12')->lines))->toBe([0, 0, null]);
    openDebtMonths('2026-12');
    $this->months->setLine(debtLine('2026-12'), Money::zero('EUR'), null);

    $view = debtMonthView('2026-12');
    expect(takenFrom($view))->toBe([0, 0])
        ->and(array_map(fn (PersonalLineView $line): array => [$line->base?->minor, $line->base?->currency, $line->rate, $line->rateDate], $view->lines))->toBe(array_fill(0, 3, [0, 'SEK', null, null]));

    $sent = count(Http::recorded());
    $this->months->close(storedDebtMonth('2026-12'), true);

    expect(Http::recorded())->toHaveCount($sent)
        ->and(storedDebtMonth('2026-12')->only(['status', 'left_minor', 'spread_minor']))->toBe(['status' => MonthStatus::Closed, 'left_minor' => 1904170, 'spread_minor' => 1904170])
        ->and(storedDebtMonth('2026-12')->lines()->pluck('base_minor')->all())->toBe([0, 0, 0]);
});

it('fetches the rate of a debt before anything is locked', function (string $close): void {
    $outside = DB::transactionLevel();
    $levels = [];
    PersonalHome::debt($this->sam, plan: PersonalHome::plan(minor: 10000, interval: PaymentInterval::Quarter), currency: 'EUR');
    openDebtMonths('2026-12', '2027-01');
    Http::fake(function () use (&$levels) {
        $levels[] = DB::transactionLevel();

        return Http::response('{"amount":1.0,"base":"EUR","date":"2026-11-30","rates":{"SEK":11.0}}');
    });

    $this->months->close(storedDebtMonth($close), true);

    expect($levels)->toBe([$outside])
        ->and(storedDebtMonth($close)->status)->toBe(MonthStatus::Closed);
})->with(['the month it is due' => '2026-12', 'a month between' => '2027-01']);

it('freezes what is left when a month closes, and drops it when it opens again', function (): void {
    PersonalHome::payment($this->sam, 'Gym', 30000);
    $debt = PersonalHome::debt($this->sam);
    openDebtMonths('2026-12');
    $this->months->close(storedDebtMonth('2026-12'), true);

    expect(debtLine('2026-12')->debt_left_minor)->toBe(1920000)
        ->and(debtLine('2026-12', 'Gym')->debt_left_minor)->toBeNull();

    // From what it froze alone.
    DB::flushQueryLog();
    DB::enableQueryLog();
    $view = debtMonthView('2026-12');
    DB::disableQueryLog();
    $queries = array_column(DB::getQueryLog(), 'query');
    expect([$view->lines[1]->debtId, $view->lines[1]->debtLeft?->minor, $view->lines[1]->asksForBill])->toBe([$debt->id, 1920000, false])
        ->and(takenFrom($view))->toBe([130000, 130000])
        // The debt is looked up for its category alone, which is that of today in a closed month too.
        ->and(array_values(array_filter($queries, fn (string $sql): bool => str_contains($sql, 'personal_debts'))))->toBe(['select * from "personal_debts" where "personal_debts"."id" in (?)'])
        ->and(implode("\n", $queries))->not->toContain('personal_debt_balances');

    $this->months->reopen(storedDebtMonth('2026-12'));
    expect(debtLine('2026-12')->debt_left_minor)->toBeNull();
});

it('never changes a closed month', function (Closure $change, array $february): void {
    $debt = PersonalHome::debt($this->sam);
    openDebtMonths('2026-12', '2027-01', '2027-02');
    $this->months->close(storedDebtMonth('2027-01'), true);
    $january = storedDebtMonth('2027-01')->id;
    $rows = fn (): array => [
        DB::table('personal_months')->where('id', $january)->get()->all(),
        DB::table('personal_month_lines')->where('personal_month_id', $january)->get()->all(),
        debtMonthView('2027-01'),
    ];
    $before = $rows();
    expect(debtLines(debtMonthView('2027-02')))->toBe([[100000, null, true, 1757592]]);

    $change($this->debts, $debt, $this->months);

    expect($rows())->toEqual($before)
        ->and(debtLines(debtMonthView('2027-01')))->toBe([[100000, null, true, 1839200]])
        // The open month after it follows, with January's 1 000 as paid.
        ->and(debtLines(debtMonthView('2027-02')))->toBe([$february]);
})->with([
    // 10 000 + 100 - 1 000 = 9 100; + 91 - 1 000 = 8 191; + 81,91 - 1 000 = 7 272,91.
    'balance' => [fn (DebtEditor $editor, PersonalDebt $debt): PersonalDebtBalance => $editor->setBalance($debt, PersonalHome::month('2026-12'), Money::of(1000000, 'SEK')), [100000, null, true, 727291]],
    // 19 000, 18 000, 17 000.
    'rate' => [fn (DebtEditor $editor, PersonalDebt $debt): PersonalDebtRate => $editor->setRate($debt, new DebtRate(PersonalHome::month('2026-12'), '0', 0)), [100000, null, true, 1700000]],
    // 20 000 + 200 - 500 = 19 700; + 197 - 1 000 = 18 897; + 188,97 - 500 = 18 585,97.
    'plan' => [fn (DebtEditor $editor, PersonalDebt $debt): PersonalDebtPlan => $editor->setPlan($debt, PersonalHome::plan(minor: 50000), replaceLater: false), [50000, null, true, 1858597]],
    // 17 200; 16 372; + 163,72 - 1 000 = 15 535,72.
    'paid in an earlier month' => [fn () => payDebt('2026-12', 300000), [100000, null, true, 1553572]],
    'delete refused' => [function (DebtEditor $editor, PersonalDebt $debt): void {
        expect(fn () => $editor->delete($debt))->toThrow(PersonalChangeRefused::class, 'The debt has been used in a month, so it cannot be deleted.');
    }, [100000, null, true, 1757592]],
    // Closed with 3 000 paid, then reopened and set back to the plan.
    'earlier month reopened' => [function (DebtEditor $editor, PersonalDebt $debt, PersonalMonthEditor $months): void {
        payDebt('2026-12', 300000);
        $months->close(storedDebtMonth('2026-12'), true);
        expect(debtLines(debtMonthView('2027-02')))->toBe([[100000, null, true, 1553572]]);
        $months->reopen(storedDebtMonth('2026-12'));
        payDebt('2026-12', null);
    }, [100000, null, true, 1757592]],
]);

it('lets open months follow when an earlier one is opened again', function (): void {
    $debt = PersonalHome::debt($this->sam);
    openDebtMonths('2026-12', '2027-01');
    $this->months->close(storedDebtMonth('2026-12'), true);

    // Another payment from January on, and December's own of 500 once it is open: until then its frozen 1 000 counts.
    $this->debts->setPlan($debt, PersonalHome::plan('2027-01', 200000), replaceLater: false);
    // 19 200 + 192 - 2 000 = 17 392.
    expect(debtLines(debtMonthView('2027-01')))->toBe([[200000, null, true, 1739200]]);

    $this->months->reopen(storedDebtMonth('2026-12'));
    $this->debts->setPlan($debt, PersonalHome::plan(minor: 50000), replaceLater: false);
    // 19 700 + 197 - 2 000 = 17 897.
    expect(debtLines(debtMonthView('2027-01')))->toBe([[200000, null, true, 1789700]]);
});

it('refuses a change from a month that is settled', function (string $settle, string $change, bool $refused): void {
    $debt = PersonalHome::debt($this->sam);
    openDebtMonths('2026-12', '2027-01');
    $january = PersonalHome::month('2027-01');
    $balance = $this->debts->setBalance($debt, $january, Money::of(1900000, 'SEK'));
    $rate = $this->debts->setRate($debt, new DebtRate($january, '6', 0));
    $plan = $this->debts->setPlan($debt, PersonalHome::plan('2027-01', 150000), replaceLater: false);
    $settle === 'closed' ? $this->months->close(storedDebtMonth('2027-01'), true) : payDebt('2027-01', 170000);
    $entries = fn (): array => [$debt->balances()->get()->toArray(), $debt->rates()->get()->toArray(), $debt->plans()->get()->toArray(), debtLine('2027-01')->toArray()];
    $before = $entries();

    $write = fn () => match ($change) {
        'setBalance' => $this->debts->setBalance($debt, $january, Money::of(1, 'SEK')),
        'removeBalance' => $this->debts->removeBalance($balance),
        'setRate' => $this->debts->setRate($debt, new DebtRate($january, '7', 0)),
        'removeRate' => $this->debts->removeRate($rate),
        'setPlan' => $this->debts->setPlan($debt, PersonalHome::plan('2027-01', 160000), replaceLater: false),
        'replace a later plan' => $this->debts->setPlan($debt, PersonalHome::plan('2026-12', 160000), replaceLater: true),
        'removePlan' => $this->debts->removePlan($plan),
        default => throw new LogicException,
    };

    if ($refused) {
        expect($write)->toThrow(PersonalChangeRefused::class, MONTH_IS_SETTLED)->and($entries())->toEqual($before);
    } else {
        $write();
        expect($entries())->not->toEqual($before);
    }
})->with(function (): Generator {
    foreach (['setBalance', 'removeBalance', 'setRate', 'removeRate', 'setPlan', 'replace a later plan', 'removePlan'] as $change) {
        yield $change.' when closed' => ['closed', $change, true];
        yield $change.' when paid' => ['paid', $change, ! str_ends_with($change, 'Balance')];
    }
});

it('keeps what was typed when a debt is no longer due', function (): void {
    $debt = PersonalHome::debt($this->sam);
    openDebtMonths('2026-12', '2027-01', '2027-02', '2027-03');
    payDebt('2027-01', 80000, 'Mindre');
    payDebt('2027-02', null, 'Fråga banken');

    // 500 and its interest of 5 is paid in December.
    $this->debts->setBalance($debt, PersonalHome::month('2026-12'), Money::of(50000, 'SEK'));
    expect(debtLines(debtMonthView('2026-12')))->toBe([[50500, null, true, 0]])
        ->and(debtLine('2027-01')->only(['due', 'actual_minor', 'note', 'interval']))->toBe(['due' => false, 'actual_minor' => 80000, 'note' => 'Mindre', 'interval' => PaymentInterval::Once])
        ->and(debtLine('2027-02')->only(['due', 'actual_minor', 'note']))->toBe(['due' => false, 'actual_minor' => null, 'note' => 'Fråga banken'])
        ->and(storedDebtMonth('2027-03')->lines()->count())->toBe(0)
        // What was really paid counts, the note alone does not.
        ->and(array_map(fn (string $month): array => takenFrom(debtMonthView($month)), ['2026-12', '2027-01', '2027-02', '2027-03']))
        ->toBe([[50500, 50500], [80000, 80000], [0, 0], [0, 0]])
        ->and(fn () => $this->debts->delete($debt))->toThrow(PersonalChangeRefused::class, 'The debt has been used in a month, so it cannot be deleted.');

    // Owed again: 19 200 + 192 - 800 = 18 592; + 185,92 - 1 000 = 17 777,92; + 177,78 - 1 000 = 16 955,70.
    $this->debts->setBalance($debt, PersonalHome::month('2026-12'), Money::of(2000000, 'SEK'));
    expect(array_map(fn (string $month): array => debtLines(debtMonthView($month)), ['2026-12', '2027-01', '2027-02', '2027-03']))
        ->toBe([[[100000, null, true, 1920000]], [[100000, 80000, true, 1859200]], [[100000, null, true, 1777792]], [[100000, null, true, 1695570]]]);

    // Only untouched lines go with a debt entered by mistake.
    payDebt('2027-01', null);
    payDebt('2027-02', null);
    $this->debts->delete($debt);
    expect(PersonalMonthLine::query()->count())->toBe(0);
});

it('removes only a line of a debt that is not due', function (): void {
    $debt = PersonalHome::debt($this->sam);
    openDebtMonths('2026-12', '2027-01');
    payDebt('2027-01', null, 'Fråga banken');
    expect(fn () => $this->months->removeLine(debtLine('2027-01')))->toThrow(PersonalChangeRefused::class, 'The line belongs to a debt and cannot be removed. Enter what was really paid, or change the debt.');

    $this->debts->setBalance($debt, PersonalHome::month('2026-12'), Money::of(50000, 'SEK'));
    $this->months->removeLine(debtLine('2027-01'));
    expect(storedDebtMonth('2027-01')->lines()->count())->toBe(0);
});

it('counts nothing as paid for a line that did not count when its month closed', function (): void {
    $debt = PersonalHome::debt($this->sam, from: '2026-11');
    openDebtMonths('2026-11', '2026-12', '2027-01');
    payDebt('2026-12', null, 'Hoppar över');
    // Every quarter from November: December is not due, and its line stays for the note.
    $this->debts->setPlan($debt, PersonalHome::plan('2026-11', 300000, PaymentInterval::Quarter), replaceLater: false);
    $this->months->close(storedDebtMonth('2026-12'), true);
    expect(takenFrom(debtMonthView('2026-12')))->toBe([0, 100000]);

    // Monthly after all. November leaves 19 200, December 19 392 with nothing paid, January 19 392 + 193,92 - 1 000.
    $this->debts->setPlan($debt, PersonalHome::plan('2026-11'), replaceLater: false);
    expect(debtLines(debtMonthView('2027-01')))->toBe([[100000, null, true, 1858592]]);
});

it('ends a card by what was really paid, and refuses what leaves it owing', function (): void {
    $card = PersonalHome::debt($this->sam, 'Kreditkort', DebtKind::Card, 1000000, plan: PersonalHome::plan(minor: 500000));
    openDebtMonths('2026-12', '2027-01', '2027-02');
    $refused = 'The card can only be ended from a month when nothing is owed on it.';
    expect(fn () => $this->debts->end($card, PersonalHome::month('2027-01')))->toThrow(PersonalChangeRefused::class, $refused);

    payDebt('2026-12', 1000000, name: 'Kreditkort');
    $this->debts->end($card, PersonalHome::month('2027-01'));
    expect(debtLines(debtMonthView('2026-12')))->toBe([[500000, 1000000, true, 0]])
        ->and(storedDebtMonth('2027-01')->lines()->count())->toBe(0);

    expect(fn () => $this->debts->setBalance($card, PersonalHome::month('2026-12'), Money::of(1100000, 'SEK')))->toThrow(PersonalChangeRefused::class, 'The card is ended, and something would still be owed on it. Take the card up again first.')
        ->and($card->balances()->sole()->balance_minor)->toBe(1000000);
    // The name can change, and so can what applies once it is taken up again.
    $this->debts->change($card, ['name' => 'Kort']);
    $this->debts->setRate($card, new DebtRate(PersonalHome::month('2027-01'), '20', 0));

    // What was really paid can always be entered: the card then owes 4 000.
    payDebt('2026-12', 600000, name: 'Kreditkort');
    $forecasts = DebtForecasts::for($this->sam);
    expect($forecasts->of($card)->outcome)->toBe(DebtOutcome::Never)
        ->and($card->fresh()?->ended_from?->toDateString())->toBe('2027-01-01')
        ->and(debtLines(debtMonthView('2026-12')))->toBe([[500000, 600000, true, 400000]]);
});

it('knows what was paid in each month from the stored lines', function (): void {
    $debt = PersonalHome::debt($this->sam);
    PersonalHome::debt($this->home->kim);
    openDebtMonths('2026-12', '2027-01', '2027-02');
    $this->months->close(storedDebtMonth('2026-12'), true);
    payDebt('2027-01', 0);

    // The closed one goes by its frozen 1 000, January by nothing, and February by the plan.
    $forecasts = DebtForecasts::for($this->sam);
    expect(array_map(fn (string $month): ?int => $forecasts->of($debt)->month(PersonalHome::month($month))?->paidMinor, ['2026-12', '2027-01', '2027-02']))->toBe([100000, 0, 100000])
        ->and($forecasts->of($debt)->nextUnpaid()?->month->toDateString())->toBe('2027-02-01')
        ->and(array_map(fn (PersonalDebt $debt): string => $debt->id, $forecasts->debts()))->toBe([$debt->id])
        // Projected once.
        ->and($forecasts->of($debt))->toBe($forecasts->of($debt));
});

it('asks the database the same number of times however many debts and months there are', function (): void {
    $count = function (): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $forecasts = DebtForecasts::for($this->sam);
        array_map($forecasts->of(...), $forecasts->debts());
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
    PersonalHome::debt($this->sam);
    openDebtMonths('2026-12');
    $one = $count();
    PersonalHome::debt($this->sam, 'Soffan', DebtKind::Instalment);
    PersonalHome::debt($this->sam, 'Kreditkort', DebtKind::Card);
    openDebtMonths('2027-01', '2027-02');

    expect($count())->toBe($one);
});

it('shows no figure for a debt that has outgrown what can be counted', function (): void {
    PersonalHome::debt($this->sam, balance: LineConverter::MAX_BASE_MINOR, plan: PersonalHome::plan(minor: 100));
    openDebtMonths('2026-12', '2027-01');

    // More is owed in January than a line may count, so there is none, and what is left is not known.
    expect(takenFrom(debtMonthView('2026-12')))->toBe([100, 100])
        ->and(debtMonthView('2027-01')->lines)->toBe([])
        ->and(takenFrom(debtMonthView('2027-01')))->toBe([null, null])
        ->and(takenFrom(PersonalMonths::coming($this->sam)[0]))->toBe([null, null]);
});

it('locks the owner, then the open months in order, before it writes a line of a debt', function (string $write): void {
    $debt = PersonalHome::debt($this->sam, plan: PersonalHome::plan(minor: 300000, interval: PaymentInterval::Quarter));
    openDebtMonths('2026-12', '2027-01', '2027-02');
    $extra = $this->months->addDebtPayment(storedDebtMonth('2027-01'), $debt, Money::of(100, 'SEK'), null);
    $december = debtLine('2026-12');
    $february = storedDebtMonth('2027-02');

    if ($write === 'reopen') {
        $this->months->close($february, true);
    }

    $statements = [];
    DB::listen(function (QueryExecuted $query) use (&$statements): void {
        $statements[] = $query->sql;
    });

    match ($write) {
        'setLine' => $this->months->setLine($december, Money::of(100, 'SEK'), null),
        'removeLine' => $this->months->removeLine($extra),
        'addDebtPayment' => $this->months->addDebtPayment($february, $debt, Money::of(100, 'SEK'), null),
        'reopen' => $this->months->reopen($february),
        default => throw new LogicException,
    };

    expect($statements[0])->toStartWith('select * from "users" where')->toEndWith('for no key update')
        ->and($statements[1])->toStartWith('select * from "personal_months" where')->toContain('"status" = ')->toEndWith('order by "month" asc for update');

    foreach ($statements as $sql) {
        expect($sql)->toMatch('/^(select|(insert into|update|delete from) "personal_month)/');
    }
})->with(['setLine', 'removeLine', 'addDebtPayment', 'reopen']);

it('opens the month in the night with its debts', function (): void {
    PersonalHome::debt($this->sam);
    openDebtMonths('2026-12');
    payDebt('2026-12', 300000);
    $this->travelTo('2027-01-01 02:35:00');

    $this->artisan('homechecker:open-personal-months')->doesntExpectOutputToContain('Privatlån')->assertSuccessful();

    expect(debtLines(debtMonthView('2027-01')))->toBe([[100000, null, true, 1637200]]);
});

it('adds the debts to a missed month that is opened late', function (): void {
    PersonalHome::debt($this->sam, from: '2026-11');
    openDebtMonths('2026-10', '2027-01');

    // November and December go by the plan until they are opened: 19 200, 18 392, 17 575,92.
    expect(debtLines(debtMonthView('2027-01')))->toBe([[100000, null, true, 1757592]]);
    $this->months->open($this->sam, PersonalHome::month('2026-12'));
    expect(debtLines(debtMonthView('2026-12')))->toBe([[100000, null, true, 1839200]])
        ->and(debtLines(debtMonthView('2027-01')))->toBe([[100000, null, true, 1757592]]);
});

it('deletes a person with debts and months', function (): void {
    PersonalHome::debt($this->sam);
    PersonalHome::debt($this->home->kim);
    openDebtMonths('2026-12', '2027-01');
    $this->months->close(storedDebtMonth('2026-12'), true);
    $this->months->open($this->home->kim, PersonalHome::month('2027-01'));

    $this->home->household->update(['payer_id' => $this->home->kim->id]);

    // The database checks the lines against their debts at the commit, which a test never reaches.
    $this->sam->delete();
    DB::statement('SET CONSTRAINTS ALL IMMEDIATE');

    expect(PersonalMonth::query()->pluck('user_id')->all())->toBe([$this->home->kim->id])
        ->and(PersonalDebt::query()->pluck('user_id')->all())->toBe([$this->home->kim->id])
        ->and(PersonalMonthLine::query()->count())->toBe(1);
});

it('does not let a debt go from under its lines', function (): void {
    $debt = PersonalHome::debt($this->sam);
    openDebtMonths('2026-12');

    expect(fn () => DB::transaction(function () use ($debt): void {
        $debt->delete();
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
    }))->toThrow(QueryException::class, 'personal_month_lines_personal_debt_id_foreign');
});

it('refuses rows the database checks do not allow', function (array $values, string $constraint): void {
    $gym = PersonalHome::payment($this->sam, 'Gym', 30000);
    PersonalHome::debt($this->sam);
    openDebtMonths('2026-12');
    $values = array_map(fn (mixed $value): mixed => match ($value) {
        'the payment' => $gym->id,
        default => $value,
    }, $values);
    $name = array_key_exists('debt_left_minor', $values) || array_key_exists('due', $values) ? 'Gym' : 'Privatlån';

    expect(fn () => DB::transaction(fn () => DB::table('personal_month_lines')->where('name', $name)->update($values)))->toThrow(QueryException::class, $constraint);
})->with([
    'both a payment and a debt' => [['personal_payment_id' => 'the payment'], 'personal_month_lines_payment_or_debt'],
    'what is left without a debt' => [['debt_left_minor' => 1], 'personal_month_lines_debt_left_only_with_debt'],
    'neither of them, and not due' => [['personal_payment_id' => null, 'due' => false], 'personal_month_lines_own_is_due'],
]);

it('has at most one line of a debt in a month', function (): void {
    $debt = PersonalHome::debt($this->sam);
    openDebtMonths('2026-12');

    expect(fn () => DB::transaction(fn () => PersonalMonthLine::factory()->for(storedDebtMonth('2026-12'), 'month')->ofDebt($debt)->create()))
        ->toThrow(QueryException::class, 'personal_month_lines_personal_month_id_personal_debt_id_unique');
});

it('leaves the lines there are as they were when the columns are added', function (): void {
    $gym = PersonalHome::payment($this->sam, 'Gym', 30000);
    openDebtMonths('2026-12', '2027-01');
    $this->months->setLine(debtLine('2026-12', 'Gym'), Money::of(25000, 'SEK'), 'Rabatt');
    $this->months->close(storedDebtMonth('2026-12'), true);
    $this->months->addLine(storedDebtMonth('2027-01'), 'Present', PaymentDirection::Out, Money::of(5000, 'SEK'), null);

    $migration = require database_path('migrations/2026_12_27_110000_add_debts_to_personal_month_lines.php');
    $rows = fn (): array => DB::table('personal_month_lines')->orderBy('id')->get()->map(fn (stdClass $row): array => (array) $row)->all();
    DB::statement('SET CONSTRAINTS ALL IMMEDIATE');

    $migration->down();
    $before = $rows();
    $migration->up();

    expect($before)->toHaveCount(3)
        ->and($before[0])->not->toHaveKeys(['personal_debt_id'])
        ->and($rows())->toEqual(array_map(fn (array $row): array => [...$row, 'personal_debt_id' => null, 'debt_left_minor' => null], $before))
        ->and($gym->exists)->toBeTrue();
});

it('leaves household figures alone', function (): void {
    $months = array_map(fn (int $offset): CarbonImmutable => PersonalHome::month('2026-10')->addMonths($offset), range(0, 12));
    $members = [$this->sam, $this->home->kim];
    $figures = function () use ($months, $members): array {
        $tables = array_column(DB::select("SELECT tablename FROM pg_tables WHERE schemaname = 'public' AND tablename NOT LIKE 'personal\\_%' ORDER BY tablename"), 'tablename');

        return [
            'rows' => array_combine($tables, array_map(fn (string $table): array => array_column(DB::select("SELECT t::text AS row FROM \"{$table}\" t ORDER BY 1"), 'row'), $tables)),
            'parts' => array_map(fn (User $member): array => HouseholdParts::of($member->refresh(), $months), $members),
            'transfers' => array_map(fn (User $member): array => OwnTransfers::of($member->refresh()), $members),
            'forecast' => serialize(Forecast::months($this->home->household->refresh(), $months[0], 13)),
        ];
    };
    $this->actingAs($this->sam);
    $before = $figures();
    expect($before['rows'])->toHaveKeys(['audits', 'cost_months', 'users']);

    foreach ($members as $member) {
        $payment = PersonalHome::payment($member, 'Lån', 100000);
        $month = $this->months->open($member, PersonalHome::month('2026-12'));
        $debt = PersonalHome::debt($member, replaces: $payment);
        $this->months->setLine($month->lines()->sole(), Money::of(300000, 'SEK'), 'Extra');
        $this->debts->setBalance($debt, PersonalHome::month('2026-12'), Money::of(1500000, 'SEK'));
        $this->months->close($month, true);
        $this->months->reopen($month);
        PersonalMonths::coming($member);
    }

    expect($figures())->toEqual($before);
});

it('tells a refusal in the language of the caller', function (Closure $refusal, string $swedish): void {
    app()->setLocale('en');
    $english = $refusal()->getMessage();
    app()->setLocale('sv');

    expect($refusal()->getMessage())->toBe($swedish)->not->toBe($english);
})->with([
    'monthIsSettled' => [PersonalChangeRefused::monthIsSettled(...), 'Skulden har en rad den månaden som är stängd eller redan betald. Välj en senare månad, eller öppna månaden igen.'],
    'paymentCannotBeReplaced' => [PersonalChangeRefused::paymentCannotBeReplaced(...), 'Betalningen kan inte ersättas av skulden. Den måste vara en utgift i samma valuta, och från skuldens första betalning får den inte finnas i en stängd månad eller ha ett belopp i en annan valuta.'],
    'debtHasLine' => [PersonalChangeRefused::debtHasLine(...), 'Skulden har redan en rad den månaden. Ange vad som faktiskt betalades på den.'],
    'debtInUse' => [PersonalChangeRefused::debtInUse(...), 'Skulden har använts i en månad, så den kan inte tas bort.'],
    'lineOfDebt' => [PersonalChangeRefused::lineOfDebt(...), 'Raden hör till en skuld och kan inte tas bort. Ange vad som faktiskt betalades, eller ändra skulden.'],
    'wrongCurrency' => [fn (): PersonalChangeRefused => PersonalChangeRefused::wrongCurrency(ofDebt: true), 'Ange beloppet i skuldens valuta.'],
]);
