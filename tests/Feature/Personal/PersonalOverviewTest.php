<?php

declare(strict_types=1);

use App\Categories\CategoryEditor;
use App\Categories\DefaultCategories;
use App\Costs\ContributionKind;
use App\Costs\CostItem;
use App\Costs\CostItemVersion;
use App\Costs\CostMonth;
use App\Costs\LineConverter;
use App\Costs\MonthCloser;
use App\Costs\MonthEditor;
use App\Costs\MonthOpener;
use App\Households\MemberRole;
use App\Ledger\EntryKind;
use App\Ledger\EntryRecorder;
use App\Ledger\LedgerEntry;
use App\Models\User;
use App\Money\Money;
use App\Personal\Debts\DebtKind;
use App\Personal\Debts\LoanEditor;
use App\Personal\Debts\PaymentWay;
use App\Personal\Debts\PersonalDebt;
use App\Personal\Expenses\ExpenseEditor;
use App\Personal\Expenses\PersonalExpense;
use App\Personal\Overview\Missing;
use App\Personal\Overview\OverviewEntry;
use App\Personal\Overview\OverviewMonth;
use App\Personal\Overview\OverviewRow;
use App\Personal\Overview\PersonalOverview;
use App\Personal\PaymentDirection;
use App\Personal\PersonalMonth;
use App\Personal\PersonalMonthEditor;
use App\Personal\PersonalPayment;
use App\Utilities\UtilityReading;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Tests\Support\OverviewRule;
use Tests\Support\PersonalHome;
use Tests\Support\SpendingHome;

beforeEach(function (): void {
    $this->travelTo('2026-12-17 10:00:00');

    $this->home = SpendingHome::make();
    $this->sam = $this->home->sam;
    $this->alex = $this->home->alex;
    $this->months = resolve(PersonalMonthEditor::class);

    DefaultCategories::seed($this->home->household);
    $this->categories = $this->home->household->categories()->pluck('id', 'name')->all();
    CostItem::query()->update(['category_id' => $this->categories['Boende']]);
});

function overviewMonth(User $owner, string $month = '2026-12'): OverviewMonth
{
    return array_last(OverviewRule::read($owner, $month)->months);
}

/**
 * The amounts of a month's rows, by the name of the category or the kind of the row.
 *
 * @return array<string, int>
 */
function overviewRows(OverviewMonth $month): array
{
    $names = test()->home->household->categories()->pluck('name', 'id')->all();
    $rows = [];

    foreach ($month->rows as $row) {
        $rows[$row->categoryId === null ? $row->kind->value : $names[$row->categoryId]] = $row->amount->minor;
    }

    return $rows;
}

/**
 * The terms of the explanation that are not zero.
 *
 * @return array<string, int>
 */
function overviewTerms(OverviewMonth $month): array
{
    return array_filter(array_map(fn (Money $money): int => $money->minor, get_object_vars($month->explanation)));
}

/**
 * @return array<string, list<Missing>> by month, those that lack something
 */
function overviewMissing(PersonalOverview $overview): array
{
    $missing = [];

    foreach ($overview->months as $month) {
        $missing[$month->month->format('Y-m')] = $month->missing;
    }

    return array_filter($missing);
}

function inCategory(PersonalExpense|PersonalPayment|PersonalDebt|CostItem $thing, string $category): void
{
    $thing->forceFill(['category_id' => test()->categories[$category]])->save();
}

function exampleWithCategories(): void
{
    test()->home->withExample();
    inCategory(PersonalExpense::query()->where('description', 'Veckohandling')->sole(), 'Mat');
    inCategory(PersonalExpense::query()->where('description', 'Bio')->sole(), 'Nöjen');
    inCategory(PersonalPayment::query()->sole(), 'Abonnemang');
}

/** Sets what was paid on a debt in an open month. */
function payOverviewDebt(PersonalDebt $debt, string $month, int $minor): void
{
    $line = test()->home->open($month)->lines()->where('personal_debt_id', $debt->id)->sole();
    test()->months->setLine($line, Money::of($minor, $debt->currency), null);
}

/** Lets a person be someone who started long ago, without anything in those months. */
function startedIn(User $owner, string $month): PersonalMonth
{
    return PersonalMonth::factory()->for($owner)->create(['month' => $month.'-01']);
}

it('gives the example to the öre, for both', function (bool $byCard, string $state): void {
    exampleWithCategories();
    startedIn($this->alex, '2026-12');
    $this->home->entry($this->sam, card: $byCard ? $this->home->card() : null, categoryId: $this->categories['Mat']);

    if ($state === 'planned') {
        startedIn($this->sam, '2026-11');
    } else {
        $state === 'open' ? $this->home->open() : $this->home->close();
    }

    $sam = overviewMonth($this->sam);
    expect(overviewRows($sam))->toBe(['Boende' => 600000, 'Mat' => 350000, 'Skulder' => 100000, 'Nöjen' => 85000, 'Abonnemang' => 64000])
        ->and($sam->total)->toEqual(Money::of(1199000, 'SEK'))
        ->and([$sam->running, $sam->incomplete, $sam->withoutFigure])->toBe([true, false, []])
        ->and(overviewTerms($sam))->toBe($byCard ? ['out' => 1169000, 'laidOut' => 30000, 'cardPurchases' => 60000] : ['out' => 1229000, 'laidOut' => 30000]);

    $alex = overviewMonth($this->alex);
    expect(overviewRows($alex))->toBe(['Boende' => 600000, 'Mat' => 30000])
        ->and(overviewTerms($alex))->toBe(['out' => 600000, 'shareOfOthers' => 30000]);
})->with(['by account' => false, 'by card' => true])->with(['planned', 'open', 'closed']);

it('gives someone else the dinner alone', function (): void {
    CostItem::query()->delete();
    startedIn($this->alex, '2026-12');
    $this->home->entry($this->sam, categoryId: $this->categories['Mat']);

    expect(overviewRows(overviewMonth($this->alex)))->toBe(['Mat' => 30000])
        ->and(overviewTerms(overviewMonth($this->alex)))->toBe(['shareOfOthers' => 30000]);
});

it('says of each amount where it comes from', function (): void {
    startedIn($this->sam, '2026-11');
    $payment = PersonalHome::payment($this->sam, 'Gym', 30000);
    PersonalHome::payment($this->sam, 'Bidrag', 5000, direction: PaymentDirection::In);
    $loan = PersonalHome::debt($this->sam);
    $expense = $this->home->expense(1000, '2026-12-20');
    $entry = $this->home->entry($this->alex);
    $entries = function (): array {
        $rows = array_merge(...array_map(fn (OverviewRow $row): array => $row->entries, overviewMonth($this->sam)->rows));

        return array_map(fn (OverviewEntry $entry): array => [$entry->source, $entry->id, $entry->name, $entry->day?->toDateString(), $entry->amount->minor, $entry->calculated], $rows);
    };
    $rent = CostItem::query()->sole()->name;

    expect($entries())->toEqualCanonicalizing([
        ['household', null, $rent, null, 600000, true],
        ['payment', $payment->id, 'Gym', null, 30000, true],
        ['debt', $loan->id, 'Privatlån', null, 100000, true],
        ['expense', $expense->id, 'Bio', '2026-12-20', 1000, false],
        ['ledger', $entry->id, 'Middag', '2026-12-12', 30000, false],
    ]);

    // Opened, nothing is calculated any more, and there can be lines of the month alone.
    resolve(MonthOpener::class)->open($this->home->household->refresh(), PersonalHome::month('2026-12'));
    $line = $this->months->addLine($this->home->open(), 'Present', PaymentDirection::Out, Money::of(200, 'SEK'), null, $this->categories['Övrigt']);
    expect(array_column($entries(), 5))->toBe(array_fill(0, 6, false))
        ->and($entries())->toContain(['line', $line->id, 'Present', null, 200, false]);
});

it('counts the purchases on a card once', function (): void {
    $card = $this->home->card();
    $this->home->open();
    inCategory($this->home->expense(200000, '2026-12-05', card: $card), 'Kläder');
    // The purchase is in a closed month before there is a bill.
    $this->home->close();
    $this->travelTo('2027-02-17 10:00:00');
    payOverviewDebt($card, '2027-01', 150000);
    payOverviewDebt($card, '2027-02', 150000);

    [$december, $january, $february] = array_slice(OverviewRule::read($this->sam, '2027-02')->months, -3);

    expect(overviewRows($december))->toBe(['Boende' => 600000, 'Kläder' => 200000])
        ->and(overviewTerms($december))->toBe(['out' => 600000, 'cardPurchases' => 200000])
        ->and(overviewRows($january))->toBe(['Boende' => 600000])
        ->and(overviewTerms($january))->toBe(['out' => 750000, 'billsLeftOut' => 150000])
        ->and(overviewRows($february))->toBe(['Boende' => 600000, 'Skulder' => 100000])
        ->and(overviewTerms($february))->toBe(['out' => 750000, 'billsLeftOut' => 50000]);

    $bill = array_find($february->rows, fn (OverviewRow $row): bool => $row->categoryId === $this->categories['Skulder'])->entries[0];
    expect([$bill->amount->minor, $bill->covered?->minor])->toBe([100000, 50000]);

    // The purchase is long before the months that are shown.
    $this->travelTo('2028-02-17 10:00:00');
    payOverviewDebt($card, '2028-02', 150000);
    expect(overviewTerms(overviewMonth($this->sam, '2028-02')))->toBe(['out' => 750000]);
});

it('goes by every payment since the first purchase, and by each card alone', function (): void {
    [$old, $other] = [$this->home->card(), $this->home->card(name: 'Annat kort')];
    startedIn($this->sam, '2026-01');
    $this->travelTo('2027-12-17 10:00:00');
    // 1 000 in January 2026, paid by 400 in March 2026 and 800 in June 2027.
    $this->home->expense(100000, '2026-01-05', card: $old);
    $this->home->entry($this->sam, 60000, '2027-05-12', card: $other);
    payOverviewDebt($old, '2026-03', 40000);
    payOverviewDebt($old, '2027-06', 80000);
    payOverviewDebt($other, '2027-06', 50000);

    $june = OverviewRule::read($this->sam, '2027-12')->months[5];

    expect(overviewTerms($june))->toBe(['out' => 730000, 'billsLeftOut' => 110000])
        ->and(overviewRows($june))->toBe(['Boende' => 600000, 'Skulder' => 20000]);
});

it('lets the purchases on a card follow it into collected loans', function (): void {
    $card = $this->home->card();
    $this->home->open();
    inCategory($this->home->expense(200000, '2026-12-05', card: $card), 'Kläder');
    $this->travelTo('2027-02-17 10:00:00');
    payOverviewDebt($card, '2027-01', 150000);
    $collected = PersonalHome::collected($this->sam, [PersonalHome::loan(cameWithMove: true)], from: '2027-02', moves: [$card]);
    payOverviewDebt($collected, '2027-02', 150000);

    $months = OverviewRule::read($this->sam, '2027-03')->months;
    [$december, $january, $february, $march] = array_slice($months, -4);

    expect(overviewRows($december))->toBe(['Boende' => 600000, 'Kläder' => 200000])
        ->and(overviewRows($january))->toBe(['Boende' => 600000])
        ->and(overviewTerms($january))->toBe(['out' => 750000, 'billsLeftOut' => 150000])
        ->and(overviewRows($february))->toBe(['Boende' => 600000, 'Skulder' => 100000])
        ->and(overviewTerms($february))->toBe(['out' => 750000, 'billsLeftOut' => 50000])
        ->and(overviewRows($march))->toBe(['Boende' => 600000, 'Skulder' => 180000]);

    $payment = array_find($february->rows, fn (OverviewRow $row): bool => $row->categoryId === $this->categories['Skulder'])->entries[0];
    expect([$payment->id, $payment->amount->minor, $payment->covered?->minor])->toBe([$collected->id, 100000, 50000]);
});

it('adds up what waits on two cards that move into one debt', function (): void {
    [$one, $other] = [$this->home->card(), $this->home->card(name: 'Annat kort')];
    $this->home->open();
    $this->home->expense(200000, '2026-12-05', card: $one);
    $this->travelTo('2027-03-17 10:00:00');
    // There before the cards moved: what is paid on it then covers none of their purchases.
    $collected = PersonalHome::collected($this->sam, from: '2027-01');
    payOverviewDebt($one, '2027-01', 150000);
    payOverviewDebt($collected, '2027-01', 180000);
    $this->home->entry($this->sam, 190000, '2027-01-12', card: $other);
    resolve(LoanEditor::class)->add($collected, PersonalHome::month('2027-02'), [PersonalHome::loan('Lån C', cameWithMove: true)], [$one, $other]);
    payOverviewDebt($collected, '2027-02', 180000);
    payOverviewDebt($collected, '2027-03', 180000);

    [$january, $february, $march] = array_slice(OverviewRule::read($this->sam, '2027-03')->months, -3);

    // 500 and 1 900 wait: 1 800 of it is covered in February, and 600 in March.
    expect(overviewTerms($january)['billsLeftOut'])->toBe(150000)
        ->and(overviewRows($january)['Skulder'])->toBe(180000)
        ->and(overviewTerms($february)['billsLeftOut'])->toBe(180000)
        ->and(overviewRows($february))->not->toHaveKey('Skulder')
        ->and(overviewTerms($march)['billsLeftOut'])->toBe(60000)
        ->and(overviewRows($march)['Skulder'])->toBe(120000);
});

it('does not know what a moved card leaves waiting when a payment before the move is unknown', function (int $january, array $expected): void {
    Http::fake(['*' => Http::response('', 404)]);

    foreach (['2026-12-05', '2027-02-01', '2027-03-01', '2027-04-01'] as $day) {
        PersonalHome::euro($day, '10');
    }

    $card = PersonalHome::debt($this->sam, 'Kortet', DebtKind::Card, 0, '2026-01', PersonalHome::plan('2026-01', 0, way: PaymentWay::Full), currency: 'EUR');
    startedIn($this->sam, '2026-12');
    $this->home->expense(1500, '2026-12-05', currency: 'EUR', card: $card);
    $this->travelTo('2027-04-17 10:00:00');
    payOverviewDebt($card, '2027-01', $january);
    $collected = PersonalHome::collected($this->sam, [PersonalHome::loan(currency: 'EUR', cameWithMove: true)], from: '2027-02', currency: 'EUR', moves: [$card]);

    foreach (['2027-02', '2027-03', '2027-04'] as $month) {
        payOverviewDebt($collected, $month, 1000);
    }

    $overview = OverviewRule::read($this->sam, '2027-04');
    expect(array_filter(overviewMissing($overview), fn (array $missing): bool => $missing !== [Missing::BeforeStart]))->toBe($expected)
        // Whatever January was, 150 is covered by then.
        ->and(overviewTerms(array_last($overview->months)))->toBe(['out' => 610000]);
})->with([
    'a rate is missing' => [500, ['2027-01' => [Missing::Rate], '2027-02' => [Missing::Rate], '2027-03' => [Missing::Rate]]],
    'nothing was paid, which needs no rate' => [0, []],
]);

it('asks once for all moves', function (): void {
    $this->home->open();
    $moves = function (): array {
        DB::flushQueryLog();
        DB::enableQueryLog();
        OverviewRule::read($this->sam);
        DB::disableQueryLog();

        return [count(DB::getQueryLog()), count(array_filter(array_column(DB::getQueryLog(), 'query'), fn (string $sql): bool => str_contains($sql, '"moved_to_id" is not null')))];
    };
    PersonalHome::collected($this->sam, [PersonalHome::loan(cameWithMove: true)], from: '2026-12', moves: [$this->home->card()]);
    $one = $moves();
    PersonalHome::collected($this->sam, [PersonalHome::loan(cameWithMove: true)], from: '2026-12', moves: [$this->home->card(), $this->home->card()]);

    expect($one[1])->toBe(1)->and($moves())->toBe($one);
});

it('makes nothing of loans and repayments', function (): void {
    startedIn($this->sam, '2026-12');
    startedIn($this->alex, '2026-12');
    $this->home->entry($this->sam, 100000, '2026-12-05', EntryKind::Debt);
    $this->home->entry($this->alex, 40000, '2026-12-28', EntryKind::Payment);

    foreach ([[$this->sam, 100000], [$this->alex, 40000]] as [$member, $out]) {
        expect(overviewRows(overviewMonth($member)))->toBe(['Boende' => 600000])
            ->and(overviewTerms(overviewMonth($member)))->toBe(['out' => 600000 + $out, 'lentAndRepaid' => $out]);
    }
});

it('shows what is written down before the first month, and never a total', function (): void {
    PersonalHome::payment($this->sam, 'Gym', 30000);
    $this->home->expense(1000, '2026-10-05');
    $this->home->entry($this->alex, 60000, '2026-10-12', categoryId: $this->categories['Mat']);
    $this->home->entry($this->alex, 500, '2026-10-12', EntryKind::Payment);

    $overview = OverviewRule::read($this->sam);
    expect(overviewMissing($overview))->toHaveCount(12)
        ->and(overviewRows($overview->months[9]))->toBe(['Mat' => 30000, 'uncategorised' => 1000])
        ->and(overviewRows($overview->months[11]))->toBe([]);

    startedIn($this->sam, '2026-11');
    $overview = OverviewRule::read($this->sam);
    expect(array_keys(overviewMissing($overview)))->toBe(['2026-01', '2026-02', '2026-03', '2026-04', '2026-05', '2026-06', '2026-07', '2026-08', '2026-09', '2026-10'])
        ->and(array_unique(array_merge(...array_values(overviewMissing($overview))), SORT_REGULAR))->toBe([Missing::BeforeStart])
        ->and(overviewRows($overview->months[9]))->toBe(['Mat' => 30000, 'uncategorised' => 1000]);
});

it('leaves out the total of the one month the household lacks a payer in', function (): void {
    startedIn($this->sam, '2026-01');

    foreach (range(1, 12) as $month) {
        if ($month !== 7) {
            resolve(MonthOpener::class)->open($this->home->household->refresh(), PersonalHome::month(sprintf('2026-%02d', $month)));
        }
    }

    $this->home->household->update(['payer_id' => null]);
    $this->home->expense(1000, '2026-07-05');

    $overview = OverviewRule::read($this->sam);

    expect(overviewMissing($overview))->toBe(['2026-07' => [Missing::Household]])
        ->and(overviewRows($overview->months[6]))->toBe(['uncategorised' => 1000])
        ->and(array_map(fn (OverviewMonth $month): ?int => $month->total?->minor, $overview->months))->toBe([...array_fill(0, 6, 600000), null, ...array_fill(0, 5, 600000)]);
});

it('has the household as one row when the shares are not known, or not to be seen', function (Closure $arrange, int $expected, bool $unknown): void {
    startedIn($this->alex, '2026-12');
    $month = resolve(MonthOpener::class)->open($this->home->household->refresh(), PersonalHome::month('2026-12'));
    $arrange($this->alex, $month);

    $overview = overviewMonth($this->alex);
    expect(overviewRows($overview))->toBe(['household' => $expected])
        ->and($overview->sharesUnknown)->toBe($unknown)
        ->and($overview->total?->minor)->toBe($expected)
        ->and($overview->rows[0]->entries[0]->name)->toBe('The household');
})->with([
    'a rate is missing and the transfer is set by hand' => [function (User $alex, CostMonth $month): void {
        resolve(MonthEditor::class)->update($month, $alex, ['override' => ['amount_minor' => 500000, 'reason' => 'Agreed']]);
        $month->lines()->sole()->update(['base_minor' => null]);
    }, 500000, true],
    'a contributor' => [fn (User $alex) => $alex->forceFill(['role' => MemberRole::Contributor])->save(), 600000, false],
    'a fixed amount' => [fn (User $alex, CostMonth $month) => $month->participants()->sole()->update(['kind' => ContributionKind::Fixed, 'fixed_minor' => 150000]), 150000, false],
]);

it('shows what is not in the shares as a row of its own', function (): void {
    startedIn($this->alex, '2026-12');
    startedIn($this->sam, '2026-12');
    $month = resolve(MonthOpener::class)->open($this->home->household->refresh(), PersonalHome::month('2026-12'));
    resolve(MonthEditor::class)->update($month, $this->alex, ['override' => ['amount_minor' => 550000, 'reason' => 'Agreed']]);

    expect(overviewRows(overviewMonth($this->alex)))->toBe(['Boende' => 600000, 'adjustment' => -50000])
        ->and(overviewRows(overviewMonth($this->sam)))->toBe(['Boende' => 600000, 'adjustment' => 50000]);
});

it('keeps the total when a cost has no figure yet, and names it', function (bool $closed): void {
    $power = CostItem::factory()->electricity()->for($this->home->household)->for(CostItem::query()->sole()->group, 'group')->create(['name' => 'El']);
    CostItemVersion::factory()->for($power, 'item')->create(['amount_minor' => null, 'valid_from' => '2026-01-01']);
    startedIn($this->sam, '2026-11');
    startedIn($this->alex, '2026-11');
    $this->alex->forceFill(['role' => MemberRole::Contributor])->save();

    if ($closed) {
        $this->home->close();
    }

    $sam = overviewMonth($this->sam);
    expect([$sam->incomplete, $sam->withoutFigure, $sam->total?->minor])->toBe([true, ['El'], 600000])
        ->and(overviewRows($sam))->toBe(['Boende' => 600000]);

    $alex = overviewMonth($this->alex);
    expect([$alex->incomplete, $alex->withoutFigure, $alex->total?->minor])->toBe([true, [], 600000]);

    // With a reading there is a figure.
    UtilityReading::factory()->for($power, 'item')->create(['month' => '2026-12-01']);
    $sam = overviewMonth($this->sam);
    expect([$sam->incomplete, $sam->withoutFigure])->toBe([false, []])
        ->and($sam->total?->minor)->toBeGreaterThan(600000);
})->with(['open' => false, 'closed' => true]);

it('says that a cost has no figure to everyone who shares it, whatever settles the transfer', function (string $state): void {
    $power = CostItem::factory()->electricity()->for($this->home->household)->for(CostItem::query()->sole()->group, 'group')->create(['name' => 'El']);
    CostItemVersion::factory()->for($power, 'item')->create(['amount_minor' => null, 'valid_from' => '2026-01-01']);
    startedIn($this->sam, '2026-12');
    startedIn($this->alex, '2026-12');
    $month = resolve(MonthOpener::class)->open($this->home->household->refresh(), PersonalHome::month('2026-12'));

    if ($state === 'set by hand') {
        resolve(MonthEditor::class)->update($month, $this->alex, ['override' => ['amount_minor' => 500000, 'reason' => 'Agreed']]);
    } elseif ($state === 'closed') {
        resolve(MonthCloser::class)->close($month, $this->sam);
    }

    foreach ([$this->sam, $this->alex] as $manager) {
        $overview = overviewMonth($manager);
        expect([$overview->incomplete, $overview->withoutFigure])->toBe([true, ['El']], $manager->name);
    }

    expect($overview->total?->minor)->toBe($state === 'set by hand' ? 500000 : 600000);
})->with(['open', 'closed', 'set by hand']);

it('asks once for a rate when the source is out, and not once a month', function (Closure $answer, int $requests): void {
    Sleep::fake();
    $asked = 0;
    Http::fake(function () use ($answer, &$asked): mixed {
        $asked++;

        return $answer();
    });
    PersonalHome::payment($this->sam, 'Musik', 1000, '2026-01', currency: 'EUR');
    PersonalHome::euro('2026-11-01', '10');
    startedIn($this->sam, '2026-01');

    $overview = PersonalOverview::of($this->sam, PersonalHome::month('2026-12'));
    // The source is asked for one rate, and tries it as often as it always does. A rate that is stored is used all the same.
    expect($asked)->toBe($requests)
        // January was opened before the payment, and has no line of it.
        ->and(array_keys(overviewMissing($overview)))->toBe(array_map(fn (int $month): string => sprintf('2026-%02d', $month), [...range(2, 10), 12]))
        ->and(array_unique(array_merge(...array_values(overviewMissing($overview))), SORT_REGULAR))->toBe([Missing::Rate]);
})->with([
    'no connection' => [fn (): never => throw new ConnectionException('Timed out'), 3],
    'a server error' => [fn () => Http::response('', 503), 3],
    // An answer for one day says nothing of the others.
    'no such rate' => [fn () => Http::response('', 404), 11],
]);

it('lacks a total where a rate is missing, and in the later months it can matter for', function (int $purchase, int $january, array $expected): void {
    Http::fake(['*' => Http::response('', 404)]);
    PersonalHome::euro('2027-02-01', '10');
    PersonalHome::euro('2027-03-01', '10');
    PersonalHome::euro('2026-12-05', '10');
    $card = PersonalHome::debt($this->sam, 'Kortet', DebtKind::Card, 0, '2026-01', PersonalHome::plan('2026-01', 0, way: PaymentWay::Full), currency: 'EUR');
    startedIn($this->sam, '2026-12');
    $this->home->expense($purchase, '2026-12-05', currency: 'EUR', card: $card);
    $this->travelTo('2027-03-17 10:00:00');
    payOverviewDebt($card, '2027-01', $january);
    payOverviewDebt($card, '2027-02', 1000);
    payOverviewDebt($card, '2027-03', 1000);

    expect(array_filter(overviewMissing(OverviewRule::read($this->sam, '2027-03')), fn (array $missing): bool => $missing !== [Missing::BeforeStart]))->toBe($expected);
})->with([
    // Nothing is known of January's payment, so nobody can tell how much of the purchase waits after it.
    'a purchase waits' => [1500, 5000, ['2027-01' => [Missing::Rate], '2027-02' => [Missing::Rate], '2027-03' => [Missing::Rate]]],
    'nothing was paid, which needs no rate' => [1500, 0, []],
]);

it('knows the bill when a missing payment cannot have changed what waits', function (): void {
    Http::fake(['*' => Http::response('', 404)]);
    PersonalHome::euro('2027-02-01', '10');
    PersonalHome::euro('2027-02-05', '10');
    $card = PersonalHome::debt($this->sam, 'Kortet', DebtKind::Card, 0, '2026-01', PersonalHome::plan('2026-01', 0, way: PaymentWay::Full), currency: 'EUR');
    startedIn($this->sam, '2026-12');
    $this->travelTo('2027-03-17 10:00:00');
    PersonalHome::euro('2027-03-01', '10');
    // The purchase is made after the payment that lacks its rate.
    $this->home->expense(1500, '2027-02-05', currency: 'EUR', card: $card);
    payOverviewDebt($card, '2027-01', 5000);
    payOverviewDebt($card, '2027-02', 1000);
    payOverviewDebt($card, '2027-03', 1000);

    $overview = OverviewRule::read($this->sam, '2027-03');
    expect(array_filter(overviewMissing($overview), fn (array $missing): bool => $missing !== [Missing::BeforeStart]))->toBe(['2027-01' => [Missing::Rate]])
        ->and(overviewTerms($overview->months[10]))->toBe(['out' => 610000, 'cardPurchases' => 15000])
        ->and(overviewTerms($overview->months[11]))->toBe(['out' => 610000, 'billsLeftOut' => 10000]);
});

it('does not ask for the rate of money that comes in', function (): void {
    Http::fake(['*' => Http::response('', 404)]);
    PersonalHome::payment($this->sam, 'Bidrag', 1000, currency: 'EUR', direction: PaymentDirection::In);
    startedIn($this->sam, '2026-11');

    expect(overviewMonth($this->sam)->total?->minor)->toBe(600000);
});

it('lacks a total for a debt that has outgrown what can be counted', function (): void {
    startedIn($this->sam, '2026-12');
    PersonalHome::debt($this->sam, balance: LineConverter::MAX_BASE_MINOR, plan: PersonalHome::plan(minor: 100));

    $overview = OverviewRule::read($this->sam, '2027-01');
    expect($overview->months[10]->missing)->toBe([])
        ->and($overview->months[11]->missing)->toBe([Missing::Debt]);
});

it('moves earlier rows and no total when a category changes', function (): void {
    exampleWithCategories();
    $this->home->close();
    $total = overviewMonth($this->sam)->total?->minor;
    $category = $this->home->household->categories()->findOrFail($this->categories['Abonnemang']);

    resolve(CategoryEditor::class)->rename($category, 'Tjänster');
    expect(overviewRows(overviewMonth($this->sam)))->toMatchArray(['Tjänster' => 64000, 'Nöjen' => 85000]);

    resolve(CategoryEditor::class)->remove($category);
    expect(overviewRows(overviewMonth($this->sam)))->toMatchArray(['Tjänster' => 64000]);

    inCategory(PersonalPayment::query()->sole(), 'Nöjen');
    resolve(ExpenseEditor::class)->change(PersonalExpense::query()->where('description', 'Bio')->sole(), ['category_id' => null]);
    expect(overviewRows(overviewMonth($this->sam)))->toBe(['Boende' => 600000, 'Mat' => 320000, 'Skulder' => 100000, 'Nöjen' => 64000, 'uncategorised' => 85000])
        ->and(overviewMonth($this->sam)->total?->minor)->toBe($total);
});

it('never changes what left a closed month, and tells what changed since', function (Closure $change, int $changed, int $total): void {
    $household = resolve(MonthOpener::class)->open($this->home->household->refresh(), PersonalHome::month('2026-12'));
    $this->home->expense(1000);
    $dinner = $this->home->entry($this->sam);
    $lent = $this->home->entry($this->sam, 5000, kind: EntryKind::Debt);
    $this->home->close();
    $closed = overviewMonth($this->sam);
    expect($closed->explanation?->out->minor)->toBe(666000)->and($closed->explanation?->changed->minor)->toBe(0);

    $change($this->home, $dinner, $lent, $household);

    $after = overviewMonth($this->sam);
    expect($after->explanation?->out->minor)->toBe(666000)
        ->and($after->explanation?->changed->minor)->toBe($changed)
        ->and($after->total?->minor)->toBe($total);
})->with([
    'an expense added' => [fn (SpendingHome $home): LedgerEntry => $home->entry($home->sam, 2000), 2000, 632000],
    'an expense of the other added' => [fn (SpendingHome $home): LedgerEntry => $home->entry($home->alex, 2000), 0, 632000],
    'another payer' => [fn (SpendingHome $home, $dinner) => resolve(EntryRecorder::class)->replace($dinner, $home->alex, $home->input($home->alex)), -60000, 631000],
    'money lent' => [fn (SpendingHome $home): LedgerEntry => $home->entry($home->sam, 700, kind: EntryKind::Debt), 700, 631000],
    'money received' => [fn (SpendingHome $home): LedgerEntry => $home->entry($home->alex, 50000, kind: EntryKind::Payment), 0, 631000],
    'a loan deleted' => [fn (SpendingHome $home, $dinner, $lent) => $lent->delete(), -5000, 631000],
    'both at once' => [function (SpendingHome $home): void {
        $home->entry($home->sam, 50000, kind: EntryKind::Debt);
        $home->entry($home->alex, 50000, kind: EntryKind::Payment);
    }, 50000, 631000],
    'the household' => [fn (SpendingHome $home, $dinner, $lent, CostMonth $month) => resolve(MonthEditor::class)->update($month, $home->alex, ['override' => ['amount_minor' => 550000, 'reason' => 'Agreed']]), 50000, 681000],
]);

it('tells money that went out before the closing from money after it', function (bool $before): void {
    $moves = function (): void {
        $this->home->entry($this->sam, 50000, '2026-12-05', EntryKind::Debt);
        $this->home->entry($this->alex, 50000, '2026-12-06', EntryKind::Payment);
    };

    if ($before) {
        $moves();
    }

    $this->home->close();

    if (! $before) {
        $moves();
    }

    expect(overviewTerms(overviewMonth($this->sam)))->toBe($before ? ['out' => 650000, 'lentAndRepaid' => 50000] : ['out' => 600000, 'lentAndRepaid' => 50000, 'changed' => 50000]);
})->with(['before' => true, 'after' => false]);

it('leaves the ledger out of a month opened before the upgrade', function (bool $closed): void {
    $month = $closed ? $this->home->close() : $this->home->open();
    DB::table('personal_months')->where('id', $month->id)->update(['counts_ledger' => false, ...($closed ? ['expenses_minor' => null, 'moves_minor' => null, 'moves_out_minor' => null] : [])]);
    $this->home->entry($this->sam);
    $this->home->entry($this->sam, 500, kind: EntryKind::Payment);

    expect(overviewTerms(overviewMonth($this->sam)))->toBe(['out' => 600000]);
})->with(['open' => false, 'closed' => true]);

it('counts the whole bill for a dinner that is in no category, from before the upgrade', function (): void {
    $card = $this->home->card();
    DB::table('personal_months')->where('id', $this->home->open()->id)->update(['counts_ledger' => false]);
    $this->home->entry($this->sam, card: $card);
    $this->travelTo('2027-01-17 10:00:00');
    payOverviewDebt($card, '2027-01', 60000);

    expect(overviewRows(overviewMonth($this->sam, '2027-01')))->toBe(['Boende' => 600000, 'Skulder' => 60000]);
});

it('asks as many queries for 12 months of data as for 1, and writes nothing', function (): void {
    $card = $this->home->card();
    PersonalHome::payment($this->sam, 'Musik', 1000, currency: 'EUR');
    PersonalHome::debt($this->sam, from: '2026-01');
    PersonalHome::euro('2026-12-17', '10');

    $fill = function (string $month) use ($card): void {
        PersonalHome::euro($month.'-01', '10');
        resolve(MonthOpener::class)->open($this->home->household->refresh(), PersonalHome::month($month));
        $this->home->expense(1000, $month.'-05', card: $card);
        $this->home->entry($this->sam, day: $month.'-12', card: $card);
        $this->home->entry($this->alex, day: $month.'-12', kind: EntryKind::Debt);
        $this->home->open($month);
    };
    $queries = function (): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        PersonalOverview::of(User::query()->findOrFail($this->sam->id), PersonalHome::month('2026-12'));
        DB::disableQueryLog();

        foreach (array_column(DB::getQueryLog(), 'query') as $sql) {
            expect($sql)->toStartWith('select')->not->toContain('for update')
                ->not->toContain('for share')
                ->not->toContain('for no key update');
        }

        return count(DB::getQueryLog());
    };

    $fill('2026-12');
    $one = $queries();
    startedIn($this->sam, '2025-12');

    foreach (range(1, 11) as $month) {
        $fill(sprintf('2026-%02d', $month));
    }

    expect($queries())->toBe($one);
    OverviewRule::read($this->sam);
});
