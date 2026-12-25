<?php

declare(strict_types=1);

use App\Costs\ContributionKind;
use App\Costs\MonthStatus;
use App\Households\Household;
use App\Households\HouseholdPartState;
use App\Households\MemberIncome;
use App\Models\User;
use App\Money\Money;
use App\Personal\PaymentDirection;
use App\Personal\PaymentInterval;
use App\Personal\PaySource;
use App\Personal\PersonalLineView;
use App\Personal\PersonalMonth;
use App\Personal\PersonalMonthEditor;
use App\Personal\PersonalMonthLine;
use App\Personal\PersonalMonths;
use App\Personal\PersonalMonthView;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Support\PersonalHome;

beforeEach(function (): void {
    $this->travelTo('2026-12-17 10:00:00');

    $this->home = PersonalHome::make();
    $this->editor = resolve(PersonalMonthEditor::class);
});

function shownMonth(User $owner, string $month = '2026-12'): PersonalMonthView
{
    return PersonalMonths::show($owner, PersonalHome::month($month)) ?? throw new LogicException('The month is not shown.');
}

function openPersonalMonth(User $owner, string $month = '2026-12'): PersonalMonth
{
    return test()->editor->open($owner, PersonalHome::month($month));
}

/**
 * What is left and the spread figure, in öre.
 *
 * @return array{int|null, int|null}
 */
function leftAndSpread(PersonalMonthView $view): array
{
    return [$view->left?->minor, $view->spread?->minor];
}

function monthLine(string $name): PersonalMonthLine
{
    return PersonalMonthLine::query()->where('name', $name)->sole();
}

/** Mobil 299 and Gym 300 every month, and a car insurance of 2 400 paid each March: 200 a month when it is spread. */
function usualPayments(User $owner): void
{
    PersonalHome::payment($owner, 'Mobil', 29900);
    PersonalHome::payment($owner, 'Gym', 30000);
    PersonalHome::payment($owner, 'Bilförsäkring', 240000, '2026-03', PaymentInterval::Year);
}

it('shows what is left', function (Closure $owner, int $pay, ?int $household, int $left, int $spread): void {
    $owner = $owner($this->home);
    PersonalHome::pay($owner, $pay);
    usualPayments($owner);

    // The same before the month is opened, when it is only calculated, and after.
    foreach ([MonthStatus::Planned, MonthStatus::Open] as $status) {
        $view = shownMonth($owner);

        expect($view->status)->toBe($status)
            ->and($view->month->toDateString())->toBe('2026-12-01')
            ->and($view->pay->planned?->minor)->toBe($pay)
            ->and($view->household->state)->toBe($household === null ? HouseholdPartState::NoPart : HouseholdPartState::Amount)
            ->and($view->household->amount?->minor)->toBe($household)
            ->and(array_map(fn (PersonalLineView $line): string => $line->name, $view->lines))->toBe(['Mobil', 'Gym'])
            ->and(leftAndSpread($view))->toBe([$left, $spread])
            ->and($view->left?->currency)->toBe('SEK')
            ->and($view->householdChanged)->toBeFalse();

        openPersonalMonth($owner);
    }
})->with([
    // 30 000 - 10 958,30 - 299 - 300 = 18 442,70, and 200 less with the insurance spread.
    'the payer' => [fn (PersonalHome $home): User => $home->sam, 3000000, 1095830, 1844270, 1824270],
    // 25 000 - 10 959 - 599 = 13 442.
    'a sharer' => [fn (PersonalHome $home): User => $home->kim, 2500000, 1095900, 1344200, 1324200],
    // 20 000 - 1 500 - 599 = 17 901.
    'a fixed contributor' => [fn (PersonalHome $home): User => $home->robin, 2000000, 150000, 1790100, 1770100],
    // 28 000 - 6 123,45 - 599 = 21 277,55.
    'someone living alone' => [function (): User {
        $household = Household::factory()->create();
        $alex = User::factory()->inHousehold($household)->create(['name' => 'Alex']);
        $household->update(['payer_id' => $alex->id]);
        PersonalHome::cost($household, 612345);

        return $alex;
    }, 2800000, 612345, 2127755, 2107755],
    // 20 000 - 599 = 19 401.
    'someone who takes no part' => [function (PersonalHome $home): User {
        $home->robin->contributions()->sole()->update(['kind' => ContributionKind::None, 'amount_minor' => null]);

        return $home->robin;
    }, 2000000, null, 1940100, 1920100],
    // 10 000 - 10 958,30 - 599 = -1 557,30.
    'a shortfall' => [fn (PersonalHome $home): User => $home->sam, 1000000, 1095830, -155730, -175730],
]);

it('counts a yearly payment in full the month it is due', function (): void {
    PersonalHome::pay($this->home->sam, 3000000);
    usualPayments($this->home->sam);
    [, $february, $march, $april] = PersonalMonths::coming($this->home->sam);

    // 18 442,70 - 2 400 = 16 042,70 in March; spread it is 200 in every month.
    expect($march->month->format('Y-m'))->toBe('2027-03')
        ->and(leftAndSpread($february))->toBe([1844270, 1824270])
        ->and(leftAndSpread($march))->toBe([1604270, 1824270])
        ->and(leftAndSpread($april))->toBe([1844270, 1824270])
        ->and(array_map(fn (PersonalLineView $line): string => $line->name, $march->lines))->toBe(['Mobil', 'Gym', 'Bilförsäkring']);
});

it('counts extra income and what is paid once', function (): void {
    $sam = $this->home->sam;
    PersonalHome::pay($sam, 3000000);
    PersonalHome::payment($sam, 'Barnbidrag', 125000, direction: PaymentDirection::In);
    PersonalHome::payment($sam, 'Cykel', 400000, '2026-12', PaymentInterval::Once);
    $month = openPersonalMonth($sam);
    $this->editor->addLine($month, 'Present', PaymentDirection::Out, Money::of(50000, 'SEK'), null);
    $this->editor->addLine($month, 'Loppis', PaymentDirection::In, Money::of(20000, 'SEK'), 'Sålde en stol');

    // 30 000 + 1 250 + 200 - 10 958,30 - 4 000 - 500 = 15 991,70, all of it in both figures.
    expect(leftAndSpread(shownMonth($sam)))->toBe([1599170, 1599170])
        // Only the child benefit goes on: 30 000 + 1 250 - 10 958,30.
        ->and(leftAndSpread(PersonalMonths::coming($sam)[0]))->toBe([2029170, 2029170]);
});

it('uses the actual amount in both figures only in its month', function (): void {
    $sam = $this->home->sam;
    PersonalHome::pay($sam, 3000000);
    PersonalHome::payment($sam, 'Gym', 30000);
    PersonalHome::payment($sam, 'Försäkring', 240000, '2026-12', PaymentInterval::Year);
    openPersonalMonth($sam);

    // 30 000 - 10 958,30 = 19 041,70 before the payments: less 300 and 2 400, or 300 and 200 when spread.
    expect(leftAndSpread(shownMonth($sam)))->toBe([1634170, 1854170]);

    $this->editor->setLine(monthLine('Gym'), Money::of(45000, 'SEK'), null);
    $this->editor->setLine(monthLine('Försäkring'), Money::of(120000, 'SEK'), 'Rabatt');

    // Less 450 and 1 200, or 450 and 100 when spread.
    expect(leftAndSpread(shownMonth($sam)))->toBe([1739170, 1849170])
        // January is planned with 300, and with 2 400 / 12 = 200.
        ->and(leftAndSpread(PersonalMonths::coming($sam)[0]))->toBe([1874170, 1854170]);
});

it('uses own pay before household income before none', function (): void {
    $sam = $this->home->sam;
    openPersonalMonth($sam);

    // Without own pay it is the 40 000 of the household: 40 000 - 10 958,30.
    $view = shownMonth($sam);
    expect([$view->pay->source, $view->pay->planned?->minor, $view->pay->actual])->toBe([PaySource::Household, 4000000, null])
        ->and($view->left?->minor)->toBe(2904170);

    // The pay in force is the latest one that has started: not that of January 2027.
    PersonalHome::pay($sam, 2000000, '2026-01');
    PersonalHome::pay($sam, 3000000, '2026-12');
    PersonalHome::pay($sam, 3500000, '2027-01');
    $view = shownMonth($sam);
    expect([$view->pay->source, $view->pay->planned?->minor])->toBe([PaySource::Own, 3000000])
        ->and($view->left?->minor)->toBe(1904170)
        ->and(PersonalMonths::coming($sam)[0]->pay->planned?->minor)->toBe(3500000);

    // What was really paid wins in its month: 31 000 - 10 958,30.
    $this->editor->setPayActual(PersonalMonth::query()->sole(), Money::of(3100000, 'SEK'));
    $view = shownMonth($sam);
    expect([$view->pay->source, $view->pay->planned?->minor, $view->pay->actual?->minor])->toBe([PaySource::Own, 3000000, 3100000])
        ->and($view->left?->minor)->toBe(2004170)
        ->and(PersonalMonths::coming($sam)[0]->pay->actual)->toBeNull();
});

it('shows a dash without pay until there is some money in the month', function (): void {
    $robin = $this->home->robin;
    PersonalHome::payment($robin, 'Gym', 30000);
    $month = openPersonalMonth($robin);

    $view = shownMonth($robin);
    expect($view->pay->source)->toBe(PaySource::None)
        ->and($view->pay->planned)->toBeNull()
        ->and(leftAndSpread($view))->toBe([null, null])
        ->and($view->household->amount?->minor)->toBe(150000);

    // Nothing is no money.
    $this->editor->addLine($month, 'Loppis', PaymentDirection::In, Money::of(0, 'SEK'), null);
    expect(leftAndSpread(shownMonth($robin)))->toBe([null, null]);

    // 5 000 - 1 500 - 300 = 3 200.
    $this->editor->setLine(monthLine('Loppis'), Money::of(500000, 'SEK'), null);
    expect(leftAndSpread(shownMonth($robin)))->toBe([320000, 320000]);

    // 20 000 of pay more, typed on the month.
    $this->editor->setPayActual($month, Money::of(2000000, 'SEK'));
    $view = shownMonth($robin);
    expect($view->pay->source)->toBe(PaySource::None)
        ->and(leftAndSpread($view))->toBe([2320000, 2320000]);
});

it('shows no figure when the household is not ready or a rate is missing', function (): void {
    Http::fake(['api.frankfurter.dev/*' => Http::response('', 404)]);
    $sam = $this->home->sam;
    PersonalHome::pay($sam, 3000000);
    openPersonalMonth($sam);

    $this->home->household->update(['payer_id' => null]);
    $view = shownMonth($sam->refresh());
    expect($view->household->state)->toBe(HouseholdPartState::NotReady)
        ->and(leftAndSpread($view))->toBe([null, null])
        ->and($view->pay->planned?->minor)->toBe(3000000);

    $this->home->household->update(['payer_id' => $sam->id]);
    expect(leftAndSpread(shownMonth($sam->refresh())))->toBe([1904170, 1904170]);

    // A yearly payment that is not due in December is only in the spread figure.
    $yearly = PersonalHome::payment($sam, 'Domän', 1200, '2026-03', PaymentInterval::Year, 'EUR');
    expect(leftAndSpread(shownMonth($sam)))->toBe([1904170, null]);

    $coming = PersonalMonths::coming($sam);
    expect(leftAndSpread($coming[1]))->toBe([1904170, null])
        ->and(leftAndSpread($coming[2]))->toBe([null, null])
        ->and($coming[2]->lines[0]->base)->toBeNull();

    PersonalHome::payment($sam, 'Musik', 1000, currency: 'EUR');
    $view = shownMonth($sam);
    expect(leftAndSpread($view))->toBe([null, null])
        ->and($view->lines[0]->planned->equals(Money::of(1000, 'EUR')))->toBeTrue()
        ->and([$view->lines[0]->base, $view->lines[0]->rate, $view->lines[0]->rateDate])->toBe([null, null, null])
        ->and($yearly->exists)->toBeTrue();
});

it('asks once for a rate that cannot be had', function (): void {
    Http::fake(['api.frankfurter.dev/*' => Http::response('', 404)]);
    PersonalHome::payment($this->home->sam, 'Musik', 1000, currency: 'EUR');
    PersonalHome::payment($this->home->sam, 'Film', 1500, currency: 'EUR');

    PersonalMonths::coming($this->home->sam);

    Http::assertSentCount(1);
});

it('converts at the rate of the first day of the month, and at the rate of today for months to come', function (): void {
    PersonalHome::euro('2026-12-01', '11');
    PersonalHome::euro('2026-12-17', '12');
    $sam = $this->home->sam;
    PersonalHome::pay($sam, 3000000);
    PersonalHome::payment($sam, 'Musik', 1000, currency: 'EUR');
    // 100 EUR a year is 1 100 kronor, 91,67 a month; converting the 8,33 euro of a month would give 91,63.
    PersonalHome::payment($sam, 'Domän', 10000, '2026-03', PaymentInterval::Year, 'EUR');

    foreach (['planned', 'open'] as $state) {
        $view = shownMonth($sam);
        // 19 041,70 - 110 = 18 931,70, and 91,67 less.
        expect(leftAndSpread($view))->toBe([1893170, 1884003], $state)
            ->and([$view->lines[0]->base?->minor, $view->lines[0]->rate, $view->lines[0]->rateDate?->toDateString()])->toBe([11000, '11.00000000', '2026-12-01']);
        openPersonalMonth($sam);
    }

    // 19 041,70 - 120 = 18 921,70, and 1 200 / 12 = 100 less.
    expect(leftAndSpread(PersonalMonths::coming($sam)[0]))->toBe([1892170, 1882170]);
});

it('keeps an amount that is absurd once converted from hiding the other months', function (): void {
    PersonalHome::euro('2026-12-17', '12');
    PersonalHome::pay($this->home->sam, 3000000);
    PersonalHome::payment($this->home->sam, 'Slott', 1_000_000_000_000, '2027-02', PaymentInterval::Once, 'EUR');

    [$january, $february, $march] = PersonalMonths::coming($this->home->sam);
    expect([leftAndSpread($january), leftAndSpread($february), leftAndSpread($march)])
        ->toBe([[1904170, 1904170], [null, null], [1904170, 1904170]]);
});

it('follows a new payer and a contribution that ends while open', function (): void {
    $sam = $this->home->sam;
    $robin = $this->home->robin;
    openPersonalMonth($sam);
    openPersonalMonth($robin);

    // Kim takes over the bills and Sam, now a sharer, transfers what Kim did.
    $this->home->household->update(['payer_id' => $this->home->kim->id]);
    expect(shownMonth($sam->refresh())->household->amount?->minor)->toBe(1095900);

    $robin->contributions()->create(['kind' => ContributionKind::None, 'currency' => 'SEK', 'valid_from' => '2026-12-01']);
    $view = shownMonth($robin->refresh());
    expect($view->household->state)->toBe(HouseholdPartState::NoPart)
        ->and($view->household->amount)->toBeNull();

    // Without the 1 500 the two halve 23 417,30: 11 708,65, rounded up.
    expect(shownMonth($sam)->household->amount?->minor)->toBe(1170900);
});

it('marks a household part that is incomplete and still counts it', function (): void {
    $power = PersonalHome::cost($this->home->household, 0);
    DB::table('cost_items')->where('id', $power->id)->update(['utility_kind' => 'electricity']);
    $power->versions()->update(['amount_minor' => null]);
    PersonalHome::pay($this->home->sam, 3000000);

    $view = shownMonth($this->home->sam);
    expect($view->household->incomplete)->toBeTrue()
        ->and(leftAndSpread($view))->toBe([1904170, 1904170]);
});

it('plans the 12 coming months without storing them', function (): void {
    $sam = $this->home->sam;
    PersonalHome::pay($sam, 3000000);
    PersonalHome::payment($sam, 'Mobil', 29900, comment: 'Avbetalning', lastMonth: '2027-03');
    PersonalHome::euro('2026-12-17', '12');
    PersonalHome::payment($sam, 'Musik', 1000, currency: 'EUR');
    PersonalHome::payment($sam, 'Film', 1000, currency: 'EUR');
    openPersonalMonth($sam);

    DB::flushQueryLog();
    DB::enableQueryLog();
    $coming = PersonalMonths::coming(User::query()->findOrFail($sam->id));
    DB::disableQueryLog();
    $asked = array_count_values(array_column(DB::getQueryLog(), 'query'));

    expect(array_map(fn (PersonalMonthView $view): string => $view->month->format('Y-m'), $coming))
        ->toBe(['2027-01', '2027-02', '2027-03', '2027-04', '2027-05', '2027-06', '2027-07', '2027-08', '2027-09', '2027-10', '2027-11', '2027-12'])
        ->and(array_unique(array_column($coming, 'status'), SORT_REGULAR))->toBe([MonthStatus::Planned])
        // 19 041,70 - 299 - 2 x 120 = 18 502,70 up to March, then without Mobil.
        ->and(array_map(fn (PersonalMonthView $view): ?int => $view->left?->minor, $coming))->toBe([...array_fill(0, 3, 1850270), ...array_fill(0, 9, 1880170)])
        ->and([$coming[0]->lines[0]->id, $coming[0]->lines[0]->comment, $coming[0]->lines[0]->lastPayment?->format('Y-m')])->toBe([null, 'Avbetalning', '2027-03'])
        ->and(PersonalMonth::query()->count())->toBe(1)
        // Nothing is asked month by month, and nothing is written.
        ->and(max($asked))->toBeLessThan(4)
        ->and(array_filter(array_keys($asked), fn (string $sql): bool => ! str_starts_with($sql, 'select')))->toBe([]);
});

it('lists the stored months and those that can be opened', function (): void {
    $sam = $this->home->sam;
    $keys = fn (array $months): array => array_map(fn (CarbonImmutable|PersonalMonth $month): string => ($month instanceof PersonalMonth ? $month->month : $month)->format('Y-m'), $months);

    expect(PersonalMonths::stored($sam))->toBe([])
        ->and($keys(PersonalMonths::openable($sam)))->toBe(['2026-12'])
        ->and(PersonalMonths::show($sam, PersonalHome::month('2026-11')))->toBeNull();

    $this->travelTo('2026-09-10 10:00:00');
    openPersonalMonth($sam, '2026-09');
    $this->travelTo('2026-12-17 10:00:00');
    openPersonalMonth($sam);
    openPersonalMonth($this->home->kim);

    expect($keys(PersonalMonths::stored($sam)))->toBe(['2026-12', '2026-09'])
        ->and($keys(PersonalMonths::openable($sam)))->toBe(['2026-11', '2026-10'])
        // Any day in the month will do.
        ->and(PersonalMonths::show($sam, CarbonImmutable::parse('2026-11-30 23:00:00'))?->status)->toBe(MonthStatus::Planned)
        ->and(PersonalMonths::show($sam, PersonalHome::month('2026-08')))->toBeNull()
        ->and(PersonalMonths::show($sam, PersonalHome::month('2027-01')))->toBeNull();
});

it('takes the income in force in the month from the household', function (): void {
    MemberIncome::factory()->for($this->home->sam)->create(['amount' => Money::of(5000000, 'SEK'), 'valid_from' => '2027-02-15']);
    $coming = PersonalMonths::coming($this->home->sam);

    // In force on the first day of the month, as the household counts it.
    expect($coming[1]->pay->planned?->minor)->toBe(4000000)
        ->and($coming[2]->pay->planned?->minor)->toBe(5000000);
});
