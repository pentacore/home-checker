<?php

declare(strict_types=1);

use App\Costs\ContributionKind;
use App\Costs\CostGroup;
use App\Costs\CostItem;
use App\Costs\CostItemVersion;
use App\Costs\Forecast;
use App\Costs\LineConverter;
use App\Costs\MonthCloser;
use App\Costs\MonthOpener;
use App\Costs\SplitRule;
use App\Households\Household;
use App\Households\HouseholdParts;
use App\Households\MemberIncome;
use App\Households\OwnTransfers;
use App\Models\User;
use App\Money\CurrencyMismatch;
use App\Money\Money;
use App\Personal\Exceptions\PersonalChangeRefused;
use App\Personal\Expenses\CardCover;
use App\Personal\Expenses\CardPurchases;
use App\Personal\Expenses\MonthSpending;
use App\Personal\Expenses\SpendingOfMonth;
use App\Personal\MonthCalculator;
use App\Personal\OpenMonthSync;
use App\Personal\Overview\CardBills;
use App\Personal\Overview\Explanation;
use App\Personal\Overview\OverviewEntry;
use App\Personal\Overview\OverviewMonth;
use App\Personal\Overview\OverviewRow;
use App\Personal\Overview\PersonalOverview;
use App\Personal\PayLine;
use App\Personal\PaymentDirection;
use App\Personal\PaymentEditor;
use App\Personal\PaymentInterval;
use App\Personal\PaymentPrice;
use App\Personal\PaymentSchedule;
use App\Personal\PersonalAccess;
use App\Personal\PersonalLimits;
use App\Personal\PersonalLineView;
use App\Personal\PersonalMonth;
use App\Personal\PersonalMonthEditor;
use App\Personal\PersonalMonthLine;
use App\Personal\PersonalMonths;
use App\Personal\PersonalMonthView;
use App\Personal\PersonalPay;
use App\Personal\PersonalPayment;
use App\Personal\PersonalPaymentPrice;
use App\Personal\PersonalPaymentView;
use App\Personal\PersonalRates;
use App\Personal\PersonalShares;
use App\Personal\SharedPayments;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

beforeEach(function (): void {
    $this->travelTo('2026-12-17 10:00:00');

    $this->household = Household::factory()->create(['name' => 'Home', 'transfer_rounding_minor' => 100]);
    $this->sam = User::factory()->inHousehold($this->household)->create(['name' => 'Sam', 'locale' => 'en']);
    $this->kim = User::factory()->inHousehold($this->household)->contributor()->create(['name' => 'Kim', 'locale' => 'en']);
    $this->household->update(['payer_id' => $this->sam->id]);

    $this->editor = resolve(PaymentEditor::class);
});

function editorMonth(string $month): CarbonImmutable
{
    return CarbonImmutable::parse($month.'-01');
}

function editorPrice(string $from, int $minor = 29900, PaymentInterval $interval = PaymentInterval::Month, string $currency = 'SEK'): PaymentPrice
{
    return new PaymentPrice(editorMonth($from), Money::of($minor, $currency), $interval);
}

function editorPayment(PaymentPrice $first, ?string $lastMonth = null, PaymentDirection $direction = PaymentDirection::Out): PersonalPayment
{
    return test()->editor->create(test()->sam, 'Mobil', $direction, $first, 'Avbetalning', false, $lastMonth === null ? null : editorMonth($lastMonth));
}

/**
 * The stored prices of a payment, the earliest first.
 *
 * @return list<array{string, int, string, string}>
 */
function storedPrices(PersonalPayment $payment): array
{
    return DB::table('personal_payment_prices')->where('personal_payment_id', $payment->id)->orderBy('valid_from')->get()
        ->map(fn (stdClass $row): array => [$row->valid_from, $row->amount_minor, $row->currency, $row->interval])->all();
}

/**
 * The write in a savepoint, so that the test's own transaction survives the database's refusal.
 */
function personalWrite(Closure $write): Closure
{
    return fn (): mixed => DB::transaction($write);
}

/**
 * Every row of every table but the personal ones.
 *
 * @return array<string, list<string>>
 */
function rowsOutsidePersonal(): array
{
    $tables = array_column(DB::select("SELECT tablename FROM pg_tables WHERE schemaname = 'public' AND tablename NOT LIKE 'personal\\_pay%' ORDER BY tablename"), 'tablename');

    expect($tables)->toContain('audits', 'households', 'member_incomes', 'cost_months', 'users');

    return array_combine($tables, array_map(
        fn (string $table): array => array_column(DB::select("SELECT t::text AS row FROM \"{$table}\" t ORDER BY 1"), 'row'),
        $tables,
    ));
}

it('stores a payment with its first price', function (): void {
    $payment = $this->editor->create(
        $this->sam,
        'Bilförsäkring',
        PaymentDirection::Out,
        new PaymentPrice(CarbonImmutable::parse('2026-03-17'), Money::of(240000, 'EUR'), PaymentInterval::Year),
        'Betalas i mars',
        true,
        CarbonImmutable::parse('2028-03-20'),
    );

    $stored = $this->sam->personalPayments()->sole();
    expect($stored->is($payment))->toBeTrue()
        ->and($stored->name)->toBe('Bilförsäkring')
        ->and($stored->direction)->toBe(PaymentDirection::Out)
        ->and($stored->comment)->toBe('Betalas i mars')
        ->and($stored->shared)->toBeTrue()
        ->and($stored->last_month?->toDateString())->toBe('2028-03-01')
        ->and(storedPrices($stored))->toBe([['2026-03-01', 240000, 'EUR', 'year']])
        ->and($stored->schedule()->nextDue(editorMonth('2026-12'))?->format('Y-m'))->toBe('2027-03')
        ->and($stored->schedule()->lastDue()?->format('Y-m'))->toBe('2028-03')
        ->and($stored->schedule()->dueIn(editorMonth('2027-03'))?->amount->equals(Money::of(240000, 'EUR')))->toBeTrue();
});

it('keeps earlier prices when a new one starts', function (): void {
    $payment = editorPayment(editorPrice('2026-01'));
    // Loaded before the change: the schedule afterwards must not come from here.
    $stale = PersonalPayment::query()->with('prices')->findOrFail($payment->id);

    $this->editor->setPrice($stale, editorPrice('2026-06', 90000, PaymentInterval::Quarter));

    expect(storedPrices($payment))->toBe([['2026-01-01', 29900, 'SEK', 'month'], ['2026-06-01', 90000, 'SEK', 'quarter']]);

    $schedule = $payment->refresh()->schedule();
    expect($schedule->dueIn(editorMonth('2026-05'))?->amount->minor)->toBe(29900)
        ->and($schedule->dueIn(editorMonth('2026-06'))?->amount->minor)->toBe(90000)
        ->and($schedule->dueIn(editorMonth('2026-07')))->toBeNull();
});

it('replaces a price that starts the same month', function (): void {
    $payment = editorPayment(editorPrice('2026-01'));
    $this->editor->setPrice($payment, editorPrice('2026-06', 39900));
    $this->editor->setPrice($payment, new PaymentPrice(CarbonImmutable::parse('2026-06-15'), Money::of(4000, 'EUR'), PaymentInterval::Year));
    $this->editor->setPrice($payment, editorPrice('2026-01', 0));

    expect(storedPrices($payment))->toBe([['2026-01-01', 0, 'SEK', 'month'], ['2026-06-01', 4000, 'EUR', 'year']]);
});

it('refuses a price outside the payment', function (string $from): void {
    $payment = editorPayment(editorPrice('2026-03'), '2026-09');

    expect(fn () => $this->editor->setPrice($payment, editorPrice($from, 39900)))
        ->toThrow(PersonalChangeRefused::class, 'The month is outside the payment: it must be from its first month up to its last.')
        ->and(storedPrices($payment))->toHaveCount(1);
})->with(['before the first month' => '2026-02', 'after the last month' => '2026-10']);

it('takes a price that starts in the last month', function (): void {
    $payment = editorPayment(editorPrice('2026-03'), '2026-09');
    $this->editor->setPrice($payment, editorPrice('2026-09', 39900));

    expect(array_column(storedPrices($payment), 0))->toBe(['2026-03-01', '2026-09-01']);
});

it('refuses a later price for a one-off payment', function (): void {
    $payment = editorPayment(editorPrice('2026-03', interval: PaymentInterval::Once));

    expect(fn () => $this->editor->setPrice($payment, editorPrice('2026-04')))
        ->toThrow(PersonalChangeRefused::class, 'A payment made once cannot have a later price.')
        ->and(storedPrices($payment))->toHaveCount(1);

    // Its own amount can still change.
    $this->editor->setPrice($payment, editorPrice('2026-03', 50000, PaymentInterval::Once));
    expect(storedPrices($payment))->toBe([['2026-03-01', 50000, 'SEK', 'once']]);
});

it('refuses to make a price one-off while a later one exists', function (): void {
    $payment = editorPayment(editorPrice('2026-01'));
    $this->editor->setPrice($payment, editorPrice('2026-06', 39900));

    expect(fn () => $this->editor->setPrice($payment, editorPrice('2026-01', interval: PaymentInterval::Once)))->toThrow(PersonalChangeRefused::class)
        ->and(fn () => $this->editor->setPrice($payment, editorPrice('2026-03', interval: PaymentInterval::Once)))->toThrow(PersonalChangeRefused::class)
        ->and(array_column(storedPrices($payment), 3))->toBe(['month', 'month']);

    // As the last price it is the end of a recurring payment, and nothing follows it.
    $this->editor->setPrice($payment, editorPrice('2026-06', 50000, PaymentInterval::Once));
    expect(array_column(storedPrices($payment), 3))->toBe(['month', 'once'])
        ->and(fn () => $this->editor->setPrice($payment, editorPrice('2026-07')))->toThrow(PersonalChangeRefused::class);
});

it('removes a later price but never the first', function (): void {
    $payment = editorPayment(editorPrice('2026-01'));
    $this->editor->setPrice($payment, editorPrice('2026-06', 39900));
    [$first, $later] = $payment->prices()->get()->all();
    $message = 'The first price of a payment cannot be removed. Change it, or delete the payment.';

    expect(fn () => $this->editor->removePrice($first))->toThrow(PersonalChangeRefused::class, $message);

    $this->editor->removePrice($later);

    expect(storedPrices($payment))->toBe([['2026-01-01', 29900, 'SEK', 'month']])
        ->and(fn () => $this->editor->removePrice($first))->toThrow(PersonalChangeRefused::class, $message)
        ->and(fn () => $this->editor->removePrice($later))->toThrow(ModelNotFoundException::class);
});

it('changes the name, comment, sharing and last month', function (): void {
    $payment = editorPayment(editorPrice('2026-03'));
    $this->editor->update($payment, 'Gym', null, true, CarbonImmutable::parse('2027-03-31'));

    $stored = $payment->fresh();
    expect($stored?->only(['name', 'comment', 'shared', 'direction']))->toBe(['name' => 'Gym', 'comment' => null, 'shared' => true, 'direction' => PaymentDirection::Out])
        ->and($stored?->last_month?->toDateString())->toBe('2027-03-01');

    $this->editor->update($payment, 'Gym', null, false, null);
    expect($payment->fresh()?->last_month)->toBeNull()
        ->and($payment->fresh()?->shared)->toBeFalse();
});

it('refuses a last month before the first month', function (): void {
    expect(fn (): PersonalPayment => editorPayment(editorPrice('2026-03'), '2026-02'))->toThrow(PersonalChangeRefused::class)
        ->and(PersonalPayment::query()->count())->toBe(0);

    $payment = editorPayment(editorPrice('2026-03'));
    expect(fn () => $this->editor->update($payment, 'Mobil', null, false, editorMonth('2026-02')))->toThrow(PersonalChangeRefused::class, 'The month is outside the payment')
        ->and($payment->fresh()?->last_month)->toBeNull();

    $this->editor->update($payment, 'Mobil', null, false, editorMonth('2026-03'));
    expect($payment->fresh()?->last_month?->toDateString())->toBe('2026-03-01');
});

it('never shares money in', function (): void {
    $message = 'Only payments can be shown to others, not money in.';

    expect(fn () => $this->editor->create($this->sam, 'Barnbidrag', PaymentDirection::In, editorPrice('2026-01'), null, true, null))
        ->toThrow(PersonalChangeRefused::class, $message);

    $income = editorPayment(editorPrice('2026-01'), direction: PaymentDirection::In);
    // What the caller holds does not count, only what is stored.
    $income->direction = PaymentDirection::Out;

    expect(fn () => $this->editor->update($income, 'Barnbidrag', null, true, null))->toThrow(PersonalChangeRefused::class, $message)
        ->and($income->fresh()?->shared)->toBeFalse()
        ->and(personalWrite(fn () => DB::table('personal_payments')->insert(['id' => Str::uuid7(), 'user_id' => $this->sam->id, 'name' => 'Barnbidrag', 'direction' => 'in', 'shared' => true])))
        ->toThrow(QueryException::class, 'personal_payments_money_in_not_shared')
        ->and(personalWrite(fn () => DB::table('personal_payments')->where('id', $income->id)->update(['shared' => true])))
        ->toThrow(QueryException::class, 'personal_payments_money_in_not_shared');
});

it('refuses rows the database checks do not allow', function (string $table, array $values, string $constraint): void {
    $payment = editorPayment(editorPrice('2026-01'));
    $row = [
        'personal_payments' => ['user_id' => $this->sam->id, 'name' => 'Gym', 'direction' => 'out'],
        'personal_payment_prices' => ['personal_payment_id' => $payment->id, 'amount_minor' => 0, 'currency' => 'SEK', 'interval' => 'month', 'valid_from' => '2026-05-01'],
        'personal_pays' => ['user_id' => $this->sam->id, 'amount_minor' => 0, 'currency' => 'SEK', 'valid_from' => '2026-05-01'],
    ][$table];

    expect(personalWrite(fn () => DB::table($table)->insert(['id' => Str::uuid7(), ...$row, ...$values])))->toThrow(QueryException::class, $constraint);

    // The row itself is fine, so it was the changed value that was refused.
    expect(DB::table($table)->insert(['id' => Str::uuid7(), ...$row]))->toBeTrue();
})->with([
    'an unknown direction' => ['personal_payments', ['direction' => 'both'], 'personal_payments_direction_known'],
    'a last month on another day' => ['personal_payments', ['last_month' => '2026-05-02'], 'personal_payments_last_month_first_of_month'],
    'a price below zero' => ['personal_payment_prices', ['amount_minor' => -1], 'personal_payment_prices_amount_not_negative'],
    'an unknown interval' => ['personal_payment_prices', ['interval' => 'week'], 'personal_payment_prices_interval_known'],
    'a price from another day' => ['personal_payment_prices', ['valid_from' => '2026-05-31'], 'personal_payment_prices_valid_from_first_of_month'],
    'a second price in a month' => ['personal_payment_prices', ['valid_from' => '2026-01-01'], 'personal_payment_prices_personal_payment_id_valid_from_unique'],
    'pay below zero' => ['personal_pays', ['amount_minor' => -1], 'personal_pays_amount_not_negative'],
    'pay from another day' => ['personal_pays', ['valid_from' => '2026-05-25'], 'personal_pays_valid_from_first_of_month'],
]);

it('stores one take-home pay per start month', function (): void {
    $first = $this->editor->setPay($this->sam, Money::of(3000000, 'SEK'), CarbonImmutable::parse('2026-08-25'));
    $this->editor->setPay($this->sam, Money::of(3100000, 'SEK'), editorMonth('2026-08'));
    $later = $this->editor->setPay($this->sam, Money::of(3200000, 'SEK'), editorMonth('2027-01'));

    expect($this->sam->personalPays()->orderBy('valid_from')->get()->map(fn (PersonalPay $pay): array => [$pay->valid_from->toDateString(), $pay->amount->minor, $pay->currency])->all())
        ->toBe([['2026-08-01', 3100000, 'SEK'], ['2027-01-01', 3200000, 'SEK']])
        ->and(personalWrite(fn () => DB::table('personal_pays')->insert(['id' => Str::uuid7(), 'user_id' => $this->sam->id, 'amount_minor' => 1, 'currency' => 'SEK', 'valid_from' => '2027-01-01'])))
        ->toThrow(UniqueConstraintViolationException::class);

    $this->editor->removePay($later);
    $this->editor->removePay($first);

    expect(PersonalPay::query()->count())->toBe(0)
        ->and(fn () => $this->editor->removePay($first))->toThrow(ModelNotFoundException::class);
});

it('takes pay only in the currency of the household', function (): void {
    expect(fn () => $this->editor->setPay($this->sam, Money::of(300000, 'EUR'), editorMonth('2026-08')))->toThrow(CurrencyMismatch::class)
        ->and(PersonalPay::query()->count())->toBe(0);
});

it('deletes a payment with its prices, and no other', function (): void {
    $gone = editorPayment(editorPrice('2026-01'));
    $kept = editorPayment(editorPrice('2026-02'));

    $this->editor->delete($gone);

    expect(PersonalPayment::query()->pluck('id')->all())->toBe([$kept->id])
        ->and(PersonalPaymentPrice::query()->pluck('personal_payment_id')->all())->toBe([$kept->id])
        ->and(fn () => $this->editor->delete($gone))->toThrow(ModelNotFoundException::class)
        ->and(fn () => $this->editor->update($gone, 'Mobil', null, false, null))->toThrow(ModelNotFoundException::class)
        ->and(fn () => $this->editor->setPrice($gone, editorPrice('2026-03')))->toThrow(ModelNotFoundException::class);
});

it('removes what is personal with the user', function (): void {
    $robin = User::factory()->create(['name' => 'Robin']);
    PersonalPaymentPrice::factory()->for(PersonalPayment::factory()->for($robin)->create(), 'payment')->create();
    PersonalPay::factory()->for($robin)->create();

    $robin->delete();

    expect([PersonalPayment::query()->count(), PersonalPaymentPrice::query()->count(), PersonalPay::query()->count()])->toBe([0, 0, 0]);
});

it('refuses values the columns are not for without repeating them', function (Closure $write): void {
    $payment = editorPayment(editorPrice('2026-01'));
    $caught = null;

    try {
        $write($this->editor, $this->sam, $payment);
    } catch (Throwable $throwable) {
        $caught = $throwable;
    }

    expect($caught)->toBeInstanceOf(InvalidArgumentException::class)
        ->and($caught?->getMessage())->not->toContain('Hemlig')
        ->not->toContain('1000000000001')
        ->and(storedPrices($payment))->toHaveCount(1)
        ->and(PersonalPay::query()->count())->toBe(0);
})->with([
    'a long name' => [fn (PaymentEditor $editor, User $sam): PersonalPayment => $editor->create($sam, 'Hemlig'.str_repeat('ö', 95), PaymentDirection::Out, editorPrice('2026-01'), null, false, null)],
    'a long comment' => [fn (PaymentEditor $editor, User $sam, PersonalPayment $payment) => $editor->update($payment, 'Mobil', 'Hemlig'.str_repeat('ö', 495), false, null)],
    'an amount too large' => [fn (PaymentEditor $editor, User $sam, PersonalPayment $payment): PersonalPaymentPrice => $editor->setPrice($payment, editorPrice('2026-02', LineConverter::MAX_BASE_MINOR + 1))],
    'an amount below zero' => [fn (PaymentEditor $editor, User $sam, PersonalPayment $payment): PersonalPaymentPrice => $editor->setPrice($payment, editorPrice('2026-02', -1))],
    'an unknown currency' => [fn (PaymentEditor $editor, User $sam, PersonalPayment $payment): PersonalPaymentPrice => $editor->setPrice($payment, editorPrice('2026-02', currency: 'XYZ'))],
    'a price after 2100' => [fn (PaymentEditor $editor, User $sam, PersonalPayment $payment): PersonalPaymentPrice => $editor->setPrice($payment, editorPrice('2101-01'))],
    'a first month before 1900' => [fn (PaymentEditor $editor, User $sam): PersonalPayment => $editor->create($sam, 'Hemlig', PaymentDirection::Out, editorPrice('1899-12'), null, false, null)],
    'a last month after 2100' => [fn (PaymentEditor $editor, User $sam, PersonalPayment $payment) => $editor->update($payment, 'Mobil', null, false, editorMonth('2101-01'))],
    'pay too large' => [fn (PaymentEditor $editor, User $sam): PersonalPay => $editor->setPay($sam, Money::of(LineConverter::MAX_BASE_MINOR + 1, 'SEK'), editorMonth('2026-01'))],
    'pay before 1900' => [fn (PaymentEditor $editor, User $sam): PersonalPay => $editor->setPay($sam, Money::of(1, 'SEK'), editorMonth('1899-12'))],
]);

it('takes the longest texts, the largest amount and the outermost months', function (): void {
    $payment = $this->editor->create($this->sam, str_repeat('ö', 100), PaymentDirection::Out, editorPrice('1900-01', LineConverter::MAX_BASE_MINOR), str_repeat('ö', 500), false, editorMonth('2100-12'));

    expect($payment->fresh()?->last_month?->toDateString())->toBe('2100-12-01')
        ->and(storedPrices($payment))->toBe([['1900-01-01', 1_000_000_000_000, 'SEK', 'month']]);
});

it('keeps the values of a failed query out of its message', function (): void {
    $payment = editorPayment(editorPrice('2026-01'));

    expect(personalWrite(fn () => PersonalPaymentPrice::factory()->for($payment, 'payment')->create(['amount' => Money::of(7654321, 'SEK'), 'valid_from' => '2026-01-01'])))
        ->toThrow(fn (UniqueConstraintViolationException $exception) => expect($exception->getMessage())->toContain('personal_payment_prices')->not->toContain('7654321'));
});

it('locks the row of the owner before anything else, and no household table', function (Closure $write): void {
    $payment = editorPayment(editorPrice('2026-01'));
    $this->editor->setPrice($payment, editorPrice('2026-06', 39900));
    $later = $payment->prices()->where('valid_from', '2026-06-01')->sole();
    $pay = $this->editor->setPay($this->sam, Money::of(3000000, 'SEK'), editorMonth('2026-01'));

    $outside = DB::transactionLevel();
    $statements = [];
    DB::listen(function (QueryExecuted $query) use (&$statements): void {
        $statements[] = [$query->sql, DB::transactionLevel()];
    });
    $write($this->editor, $this->sam, $payment, $later, $pay);

    expect($statements[0][0])->toStartWith('select * from "users" where')->toEndWith('for no key update')
        ->and(min(array_column($statements, 1)))->toBeGreaterThan($outside);

    foreach (array_slice(array_column($statements, 0), 1) as $sql) {
        // The person's own open months come next, in month order.
        if (! str_starts_with($sql, 'select * from "personal_months" where') || ! str_ends_with($sql, 'order by "month" asc for update')) {
            expect($sql)->not->toContain('for update')
                ->not->toContain('for no key update')
                ->not->toContain('for share')
                ->not->toContain('for key share');
        }

        if (! str_starts_with($sql, 'select')) {
            expect($sql)->toMatch('/^(insert into|update|delete from) "personal_(payments|payment_prices|pays|month_lines)"/');
        }
    }
})->with([
    'create' => [fn (PaymentEditor $editor, User $sam): PersonalPayment => $editor->create($sam, 'Gym', PaymentDirection::Out, editorPrice('2026-01'), null, false, null)],
    'update' => [fn (PaymentEditor $editor, User $sam, PersonalPayment $payment) => $editor->update($payment, 'Gym', null, true, null)],
    'setPrice' => [fn (PaymentEditor $editor, User $sam, PersonalPayment $payment): PersonalPaymentPrice => $editor->setPrice($payment, editorPrice('2026-07'))],
    'removePrice' => [fn (PaymentEditor $editor, User $sam, PersonalPayment $payment, PersonalPaymentPrice $later) => $editor->removePrice($later)],
    'delete' => [fn (PaymentEditor $editor, User $sam, PersonalPayment $payment) => $editor->delete($payment)],
    'setPay' => [fn (PaymentEditor $editor, User $sam): PersonalPay => $editor->setPay($sam, Money::of(1, 'SEK'), editorMonth('2026-02'))],
    'removePay' => [fn (PaymentEditor $editor, User $sam, PersonalPayment $payment, PersonalPaymentPrice $later, PersonalPay $pay) => $editor->removePay($pay)],
]);

it('goes by what is stored, not by the model it is given', function (): void {
    $payment = editorPayment(editorPrice('2026-03'), '2026-09');
    $stale = PersonalPayment::query()->with('prices')->findOrFail($payment->id);

    // Another request moves the last month and changes the name.
    $this->editor->update($payment, 'Gym', null, false, editorMonth('2026-05'));

    expect(fn () => $this->editor->setPrice($stale, editorPrice('2026-08')))->toThrow(PersonalChangeRefused::class);

    // The stale model holds these very values, so saving through it would change nothing.
    $this->editor->update($stale, 'Mobil', 'Avbetalning', false, editorMonth('2026-09'));
    expect($payment->fresh()?->only(['name', 'comment']))->toBe(['name' => 'Mobil', 'comment' => 'Avbetalning'])
        ->and($payment->fresh()?->last_month?->toDateString())->toBe('2026-09-01');
});

it('writes nothing to the audit trail', function (): void {
    $this->actingAs($this->sam);
    $before = DB::table('audits')->count();

    $payment = editorPayment(editorPrice('2026-01'));
    $this->editor->update($payment, 'Gym', 'Ny', true, null);
    $this->editor->setPrice($payment, editorPrice('2026-06', 39900));
    $this->editor->removePrice($payment->prices()->where('valid_from', '2026-06-01')->sole());

    $pay = $this->editor->setPay($this->sam, Money::of(3000000, 'SEK'), editorMonth('2026-08'));
    $this->editor->removePay($pay);
    $this->editor->delete($payment);

    expect(DB::table('audits')->count())->toBe($before);

    // The trail does record a change of the household, so the count means something.
    $this->household->update(['name' => 'Our home']);
    expect(DB::table('audits')->count())->toBe($before + 1);
});

it('stores take-home pay without touching the income the split uses', function (): void {
    foreach ([[$this->sam, 3000000], [$this->kim, 2000000]] as [$member, $minor]) {
        MemberIncome::factory()->for($member)->create(['amount' => Money::of($minor, 'SEK'), 'valid_from' => '2026-08-01']);
    }

    $robin = User::factory()->inHousehold($this->household)->contributor()->create(['name' => 'Robin']);
    $robin->contributions()->sole()->update(['kind' => ContributionKind::Fixed, 'amount_minor' => 150000]);
    $rent = CostItem::factory()->for($this->household)->for(CostGroup::factory()->for($this->household)->create(), 'group')->create(['name' => 'Avgift']);
    CostItemVersion::factory()->for($rent, 'item')->create(['amount_minor' => 900100, 'split_rule' => SplitRule::IncomeShare, 'valid_from' => '2026-08-01']);

    // A closed month, an open one and months only planned.
    resolve(MonthCloser::class)->close(resolve(MonthOpener::class)->open($this->household->refresh(), editorMonth('2026-11')), $this->sam);
    resolve(MonthOpener::class)->open($this->household->refresh(), editorMonth('2026-12'));

    $months = array_map(fn (int $offset): CarbonImmutable => editorMonth('2026-10')->addMonths($offset), range(0, 12));
    $members = [$this->sam, $this->kim, $robin];
    $figures = fn (): array => [
        'rows' => rowsOutsidePersonal(),
        'parts' => array_map(fn (User $member): array => HouseholdParts::of($member->refresh(), $months), $members),
        'transfers' => array_map(fn (User $member): array => OwnTransfers::of($member->refresh()), $members),
        'forecast' => serialize(Forecast::months($this->household->refresh(), $months[0], 13)),
    ];

    $before = $figures();
    expect($before['parts'][1]['2026-12']->amount?->minor)->toBeGreaterThan(0);

    foreach ($members as $member) {
        $this->editor->setPay($member, Money::of(100, 'SEK'), editorMonth('2026-08'));
        $this->editor->create($member, 'Mobil', PaymentDirection::Out, editorPrice('2026-08'), null, false, null);
        $this->editor->create($member, 'Barnbidrag', PaymentDirection::In, editorPrice('2026-08'), null, false, null);
    }

    $after = $figures();
    expect($after)->toEqual($before)
        ->and(PersonalPay::query()->count())->toBe(3)
        ->and(PersonalPayment::query()->count())->toBe(6);
});

it('answers a refused change with a 422 in the language of the caller', function (string $locale, string $message): void {
    Route::get('api/v1/personal-refused-probe', fn (): never => throw PersonalChangeRefused::outsidePayment());
    app()->setLocale($locale);

    $this->getJson('/api/v1/personal-refused-probe')
        ->assertUnprocessable()
        ->assertExactJson(['message' => $message]);
})->with([
    'English' => ['en', 'The month is outside the payment: it must be from its first month up to its last.'],
    'Swedish' => ['sv', 'Månaden ligger utanför betalningen: den måste vara från betalningens första månad till dess sista.'],
]);

it('keeps the texts and amounts of a failed change out of the log', function (string $method, Closure $write): void {
    $payment = editorPayment(editorPrice('2026-01'));
    $caught = null;

    // The write itself fails in the database, as it would for a reason nobody foresaw.
    DB::statement($method === 'setPrice' || $method === 'setPay'
        ? 'ALTER TABLE '.($method === 'setPay' ? 'personal_pays' : 'personal_payment_prices').' RENAME COLUMN amount_minor TO renamed'
        : 'ALTER TABLE personal_payments RENAME COLUMN comment TO renamed');

    $log = loggedDuring(function () use ($write, $payment, &$caught): void {
        try {
            $write($this->editor, $this->sam, $payment);
        } catch (QueryException $queryException) {
            $caught = $queryException;
            report($queryException);
        }
    });

    // The trace is there with its arguments, so what is missing from it was left out on purpose.
    expect($log)->toContain("PaymentEditor->{$method}(Object(App\\", 'Object(SensitiveParameterValue)')
        ->not->toContain('Hemlig')
        ->not->toContain('7654321');

    // The formatter shows an object by its class only, another one may not: no call in our code hands on an amount.
    $arguments = collect($caught?->getTrace())
        ->filter(fn (array $frame): bool => str_starts_with($frame['class'] ?? '', 'App\\Personal\\'))
        ->flatMap(fn (array $frame): array => $frame['args'] ?? []);

    expect($arguments)->not->toBeEmpty()
        ->and($arguments->filter(fn (mixed $argument): bool => $argument instanceof Money || $argument instanceof PaymentPrice)->all())->toBe([]);
})->with([
    'create' => ['create', fn (PaymentEditor $editor, User $sam): PersonalPayment => $editor->create($sam, 'Hemlig gym', PaymentDirection::Out, editorPrice('2026-01', 7654321), 'Hemlig text', false, null)],
    'update' => ['update', fn (PaymentEditor $editor, User $sam, PersonalPayment $payment) => $editor->update($payment, 'Hemlig gym', 'Hemlig text', false, null)],
    'setPrice' => ['setPrice', fn (PaymentEditor $editor, User $sam, PersonalPayment $payment): PersonalPaymentPrice => $editor->setPrice($payment, editorPrice('2026-02', 7654321))],
    'setPay' => ['setPay', fn (PaymentEditor $editor, User $sam): PersonalPay => $editor->setPay($sam, Money::of(7654321, 'SEK'), editorMonth('2026-02'))],
]);

it('marks every text and amount in the signatures as sensitive', function (string $class): void {
    $open = [];

    foreach (new ReflectionClass($class)->getMethods() as $method) {
        // Not what a model inherits from the framework.
        if (! str_starts_with((string) $method->getFileName(), app_path('Personal'))) {
            continue;
        }

        foreach ($method->getParameters() as $parameter) {
            // An id is a string and tells nothing.
            if (in_array($parameter->getName(), ['id', 'paymentId'], true)) {
                continue;
            }

            $type = mb_ltrim((string) $parameter->getType(), '?');

            if (in_array($type, ['string', 'array', Money::class, PaymentPrice::class], true) && $parameter->getAttributes(SensitiveParameter::class) === []) {
                $open[] = $method->getName().'($'.$parameter->getName().')';
            }
        }
    }

    expect($open)->toBe([]);
})->with([
    PaymentEditor::class, PaymentPrice::class, PaymentSchedule::class, PersonalMonthEditor::class, OpenMonthSync::class, PersonalMonths::class,
    MonthCalculator::class, PersonalRates::class, PersonalLimits::class, PersonalMonth::class, PersonalMonthLine::class, PersonalMonthView::class,
    PersonalLineView::class, PersonalPaymentView::class, PayLine::class, PersonalShares::class, PersonalAccess::class, SharedPayments::class,
    MonthSpending::class, SpendingOfMonth::class, CardCover::class, CardPurchases::class,
    PersonalOverview::class, OverviewMonth::class, OverviewRow::class, OverviewEntry::class, Explanation::class, CardBills::class,
]);

it('does not report a refusal', function (): void {
    Route::post('api/v1/personal-refused-probe', fn (): PersonalPayment => $this->editor->create($this->sam, 'Hemlig gym', PaymentDirection::In, editorPrice('2026-01'), 'Hemlig text', true, null));

    $log = loggedDuring(fn () => $this->postJson('/api/v1/personal-refused-probe')->assertUnprocessable());

    expect($log)->toBe('')
        // Any other failure does end up there.
        ->and(loggedDuring(fn () => report(new RuntimeException('Something else'))))->toContain('Something else');
});
