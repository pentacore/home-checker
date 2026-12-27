<?php

declare(strict_types=1);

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
use App\Personal\Debts\CollectedDraft;
use App\Personal\Debts\CollectedForecast;
use App\Personal\Debts\CollectedProjector;
use App\Personal\Debts\CollectedTerms;
use App\Personal\Debts\DebtChanges;
use App\Personal\Debts\DebtDraft;
use App\Personal\Debts\DebtEditor;
use App\Personal\Debts\DebtForecast;
use App\Personal\Debts\DebtForecasts;
use App\Personal\Debts\DebtHistory;
use App\Personal\Debts\DebtHistoryView;
use App\Personal\Debts\DebtKind;
use App\Personal\Debts\DebtLoan;
use App\Personal\Debts\DebtLoanBalance;
use App\Personal\Debts\DebtLoanTerms;
use App\Personal\Debts\DebtMonth;
use App\Personal\Debts\DebtMoves;
use App\Personal\Debts\DebtOutcome;
use App\Personal\Debts\DebtPayable;
use App\Personal\Debts\DebtPlan;
use App\Personal\Debts\DebtProjector;
use App\Personal\Debts\DebtRate;
use App\Personal\Debts\DebtTerms;
use App\Personal\Debts\HistoryFigures;
use App\Personal\Debts\HistoryLine;
use App\Personal\Debts\HistoryMonth;
use App\Personal\Debts\HistoryOverview;
use App\Personal\Debts\HistoryPoint;
use App\Personal\Debts\LoanDraft;
use App\Personal\Debts\LoanEditor;
use App\Personal\Debts\LoanRate;
use App\Personal\Debts\LoanTerms;
use App\Personal\Debts\OlderBalance;
use App\Personal\Debts\OlderBalances;
use App\Personal\Debts\PaymentWay;
use App\Personal\Debts\PersonalDebt;
use App\Personal\Debts\PersonalDebtBalance;
use App\Personal\Debts\PersonalDebtPlan;
use App\Personal\Debts\PersonalDebtRate;
use App\Personal\Exceptions\PersonalChangeRefused;
use App\Personal\PaymentInterval;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

beforeEach(function (): void {
    $this->travelTo('2026-12-17 10:00:00');

    $this->household = Household::factory()->create(['name' => 'Home', 'transfer_rounding_minor' => 100]);
    $this->sam = User::factory()->inHousehold($this->household)->create(['name' => 'Sam', 'locale' => 'en']);
    $this->kim = User::factory()->inHousehold($this->household)->contributor()->create(['name' => 'Kim', 'locale' => 'en']);
    $this->household->update(['payer_id' => $this->sam->id]);

    $this->editor = resolve(DebtEditor::class);
});

function owedMonth(string $month): CarbonImmutable
{
    return CarbonImmutable::parse($month.'-01');
}

function owedRate(string $from = '2026-12', string $percent = '12', int $fee = 0): DebtRate
{
    return new DebtRate(owedMonth($from), $percent, $fee);
}

function owedPlan(string $from = '2026-12', int $amount = 100000, PaymentWay $way = PaymentWay::Same, ?string $percent = null, PaymentInterval $interval = PaymentInterval::Month, ?string $dueFrom = null, int $purchases = 0): DebtPlan
{
    return new DebtPlan(owedMonth($from), $way, $amount, $percent, $interval, owedMonth($dueFrom ?? $from), $purchases);
}

/**
 * A loan of 20 000 at 12 %, paid with 1 000 a month from December 2026, unless said.
 */
function owedDraft(DebtKind $kind = DebtKind::Loan, int $balance = 2000000, ?DebtPlan $plan = null, ?DebtRate $rate = null, bool $shared = false, string $name = 'Privatlån', ?string $comment = 'Hos banken', string $currency = 'SEK', string $month = '2026-12'): DebtDraft
{
    return new DebtDraft($name, $kind, Money::of($balance, $currency), owedMonth($month), $rate ?? owedRate($month), $plan ?? owedPlan($month), $comment, $shared);
}

function storedDebt(DebtKind $kind = DebtKind::Loan, int $balance = 2000000, ?DebtPlan $plan = null): PersonalDebt
{
    return test()->editor->create(test()->sam, owedDraft($kind, $balance, $plan));
}

/**
 * @return list<array{string, int}>
 */
function storedBalances(PersonalDebt $debt): array
{
    return $debt->balances()->get()->map(fn (PersonalDebtBalance $balance): array => [$balance->month->format('Y-m'), $balance->balance_minor])->all();
}

/**
 * @return list<array{string, string, int}>
 */
function storedRates(PersonalDebt $debt): array
{
    return $debt->rates()->get()->map(fn (PersonalDebtRate $rate): array => [$rate->valid_from->format('Y-m'), $rate->percent, $rate->fee_minor])->all();
}

/**
 * @return list<array{string, int}>
 */
function storedPlans(PersonalDebt $debt): array
{
    return $debt->plans()->get()->map(fn (PersonalDebtPlan $plan): array => [$plan->valid_from->format('Y-m'), $plan->amount_minor])->all();
}

/**
 * The write in a savepoint, so that the test's own transaction survives the database's refusal.
 */
function debtWrite(Closure $write): Closure
{
    return fn (): mixed => DB::transaction($write);
}

/**
 * Every row of every table but those of the debts.
 *
 * @return array<string, list<string>>
 */
function rowsOutsideDebts(): array
{
    $tables = array_column(DB::select("SELECT tablename FROM pg_tables WHERE schemaname = 'public' AND tablename NOT LIKE 'personal\\_debt%' ORDER BY tablename"), 'tablename');

    expect($tables)->toContain('audits', 'households', 'member_incomes', 'cost_months', 'users', 'personal_payments');

    return array_combine($tables, array_map(
        fn (string $table): array => array_column(DB::select("SELECT t::text AS row FROM \"{$table}\" t ORDER BY 1"), 'row'),
        $tables,
    ));
}

const BEFORE_DEBT = 'The debt is entered from a later month. Choose its first month or a later one.';

const CARD_ENDED_BY_THEN = 'The card is ended by then. Choose an earlier month, or take the card up again first.';

const OUTSIDE_DEBT = 'The month is outside the debt. Nothing can be entered before its first month, and a card ends after its last balance.';
const WAY_DOES_NOT_FIT = 'This way of paying is not for this kind of debt.';
const ONLY_ENTRY = 'The debt needs this one, so it cannot be removed. Change it, or delete the debt.';
const CARD_HAS_DEBT = 'The card can only be ended from a month when nothing is owed on it.';
const CARD_WOULD_OWE = 'The card is ended, and something would still be owed on it. Take the card up again first.';

it('stores a debt with its first balance, rate and payment', function (): void {
    $debt = $this->editor->create($this->sam, new DebtDraft(
        'Studielån',
        DebtKind::Student,
        Money::of(2000000, 'EUR'),
        CarbonImmutable::parse('2026-12-17'),
        new DebtRate(CarbonImmutable::parse('2026-12-31'), '1.1234', 2500),
        new DebtPlan(CarbonImmutable::parse('2026-12-02'), PaymentWay::Straight, 300000, null, PaymentInterval::Quarter, CarbonImmutable::parse('2027-02-28'), 0),
        'Betalas varje kvartal',
        true,
    ));

    $stored = $this->sam->personalDebts()->sole();
    expect($stored->is($debt))->toBeTrue()
        ->and(Str::isUuid($stored->id, 7))->toBeTrue()
        ->and($stored->only(['name', 'kind', 'currency', 'comment', 'shared', 'ended_from']))
        ->toBe(['name' => 'Studielån', 'kind' => DebtKind::Student, 'currency' => 'EUR', 'comment' => 'Betalas varje kvartal', 'shared' => true, 'ended_from' => null])
        ->and($stored->firstMonth()->toDateString())->toBe('2026-12-01')
        ->and($stored->terms(['2026-12' => 5]))->toEqual(new DebtTerms(
            DebtKind::Student,
            'EUR',
            ['2026-12' => 2000000],
            [owedRate(percent: '1.1234', fee: 2500)],
            [owedPlan(amount: 300000, way: PaymentWay::Straight, interval: PaymentInterval::Quarter, dueFrom: '2027-02')],
            ['2026-12' => 5],
            null,
        ));
});

it('projects a stored debt as the design says', function (): void {
    $forecast = DebtProjector::project(storedDebt()->terms(), owedMonth('2026-12'));

    expect($forecast->payments())->toBe(23)
        ->and($forecast->interest())->toBe(242696);
});

it('keeps earlier rates and payments when a new one starts', function (): void {
    $debt = storedDebt();
    // Loaded before the change: nothing afterwards may come from here.
    $stale = PersonalDebt::query()->with(['balances', 'rates', 'plans'])->findOrFail($debt->id);

    $this->editor->setRate($stale, owedRate('2027-03', '6.5', 2500));
    $this->editor->setPlan($stale, owedPlan('2027-02', 150000), replaceLater: false);

    $balance = $this->editor->setBalance($stale, CarbonImmutable::parse('2027-04-20'), Money::of(1500000, 'SEK'));

    expect(storedRates($debt))->toBe([['2026-12', '12.0000', 0], ['2027-03', '6.5000', 2500]])
        ->and(storedPlans($debt))->toBe([['2026-12', 100000], ['2027-02', 150000]])
        ->and(storedBalances($debt))->toBe([['2026-12', 2000000], ['2027-04', 1500000]])
        ->and($balance->month->toDateString())->toBe('2027-04-01');

    $forecast = DebtProjector::project($debt->refresh()->terms(), owedMonth('2026-12'));
    expect($forecast->month(owedMonth('2027-01'))?->paidMinor)->toBe(100000)
        ->and($forecast->month(owedMonth('2027-02'))?->paidMinor)->toBe(150000)
        ->and($forecast->month(owedMonth('2027-02'))?->feeMinor)->toBe(0)
        ->and($forecast->month(owedMonth('2027-04')))->toEqual(new DebtMonth(owedMonth('2027-04'), 1500000, 8125, 2500, true, 150000, 150000, 1360625));
});

it('replaces an entry that starts the same month', function (): void {
    $debt = storedDebt();
    $this->editor->setBalance($debt, owedMonth('2026-12'), Money::of(1900000, 'SEK'));
    $this->editor->setRate($debt, owedRate(percent: '0'));
    $this->editor->setPlan($debt, owedPlan(amount: 5000, way: PaymentWay::Straight, interval: PaymentInterval::Quarter, dueFrom: '2027-01'), replaceLater: false);

    expect(storedBalances($debt))->toBe([['2026-12', 1900000]])
        ->and(storedRates($debt))->toBe([['2026-12', '0.0000', 0]])
        ->and($debt->plans()->sole()->toDebtPlan())->toEqual(owedPlan(amount: 5000, way: PaymentWay::Straight, interval: PaymentInterval::Quarter, dueFrom: '2027-01'));
});

it('replaces later payments only when asked', function (): void {
    $debt = storedDebt();
    $this->editor->setPlan($debt, owedPlan('2027-03', 200000), replaceLater: false);
    $this->editor->setPlan($debt, owedPlan('2027-06', 300000), replaceLater: false);
    $this->editor->setPlan($debt, owedPlan('2027-02', 150000), replaceLater: false);

    expect(storedPlans($debt))->toBe([['2026-12', 100000], ['2027-02', 150000], ['2027-03', 200000], ['2027-06', 300000]]);

    $this->editor->setPlan($debt, owedPlan('2027-03', 250000), replaceLater: true);

    expect(storedPlans($debt))->toBe([['2026-12', 100000], ['2027-02', 150000], ['2027-03', 250000]]);
});

it('refuses a way of paying that is not for the kind', function (DebtKind $kind, DebtPlan $plan): void {
    expect(fn (): PersonalDebt => $this->editor->create($this->sam, owedDraft($kind, plan: $plan)))->toThrow(PersonalChangeRefused::class, WAY_DOES_NOT_FIT)
        ->and(PersonalDebt::query()->count())->toBe(0);

    $debt = storedDebt($kind);
    // What the caller holds does not count, only what is stored.
    $debt->kind = $kind->isCard() ? DebtKind::Loan : DebtKind::Card;

    expect(fn () => $this->editor->setPlan($debt, $plan, replaceLater: true))->toThrow(PersonalChangeRefused::class, WAY_DOES_NOT_FIT)
        ->and(storedPlans($debt))->toBe([['2026-12', 100000]]);
})->with([
    'a card with straight amortisation' => fn (): array => [DebtKind::Card, owedPlan(way: PaymentWay::Straight)],
    'a card paid every quarter' => fn (): array => [DebtKind::Card, owedPlan(interval: PaymentInterval::Quarter)],
    'a loan paid as a whole bill' => fn (): array => [DebtKind::Loan, owedPlan(amount: 0, way: PaymentWay::Full)],
    'a student loan with a lowest amount' => fn (): array => [DebtKind::Student, owedPlan(way: PaymentWay::Lowest, percent: '3')],
    'an instalment with purchases' => fn (): array => [DebtKind::Instalment, owedPlan(purchases: 1)],
    'a loan paid once a year' => fn (): array => [DebtKind::Loan, owedPlan(interval: PaymentInterval::Year)],
]);

it('takes every way of paying a card', function (): void {
    $debt = storedDebt(DebtKind::Card, plan: owedPlan(amount: 20000, way: PaymentWay::Lowest, percent: '2.5', purchases: 30000));
    $this->editor->setPlan($debt, owedPlan('2027-01', 0, PaymentWay::Full), replaceLater: false);
    $this->editor->setPlan($debt, owedPlan('2027-02', 50000), replaceLater: false);

    expect($debt->refresh()->terms()->plans)->toEqual([
        owedPlan(amount: 20000, way: PaymentWay::Lowest, percent: '2.50', purchases: 30000),
        owedPlan('2027-01', 0, PaymentWay::Full),
        owedPlan('2027-02', 50000),
    ]);
});

it('refuses a payment that is due before it applies', function (): void {
    $message = 'The first payment cannot be due before the month the change applies from.';

    expect(fn (): PersonalDebt => $this->editor->create($this->sam, owedDraft(plan: owedPlan(dueFrom: '2026-11'))))->toThrow(PersonalChangeRefused::class, $message)
        ->and(PersonalDebt::query()->count())->toBe(0);

    $debt = storedDebt();
    expect(fn () => $this->editor->setPlan($debt, owedPlan('2027-03', dueFrom: '2027-02'), replaceLater: false))->toThrow(PersonalChangeRefused::class, $message)
        ->and(storedPlans($debt))->toHaveCount(1);
});

it('never shares a card', function (): void {
    $message = 'A card cannot be shown to others: what is paid often tells what is owed.';

    expect(fn (): PersonalDebt => $this->editor->create($this->sam, owedDraft(DebtKind::Card, shared: true)))->toThrow(PersonalChangeRefused::class, $message);

    $card = storedDebt(DebtKind::Card);
    $card->kind = DebtKind::Loan;

    expect(fn () => $this->editor->change($card, ['name' => 'Kort', 'shared' => true]))->toThrow(PersonalChangeRefused::class, $message)
        ->and($card->fresh()?->only(['name', 'shared']))->toBe(['name' => 'Privatlån', 'shared' => false])
        ->and(debtWrite(fn () => DB::table('personal_debts')->insert(['id' => Str::uuid7(), 'user_id' => $this->sam->id, 'name' => 'Kreditkort', 'kind' => 'card', 'currency' => 'SEK', 'shared' => true])))
        ->toThrow(QueryException::class, 'personal_debts_card_not_shared')
        ->and(debtWrite(fn () => DB::table('personal_debts')->where('id', $card->id)->update(['shared' => true])))
        ->toThrow(QueryException::class, 'personal_debts_card_not_shared');
});

it('changes the name, comment and sharing, and leaves the rest', function (): void {
    $debt = storedDebt();
    $stale = PersonalDebt::query()->findOrFail($debt->id);

    $this->editor->change($debt, ['name' => 'Billån', 'shared' => true]);
    // The stale model still holds the old name, which is not put back.
    $this->editor->change($stale, ['comment' => null]);
    $this->editor->change($stale, []);

    expect($debt->fresh()?->only(['name', 'comment', 'shared', 'kind', 'currency']))
        ->toBe(['name' => 'Billån', 'comment' => null, 'shared' => true, 'kind' => DebtKind::Loan, 'currency' => 'SEK']);
});

it('ends a card only when nothing is owed', function (): void {
    // 10 000 is paid with 5 000 in December and the rest, with 1 % on 5 000, in January and February.
    $card = storedDebt(DebtKind::Card, 1000000, owedPlan(amount: 500000));

    expect(fn () => $this->editor->end($card, owedMonth('2027-01')))->toThrow(PersonalChangeRefused::class, CARD_HAS_DEBT)
        ->and(fn () => $this->editor->end($card, owedMonth('2027-02')))->toThrow(PersonalChangeRefused::class, CARD_HAS_DEBT)
        ->and($card->fresh()?->ended_from)->toBeNull();

    $this->editor->end($card, CarbonImmutable::parse('2027-03-15'));
    expect($card->fresh()?->ended_from?->toDateString())->toBe('2027-03-01')
        ->and(DebtProjector::project($card->refresh()->terms(), owedMonth('2026-12'))->outcome)->toBe(DebtOutcome::PaidOff);

    $this->editor->resume($card);
    expect($card->fresh()?->ended_from)->toBeNull();
});

it('ends a card with purchases that is paid in full', function (): void {
    $card = storedDebt(DebtKind::Card, plan: owedPlan(amount: 0, way: PaymentWay::Full, purchases: 100000));
    $this->editor->end($card, owedMonth('2027-01'));

    expect($card->fresh()?->ended_from?->toDateString())->toBe('2027-01-01');
});

it('changes the end of a card together with the rest, or nothing', function (): void {
    $card = storedDebt(DebtKind::Card, 1000000, owedPlan(amount: 500000));

    expect(fn () => $this->editor->change($card, ['name' => 'Gammalt kort', 'ended_from' => owedMonth('2027-01')]))->toThrow(PersonalChangeRefused::class, CARD_HAS_DEBT)
        ->and($card->fresh()?->name)->toBe('Privatlån');

    $this->editor->change($card, ['name' => 'Gammalt kort', 'ended_from' => CarbonImmutable::parse('2027-03-31')]);
    expect($card->fresh()?->name)->toBe('Gammalt kort')
        ->and($card->fresh()?->ended_from?->toDateString())->toBe('2027-03-01');

    $this->editor->change($card, ['name' => 'Kort', 'ended_from' => owedMonth('2027-03')]);
    expect($card->fresh()?->name)->toBe('Kort');

    $this->editor->change($card, ['ended_from' => null]);
    expect($card->fresh()?->ended_from)->toBeNull();
});

it('refuses a change that leaves an ended card owing', function (Closure $change): void {
    // Two payments of 5 000 and what is left of the interest: nothing is owed from March.
    $card = storedDebt(DebtKind::Card, 1000000, owedPlan(amount: 500000));
    $this->editor->setBalance($card, owedMonth('2027-01'), Money::of(500000, 'SEK'));
    $this->editor->end($card, owedMonth('2027-02'));

    $entries = fn (): array => [storedBalances($card), storedRates($card), storedPlans($card)];
    $before = $entries();

    expect(fn () => $change($this->editor, $card))->toThrow(PersonalChangeRefused::class, CARD_WOULD_OWE)
        ->and($entries())->toBe($before);

    // What starts when it is no longer used changes nothing until it is taken up again.
    $this->editor->setPlan($card, owedPlan('2027-02', 100), replaceLater: false);
    $this->editor->resume($card);
    $change($this->editor, $card);
    expect($entries())->not->toBe($before);
})->with([
    'a higher balance' => [fn (DebtEditor $editor, PersonalDebt $card): PersonalDebtBalance => $editor->setBalance($card, owedMonth('2027-01'), Money::of(500001, 'SEK'))],
    // Without the balance of January, 50 in interest is owed after it.
    'a removed balance' => [fn (DebtEditor $editor, PersonalDebt $card) => $editor->removeBalance($card->balances()->get()->last())],
    'a lower payment' => [fn (DebtEditor $editor, PersonalDebt $card): PersonalDebtPlan => $editor->setPlan($card, owedPlan(amount: 499999), replaceLater: false)],
]);

it('ends nothing but a card', function (): void {
    $debt = storedDebt(balance: 0);

    expect(fn () => $this->editor->end($debt, owedMonth('2027-02')))->toThrow(PersonalChangeRefused::class, 'Only a card can be ended. Other debts are done when they are paid off.')
        ->and($debt->fresh()?->ended_from)->toBeNull();

    // Taking up what was never ended changes nothing.
    $this->editor->resume($debt);
    expect($debt->fresh()?->ended_from)->toBeNull();
});

it('keeps the balances of a card before its end', function (): void {
    $card = storedDebt(DebtKind::Card, 0);

    // The end would leave its only balance outside.
    expect(fn () => $this->editor->end($card, owedMonth('2026-12')))->toThrow(PersonalChangeRefused::class, OUTSIDE_DEBT);

    $this->editor->end($card, owedMonth('2027-02'));

    expect(fn () => $this->editor->setBalance($card, owedMonth('2027-02'), Money::of(100, 'SEK')))->toThrow(PersonalChangeRefused::class, CARD_ENDED_BY_THEN)
        ->and(fn () => $this->editor->setBalance($card, owedMonth('2027-05'), Money::zero('SEK')))->toThrow(PersonalChangeRefused::class, CARD_ENDED_BY_THEN)
        ->and(storedBalances($card))->toBe([['2026-12', 0]]);

    $this->editor->setBalance($card, owedMonth('2027-01'), Money::zero('SEK'));
    $this->editor->resume($card);
    $this->editor->setBalance($card, owedMonth('2027-02'), Money::of(100, 'SEK'));

    expect(storedBalances($card))->toBe([['2026-12', 0], ['2027-01', 0], ['2027-02', 100]]);
});

it('refuses entries before the first month', function (): void {
    $debt = storedDebt();

    expect(fn () => $this->editor->setBalance($debt, owedMonth('2026-11'), Money::of(1, 'SEK')))->toThrow(PersonalChangeRefused::class, BEFORE_DEBT)
        ->and(fn () => $this->editor->setRate($debt, owedRate('2026-11')))->toThrow(PersonalChangeRefused::class, BEFORE_DEBT)
        ->and(fn () => $this->editor->setPlan($debt, owedPlan('2026-11'), replaceLater: true))->toThrow(PersonalChangeRefused::class, BEFORE_DEBT)
        ->and([storedBalances($debt), storedRates($debt), storedPlans($debt)])->toBe([[['2026-12', 2000000]], [['2026-12', '12.0000', 0]], [['2026-12', 100000]]]);
});

it('removes what was entered by mistake, but never what the debt needs', function (): void {
    $debt = storedDebt();
    $firstBalance = $debt->balances()->sole();
    $firstRate = $debt->rates()->sole();
    $firstPlan = $debt->plans()->sole();
    $balance = $this->editor->setBalance($debt, owedMonth('2027-02'), Money::of(1500000, 'SEK'));
    $rate = $this->editor->setRate($debt, owedRate('2027-02', '6'));
    $plan = $this->editor->setPlan($debt, owedPlan('2027-02', 150000), replaceLater: false);

    expect(fn () => $this->editor->removeRate($firstRate))->toThrow(PersonalChangeRefused::class, ONLY_ENTRY)
        ->and(fn () => $this->editor->removePlan($firstPlan))->toThrow(PersonalChangeRefused::class, ONLY_ENTRY);

    $this->editor->removeRate($rate);
    $this->editor->removePlan($plan);
    // The first balance may go while there is another, and can be entered again.
    $this->editor->removeBalance($firstBalance);

    expect([storedBalances($debt), storedRates($debt), storedPlans($debt)])->toBe([[['2027-02', 1500000]], [['2026-12', '12.0000', 0]], [['2026-12', 100000]]])
        ->and($debt->refresh()->firstMonth()->toDateString())->toBe('2027-02-01')
        ->and(DebtProjector::project($debt->terms(), owedMonth('2026-12'))->nextUnpaid()?->month->toDateString())->toBe('2027-02-01')
        ->and(fn () => $this->editor->removeBalance($balance))->toThrow(PersonalChangeRefused::class, ONLY_ENTRY)
        ->and(fn () => $this->editor->removeBalance($firstBalance))->toThrow(ModelNotFoundException::class)
        ->and(fn () => $this->editor->removeRate($rate))->toThrow(ModelNotFoundException::class)
        ->and(fn () => $this->editor->removePlan($plan))->toThrow(ModelNotFoundException::class);

    $this->editor->setBalance($debt, owedMonth('2026-12'), Money::of(1600000, 'SEK'));
    expect(storedBalances($debt))->toBe([['2026-12', 1600000], ['2027-02', 1500000]]);
});

it('goes on from the next balance with the rate and the payment that started before it', function (): void {
    $debt = storedDebt();
    $first = $debt->balances()->sole();
    $this->editor->setRate($debt, owedRate('2027-01', '6', 1000));
    $this->editor->setPlan($debt, owedPlan('2027-01', 150000), replaceLater: false);
    $this->editor->setBalance($debt, owedMonth('2027-03'), Money::of(1500000, 'SEK'));

    $this->editor->removeBalance($first);

    $debt = $debt->fresh() ?? throw new LogicException('The debt is gone.');
    expect($debt->firstMonth()->toDateString())->toBe('2027-03-01')
        ->and($debt->startsFrom()->toDateString())->toBe('2026-12-01');

    // 6 % of 15 000 is 75 a month: 15 000 + 75 + 10 - 1 500 = 13 585.
    expect(DebtProjector::project($debt->terms(), owedMonth('2026-12'))->rows()[0])
        ->toEqual(new DebtMonth(owedMonth('2027-03'), 1500000, 7500, 1000, true, 150000, 150000, 1358500));

    // The months before can still be filled in.
    $this->editor->setBalance($debt, owedMonth('2026-12'), Money::of(1600000, 'SEK'));
    expect(storedBalances($debt))->toBe([['2026-12', 1600000], ['2027-03', 1500000]]);
});

it('keeps no amount with the whole bill', function (): void {
    $debt = storedDebt(DebtKind::Card, plan: owedPlan(amount: 77700, way: PaymentWay::Full));
    $this->editor->setPlan($debt, owedPlan('2027-01', 77700, PaymentWay::Full), replaceLater: false);

    expect(storedPlans($debt))->toBe([['2026-12', 0], ['2027-01', 0]]);
});

it('takes a balance only in the currency of the debt', function (): void {
    $debt = storedDebt();

    expect(fn () => $this->editor->setBalance($debt, owedMonth('2027-01'), Money::of(100, 'EUR')))->toThrow(CurrencyMismatch::class)
        ->and(storedBalances($debt))->toHaveCount(1);
});

it('refuses the 51st debt', function (): void {
    PersonalDebt::factory()->for($this->sam)->count(49)->create();
    PersonalDebt::factory()->for($this->kim)->create();
    $debt = storedDebt();

    expect(fn (): PersonalDebt => storedDebt())->toThrow(PersonalChangeRefused::class, 'You can have at most 50 debts. Delete one you no longer need first.')
        ->and($this->sam->personalDebts()->count())->toBe(50);

    $this->editor->delete($debt);
    storedDebt();
    expect($this->sam->personalDebts()->count())->toBe(50);
});

it('refuses to change the debt of someone who is gone', function (): void {
    $robin = User::factory()->create(['name' => 'Robin']);
    $debt = $this->editor->create($robin, owedDraft());
    [$balance, $rate, $plan] = [$debt->balances()->sole(), $debt->rates()->sole(), $debt->plans()->sole()];
    $robin->delete();

    foreach ([
        fn () => $this->editor->create($robin, owedDraft()),
        fn () => $this->editor->change($debt, ['name' => 'Billån']),
        fn () => $this->editor->setBalance($debt, owedMonth('2027-01'), Money::zero('SEK')),
        fn () => $this->editor->removeBalance($balance),
        fn () => $this->editor->setRate($debt, owedRate('2027-01')),
        fn () => $this->editor->removeRate($rate),
        fn () => $this->editor->setPlan($debt, owedPlan('2027-01'), replaceLater: true),
        fn () => $this->editor->removePlan($plan),
        fn () => $this->editor->end($debt, owedMonth('2027-01')),
        fn () => $this->editor->resume($debt),
        fn () => $this->editor->delete($debt),
    ] as $write) {
        expect($write)->toThrow(ModelNotFoundException::class);
    }

    // Their debts went with them.
    expect([PersonalDebt::query()->count(), PersonalDebtBalance::query()->count(), PersonalDebtRate::query()->count(), PersonalDebtPlan::query()->count()])->toBe([0, 0, 0, 0]);
});

it('deletes a debt with all that is entered about it, and no other', function (): void {
    $gone = storedDebt();
    $kept = storedDebt();
    $this->editor->delete($gone);

    expect(PersonalDebt::query()->pluck('id')->all())->toBe([$kept->id])
        ->and(PersonalDebtBalance::query()->pluck('personal_debt_id')->all())->toBe([$kept->id])
        ->and(PersonalDebtRate::query()->pluck('personal_debt_id')->all())->toBe([$kept->id])
        ->and(PersonalDebtPlan::query()->pluck('personal_debt_id')->all())->toBe([$kept->id]);
});

it('refuses rows the database checks do not allow', function (string $table, array $values, string $constraint): void {
    $debt = storedDebt(DebtKind::Card);
    $row = [
        'personal_debts' => ['user_id' => $this->sam->id, 'name' => 'Soffan', 'kind' => 'instalment', 'currency' => 'SEK'],
        'personal_debt_balances' => ['personal_debt_id' => $debt->id, 'month' => '2027-05-01', 'balance_minor' => 0],
        'personal_debt_rates' => ['personal_debt_id' => $debt->id, 'valid_from' => '2027-05-01', 'percent' => '100', 'fee_minor' => 0],
        'personal_debt_plans' => ['personal_debt_id' => $debt->id, 'valid_from' => '2027-05-01', 'way' => 'same', 'amount_minor' => 0, 'interval' => 'month', 'due_from' => '2027-05-01', 'purchases_minor' => 0],
    ][$table];

    expect(debtWrite(fn () => DB::table($table)->insert(['id' => Str::uuid7(), ...$row, ...$values])))->toThrow(QueryException::class, $constraint);

    // The row itself is fine, so it was the changed value that was refused.
    expect(DB::table($table)->insert(['id' => Str::uuid7(), ...$row]))->toBeTrue();
})->with([
    'an unknown kind' => ['personal_debts', ['kind' => 'mortgage'], 'personal_debts_kind_known'],
    'a loan that is ended' => ['personal_debts', ['ended_from' => '2027-01-01'], 'personal_debts_only_card_ends'],
    'an end on another day' => ['personal_debts', ['kind' => 'card', 'ended_from' => '2027-01-02'], 'personal_debts_ended_from_first_of_month'],
    'a balance below zero' => ['personal_debt_balances', ['balance_minor' => -1], 'personal_debt_balances_balance_not_negative'],
    'a balance on another day' => ['personal_debt_balances', ['month' => '2027-05-31'], 'personal_debt_balances_first_of_month'],
    'a second balance in a month' => ['personal_debt_balances', ['month' => '2026-12-01'], 'personal_debt_balances_personal_debt_id_month_unique'],
    'a percent below zero' => ['personal_debt_rates', ['percent' => '-0.0001'], 'personal_debt_rates_percent_in_range'],
    'a percent above a hundred' => ['personal_debt_rates', ['percent' => '100.0001'], 'personal_debt_rates_percent_in_range'],
    'a fee below zero' => ['personal_debt_rates', ['fee_minor' => -1], 'personal_debt_rates_fee_not_negative'],
    'a rate from another day' => ['personal_debt_rates', ['valid_from' => '2027-05-02'], 'personal_debt_rates_valid_from_first_of_month'],
    'a second rate in a month' => ['personal_debt_rates', ['valid_from' => '2026-12-01'], 'personal_debt_rates_personal_debt_id_valid_from_unique'],
    'an unknown way' => ['personal_debt_plans', ['way' => 'some'], 'personal_debt_plans_way_known'],
    'a payment once a year' => ['personal_debt_plans', ['interval' => 'year'], 'personal_debt_plans_interval_known'],
    'a payment below zero' => ['personal_debt_plans', ['amount_minor' => -1], 'personal_debt_plans_amounts_not_negative'],
    'purchases below zero' => ['personal_debt_plans', ['purchases_minor' => -1], 'personal_debt_plans_amounts_not_negative'],
    'the same amount with a percent' => ['personal_debt_plans', ['percent' => '3'], 'personal_debt_plans_percent_only_for_lowest'],
    'a lowest amount without a percent' => ['personal_debt_plans', ['way' => 'lowest'], 'personal_debt_plans_percent_only_for_lowest'],
    'a lowest amount above a hundred percent' => ['personal_debt_plans', ['way' => 'lowest', 'percent' => '100.01'], 'personal_debt_plans_percent_in_range'],
    'due before it applies' => ['personal_debt_plans', ['due_from' => '2027-04-01'], 'personal_debt_plans_due_from_not_before'],
    'due on another day' => ['personal_debt_plans', ['due_from' => '2027-05-02'], 'personal_debt_plans_due_from_first_of_month'],
    'a plan from another day' => ['personal_debt_plans', ['valid_from' => '2027-04-02'], 'personal_debt_plans_valid_from_first_of_month'],
    'a second plan in a month' => ['personal_debt_plans', ['valid_from' => '2026-12-01'], 'personal_debt_plans_personal_debt_id_valid_from_unique'],
]);

it('refuses values the columns are not for without repeating them', function (Closure $write): void {
    $debt = storedDebt(DebtKind::Card);
    $queries = 0;
    DB::listen(function (QueryExecuted $query) use (&$queries): void {
        $queries += preg_match('/^(insert|update|delete)/', $query->sql) === 1 ? 1 : 0;
    });
    $caught = null;

    try {
        $write($this->editor, $this->sam, $debt);
    } catch (Throwable $throwable) {
        $caught = $throwable;
    }

    // Stopped before the database, whose own log repeats the row.
    expect($caught)->toBeInstanceOf(InvalidArgumentException::class)
        ->and($caught?->getMessage())->not->toContain('Hemlig')
        ->not->toContain('1000000000001')
        ->not->toContain('77')
        ->and($queries)->toBe(0);
})->with([
    'a long name' => [fn (DebtEditor $editor, User $sam): PersonalDebt => $editor->create($sam, owedDraft(name: 'Hemlig'.str_repeat('ö', 95)))],
    'a long comment' => [fn (DebtEditor $editor, User $sam, PersonalDebt $debt) => $editor->change($debt, ['comment' => 'Hemlig'.str_repeat('ö', 495)])],
    'a balance too large' => [fn (DebtEditor $editor, User $sam): PersonalDebt => $editor->create($sam, owedDraft(balance: LineConverter::MAX_BASE_MINOR + 1))],
    'a balance below zero' => [fn (DebtEditor $editor, User $sam, PersonalDebt $debt): PersonalDebtBalance => $editor->setBalance($debt, owedMonth('2027-01'), Money::of(-77, 'SEK'))],
    'an unknown currency' => [fn (DebtEditor $editor, User $sam): PersonalDebt => $editor->create($sam, owedDraft(currency: 'XYZ'))],
    'a rate from another month than the balance' => [fn (DebtEditor $editor, User $sam): PersonalDebt => $editor->create($sam, owedDraft(rate: owedRate('2027-01')))],
    'a plan from another month than the balance' => [fn (DebtEditor $editor, User $sam): PersonalDebt => $editor->create($sam, owedDraft(plan: owedPlan('2027-01')))],
    'a first month before 1900' => [fn (DebtEditor $editor, User $sam): PersonalDebt => $editor->create($sam, owedDraft(month: '1899-12'))],
    'a balance after 2100' => [fn (DebtEditor $editor, User $sam, PersonalDebt $debt): PersonalDebtBalance => $editor->setBalance($debt, owedMonth('2101-01'), Money::zero('SEK'))],
    'a rate after 2100' => [fn (DebtEditor $editor, User $sam, PersonalDebt $debt): PersonalDebtRate => $editor->setRate($debt, owedRate('2101-01'))],
    'a due month after 2100' => [fn (DebtEditor $editor, User $sam, PersonalDebt $debt): PersonalDebtPlan => $editor->setPlan($debt, owedPlan('2100-12', dueFrom: '2101-01'), replaceLater: false)],
    'an end after 2100' => [fn (DebtEditor $editor, User $sam, PersonalDebt $debt) => $editor->end($debt, owedMonth('2101-01'))],
    'a percent that is no number' => [fn (DebtEditor $editor, User $sam, PersonalDebt $debt): PersonalDebtRate => $editor->setRate($debt, owedRate(percent: '77 %'))],
    'a percent with an exponent' => [fn (DebtEditor $editor, User $sam, PersonalDebt $debt): PersonalDebtRate => $editor->setRate($debt, owedRate(percent: '77e-1'))],
    'a percent with five decimals' => [fn (DebtEditor $editor, User $sam, PersonalDebt $debt): PersonalDebtRate => $editor->setRate($debt, owedRate(percent: '0.77777'))],
    'a percent above a hundred' => [fn (DebtEditor $editor, User $sam, PersonalDebt $debt): PersonalDebtRate => $editor->setRate($debt, owedRate(percent: '177'))],
    'a percent below zero' => [fn (DebtEditor $editor, User $sam, PersonalDebt $debt): PersonalDebtRate => $editor->setRate($debt, owedRate(percent: '-77'))],
    'a fee below zero' => [fn (DebtEditor $editor, User $sam, PersonalDebt $debt): PersonalDebtRate => $editor->setRate($debt, owedRate(fee: -77))],
    'a payment too large' => [fn (DebtEditor $editor, User $sam, PersonalDebt $debt): PersonalDebtPlan => $editor->setPlan($debt, owedPlan(amount: LineConverter::MAX_BASE_MINOR + 1), replaceLater: false)],
    'purchases below zero' => [fn (DebtEditor $editor, User $sam, PersonalDebt $debt): PersonalDebtPlan => $editor->setPlan($debt, owedPlan(purchases: -77), replaceLater: false)],
    'a lowest amount without a percent' => [fn (DebtEditor $editor, User $sam, PersonalDebt $debt): PersonalDebtPlan => $editor->setPlan($debt, owedPlan(way: PaymentWay::Lowest), replaceLater: false)],
    'a lowest amount with three decimals' => [fn (DebtEditor $editor, User $sam, PersonalDebt $debt): PersonalDebtPlan => $editor->setPlan($debt, owedPlan(way: PaymentWay::Lowest, percent: '0.777'), replaceLater: false)],
    'the same amount with a percent' => [fn (DebtEditor $editor, User $sam, PersonalDebt $debt): PersonalDebtPlan => $editor->setPlan($debt, owedPlan(percent: '77'), replaceLater: false)],
]);

it('takes the longest texts, the largest amounts and the outermost months', function (): void {
    $max = LineConverter::MAX_BASE_MINOR;
    $debt = $this->editor->create($this->sam, owedDraft(
        balance: $max,
        plan: owedPlan('1900-01', $max, dueFrom: '2100-12'),
        rate: owedRate('1900-01', '100.0000', $max),
        name: str_repeat('ö', 100),
        comment: str_repeat('ö', 500),
        month: '1900-01',
    ));

    expect($debt->fresh()?->terms())->toEqual(new DebtTerms(DebtKind::Loan, 'SEK', ['1900-01' => $max], [owedRate('1900-01', '100.0000', $max)], [owedPlan('1900-01', $max, dueFrom: '2100-12')], [], null));
});

it('locks the row of the owner before anything else, and no household table', function (Closure $write): void {
    $debt = storedDebt(DebtKind::Card, 0);
    $this->editor->setBalance($debt, owedMonth('2027-01'), Money::zero('SEK'));
    $this->editor->setRate($debt, owedRate('2027-01', '6'));
    $this->editor->setPlan($debt, owedPlan('2027-01', 150000), replaceLater: false);

    $outside = DB::transactionLevel();
    $statements = [];
    DB::listen(function (QueryExecuted $query) use (&$statements): void {
        $statements[] = [$query->sql, DB::transactionLevel()];
    });
    $write($this->editor, $this->sam, $debt);

    // What the closure itself reads to have something to give is outside the transaction, and only reads.
    $inside = array_column(array_filter($statements, fn (array $statement): bool => $statement[1] > $outside), 0);
    $before = array_column(array_filter($statements, fn (array $statement): bool => $statement[1] <= $outside), 0);

    expect(array_first($inside))->toStartWith('select * from "users" where')->toEndWith('for no key update')
        ->and(count($before))->toBeLessThanOrEqual(1);

    foreach ($before as $sql) {
        expect($sql)->toStartWith('select * from "personal_debt_');
    }

    foreach ($inside as $sql) {
        if (! str_starts_with($sql, 'select')) {
            expect($sql)->toMatch('/^(insert into|update|delete from) "personal_(debts|debt_balances|debt_rates|debt_plans|month_lines|card_marks)"/');
        }
    }

    // Then only the open months, in their order, whose lines follow.
    $locks = array_slice(array_values(array_filter(array_column($statements, 0), fn (string $sql): bool => preg_match('/ for (update|no key update|share|key share)$/', $sql) === 1)), 1);

    expect($locks)->toHaveCount(1)
        ->and($locks[0])->toStartWith('select * from "personal_months" where')->toEndWith('order by "month" asc for update');
})->with([
    'create' => [fn (DebtEditor $editor, User $sam): PersonalDebt => $editor->create($sam, owedDraft())],
    'change' => [fn (DebtEditor $editor, User $sam, PersonalDebt $debt) => $editor->change($debt, ['name' => 'Kort'])],
    'setBalance' => [fn (DebtEditor $editor, User $sam, PersonalDebt $debt): PersonalDebtBalance => $editor->setBalance($debt, owedMonth('2027-02'), Money::zero('SEK'))],
    'setRate' => [fn (DebtEditor $editor, User $sam, PersonalDebt $debt): PersonalDebtRate => $editor->setRate($debt, owedRate('2027-02'))],
    'setPlan' => [fn (DebtEditor $editor, User $sam, PersonalDebt $debt): PersonalDebtPlan => $editor->setPlan($debt, owedPlan(), replaceLater: true)],
    'removeBalance' => [fn (DebtEditor $editor, User $sam, PersonalDebt $debt) => $editor->removeBalance($debt->balances()->get()->last())],
    'removeRate' => [fn (DebtEditor $editor, User $sam, PersonalDebt $debt) => $editor->removeRate($debt->rates()->get()->last())],
    'removePlan' => [fn (DebtEditor $editor, User $sam, PersonalDebt $debt) => $editor->removePlan($debt->plans()->get()->last())],
    'end' => [fn (DebtEditor $editor, User $sam, PersonalDebt $debt) => $editor->end($debt, owedMonth('2027-02'))],
    'resume' => [fn (DebtEditor $editor, User $sam, PersonalDebt $debt) => $editor->resume($debt)],
    'delete' => [fn (DebtEditor $editor, User $sam, PersonalDebt $debt) => $editor->delete($debt)],
]);

it('writes nothing to the audit trail', function (): void {
    $this->actingAs($this->sam);
    $before = DB::table('audits')->count();

    $debt = storedDebt(DebtKind::Card, 0);
    $this->editor->change($debt, ['name' => 'Kort', 'comment' => 'Ny']);
    $balance = $this->editor->setBalance($debt, owedMonth('2027-01'), Money::zero('SEK'));
    $rate = $this->editor->setRate($debt, owedRate('2027-01'));
    $plan = $this->editor->setPlan($debt, owedPlan('2027-01'), replaceLater: true);
    $this->editor->removeBalance($balance);
    $this->editor->removeRate($rate);
    $this->editor->removePlan($plan);
    $this->editor->end($debt, owedMonth('2027-02'));
    $this->editor->resume($debt);
    $this->editor->delete($debt);

    expect(DB::table('audits')->count())->toBe($before);

    // The trail does record a change of the household, so the count means something.
    $this->household->update(['name' => 'Our home']);
    expect(DB::table('audits')->count())->toBe($before + 1);
});

it('changes no household figure', function (): void {
    foreach ([[$this->sam, 3000000], [$this->kim, 2000000]] as [$member, $minor]) {
        MemberIncome::factory()->for($member)->create(['amount' => Money::of($minor, 'SEK'), 'valid_from' => '2026-08-01']);
    }

    $rent = CostItem::factory()->for($this->household)->for(CostGroup::factory()->for($this->household)->create(), 'group')->create(['name' => 'Avgift']);
    CostItemVersion::factory()->for($rent, 'item')->create(['amount_minor' => 900100, 'split_rule' => SplitRule::IncomeShare, 'valid_from' => '2026-08-01']);

    // A closed month, an open one and months only planned.
    resolve(MonthCloser::class)->close(resolve(MonthOpener::class)->open($this->household->refresh(), owedMonth('2026-11')), $this->sam);
    resolve(MonthOpener::class)->open($this->household->refresh(), owedMonth('2026-12'));

    $months = array_map(fn (int $offset): CarbonImmutable => owedMonth('2026-10')->addMonths($offset), range(0, 12));
    $members = [$this->sam, $this->kim];
    $figures = fn (): array => [
        'rows' => rowsOutsideDebts(),
        'parts' => array_map(fn (User $member): array => HouseholdParts::of($member->refresh(), $months), $members),
        'transfers' => array_map(fn (User $member): array => OwnTransfers::of($member->refresh()), $members),
        'forecast' => serialize(Forecast::months($this->household->refresh(), $months[0], 13)),
    ];

    $before = $figures();
    expect($before['parts'][1]['2026-12']->amount?->minor)->toBeGreaterThan(0);

    foreach ($members as $member) {
        $this->editor->create($member, owedDraft(month: '2026-10'));
        $card = $this->editor->create($member, owedDraft(DebtKind::Card, 0));
        $this->editor->setBalance($card, owedMonth('2027-01'), Money::of(500000, 'SEK'));
    }

    expect($figures())->toEqual($before)
        ->and(PersonalDebt::query()->count())->toBe(4);
});

it('tells a refusal in the language of the caller, without a name or an amount', function (string $method, string $swedish): void {
    app()->setLocale('en');
    $english = PersonalChangeRefused::{$method}()->getMessage();
    app()->setLocale('sv');

    expect(PersonalChangeRefused::{$method}()->getMessage())->toBe($swedish)->not->toBe($english);
})->with([
    ['tooManyDebts', 'Du kan ha högst 50 skulder. Ta först bort en som du inte behöver längre.'],
    ['wayDoesNotFit', 'Det här sättet att betala passar inte den här sortens skuld.'],
    ['dueBeforeStart', 'Den första betalningen kan inte vara före den månad som ändringen gäller från.'],
    ['cardIsNotShared', 'Ett kort kan inte visas för andra: det som betalas säger ofta vad du är skyldig.'],
    ['outsideDebt', 'Månaden ligger utanför skulden. Inget kan läggas in före skuldens första månad, och ett kort avslutas efter sitt sista saldo.'],
    ['paidOffByThen', 'Skulden är redan slutbetald den här månaden, så inget belopp kan anges. Om något ändå är kvar att betala, skriv in det som ett nytt saldo.'],
    ['cardHasEnded', 'Kortet är avslutat då. Välj en tidigare månad, eller ta upp kortet igen först.'],
    ['onlyEntry', 'Skulden behöver den här uppgiften, så den kan inte tas bort. Ändra den eller ta bort skulden.'],
    ['cardHasDebt', 'Kortet kan bara avslutas från en månad när du inte är skyldig något på det.'],
    ['endedCardWouldOwe', 'Kortet är avslutat, och något skulle bli kvar att betala på det. Ta upp kortet igen först.'],
    ['onlyCardsEnd', 'Bara ett kort kan avslutas. Andra skulder är klara när de är slutbetalda.'],
]);

it('keeps the texts and amounts of a failed change out of the log', function (string $method, string $rename, Closure $write): void {
    $debt = storedDebt();
    // The write itself fails in the database, as it would for a reason nobody foresaw.
    DB::statement("ALTER TABLE {$rename} TO renamed");
    $caught = null;

    $log = loggedDuring(function () use ($write, $debt, &$caught): void {
        try {
            $write($this->editor, $this->sam, $debt);
        } catch (QueryException $queryException) {
            $caught = $queryException;
            report($queryException);
        }
    });

    // The trace is there with its arguments, so what is missing from it was left out on purpose.
    expect($log)->toContain("DebtEditor->{$method}(Object(App\\", 'Object(SensitiveParameterValue)')
        ->not->toContain('Hemlig')
        ->not->toContain('7654321')
        ->not->toContain('77.77');

    // The formatter shows an object by its class only, another one may not: no call in our code hands on an amount.
    $arguments = collect($caught?->getTrace())
        ->filter(fn (array $frame): bool => str_starts_with($frame['class'] ?? '', 'App\\Personal\\'))
        ->flatMap(fn (array $frame): array => $frame['args'] ?? []);

    expect($arguments)->not->toBeEmpty()
        ->and($arguments->filter(fn (mixed $argument): bool => $argument instanceof Money || $argument instanceof DebtRate || $argument instanceof DebtPlan || $argument instanceof DebtDraft)->all())->toBe([]);
})->with([
    'create' => ['create', 'personal_debts RENAME COLUMN comment', fn (DebtEditor $editor, User $sam): PersonalDebt => $editor->create($sam, owedDraft(name: 'Hemligt lån', comment: 'Hemlig text'))],
    'change' => ['change', 'personal_debts RENAME COLUMN comment', fn (DebtEditor $editor, User $sam, PersonalDebt $debt) => $editor->change($debt, ['name' => 'Hemligt lån', 'comment' => 'Hemlig text'])],
    'setBalance' => ['setBalance', 'personal_debt_balances RENAME COLUMN balance_minor', fn (DebtEditor $editor, User $sam, PersonalDebt $debt): PersonalDebtBalance => $editor->setBalance($debt, owedMonth('2027-01'), Money::of(7654321, 'SEK'))],
    'setRate' => ['setRate', 'personal_debt_rates RENAME COLUMN percent', fn (DebtEditor $editor, User $sam, PersonalDebt $debt): PersonalDebtRate => $editor->setRate($debt, owedRate('2027-01', '77.77', 7654321))],
    'setPlan' => ['setPlan', 'personal_debt_plans RENAME COLUMN amount_minor', fn (DebtEditor $editor, User $sam, PersonalDebt $debt): PersonalDebtPlan => $editor->setPlan($debt, owedPlan('2027-01', 7654321), replaceLater: false)],
]);

it('marks every text and amount in the signatures as sensitive', function (string $class): void {
    $open = [];

    foreach (new ReflectionClass($class)->getMethods() as $method) {
        // Not what a model inherits from the framework.
        if (! str_starts_with((string) $method->getFileName(), app_path('Personal'))) {
            continue;
        }

        foreach ($method->getParameters() as $parameter) {
            // An id, a currency, the name of a relation or a field, or a constant is a string and tells nothing.
            if (in_array($parameter->getName(), ['id', 'loanId', 'currency', 'relation', 'field', 'twiceDivisor'], true)) {
                continue;
            }

            $type = mb_ltrim((string) $parameter->getType(), '?');

            if ((in_array($type, ['string', 'array', Money::class], true) || str_ends_with($parameter->getName(), 'Minor') || in_array($type, [DebtRate::class, DebtPlan::class, DebtDraft::class, DebtTerms::class, LoanRate::class, LoanDraft::class, CollectedDraft::class, CollectedTerms::class, CollectedForecast::class], true)) && $parameter->getAttributes(SensitiveParameter::class) === []) {
                $open[] = $method->getName().'($'.$parameter->getName().')';
            }
        }
    }

    expect($open)->toBe([]);
})->with([
    DebtEditor::class, DebtDraft::class, DebtRate::class, DebtPlan::class, DebtTerms::class, DebtMonth::class, DebtPayable::class, DebtForecast::class, DebtForecasts::class, DebtProjector::class,
    PersonalDebt::class, PersonalDebtBalance::class, PersonalDebtRate::class, PersonalDebtPlan::class,
    DebtChanges::class, DebtMoves::class, LoanEditor::class, LoanDraft::class, CollectedDraft::class, LoanRate::class, LoanTerms::class, CollectedTerms::class, CollectedForecast::class, CollectedProjector::class,
    DebtLoan::class, DebtLoanBalance::class, DebtLoanTerms::class, OlderBalance::class, OlderBalances::class, DebtHistory::class, HistoryMonth::class,
    HistoryOverview::class, HistoryLine::class, HistoryPoint::class, HistoryFigures::class, DebtHistoryView::class,
]);
