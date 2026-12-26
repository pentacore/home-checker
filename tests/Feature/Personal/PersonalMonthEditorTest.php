<?php

declare(strict_types=1);

use App\Costs\ContributionKind;
use App\Costs\Exceptions\MonthIsClosed;
use App\Costs\Exceptions\MonthIsOpen;
use App\Costs\Forecast;
use App\Costs\MonthCloser;
use App\Costs\MonthOpener;
use App\Costs\MonthStatus;
use App\Households\HouseholdParts;
use App\Households\HouseholdPartState;
use App\Households\OwnTransfers;
use App\Models\User;
use App\Money\CurrencyMismatch;
use App\Money\Money;
use App\Personal\Exceptions\PersonalChangeRefused;
use App\Personal\PaymentDirection;
use App\Personal\PaymentEditor;
use App\Personal\PaymentInterval;
use App\Personal\PaymentPrice;
use App\Personal\PaySource;
use App\Personal\PersonalMonth;
use App\Personal\PersonalMonthEditor;
use App\Personal\PersonalMonthLine;
use App\Personal\PersonalMonths;
use App\Personal\PersonalMonthView;
use App\Personal\PersonalPayment;
use App\Personal\PersonalPaymentPrice;
use App\Statistics\ClosedMonths;
use App\Statistics\HouseholdParties;
use App\Statistics\MonthSeries;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Tests\Support\PersonalHome;

beforeEach(function (): void {
    $this->travelTo('2026-12-17 10:00:00');

    $this->home = PersonalHome::make();
    $this->sam = $this->home->sam;
    $this->editor = resolve(PersonalMonthEditor::class);
    $this->payments = resolve(PaymentEditor::class);
});

function decemberView(): PersonalMonthView
{
    return PersonalMonths::show(User::query()->findOrFail(test()->sam->id), PersonalHome::month('2026-12')) ?? throw new LogicException('The month is not shown.');
}

function openDecember(): PersonalMonth
{
    return test()->editor->open(test()->sam, PersonalHome::month('2026-12'));
}

function personalLineNamed(string $name): PersonalMonthLine
{
    return PersonalMonthLine::query()->where('name', $name)->sole();
}

function closeHouseholdDecember(): void
{
    resolve(MonthCloser::class)->close(resolve(MonthOpener::class)->open(test()->home->household->refresh(), PersonalHome::month('2026-12')), test()->sam);
}

/** The write in a savepoint, so that the test's own transaction survives the database's refusal. */
function monthWrite(Closure $write): Closure
{
    return fn (): mixed => DB::transaction($write);
}

it('keeps a closed month when everything around it changes', function (): void {
    PersonalHome::euro('2026-12-01', '11');
    PersonalHome::pay($this->sam, 3000000);
    $gym = PersonalHome::payment($this->sam, 'Gym', 30000, comment: 'Uppsägning tre månader');
    $music = PersonalHome::payment($this->sam, 'Musik', 1000, currency: 'EUR');
    PersonalHome::payment($this->sam, 'Bilförsäkring', 240000, '2026-03', PaymentInterval::Year);
    $month = openDecember();
    $this->editor->setLine(personalLineNamed('Gym'), Money::of(25000, 'SEK'), 'Halva månaden');
    $this->editor->close($month, true);

    $closed = decemberView();
    // 30 000 - 10 958,30 - 250 - 110 = 18 681,70, and 200 less with the insurance spread.
    expect($closed->status)->toBe(MonthStatus::Closed)
        ->and([$closed->left?->minor, $closed->spread?->minor])->toBe([1868170, 1848170])
        ->and([$closed->pay->planned?->minor, $closed->pay->source])->toBe([3000000, PaySource::Own])
        ->and([$closed->household->state, $closed->household->amount?->minor])->toBe([HouseholdPartState::Amount, 1095830])
        ->and([$closed->lines[0]->name, $closed->lines[0]->comment, $closed->lines[0]->note, $closed->lines[0]->base?->minor])->toBe(['Gym', 'Uppsägning tre månader', 'Halva månaden', 25000])
        ->and([$closed->lines[1]->base?->minor, $closed->lines[1]->rate, $closed->lines[1]->rateDate?->toDateString()])->toBe([11000, '11.00000000', '2026-12-01']);

    // Everything the figures were made of changes, except the part of the household.
    $this->sam->incomes()->update(['amount_minor' => 5000000]);
    $this->home->kim->incomes()->update(['amount_minor' => 5000000]);
    PersonalHome::pay($this->sam, 100);
    PersonalHome::euro('2026-12-01', '99');
    $this->payments->update($gym, 'Simhall', 'Annat', false, PersonalHome::month('2026-11'));
    $this->payments->setPrice($music, new PaymentPrice(PersonalHome::month('2026-12'), Money::of(9900, 'EUR'), PaymentInterval::Year));
    PersonalHome::payment($this->sam, 'Tidning', 9900);
    expect(decemberView())->toEqual($closed);

    // The household's costs change too: only the notice of it differs.
    $this->home->rent->versions()->update(['amount_minor' => 5000000]);
    $after = decemberView();
    expect($after->householdChanged)->toBeTrue()
        ->and([$after->left, $after->spread, $after->pay, $after->household, $after->lines])->toEqual([$closed->left, $closed->spread, $closed->pay, $closed->household, $closed->lines]);
});

it('shows a closed month from what it froze alone', function (): void {
    PersonalHome::euro('2026-12-01', '11');
    PersonalHome::payment($this->sam, 'Musik', 1000, currency: 'EUR');
    $this->editor->close(openDecember(), true);

    DB::flushQueryLog();
    DB::enableQueryLog();
    decemberView();
    DB::disableQueryLog();

    $queries = array_column(DB::getQueryLog(), 'query');

    // The payment is looked up for its category alone, which is that of today in a closed month too.
    expect(array_values(array_filter($queries, fn (string $sql): bool => str_contains($sql, '"personal_payments"'))))->toBe(['select * from "personal_payments" where "personal_payments"."id" in (?)'])
        ->and(implode("\n", $queries))->toContain('"personal_months"', '"personal_month_lines"')
        ->not->toContain('"personal_payment_prices"')
        ->not->toContain('"personal_pays"')
        ->not->toContain('"exchange_rates"');
});

it('says when the household part changed after closing', function (): void {
    $this->editor->close(openDecember(), true);
    expect(decemberView()->householdChanged)->toBeFalse();

    // Not known is not changed.
    $this->home->household->update(['payer_id' => null]);
    expect(decemberView()->householdChanged)->toBeFalse();

    // Taking no part any more is.
    $this->home->household->update(['payer_id' => $this->home->kim->id]);
    $this->sam->contributions()->update(['kind' => ContributionKind::None]);
    $view = decemberView();
    expect($view->householdChanged)->toBeTrue()
        ->and($view->household->amount?->minor)->toBe(1095830);

    $this->home->household->update(['payer_id' => $this->sam->id]);
    expect(decemberView()->householdChanged)->toBeFalse();

    // And so is another amount, until the month is calculated again.
    $this->home->rent->versions()->update(['amount_minor' => 2600560]);
    expect(decemberView()->householdChanged)->toBeTrue();
    $this->editor->reopen(PersonalMonth::query()->sole());
    expect(decemberView()->householdChanged)->toBeFalse();
});

it('asks once more when the household month can still change', function (): void {
    $month = openDecember();
    $close = fn (bool $confirmed): Closure => fn () => $this->editor->close($month, $confirmed);

    expect($close(false))->toThrow(PersonalChangeRefused::class, 'The household has not opened the month, so your part of it is calculated and can change. Confirm to close anyway.');

    $household = resolve(MonthOpener::class)->open($this->home->household->refresh(), PersonalHome::month('2026-12'));
    expect($close(false))->toThrow(PersonalChangeRefused::class, "The household's month is still open, so your part of it can change. Confirm to close anyway.")
        ->and($month->fresh()?->status)->toBe(MonthStatus::Open);

    $close(true)();
    expect($month->fresh()?->status)->toBe(MonthStatus::Closed);

    // With the household's month closed there is nothing to ask.
    $this->editor->reopen($month);
    resolve(MonthCloser::class)->close($household, $this->sam);
    $close(false)();
    expect($month->fresh()?->status)->toBe(MonthStatus::Closed);
});

it('asks nothing of someone who takes no part', function (): void {
    $robin = $this->home->robin;
    $robin->contributions()->sole()->update(['kind' => ContributionKind::None, 'amount_minor' => null]);
    PersonalHome::pay($robin, 2000000);
    $month = $this->editor->open($robin, PersonalHome::month('2026-12'));

    $this->editor->close($month, false);

    $view = PersonalMonths::show($robin, PersonalHome::month('2026-12'));
    expect($view?->status)->toBe(MonthStatus::Closed)
        ->and($view?->household->state)->toBe(HouseholdPartState::NoPart)
        ->and($view?->left?->minor)->toBe(2000000);
});

it('refuses to close with an unknown part', function (): void {
    Http::fake(['api.frankfurter.dev/*' => Http::response('', 404)]);
    PersonalHome::pay($this->sam, 3000000);
    $month = openDecember();
    $close = fn () => $this->editor->close($month, true);

    $this->home->household->update(['payer_id' => null]);
    expect($close)->toThrow(PersonalChangeRefused::class, "The month cannot be closed: the household's part of it is not known yet.");
    $this->home->household->update(['payer_id' => $this->sam->id]);

    // A yearly payment that is not due is a part of the spread figure.
    $yearly = PersonalHome::payment($this->sam, 'Domän', 1200, '2026-03', PaymentInterval::Year, 'EUR');
    $message = 'The month cannot be closed: an exchange rate is not available right now. Try again later.';
    expect($close)->toThrow(PersonalChangeRefused::class, $message);
    $this->payments->delete($yearly);

    PersonalHome::payment($this->sam, 'Musik', 1000, currency: 'EUR');
    expect($close)->toThrow(PersonalChangeRefused::class, $message)
        ->and($month->fresh()?->status)->toBe(MonthStatus::Open)
        ->and(personalLineNamed('Musik')->base_minor)->toBeNull();

    // What was paid in kronor needs no rate.
    $this->editor->setLine(personalLineNamed('Musik'), Money::of(11500, 'SEK'), null);
    $close();
    expect($month->fresh()?->status)->toBe(MonthStatus::Closed);
});

it('refuses a missing rate also when there is no pay, and closes without pay otherwise', function (): void {
    Http::fake(['api.frankfurter.dev/*' => Http::response('', 404)]);
    $robin = $this->home->robin;
    $music = PersonalHome::payment($robin, 'Musik', 1000, currency: 'EUR');
    $month = $this->editor->open($robin, PersonalHome::month('2026-12'));
    expect(fn () => $this->editor->close($month, true))->toThrow(PersonalChangeRefused::class);

    $this->payments->delete($music);
    $this->editor->close($month, true);

    $view = PersonalMonths::show($robin, PersonalHome::month('2026-12'));
    expect($view?->status)->toBe(MonthStatus::Closed)
        ->and($view?->pay->source)->toBe(PaySource::None)
        ->and([$view?->left, $view?->spread])->toBe([null, null])
        ->and($view?->household->amount?->minor)->toBe(150000);
});

it('fetches a rate before anything is locked', function (): void {
    $outside = DB::transactionLevel();
    $levels = [];
    Http::fake(function () use (&$levels) {
        $levels[] = DB::transactionLevel();

        // Not the rate of the day itself, so it is not stored and would be asked for again.
        return Http::response('{"amount":1.0,"base":"EUR","date":"2026-11-30","rates":{"SEK":11.0}}');
    });
    $this->travelTo('2026-12-01 08:00:00');
    PersonalHome::payment($this->sam, 'Musik', 1000, currency: 'EUR');

    $this->editor->close(openDecember(), true);

    expect($levels)->toBe([$outside])
        ->and(personalLineNamed('Musik')->base_minor)->toBe(11000)
        ->and(personalLineNamed('Musik')->rate_date?->toDateString())->toBe('2026-11-30');
});

/** Runs once, first thing in the next transaction: what another request did after this one had read. */
function beforeNextTransaction(Closure $change): void
{
    $done = false;
    Event::listen(function (TransactionBeginning $event) use (&$done, $change): void {
        if (! $done) {
            $done = true;
            $change();
        }
    });
}

it('fetches no rate for a payment another tab adds while closing', function (): void {
    Http::fake(['api.frankfurter.dev/*' => Http::response('{"amount":1.0,"base":"EUR","date":"2026-12-01","rates":{"SEK":11.0}}')]);
    $month = openDecember();

    beforeNextTransaction(fn (): PersonalPayment => PersonalHome::payment($this->sam, 'Musik', 1000, currency: 'EUR'));

    expect(fn () => $this->editor->close($month, true))
        ->toThrow(PersonalChangeRefused::class, 'The month cannot be closed: an exchange rate is not available right now. Try again later.');
    Http::assertNothingSent();

    // The refusal took the other tab's payment back with it here, as the test has one connection. The next try knows of the
    // payment before it locks anything.
    PersonalHome::payment($this->sam, 'Musik', 1000, currency: 'EUR');
    $this->editor->close($month, true);
    Http::assertSentCount(1);
    expect(personalLineNamed('Musik')->base_minor)->toBe(11000);
});

it('freezes the household part it has read, and says so when it changed meanwhile', function (): void {
    PersonalHome::pay($this->sam, 3000000);
    $month = openDecember();

    beforeNextTransaction(fn () => $this->home->rent->versions()->update(['amount_minor' => 5000000]));
    $this->editor->close($month, true);

    // 30 000 - 10 958,30, by the part as it was read.
    $view = decemberView();
    expect([$view->household->amount?->minor, $view->left?->minor, $view->householdChanged])->toBe([1095830, 1904170, true]);
});

it('leaves a line that is only kept for its note out of both figures', function (Closure $move, PaymentInterval $interval, PaymentDirection $direction, int $left, int $spread): void {
    PersonalHome::pay($this->sam, 3000000);
    // First due in December 2025, so a yearly one is due again in December 2026.
    $payment = PersonalHome::payment($this->sam, 'Gym', 240000, '2025-12', $interval, direction: $direction);
    $month = openDecember();
    $this->editor->setLine(personalLineNamed('Gym'), null, 'Uppsagt');
    expect(decemberView()->lines[0]->due)->toBeTrue()
        ->and(decemberView()->left?->minor)->toBe($direction === PaymentDirection::In ? 2144170 : 1664170);

    $move($this->payments, $payment);
    $shown = function () use ($left, $spread): void {
        $view = decemberView();
        expect([$view->left?->minor, $view->spread?->minor])->toBe([$left, $spread])
            ->and($view->lines)->toHaveCount(1)
            ->and([$view->lines[0]->due, $view->lines[0]->note, $view->lines[0]->planned->minor, $view->lines[0]->base])->toBe([false, 'Uppsagt', 240000, null]);
    };

    $shown();
    $this->editor->close($month, true);
    $shown();

    // Due again since, but the closed month stays as it was until it is reopened.
    $this->payments->update($payment, 'Gym', null, false, null);
    $this->payments->setPrice($payment, new PaymentPrice(PersonalHome::month('2026-12'), Money::of(240000, 'SEK'), $interval));
    $shown();
    $this->editor->reopen($month);
    expect(decemberView()->lines[0]->due)->toBeTrue()
        ->and(decemberView()->left?->minor)->toBe($direction === PaymentDirection::In ? 2144170 : 1664170);
})->with([
    // Without the line there is 30 000 - 10 958,30 = 19 041,70 left.
    'a monthly payment that ended' => [fn (PaymentEditor $editor, PersonalPayment $payment) => $editor->update($payment, 'Gym', null, false, PersonalHome::month('2026-10')), PaymentInterval::Month, PaymentDirection::Out, 1904170, 1904170],
    'money in that ended' => [fn (PaymentEditor $editor, PersonalPayment $payment) => $editor->update($payment, 'Gym', null, false, PersonalHome::month('2026-10')), PaymentInterval::Month, PaymentDirection::In, 1904170, 1904170],
    // Paid each January from 2026 instead, at 1 200: a month of it is 100, by the payment and not by the line.
    'a yearly payment that moved' => [fn (PaymentEditor $editor, PersonalPayment $payment): PersonalPaymentPrice => $editor->setPrice($payment, new PaymentPrice(PersonalHome::month('2026-01'), Money::of(120000, 'SEK'), PaymentInterval::Year)), PaymentInterval::Year, PaymentDirection::Out, 1904170, 1894170],
]);

it('takes no kept line for money when there is no pay', function (): void {
    $robin = $this->home->robin;
    $benefit = PersonalHome::payment($robin, 'Barnbidrag', 125000, direction: PaymentDirection::In);
    $this->editor->open($robin, PersonalHome::month('2026-12'));
    $this->editor->setLine(personalLineNamed('Barnbidrag'), null, 'Slut');

    $left = fn (): ?Money => PersonalMonths::show($robin, PersonalHome::month('2026-12'))?->left;
    // 1 250 - 1 500.
    expect($left()?->minor)->toBe(-25000);

    $this->payments->update($benefit, 'Barnbidrag', null, false, PersonalHome::month('2026-11'));
    expect($left())->toBeNull();
});

it('counts a line that is not due by its actual amount, and needs no rate without one', function (): void {
    Http::fake(['api.frankfurter.dev/*' => Http::response('', 404)]);
    PersonalHome::pay($this->sam, 3000000);
    $music = PersonalHome::payment($this->sam, 'Musik', 1000, currency: 'EUR');
    $month = openDecember();
    $this->editor->setLine(personalLineNamed('Musik'), Money::of(11000, 'SEK'), 'Sista');
    $this->payments->update($music, 'Musik', null, false, PersonalHome::month('2026-11'));

    // 19 041,70 - 110.
    $view = decemberView();
    expect([$view->lines[0]->due, $view->lines[0]->base?->minor, $view->left?->minor, $view->spread?->minor])->toBe([false, 11000, 1893170, 1893170])
        ->and(fn () => $this->editor->removeLine(personalLineNamed('Musik')))->toThrow(PersonalChangeRefused::class);

    $this->editor->setLine(personalLineNamed('Musik'), null, 'Sista');
    expect(decemberView()->left?->minor)->toBe(1904170);
    $this->editor->close($month, true);
    expect(decemberView()->left?->minor)->toBe(1904170);
    Http::assertNothingSent();

    // It can be removed, and the payment does not bring it back.
    $this->editor->reopen($month);
    $this->editor->removeLine(personalLineNamed('Musik'));

    $this->payments->update($music, 'Musik', 'Ny text', false, PersonalHome::month('2026-11'));
    expect(PersonalMonthLine::query()->count())->toBe(0);
});

it('calculates again when reopened', function (): void {
    PersonalHome::pay($this->sam, 3000000);
    $gym = PersonalHome::payment($this->sam, 'Gym', 30000);
    PersonalHome::payment($this->sam, 'Mobil', 29900);
    $month = openDecember();
    $this->editor->setLine(personalLineNamed('Mobil'), Money::of(19900, 'SEK'), 'Rabatt');
    $this->editor->close($month, true);

    PersonalHome::pay($this->sam, 3100000);
    $this->payments->setPrice($gym, new PaymentPrice(PersonalHome::month('2026-12'), Money::of(35000, 'SEK'), PaymentInterval::Month));
    PersonalHome::payment($this->sam, 'Tidning', 9900);
    $this->editor->reopen($month);

    // 31 000 - 10 958,30 - 350 - 199 - 99 = 19 393,70.
    $view = decemberView();
    expect($view->status)->toBe(MonthStatus::Open)
        ->and($view->left?->minor)->toBe(1939370)
        ->and([$view->lines[1]->name, $view->lines[1]->actual?->minor, $view->lines[1]->note])->toBe(['Mobil', 19900, 'Rabatt']);

    $stored = DB::table('personal_months')->where('id', $month->id)->first();
    foreach (['closed_at', 'pay_minor', 'pay_source', 'household_state', 'household_minor', 'household_incomplete', 'left_minor', 'spread_minor'] as $column) {
        expect($stored?->{$column})->toBeNull($column);
    }

    expect(PersonalMonthLine::query()->whereNotNull('base_minor')->count())->toBe(0)
        ->and(fn () => $this->editor->reopen($month))->toThrow(MonthIsOpen::class);
});

it('changes a one-off payment until its month is closed', function (string $from, PaymentInterval $first): void {
    $price = fn (int $minor, PaymentInterval $interval = PaymentInterval::Once): PaymentPrice => new PaymentPrice(PersonalHome::month('2026-12'), Money::of($minor, 'SEK'), $interval);
    $payment = PersonalHome::payment($this->sam, 'Cykel', 40000, $from, $first);
    $this->payments->setPrice($payment, $price(50000));
    $month = openDecember();
    $this->payments->setPrice($payment, $price(60000));
    expect(personalLineNamed('Cykel')->planned_minor)->toBe(60000);

    $this->editor->close($month, true);

    foreach ([PaymentInterval::Once, PaymentInterval::Month] as $interval) {
        expect(fn () => $this->payments->setPrice($payment, $price(70000, $interval)))
            ->toThrow(PersonalChangeRefused::class, 'The payment is in a closed month. Reopen the month to change the amount.');
    }

    expect($payment->prices()->get()->last()?->amount->minor)->toBe(60000);

    $this->editor->reopen($month);
    $this->payments->setPrice($payment, $price(70000));
    expect(personalLineNamed('Cykel')->planned_minor)->toBe(70000);
})->with([
    'made once' => ['2026-12', PaymentInterval::Once],
    // Its last payment is made once too.
    'ended by a last one' => ['2026-01', PaymentInterval::Month],
]);

it('changes the price of a payment that comes back though its month is closed', function (): void {
    $payment = PersonalHome::payment($this->sam, 'Gym', 30000, '2026-12');
    $this->editor->close(openDecember(), true);

    $this->payments->setPrice($payment, new PaymentPrice(PersonalHome::month('2026-12'), Money::of(35000, 'SEK'), PaymentInterval::Month));

    expect($payment->prices()->sole()->amount->minor)->toBe(35000)
        ->and(personalLineNamed('Gym')->planned_minor)->toBe(30000);
});

it('takes an actual amount in either currency', function (): void {
    PersonalHome::euro('2026-12-01', '11');
    PersonalHome::pay($this->sam, 3000000);
    PersonalHome::payment($this->sam, 'Musik', 1000, currency: 'EUR');
    openDecember();

    // 12 euro is 132 kronor: 19 041,70 - 132 = 18 909,70.
    $this->editor->setLine(personalLineNamed('Musik'), Money::of(1200, 'EUR'), null);
    $line = decemberView()->lines[0];
    expect([$line->actual?->currency, $line->base?->minor, $line->rate])->toBe(['EUR', 13200, '11.00000000'])
        ->and(decemberView()->left?->minor)->toBe(1890970);

    // 137,50 kronor on the bank statement needs no rate: 19 041,70 - 137,50 = 18 904,20.
    $this->editor->setLine(personalLineNamed('Musik'), Money::of(13750, 'SEK'), null);
    $line = decemberView()->lines[0];
    expect($line->planned->equals(Money::of(1000, 'EUR')))->toBeTrue()
        ->and([$line->actual?->currency, $line->base?->minor, $line->rate, $line->rateDate])->toBe(['SEK', 13750, null, null])
        ->and(decemberView()->left?->minor)->toBe(1890420)
        ->and(fn () => $this->editor->setLine(personalLineNamed('Musik'), Money::of(1, 'USD'), null))
        ->toThrow(PersonalChangeRefused::class, 'Enter the amount in the currency of the line or of the household.');

    $this->editor->close(PersonalMonth::query()->sole(), true);
    expect(personalLineNamed('Musik')->only(['actual_minor', 'actual_currency', 'base_minor', 'rate', 'rate_date']))
        ->toBe(['actual_minor' => 13750, 'actual_currency' => 'SEK', 'base_minor' => 13750, 'rate' => null, 'rate_date' => null]);
});

it('takes the actual pay in the currency of the household only', function (): void {
    $month = openDecember();

    expect(fn () => $this->editor->setPayActual($month, Money::of(1, 'EUR')))->toThrow(CurrencyMismatch::class);

    $this->editor->setPayActual($month, Money::of(3100000, 'SEK'));
    $this->editor->setPayActual($month, null);

    expect($month->fresh()?->pay_actual_minor)->toBeNull();
});

it('goes back to the payment when an actual amount is taken away', function (): void {
    $gym = PersonalHome::payment($this->sam, 'Gym', 30000);
    openDecember();
    $this->editor->setLine(personalLineNamed('Gym'), Money::of(25000, 'SEK'), null);
    $this->payments->setPrice($gym, new PaymentPrice(PersonalHome::month('2026-12'), Money::of(35000, 'SEK'), PaymentInterval::Month));
    expect(personalLineNamed('Gym')->planned_minor)->toBe(30000);

    $this->editor->setLine(personalLineNamed('Gym'), null, '  ');
    expect(personalLineNamed('Gym')->only(['planned_minor', 'actual_minor', 'actual_currency', 'note']))
        ->toBe(['planned_minor' => 35000, 'actual_minor' => null, 'actual_currency' => null, 'note' => null]);
});

it('adds and removes a line of its own, and never removes that of a payment', function (): void {
    PersonalHome::payment($this->sam, 'Gym', 30000);
    $month = openDecember();
    $line = $this->editor->addLine($month, 'Present', PaymentDirection::Out, Money::of(5000, 'EUR'), 'Till Alex');

    expect($line->refresh()->only(['personal_payment_id', 'name', 'direction', 'interval', 'planned_minor', 'currency', 'note', 'sort_order']))->toBe([
        'personal_payment_id' => null, 'name' => 'Present', 'direction' => PaymentDirection::Out, 'interval' => PaymentInterval::Once,
        'planned_minor' => 5000, 'currency' => 'EUR', 'note' => 'Till Alex', 'sort_order' => 1,
    ]);

    $this->editor->removeLine($line);
    expect(PersonalMonthLine::query()->pluck('name')->all())->toBe(['Gym'])
        ->and(fn () => $this->editor->removeLine(personalLineNamed('Gym')))->toThrow(PersonalChangeRefused::class, 'The line belongs to a payment and cannot be removed.')
        ->and(fn () => $this->editor->removeLine($line))->toThrow(ModelNotFoundException::class);
});

it('refuses every change of a closed month', function (Closure $change): void {
    PersonalHome::payment($this->sam, 'Gym', 30000);
    $month = openDecember();
    $line = $this->editor->addLine($month, 'Present', PaymentDirection::Out, Money::of(100, 'SEK'), null);
    // Loaded while the month was open: what counts is what is stored.
    $stale = PersonalMonth::query()->findOrFail($month->id);
    $this->editor->close($month, true);
    $before = DB::table('personal_month_lines')->orderBy('id')->get()->all();

    expect(fn () => $change($this->editor, $stale, $line))->toThrow(MonthIsClosed::class)
        ->and(DB::table('personal_month_lines')->orderBy('id')->get()->all())->toEqual($before);
})->with([
    'close' => [fn (PersonalMonthEditor $editor, PersonalMonth $month) => $editor->close($month, true)],
    'setPayActual' => [fn (PersonalMonthEditor $editor, PersonalMonth $month) => $editor->setPayActual($month, null)],
    'setLine' => [fn (PersonalMonthEditor $editor, PersonalMonth $month, PersonalMonthLine $line) => $editor->setLine($line, null, 'Ny')],
    'addLine' => [fn (PersonalMonthEditor $editor, PersonalMonth $month): PersonalMonthLine => $editor->addLine($month, 'Ny', PaymentDirection::Out, Money::of(1, 'SEK'), null)],
    'removeLine' => [fn (PersonalMonthEditor $editor, PersonalMonth $month, PersonalMonthLine $line) => $editor->removeLine($line)],
]);

it('opens a missed month but no earlier or coming one', function (): void {
    $message = 'Only the current month can be opened, or one you have missed since the first you opened.';
    $open = fn (string $month): Closure => fn (): PersonalMonth => $this->editor->open($this->sam, PersonalHome::month($month));

    // Before the first one there is no missed month.
    expect($open('2026-11'))->toThrow(PersonalChangeRefused::class, $message);

    $this->travelTo('2026-10-05 10:00:00');
    PersonalHome::payment($this->sam, 'Gym', 30000, '2026-11');
    $open('2026-10')();
    $this->travelTo('2026-12-17 10:00:00');

    expect($open('2026-09'))->toThrow(PersonalChangeRefused::class, $message)
        ->and($open('2027-01'))->toThrow(PersonalChangeRefused::class, $message)
        ->and($open('2026-11')()->lines()->pluck('name')->all())->toBe(['Gym'])
        ->and(PersonalMonth::query()->orderBy('month')->get()->map(fn (PersonalMonth $month): string => $month->month->format('Y-m'))->all())->toBe(['2026-10', '2026-11']);
});

it('opens a month once when asked twice', function (): void {
    PersonalHome::payment($this->sam, 'Gym', 30000);

    $first = $this->editor->open($this->sam, CarbonImmutable::parse('2026-12-17 09:00:00'));
    $second = $this->editor->open($this->sam, PersonalHome::month('2026-12'));

    expect($second->is($first))->toBeTrue()
        ->and($first->base_currency)->toBe('SEK')
        ->and(PersonalMonth::query()->count())->toBe(1)
        ->and(PersonalMonthLine::query()->count())->toBe(1)
        // The database would stop a second one too.
        ->and(monthWrite(fn () => PersonalMonth::factory()->for($this->sam)->create(['month' => '2026-12-01'])))->toThrow(QueryException::class, 'personal_months_user_id_month_unique');
});

it('locks the owner, then their month, and nothing of the household', function (Closure $write, bool $closed = false): void {
    PersonalHome::payment($this->sam, 'Gym', 30000);
    $month = openDecember();
    $line = $this->editor->addLine($month, 'Present', PaymentDirection::Out, Money::of(100, 'SEK'), null);
    closeHouseholdDecember();

    if ($closed) {
        $this->editor->close($month, false);
    }

    $outside = DB::transactionLevel();
    $statements = [];
    DB::listen(function (QueryExecuted $query) use (&$statements, $outside): void {
        if (DB::transactionLevel() > $outside) {
            $statements[] = $query->sql;
        } else {
            expect($query->sql)->toStartWith('select')->not->toContain('for update')
                ->not->toContain('for no key update')
                ->not->toContain('for share')
                ->not->toContain('for key share');
        }
    });

    $write($this->editor, $month, $line);

    expect($statements[0])->toStartWith('select * from "users" where')->toEndWith('for no key update')
        ->and($statements[1])->toStartWith('select * from "personal_months" where')->toEndWith('for update');

    foreach (array_slice($statements, 2) as $sql) {
        expect($sql)->toMatch('/^(select|(insert into|update|delete from) "personal_month)/')->not->toContain('for update')
            ->not->toContain('for no key update')
            ->not->toContain('for share')
            ->not->toContain('for key share');
    }
})->with([
    'open' => [fn (PersonalMonthEditor $editor, PersonalMonth $month): PersonalMonth => $editor->open($month->user, $month->month)],
    'close' => [fn (PersonalMonthEditor $editor, PersonalMonth $month) => $editor->close($month, false)],
    'reopen' => [fn (PersonalMonthEditor $editor, PersonalMonth $month) => $editor->reopen($month), true],
    'setPayActual' => [fn (PersonalMonthEditor $editor, PersonalMonth $month) => $editor->setPayActual($month, Money::of(1, 'SEK'))],
    'setLine' => [fn (PersonalMonthEditor $editor, PersonalMonth $month, PersonalMonthLine $line) => $editor->setLine($line, Money::of(1, 'SEK'), null)],
    'setLine of a payment' => [fn (PersonalMonthEditor $editor) => $editor->setLine(personalLineNamed('Gym'), Money::of(1, 'SEK'), null)],
    'addLine' => [fn (PersonalMonthEditor $editor, PersonalMonth $month): PersonalMonthLine => $editor->addLine($month, 'Ny', PaymentDirection::Out, Money::of(1, 'SEK'), null)],
    'removeLine' => [fn (PersonalMonthEditor $editor, PersonalMonth $month, PersonalMonthLine $line) => $editor->removeLine($line)],
]);

it('refuses texts and amounts the columns are not for without repeating them', function (Closure $write): void {
    $month = openDecember();
    $line = $this->editor->addLine($month, 'Present', PaymentDirection::Out, Money::of(100, 'SEK'), null);

    expect(fn () => $write($this->editor, $month, $line))->toThrow(fn (InvalidArgumentException $exception) => expect($exception->getMessage())->not->toContain('Hemlig')
        ->not->toContain('1000000000001'))
        ->and(PersonalMonthLine::query()->count())->toBe(1);
})->with([
    'a long name' => [fn (PersonalMonthEditor $editor, PersonalMonth $month): PersonalMonthLine => $editor->addLine($month, 'Hemlig'.str_repeat('ö', 95), PaymentDirection::Out, Money::of(1, 'SEK'), null)],
    'a long note' => [fn (PersonalMonthEditor $editor, PersonalMonth $month): PersonalMonthLine => $editor->addLine($month, 'Ny', PaymentDirection::Out, Money::of(1, 'SEK'), 'Hemlig'.str_repeat('ö', 495))],
    'an amount too large' => [fn (PersonalMonthEditor $editor, PersonalMonth $month): PersonalMonthLine => $editor->addLine($month, 'Ny', PaymentDirection::Out, Money::of(1_000_000_000_001, 'SEK'), null)],
    'an unknown currency' => [fn (PersonalMonthEditor $editor, PersonalMonth $month): PersonalMonthLine => $editor->addLine($month, 'Ny', PaymentDirection::Out, Money::of(1, 'XYZ'), null)],
    'an actual amount below zero' => [fn (PersonalMonthEditor $editor, PersonalMonth $month, PersonalMonthLine $line) => $editor->setLine($line, Money::of(-1, 'SEK'), null)],
    'a long note on a line' => [fn (PersonalMonthEditor $editor, PersonalMonth $month, PersonalMonthLine $line) => $editor->setLine($line, null, 'Hemlig'.str_repeat('ö', 495))],
    'pay below zero' => [fn (PersonalMonthEditor $editor, PersonalMonth $month) => $editor->setPayActual($month, Money::of(-1, 'SEK'))],
]);

it('refuses rows the database checks do not allow', function (string $table, array $values, string $constraint): void {
    $month = openDecember();
    PersonalHome::payment($this->sam, 'Gym', 30000);

    if ($table === 'personal_months') {
        expect(monthWrite(fn () => DB::table($table)->where('id', $month->id)->update($values)))->toThrow(QueryException::class, $constraint);

        return;
    }

    expect(monthWrite(fn () => DB::table($table)->where('id', personalLineNamed('Gym')->id)->update($values)))->toThrow(QueryException::class, $constraint);
})->with([
    'a month on another day' => ['personal_months', ['month' => '2026-12-02'], 'personal_months_first_of_month'],
    'an unknown status' => ['personal_months', ['status' => 'planned'], 'personal_months_status_known'],
    'pay below zero' => ['personal_months', ['pay_actual_minor' => -1], 'personal_months_pay_actual_not_negative'],
    'a closed month that froze nothing' => ['personal_months', ['status' => 'closed'], 'personal_months_frozen_when_closed'],
    'an open month with a frozen figure' => ['personal_months', ['left_minor' => 1], 'personal_months_frozen_when_closed'],
    'an actual amount without currency' => ['personal_month_lines', ['actual_minor' => 1], 'personal_month_lines_actual_complete'],
    'a planned amount below zero' => ['personal_month_lines', ['planned_minor' => -1], 'personal_month_lines_amounts_not_negative'],
    'an unknown direction' => ['personal_month_lines', ['direction' => 'both'], 'personal_month_lines_direction_known'],
    'a line of its own that is not due' => ['personal_month_lines', ['due' => false, 'personal_payment_id' => null], 'personal_month_lines_own_is_due'],
    'an unknown interval' => ['personal_month_lines', ['interval' => 'week'], 'personal_month_lines_interval_known'],
]);

it('does not let a payment go from under its lines', function (): void {
    $gym = PersonalHome::payment($this->sam, 'Gym', 30000);
    openDecember();

    expect(monthWrite(function () use ($gym): void {
        $gym->delete();
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
    }))->toThrow(QueryException::class, 'personal_month_lines_personal_payment_id_foreign');
});

it('removes months, lines and payments with the user', function (): void {
    $robin = User::factory()->inHousehold($this->home->household)->create(['name' => 'Robin']);
    PersonalHome::payment($robin, 'Gym', 30000);
    $this->editor->addLine($this->editor->open($robin, PersonalHome::month('2026-12')), 'Present', PaymentDirection::Out, Money::of(100, 'SEK'), null);
    expect(PersonalMonthLine::query()->count())->toBe(2);

    // The database checks the lines against their payments at the commit, which a test never reaches.
    $robin->delete();
    DB::statement('SET CONSTRAINTS ALL IMMEDIATE');

    expect([PersonalMonth::query()->count(), PersonalMonthLine::query()->count(), PersonalPayment::query()->count()])->toBe([0, 0, 0]);
});

it('leaves every household month, forecast and statistic as it was', function (): void {
    $household = $this->home->household;
    $months = array_map(fn (int $offset): CarbonImmutable => PersonalHome::month('2026-10')->addMonths($offset), range(0, 12));
    // A closed month, an open one, and months only planned.
    resolve(MonthCloser::class)->close(resolve(MonthOpener::class)->open($household->refresh(), $months[1]), $this->sam);
    resolve(MonthOpener::class)->open($household->refresh(), $months[2]);

    $members = [$this->sam, $this->home->kim, $this->home->robin];
    $figures = function () use ($household, $members, $months): array {
        $personal = ['personal_payments', 'personal_payment_prices', 'personal_pays', 'personal_months', 'personal_month_lines'];
        $tables = array_diff(array_column(DB::select("SELECT tablename FROM pg_tables WHERE schemaname = 'public' ORDER BY tablename"), 'tablename'), $personal);
        $closed = new ClosedMonths($household->refresh());

        return [
            'rows' => array_combine($tables, array_map(fn (string $table): array => array_column(DB::select("SELECT t::text AS row FROM \"{$table}\" t ORDER BY 1"), 'row'), $tables)),
            'parts' => array_map(fn (User $member): array => HouseholdParts::of($member->refresh(), $months), $members),
            'transfers' => array_map(fn (User $member): array => OwnTransfers::of($member->refresh()), $members),
            'forecast' => serialize(Forecast::months($household->refresh(), $months[0], 13)),
            'statistics' => MonthSeries::load($closed, $closed->resolve(null, null), HouseholdParties::of($household)),
        ];
    };

    $this->actingAs($this->sam);
    $before = $figures();
    expect($before['statistics']['months'])->toHaveCount(1)
        ->and($before['rows'])->toHaveKeys(['audits', 'cost_months', 'cost_month_lines', 'users']);

    foreach ($members as $member) {
        PersonalHome::pay($member, 100);
        $gym = PersonalHome::payment($member, 'Gym', 30000);
        $month = $this->editor->open($member, $months[2]);
        $this->editor->setPayActual($month, Money::of(200, 'SEK'));
        $this->editor->setLine($month->lines()->sole(), Money::of(100, 'SEK'), 'Rabatt');
        $this->editor->removeLine($this->editor->addLine($month, 'Present', PaymentDirection::Out, Money::of(100, 'SEK'), null));
        $this->editor->close($month, true);
        $this->editor->reopen($month);
        $this->editor->close($month, true);
        $this->payments->update($gym, 'Simhall', null, true, $months[2]);
        PersonalMonths::coming($member);
    }

    expect(PersonalMonth::query()->count())->toBe(3)
        ->and($figures())->toEqual($before);
});
