<?php

declare(strict_types=1);

use App\Categories\Category;
use App\Costs\CostItem;
use App\Costs\MonthCloser;
use App\Costs\MonthOpener;
use App\Costs\MonthStatus;
use App\Ledger\EntryKind;
use App\Ledger\EntryRecorder;
use App\Ledger\LedgerEntry;
use App\Models\User;
use App\Personal\Debts\PersonalDebt;
use App\Personal\Exceptions\PersonalChangeRefused;
use App\Personal\Expenses\PersonalExpense;
use App\Personal\PaymentDirection;
use App\Personal\PaymentInterval;
use App\Personal\PaySource;
use App\Personal\PersonalMonth;
use App\Personal\PersonalMonthEditor;
use App\Personal\PersonalMonths;
use App\Personal\PersonalMonthView;
use App\Personal\PersonalPayment;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\Support\PersonalHome;
use Tests\Support\SpendingHome;

beforeEach(function (): void {
    $this->travelTo('2026-12-17 10:00:00');

    $this->home = SpendingHome::make();
    $this->sam = $this->home->sam;
    $this->alex = $this->home->alex;
    $this->months = resolve(PersonalMonthEditor::class);
});

/**
 * What is left for Sam and for Alex, and the same with the yearly payments spread.
 *
 * @return array{int|null, int|null, int|null, int|null}
 */
function leftOfBoth(string $month = '2026-12'): array
{
    [$sam, $alex] = [test()->home->month(test()->sam, $month), test()->home->month(test()->alex, $month)];

    return [$sam->left?->minor, $alex->left?->minor, $sam->spread?->minor, $alex->spread?->minor];
}

/**
 * Left, expenses, moves, upcoming, on a card and what the ledger changed since the closing.
 *
 * @return array{int|null, int|null, int|null, int, int, int|null}
 */
function countedIn(PersonalMonthView $view): array
{
    return [$view->left?->minor, $view->expenses?->minor, $view->moves?->minor, $view->upcoming->minor, $view->onCard->minor, $view->ledgerChange?->minor];
}

/** A month as one that was opened before the upgrade is stored. */
function openedBeforeUpgrade(PersonalMonth $month): PersonalMonth
{
    DB::table('personal_months')->where('id', $month->id)->update(['counts_ledger' => false]);

    return $month->refresh();
}

function refusalOf(Closure $change): ?string
{
    try {
        $change();
    } catch (PersonalChangeRefused $personalChangeRefused) {
        return $personalChangeRefused->getMessage();
    }

    return null;
}

it('counts the example, in a month that is planned, open and closed', function (bool $byCard): void {
    $this->home->withExample();
    $this->home->entry($this->sam, card: $byCard ? $this->home->card() : null);
    // 25 000 - 6 000 - 640 - 1 000 - 3 200 - 850, and the dinner of 600 when no card paid it.
    $expected = $byCard ? [1331000, 405000, 0, 0, 60000, null] : [1271000, 465000, 0, 0, 0, null];

    expect(countedIn($this->home->month()))->toBe($expected)
        ->and(countedIn($this->home->month($this->alex)))->toBe([1400000, 0, 0, 0, 0, null]);

    $this->home->open();
    expect(countedIn($this->home->month()))->toBe($expected);
    $this->home->close();
    expect(countedIn($this->home->month()))->toBe($expected);
})->with(['by account' => false, 'by card' => true]);

it('counts the repayment in the month it is made', function (): void {
    $this->home->withExample();
    $this->home->entry($this->sam);
    [$sam, $alex] = leftOfBoth('2027-01');
    $december = leftOfBoth();

    $this->home->entry($this->alex, 30000, '2027-01-05', EntryKind::Payment);

    expect(array_slice(leftOfBoth('2027-01'), 0, 2))->toBe([$sam + 30000, $alex - 30000])
        ->and(leftOfBoth())->toBe($december)
        ->and($this->home->month(month: '2027-01')->moves?->minor)->toBe(30000)
        ->and($this->home->month($this->alex, '2027-01')->moves?->minor)->toBe(-30000);
});

it('makes nothing of a loan and its repayment, in one month or two', function (string $repaid, array $months): void {
    $sum = fn (): array => array_map(fn (int $who): int => array_sum(array_map(fn (string $month): int => (int) leftOfBoth($month)[$who], $months)), [0, 1, 2, 3]);
    $before = $sum();

    $this->home->entry($this->sam, 100000, '2026-12-05', EntryKind::Debt);
    expect($sum())->toBe([$before[0] - 100000, $before[1] + 100000, $before[2] - 100000, $before[3] + 100000]);

    $this->home->entry($this->alex, 100000, $repaid, EntryKind::Payment);
    expect($sum())->toBe($before);
})->with([
    'one' => ['2026-12-28', ['2026-12']],
    'two' => ['2027-01-05', ['2026-12', '2027-01']],
]);

it('counts each kind of money as the design says', function (Closure $spend, int $sam, int $alex): void {
    foreach (['SEK', 'EUR'] as $currency) {
        PersonalHome::euro('2026-12-01', '10');
        PersonalHome::euro('2026-12-12', '10');
        PersonalHome::euro('2026-12-17', '10');
        $before = leftOfBoth();

        // 600 kronor, or the 60 euro they are worth.
        $spend($this->home, $currency === 'SEK' ? 60000 : 6000, $currency);

        // Every one of them is counted in full in the spread figure too.
        expect(leftOfBoth())->toBe([$before[0] + $sam, $before[1] + $alex, $before[2] + $sam, $before[3] + $alex], $currency);
    }
})->with([
    'own expense' => [fn (SpendingHome $home, int $minor, string $currency): PersonalExpense => $home->expense($minor, '2026-12-12', currency: $currency), -60000, 0],
    'own expense paid by an own card' => [fn (SpendingHome $home, int $minor, string $currency): PersonalExpense => $home->expense($minor, '2026-12-12', currency: $currency, card: $home->card()), 0, 0],
    'shared expense one paid' => [fn (SpendingHome $home, int $minor, string $currency): LedgerEntry => $home->entry($home->sam, $minor, currency: $currency), -60000, 0],
    'shared expense one paid by an own card' => [fn (SpendingHome $home, int $minor, string $currency): LedgerEntry => $home->entry($home->sam, $minor, currency: $currency, card: $home->card()), 0, 0],
    'shared expense someone else paid' => [fn (SpendingHome $home, int $minor, string $currency): LedgerEntry => $home->entry($home->alex, $minor, currency: $currency), 0, -60000],
    'repayment made' => [fn (SpendingHome $home, int $minor, string $currency): LedgerEntry => $home->entry($home->sam, $minor, kind: EntryKind::Payment, currency: $currency), -60000, 60000],
    'repayment received' => [fn (SpendingHome $home, int $minor, string $currency): LedgerEntry => $home->entry($home->alex, $minor, kind: EntryKind::Payment, currency: $currency), 60000, -60000],
    'money lent' => [fn (SpendingHome $home, int $minor, string $currency): LedgerEntry => $home->entry($home->sam, $minor, kind: EntryKind::Debt, currency: $currency), -60000, 60000],
    'personal payment' => [fn (SpendingHome $home, int $minor, string $currency): PersonalPayment => PersonalHome::payment($home->sam, 'Gym', $minor, currency: $currency), -60000, 0],
    'debt' => [fn (SpendingHome $home, int $minor, string $currency): PersonalDebt => PersonalHome::debt($home->sam, plan: PersonalHome::plan(minor: $minor), currency: $currency), -60000, 0],
    'part of the household' => [fn (SpendingHome $home, int $minor, string $currency): CostItem => PersonalHome::cost($home->household, 2 * $minor, $currency), -60000, -60000],
    'other money in' => [fn (SpendingHome $home, int $minor, string $currency): PersonalPayment => PersonalHome::payment($home->sam, 'Bidrag', $minor, currency: $currency, direction: PaymentDirection::In), 60000, 0],
]);

it('counts expenses and repayments in full beside what is spread', function (): void {
    PersonalHome::payment($this->sam, 'Bilförsäkring', 120000, '2026-12', PaymentInterval::Year);
    $this->home->expense(120000);
    $this->home->entry($this->sam, 60000, kind: EntryKind::Payment);

    // 25 000 - 6 000 - 1 200 - 600 less the whole insurance of 1 200, or a twelfth of it.
    $view = $this->home->month();
    expect([$view->left?->minor, $view->spread?->minor])->toBe([1600000, 1710000]);
});

it('counts own expenses but not the ledger in a month opened before the upgrade', function (): void {
    openedBeforeUpgrade($this->home->open());
    $this->home->expense(1000);
    $this->home->entry($this->sam);
    $this->home->entry($this->alex, 500, kind: EntryKind::Payment);

    expect(countedIn($this->home->month()))->toBe([1899000, 1000, 0, 0, 0, null])
        // Alex opened nothing then.
        ->and(countedIn($this->home->month($this->alex)))->toBe([1399500, 0, -500, 0, 0, null]);

    $this->home->close();
    $this->home->entry($this->sam);

    expect(countedIn($this->home->month()))->toBe([1899000, 1000, 0, 0, 0, null]);

    // Opened anew it is still a month from before.
    $this->months->reopen(PersonalMonth::query()->sole());
    expect(countedIn($this->home->month()))->toBe([1899000, 1000, 0, 0, 0, null]);
});

it('counts what is coming in the twelve months to come, with as many queries as without', function (): void {
    $coming = function (): array {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $views = PersonalMonths::coming(User::query()->findOrFail($this->sam->id));
        DB::disableQueryLog();

        return [array_map(countedIn(...), $views), count(DB::getQueryLog())];
    };
    $this->home->expense(1);
    $this->home->entry($this->sam, 2);
    // Paid by Alex, so nothing for Sam.
    $this->home->entry($this->alex, 2, '2027-03-01');
    [$before, $queries] = $coming();
    expect($before)->toBe(array_fill(0, 12, [1900000, 0, 0, 0, 0, null]));

    foreach (range(1, 12) as $month) {
        $day = PersonalHome::month('2026-12')->addMonths($month)->toDateString();
        $this->home->expense(1000, $day);
        $this->home->entry($this->sam, 600, $day);
        $this->home->entry($this->alex, 50, $day, EntryKind::Payment);
    }

    expect($coming())->toBe([array_fill(0, 12, [1898450, 1600, 50, 1600, 0, null]), $queries]);
});

it('does not take a repayment for a pay', function (): void {
    $this->home->entry($this->sam, 100, kind: EntryKind::Payment);
    $this->alex->personalPays()->delete();
    $this->alex->incomes()->update(['valid_from' => '2027-06-01']);

    $view = $this->home->month($this->alex);
    expect($view->pay->source)->toBe(PaySource::None)
        ->and([$view->left, $view->moves?->minor])->toBe([null, 100]);
});

it('keeps an unknown figure unknown and shows what is written down', function (): void {
    Http::fake(['*' => Http::response('', 404)]);
    PersonalHome::payment($this->sam, 'Musik', 1000, currency: 'EUR');
    $this->home->expense(1000);
    $this->home->open();

    expect(countedIn($this->home->month()))->toBe([null, 1000, 0, 0, 0, null])
        ->and($this->home->month()->spread)->toBeNull();
});

it('freezes the sums when the month closes, and drops them when it opens', function (): void {
    $this->home->expense(1000);
    $this->home->entry($this->sam);
    $this->home->entry($this->alex, 500, kind: EntryKind::Debt);
    $this->home->entry($this->sam, 200, kind: EntryKind::Payment);

    $frozen = fn (): array => PersonalMonth::query()->sole()->only(['counts_ledger', 'expenses_minor', 'moves_minor', 'moves_out_minor', 'left_minor']);

    $this->home->open();
    expect($frozen())->toBe(['counts_ledger' => true, 'expenses_minor' => null, 'moves_minor' => null, 'moves_out_minor' => null, 'left_minor' => null]);
    $month = $this->home->close();
    expect($frozen())->toBe(['counts_ledger' => true, 'expenses_minor' => 61000, 'moves_minor' => 300, 'moves_out_minor' => 200, 'left_minor' => 1839300]);

    $this->home->entry($this->sam, 200);
    $this->months->reopen($month);
    expect($frozen())->toBe(['counts_ledger' => true, 'expenses_minor' => null, 'moves_minor' => null, 'moves_out_minor' => null, 'left_minor' => null])
        ->and(countedIn($this->home->month()))->toBe([1839100, 61200, 300, 0, 0, null]);
});

it('freezes what is stored when the month is locked, not what was read before', function (): void {
    $month = $this->home->open();
    $done = false;
    Event::listen(function (TransactionBeginning $event) use (&$done): void {
        if (! $done) {
            $done = true;
            $this->home->entry($this->sam);
        }
    });

    $this->months->close($month, true);

    expect(countedIn($this->home->month()))->toBe([1840000, 60000, 0, 0, 0, null]);
});

it('keeps what it read when the ledger changes before the month is stored, and tells the change', function (): void {
    $this->home->entry($this->sam);
    $month = $this->home->open();
    $added = 0;
    DB::listen(function (QueryExecuted $query) use (&$added): void {
        // The sums are read by now, and the closing is not committed.
        if ($added === 0 && str_starts_with($query->sql, 'update "personal_months"')) {
            $added++;
            expect(DB::transactionLevel())->toBeGreaterThan(1);
            $this->home->entry($this->sam, 7000);
        }
    });

    $this->months->close($month, true);

    expect($added)->toBe(1)
        ->and(countedIn($this->home->month()))->toBe([1840000, 60000, 0, 0, 0, -7000]);
});

it('asks once more when an expense is still to come', function (Closure $spend, bool $asks): void {
    $close = fn (bool $confirmed): Closure => fn () => $this->months->close($this->home->open(), $confirmed);
    $household = resolve(MonthOpener::class)->open($this->home->household->refresh(), PersonalHome::month('2026-12'));
    $spend($this->home);

    // The household's month can still change too, and one confirmation is for both.
    expect(refusalOf($close(false)))->toBe(($asks ? 'An expense still to come counts as paid. ' : '')."The household's month is still open, so your part of it can change. Confirm to close anyway.");

    resolve(MonthCloser::class)->close($household, $this->sam);
    expect(refusalOf($close(false)))->toBe($asks ? 'An expense still to come counts as paid. Confirm to close anyway.' : null);

    if ($asks) {
        expect($this->home->open()->status)->toBe(MonthStatus::Open)
            ->and(refusalOf($close(true)))->toBeNull();
        // It counts as paid from here on.
        expect(countedIn($this->home->month()))->toBe([1840000, 60000, 0, 0, 0, null]);
    }
})->with([
    'an own one' => [fn (SpendingHome $home): PersonalExpense => $home->expense(60000, '2026-12-18'), true],
    'a shared one' => [fn (SpendingHome $home): LedgerEntry => $home->entry($home->sam, day: '2026-12-18'), true],
    'one of today' => [fn (SpendingHome $home): PersonalExpense => $home->expense(60000, '2026-12-17'), false],
    'one a card will pay' => [fn (SpendingHome $home): PersonalExpense => $home->expense(60000, '2026-12-18', card: $home->card()), false],
    'one someone else pays' => [fn (SpendingHome $home): LedgerEntry => $home->entry($home->alex, day: '2026-12-18'), false],
]);

it('says it in Swedish', function (): void {
    app()->setLocale('sv');

    expect(PersonalChangeRefused::expenseToCome()->getMessage())->toBe('En kommande utgift räknas som betald. Bekräfta för att stänga ändå.')
        ->and(PersonalChangeRefused::expenseToCome(PersonalChangeRefused::householdMonthOpen())->getMessage())->toStartWith('En kommande utgift räknas som betald. Hushållets månad är fortfarande öppen');
});

it('answers a change of the ledger as ever when the month is closed, keeps what was left and tells the owner', function (string $method, array $changes, ?int $change): void {
    $inside = $this->home->entry($this->sam);
    $outside = $this->home->entry($this->sam, 7000, '2026-11-12');
    $this->home->open();
    $member = fn (User $member): array => ['type' => 'member', 'id' => $member->id];
    $target = ($changes['outside'] ?? false) ? $outside : $inside;
    unset($changes['outside']);
    $body = [
        'kind' => 'expense', 'occurred_on' => $target->occurred_on->toDateString(), 'description' => 'Middag', 'payer' => $member($this->sam), 'total_minor' => $target->total_minor, 'currency' => 'SEK',
        'split' => 'equal', 'parts' => [['party' => $member($this->sam)], ['party' => $member($this->alex)]], ...array_map(fn (mixed $value): mixed => $value instanceof Closure ? $value() : $value, $changes),
    ];
    $answer = function () use ($method, $target, $body): array {
        $this->actingAs($this->alex);
        $response = $this->json($method, '/api/v1/ledger/entries'.($method === 'POST' ? '' : '/'.$target->id), $method === 'DELETE' ? [] : $body);
        $content = $response->getStatusCode() === 204 ? [] : $response->json();

        if ($method === 'POST') {
            // The only thing that differs between two new ones.
            data_forget($content, 'data.id');
        }

        return [$response->getStatusCode(), $content];
    };

    DB::beginTransaction();
    $open = $answer();
    DB::rollBack();
    $month = $this->home->close();
    $row = fn (): array => (array) DB::table('personal_months')->where('id', $month->id)->sole();
    $before = $row();
    expect(countedIn($this->home->month()))->toBe([1840000, 60000, 0, 0, 0, null]);

    expect($answer())->toBe($open)
        ->and($open[0])->toBe(['POST' => 201, 'PUT' => 200, 'DELETE' => 204][$method])
        ->and($row())->toBe($before)
        ->and(countedIn($this->home->month()))->toBe([1840000, 60000, 0, 0, 0, $change]);
    $spread = $this->home->month()->spread?->minor;
    expect($spread)->toBe(1840000);

    // What the notice says is what opening the month again does.
    $this->months->reopen($month);
    expect($this->home->month()->left?->minor)->toBe(1840000 + (int) $change);
})->with([
    'added' => ['POST', ['total_minor' => 10000], -10000],
    'added, paid by Alex' => ['POST', ['payer' => fn (): array => ['type' => 'member', 'id' => test()->alex->id]], null],
    'a repayment added' => ['POST', ['kind' => 'payment', 'total_minor' => 2500, 'payer' => fn (): array => ['type' => 'member', 'id' => test()->alex->id], 'parts' => fn (): array => [['party' => ['type' => 'member', 'id' => test()->sam->id]]]], 2500],
    'moved in' => ['PUT', ['outside' => true, 'occurred_on' => '2026-12-01'], -7000],
    'moved out' => ['PUT', ['occurred_on' => '2027-01-02'], 60000],
    'another amount' => ['PUT', ['total_minor' => 50000], 10000],
    'another payer' => ['PUT', ['payer' => fn (): array => ['type' => 'member', 'id' => test()->alex->id]], 60000],
    'another text' => ['PUT', ['description' => 'Lunch'], null],
    'another category' => ['PUT', ['category_id' => fn (): int => Category::factory()->for(test()->home->household)->create()->id], null],
    'another day of the month' => ['PUT', ['occurred_on' => '2026-12-30'], null],
    'deleted' => ['DELETE', [], 60000],
]);

it('gives no notice when what is changed cancels out or was paid by card', function (): void {
    $card = $this->home->card();
    $dinner = $this->home->entry($this->sam, card: $card);
    $this->home->close();
    $recorder = resolve(EntryRecorder::class);

    $recorder->replace($dinner, $this->alex, $this->home->input($this->sam, 90000));

    expect(countedIn($this->home->month()))->toBe([1900000, 0, 0, 0, 90000, null]);

    $this->home->entry($this->sam, 5000);
    $this->home->entry($this->alex, 5000, kind: EntryKind::Payment);

    expect($this->home->month()->ledgerChange)->toBeNull();

    // Without the mark it would have left the account: the entry is not an expense on the card any more.
    $recorder->replace($dinner, $this->alex, $this->home->input($this->sam, 90000, kind: EntryKind::Debt));
    expect($this->home->month()->ledgerChange?->minor)->toBe(-90000);
});

it('never says that a month closed before the upgrade has changed', function (): void {
    $month = openedBeforeUpgrade($this->home->close());
    DB::table('personal_months')->where('id', $month->id)->update(['expenses_minor' => null, 'moves_minor' => null, 'moves_out_minor' => null]);
    $this->home->entry($this->sam);

    expect(countedIn($this->home->month()))->toBe([1900000, null, null, 0, 0, null]);
});

it('upgrades a database with months, down and up again', function (): void {
    $migration = require database_path('migrations/2026_12_28_120000_add_spending_to_personal_months.php');
    $closed = $this->home->close();
    $open = $this->months->open($this->alex, PersonalHome::month('2026-12'));
    // What the commits would have checked.
    DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
    $new = ['counts_ledger' => 1, 'expenses_minor' => 1, 'moves_minor' => 1, 'moves_out_minor' => 1];
    $rows = fn (): array => DB::table('personal_months')->orderBy('id')->get()->map(fn (object $row): array => array_diff_key((array) $row, $new))->all();
    $before = $rows();

    $migration->down();
    expect(Schema::hasColumns('personal_months', array_keys($new)))->toBeFalse()->and($rows())->toBe($before);
    $migration->up();
    $migration->down();
    $migration->up();

    expect($rows())->toBe($before)
        ->and($closed->refresh()->only(array_keys($new)))->toBe(['counts_ledger' => false, 'expenses_minor' => null, 'moves_minor' => null, 'moves_out_minor' => null])
        ->and($open->refresh()->only(array_keys($new)))->toBe(['counts_ledger' => false, 'expenses_minor' => null, 'moves_minor' => null, 'moves_out_minor' => null]);

    // A dinner of an old month changes nothing, and one of a new month does.
    $this->home->entry($this->sam);
    expect(countedIn($this->home->month()))->toBe([1900000, null, null, 0, 0, null]);
    $this->travelTo('2027-01-17 10:00:00');
    $january = $this->home->open('2027-01');
    $this->home->entry($this->sam, day: '2027-01-12');

    expect($january->counts_ledger)->toBeTrue()
        ->and($january->refresh()->counts_ledger)->toBeTrue()
        ->and($this->home->month(month: '2027-01')->left?->minor)->toBe(1840000);
});

it('keeps in the database that the sums are frozen together, and only when closed', function (bool $closed, array $values): void {
    $month = $closed ? $this->home->close() : $this->home->open();

    expect(fn () => DB::transaction(fn () => DB::table('personal_months')->where('id', $month->id)->update($values)))->toThrow(QueryException::class, 'personal_months_spending_frozen');
})->with([
    'open' => [false, ['expenses_minor' => 1, 'moves_minor' => 1, 'moves_out_minor' => 0]],
    'one of them' => [true, ['moves_minor' => null]],
    'without what went out' => [true, ['moves_out_minor' => null]],
    'less than nothing spent' => [true, ['expenses_minor' => -1]],
    'less than nothing went out' => [true, ['moves_out_minor' => -1, 'moves_minor' => 1]],
    'more net than went out' => [true, ['moves_out_minor' => 1, 'moves_minor' => -2]],
]);
