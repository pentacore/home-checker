<?php

declare(strict_types=1);

use App\Models\User;
use App\Money\Money;
use App\Personal\Debts\DebtKind;
use App\Personal\Debts\PaymentWay;
use App\Personal\Debts\PersonalDebt;
use App\Personal\Exceptions\PersonalChangeRefused;
use App\Personal\PaymentDirection;
use App\Personal\PaymentEditor;
use App\Personal\PaymentInterval;
use App\Personal\PaymentPrice;
use App\Personal\PersonalLineView;
use App\Personal\PersonalMonth;
use App\Personal\PersonalMonthEditor;
use App\Personal\PersonalMonthLine;
use App\Personal\PersonalMonths;
use App\Personal\PersonalMonthView;
use App\Personal\PersonalPayment;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Tests\Support\PersonalHome;

/*
 * November, December and January are open. Sam has 19 041,70 left before anything else, and pays 1 000 a month: as a payment
 * first, and from December as a loan of 20 000 at 12 %. Counted once, it takes 1 000 from every month.
 */
beforeEach(function (): void {
    $this->home = PersonalHome::make();
    $this->sam = $this->home->sam;
    PersonalHome::pay($this->sam, 3000000);
    $this->months = resolve(PersonalMonthEditor::class);

    foreach (['2026-11', '2026-12', '2027-01'] as $month) {
        $this->travelTo($month.'-17 10:00:00');
        $this->months->open($this->sam, PersonalHome::month($month));
    }
});

function replacedMonth(string $month): PersonalMonth
{
    return PersonalMonth::query()->where('month', $month.'-01')->sole();
}

function replacedLine(string $month): PersonalMonthLine
{
    return replacedMonth($month)->lines()->sole();
}

function typeOn(string $month, ?int $actual, ?string $note, string $currency = 'SEK'): void
{
    test()->months->setLine(replacedLine($month), $actual === null ? null : Money::of($actual, $currency), $note);
}

/**
 * What November to January take, and then each of the 12 months to come, in kronor: what is due and the spread figure.
 *
 * @return list<array{float|int, float|int}>
 */
function takenEachMonth(): array
{
    $sam = User::query()->findOrFail(test()->sam->id);
    $views = [
        ...array_map(fn (string $month): PersonalMonthView => PersonalMonths::showOrFail($sam, PersonalHome::month($month)), ['2026-11', '2026-12', '2027-01']),
        ...PersonalMonths::coming($sam),
    ];

    return array_map(fn (PersonalMonthView $view): array => [(1904170 - $view->left?->minor) / 100, (1904170 - $view->spread?->minor) / 100], $views);
}

/**
 * @return list<string> every line of the three open months, as `month name planned/actual note`
 */
function replacedLines(): array
{
    return array_merge(...array_map(
        fn (string $month): array => array_map(
            fn (PersonalLineView $line): string => mb_trim($month.' '.($line->debtId === null ? 'payment' : 'debt').' '.$line->planned->minor.'/'.($line->actual->minor ?? '-').($line->due ? '' : ' not due').' '.$line->note),
            PersonalMonths::showOrFail(test()->sam, PersonalHome::month($month))->lines,
        ),
        ['2026-11', '2026-12', '2027-01'],
    ));
}

const CANNOT_BE_REPLACED = 'The payment cannot be replaced by this debt.';

it('counts a replaced payment once in every month', function (string $from, Closure $type, ?string $lastMonth, array $lines, array $taken, ?string $ends = null): void {
    $payment = PersonalHome::payment($this->sam, 'Lån hos banken', 100000, $from, lastMonth: $ends);
    $type();
    $before = PersonalMonthLine::query()->where('personal_month_id', replacedMonth('2026-11')->id)->get()->toArray();

    $debt = PersonalHome::debt($this->sam, replaces: $payment);

    expect($payment->fresh()?->last_month?->format('Y-m'))->toBe($lastMonth)
        ->and(PersonalPayment::query()->count())->toBe($lastMonth === null ? 0 : 1)
        ->and(replacedLines())->toBe($lines)
        // The month before is as it was.
        ->and(PersonalMonthLine::query()->where('personal_month_id', replacedMonth('2026-11')->id)->get()->toArray())->toEqual($before)
        // Then 1 000 in each month to come, the 23 payments of the loan not being over.
        ->and(takenEachMonth())->toBe([...array_map(fn (int $kronor): array => [$kronor, $kronor], $taken), ...array_fill(0, 12, [1000, 1000])])
        ->and(PersonalMonthLine::query()->where('personal_debt_id', $debt->id)->pluck('name')->unique()->all())->toBe(['Privatlån']);
})->with([
    'started before' => ['2026-01', fn (): null => null, '2026-11', ['2026-11 payment 100000/-', '2026-12 debt 100000/-', '2027-01 debt 100000/-'], [1000, 1000, 1000]],
    'starts the same month' => ['2026-12', fn (): null => null, null, ['2026-12 debt 100000/-', '2027-01 debt 100000/-'], [0, 1000, 1000]],
    'starts later' => ['2027-01', fn (): null => null, null, ['2026-12 debt 100000/-', '2027-01 debt 100000/-'], [0, 1000, 1000]],
    'actual amount typed' => ['2026-01', fn () => typeOn('2026-12', 120000, null), '2026-11', ['2026-11 payment 100000/-', '2026-12 debt 100000/120000', '2027-01 debt 100000/-'], [1000, 1200, 1000]],
    'actual amount typed, starts the same month' => ['2026-12', fn () => typeOn('2027-01', 0, 'Hoppade över'), null, ['2026-12 debt 100000/-', '2027-01 debt 100000/0 Hoppade över'], [0, 1000, 0]],
    'note typed' => ['2026-01', fn () => typeOn('2026-12', null, 'Ring banken'), '2026-11', ['2026-11 payment 100000/-', '2026-12 debt 100000/- Ring banken', '2027-01 debt 100000/-'], [1000, 1000, 1000]],
    'typed before the debt' => ['2026-01', fn () => typeOn('2026-11', 90000, 'Mindre'), '2026-11', ['2026-11 payment 100000/90000 Mindre', '2026-12 debt 100000/-', '2027-01 debt 100000/-'], [900, 1000, 1000]],
    'ended already' => ['2026-01', fn (): null => null, '2026-10', ['2026-12 debt 100000/-', '2027-01 debt 100000/-'], [0, 1000, 1000], '2026-10'],
]);

it('takes over what was typed on a line whose payment had ended', function (): void {
    $payment = PersonalHome::payment($this->sam, 'Lån hos banken', 100000);
    typeOn('2027-01', 110000, 'Sista');
    resolve(PaymentEditor::class)->change($payment, ['last_month' => PersonalHome::month('2026-10')]);

    PersonalHome::debt($this->sam, replaces: $payment);

    expect(replacedLines())->toBe(['2026-12 debt 100000/-', '2027-01 debt 100000/110000 Sista'])
        ->and($payment->fresh()?->last_month?->format('Y-m'))->toBe('2026-10')
        ->and(array_slice(takenEachMonth(), 0, 4))->toBe([[0, 0], [1000, 1000], [1100, 1100], [1000, 1000]]);
});

it('lets the forecast count what was typed on the payment', function (): void {
    $payment = PersonalHome::payment($this->sam, 'Lån hos banken', 100000);
    typeOn('2026-12', 300000, null);
    PersonalHome::debt($this->sam, replaces: $payment);

    // 17 200 left after December, and 16 372 after January.
    expect(array_map(fn (string $month): ?int => PersonalMonths::showOrFail($this->sam, PersonalHome::month($month))->lines[0]->debtLeft?->minor, ['2026-12', '2027-01']))->toBe([1720000, 1637200]);
});

it('leaves the payment in the months before the first of the debt', function (): void {
    $payment = PersonalHome::payment($this->sam, 'Lån hos banken', 100000);
    typeOn('2026-12', 120000, null);
    PersonalHome::debt($this->sam, plan: PersonalHome::plan(dueFrom: '2027-01'), replaces: $payment);

    expect($payment->fresh()?->last_month?->format('Y-m'))->toBe('2026-12')
        ->and(replacedLines())->toBe(['2026-11 payment 100000/-', '2026-12 payment 100000/120000', '2027-01 debt 100000/-'])
        ->and(array_slice(takenEachMonth(), 0, 4))->toBe([[1000, 1000], [1200, 1200], [1000, 1000], [1000, 1000]]);
});

it('keeps an amount typed in a month without a payment of the debt as an extra one', function (): void {
    $payment = PersonalHome::payment($this->sam, 'Lån hos banken', 100000);
    typeOn('2027-01', 110000, null);
    PersonalHome::debt($this->sam, plan: PersonalHome::plan(minor: 300000, interval: PaymentInterval::Quarter), replaces: $payment);

    // 3 000 in December and March, and January's 1 100 beside a third of it.
    expect(replacedLines())->toBe(['2026-11 payment 100000/-', '2026-12 debt 300000/-', '2027-01 debt 0/110000 not due'])
        ->and(array_slice(takenEachMonth(), 0, 5))->toBe([[1000, 1000], [3000, 1000], [1100, 2100], [0, 1000], [3000, 1000]]);
});

it('spreads a quarterly payment once over the months before the debt takes over', function (): void {
    // Paid in November, and next in February, when the debt begins.
    $payment = PersonalHome::payment($this->sam, 'Studielån', 300000, '2026-11', PaymentInterval::Quarter);
    PersonalHome::debt($this->sam, plan: PersonalHome::plan(minor: 300000, interval: PaymentInterval::Quarter, dueFrom: '2027-02'), replaces: $payment);

    expect(array_slice(takenEachMonth(), 0, 7))->toBe([[3000, 1000], [0, 1000], [0, 1000], [3000, 1000], [0, 1000], [0, 1000], [3000, 1000]]);
});

it('replaces a payment by a card that is paid in full', function (): void {
    $payment = PersonalHome::payment($this->sam, 'Kreditkort', 200000);
    PersonalHome::debt($this->sam, 'Kreditkort', DebtKind::Card, 450000, plan: PersonalHome::plan(minor: 0, way: PaymentWay::Full, purchases: 100000), replaces: $payment);

    // The bill of 4 500, and then the purchases of 1 000.
    expect(array_slice(takenEachMonth(), 0, 4))->toBe([[2000, 2000], [4500, 4500], [1000, 1000], [1000, 1000]]);
});

it('counts a replaced payment once in the present month before it is opened', function (): void {
    $payment = PersonalHome::payment($this->sam, 'Lån hos banken', 100000);
    $this->travelTo('2027-02-17 10:00:00');
    PersonalHome::debt($this->sam, replaces: $payment);

    $view = PersonalMonths::showOrFail($this->sam, PersonalHome::month('2027-02'));
    expect($view->lines)->toHaveCount(1)
        ->and($view->left?->minor)->toBe(1804170);
});

it('refuses to replace a payment used in a closed month', function (): void {
    $payment = PersonalHome::payment($this->sam, 'Lån hos banken', 100000);
    $rows = fn (): array => array_map(fn (string $table): array => DB::table($table)->orderBy('id')->get()->all(), ['personal_payments', 'personal_months', 'personal_month_lines', 'personal_debts', 'personal_debt_balances']);
    $this->months->close(replacedMonth('2026-11'), true);
    $this->months->close(replacedMonth('2026-12'), true);

    $before = $rows();

    expect(fn (): PersonalDebt => PersonalHome::debt($this->sam, replaces: $payment))->toThrow(PersonalChangeRefused::class, CANNOT_BE_REPLACED)
        ->and($rows())->toEqual($before);

    // A closed month before the first payment of the debt is no hindrance, and stays as it is.
    $november = PersonalMonths::showOrFail($this->sam, PersonalHome::month('2026-11'));
    $this->months->reopen(replacedMonth('2026-12'));
    PersonalHome::debt($this->sam, replaces: $payment);
    expect(PersonalMonths::showOrFail($this->sam, PersonalHome::month('2026-11')))->toEqual($november)
        ->and(array_slice(takenEachMonth(), 0, 3))->toBe([[1000, 1000], [1000, 1000], [1000, 1000]]);

    // Opened again, it still has its payment, and only that.
    $this->months->reopen(replacedMonth('2026-11'));
    expect(replacedLines())->toBe(['2026-11 payment 100000/-', '2026-12 debt 100000/-', '2027-01 debt 100000/-']);
});

it('refuses a payment the debt cannot stand for', function (Closure $payment, string $currency): void {
    $payment = $payment($this->sam);
    $lines = PersonalMonthLine::query()->orderBy('id')->get()->toArray();

    expect(fn (): PersonalDebt => PersonalHome::debt($this->sam, currency: $currency, replaces: $payment))->toThrow(PersonalChangeRefused::class, CANNOT_BE_REPLACED)
        ->and(PersonalDebt::query()->count())->toBe(0)
        ->and($payment->fresh()?->last_month)->toBeNull()
        ->and(PersonalMonthLine::query()->orderBy('id')->get()->toArray())->toEqual($lines);
})->with([
    'money in' => [fn (User $sam): PersonalPayment => PersonalHome::payment($sam, 'Barnbidrag', 100000, direction: PaymentDirection::In), 'SEK'],
    'another currency' => [fn (User $sam): PersonalPayment => PersonalHome::payment($sam, 'Lån', 10000, currency: 'EUR'), 'SEK'],
    'another currency later on' => [function (User $sam): PersonalPayment {
        $payment = PersonalHome::payment($sam, 'Lån', 100000);
        resolve(PaymentEditor::class)->setPrice($payment, new PaymentPrice(PersonalHome::month('2027-03'), Money::of(10000, 'EUR'), PaymentInterval::Month));

        return $payment;
    }, 'SEK'],
    'an actual amount in another currency' => [function (User $sam): PersonalPayment {
        $payment = PersonalHome::payment($sam, 'Lån', 10000, currency: 'EUR');
        typeOn('2027-01', 115000, null);

        return $payment;
    }, 'EUR'],
]);

it('replaces a payment that had another currency before', function (): void {
    $payment = PersonalHome::payment($this->sam, 'Lån', 10000, currency: 'EUR');
    resolve(PaymentEditor::class)->setPrice($payment, new PaymentPrice(PersonalHome::month('2026-11'), Money::of(100000, 'SEK'), PaymentInterval::Month));
    PersonalHome::debt($this->sam, replaces: $payment);

    expect(array_slice(takenEachMonth(), 0, 4))->toBe([[1000, 1000], [1000, 1000], [1000, 1000], [1000, 1000]]);
});

it('does not replace the payment of someone else', function (): void {
    $payment = PersonalHome::payment($this->home->kim, 'Lån', 100000);

    expect(fn (): PersonalDebt => PersonalHome::debt($this->sam, replaces: $payment))->toThrow(ModelNotFoundException::class)
        ->and(PersonalDebt::query()->count())->toBe(0)
        ->and($payment->fresh()?->last_month)->toBeNull();
});
