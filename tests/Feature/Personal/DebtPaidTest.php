<?php

declare(strict_types=1);

use App\Costs\Exceptions\MonthIsClosed;
use App\Models\User;
use App\Money\Money;
use App\Personal\Debts\DebtDraft;
use App\Personal\Debts\DebtEditor;
use App\Personal\Debts\DebtKind;
use App\Personal\Debts\DebtPayable;
use App\Personal\Debts\DebtRate;
use App\Personal\Debts\DebtView;
use App\Personal\Debts\LoanEditor;
use App\Personal\Debts\PaymentWay;
use App\Personal\Debts\PersonalDebt;
use App\Personal\Exceptions\PersonalChangeRefused;
use App\Personal\PaymentInterval;
use App\Personal\PersonalMonth;
use App\Personal\PersonalMonthEditor;
use App\Personal\PersonalMonthLine;
use App\Personal\PersonalShares;
use App\Personal\ShareLevel;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\PersonalHome;

/*
 * Billånet is 12 000 at 12 %, 1 % a month, paid with 1 000 a month from December 2026. December has 120 in interest, so all of
 * it is 12 120 and 11 120 is left after the planned payment.
 */
beforeEach(function (): void {
    $this->travelTo('2026-12-17 10:00:00');

    $this->home = PersonalHome::make();
    $this->sam = $this->home->sam;
    $this->kim = $this->home->kim;
    $this->months = resolve(PersonalMonthEditor::class);
    $this->debts = resolve(DebtEditor::class);
});

/** Opens the months one after the other, each when it comes. */
function openPaidMonths(string ...$months): void
{
    foreach ($months as $month) {
        test()->travelTo($month.'-17 10:00:00');
        test()->months->open(test()->sam, PersonalHome::month($month));
    }
}

function paidMonth(string $month = '2026-12'): PersonalMonth
{
    return PersonalMonth::query()->where('user_id', test()->sam->id)->where('month', $month.'-01')->sole();
}

function carLoan(PaymentInterval $interval = PaymentInterval::Month, ?string $dueFrom = null): PersonalDebt
{
    return PersonalHome::debt(test()->sam, 'Billånet', balance: 1200000, plan: PersonalHome::plan(interval: $interval, dueFrom: $dueFrom));
}

/** The only line of the debt in the month; null when it has none. */
function paidLine(PersonalDebt $debt, string $month = '2026-12'): ?PersonalMonthLine
{
    $lines = paidMonth($month)->lines()->where('personal_debt_id', $debt->id)->get();
    expect($lines->count())->toBeLessThan(2);

    return $lines->first();
}

/** What is owed on the debt after the payment of a month. */
function leftAfter(PersonalDebt $debt, string $month = '2026-12'): ?int
{
    return DebtView::find(test()->sam, $debt->id)->forecast->month(PersonalHome::month($month))?->leftMinor;
}

/** @return list<DebtPayable> */
function payableOf(PersonalDebt $debt): array
{
    return DebtView::find(test()->sam, $debt->id)->payable();
}

/**
 * @param  array<string, mixed>  $body
 * @param  list<string>  $abilities
 */
function putPaid(string $debt, array $body, string $month = '2026-12', ?User $by = null, array $abilities = ['read', 'create', 'update', 'delete', 'personal']): TestResponse
{
    resolve('auth')->forgetGuards();
    $token = ($by ?? test()->sam)->createToken('t', $abilities)->plainTextToken;

    return test()->json('PUT', "/api/v1/me/personal/months/{$month}/debts/{$debt}/paid", $body, ['Authorization' => 'Bearer '.$token]);
}

/** Runs the change when the next transaction begins, as another tab that gets there first. */
function anotherTabFirst(Closure $change): void
{
    $done = false;
    Event::listen(function (TransactionBeginning $event) use (&$done, $change): void {
        if (! $done) {
            $done = true;
            $change();
        }
    });
}

it('stores what is chosen', function (int $minor, int $left): void {
    $debt = carLoan();
    openPaidMonths('2026-12');

    $answer = putPaid($debt->id, ['amount_minor' => $minor])->assertOk()->json('data');

    expect(paidLine($debt)?->actual_minor)->toBe($minor)
        ->and(leftAfter($debt))->toBe($left)
        // The debt as in the list, counted from the next month.
        ->and($answer)->toHaveKeys(['id', 'left', 'payable', 'forecast'])
        ->and($answer)->not->toHaveKey('months')
        ->and($answer['payable'][0]['actual'])->toBe(['minor' => $minor, 'currency' => 'SEK'])
        ->and($answer['counted_from'])->toBe($left === 0 ? null : '2027-01');
})->with([
    'as planned' => [100000, 1112000],
    'all of it' => [1212000, 0],
    'nothing' => [0, 1212000],
]);

it('says what all of it is', function (Closure $make, array $expected): void {
    $debt = $make($this);
    openPaidMonths('2026-12');
    $payable = payableOf($debt);

    expect($payable)->toHaveCount(1)
        ->and([$payable[0]->due, $payable[0]->plannedMinor, $payable[0]->allMinor, $payable[0]->lowestMinor])->toBe($expected);

    // Paying it leaves nothing, whatever it holds.
    $this->months->payDebt(paidMonth(), $debt, ['amount' => Money::of($payable[0]->allMinor, 'SEK')]);
    expect(leftAfter($debt))->toBe(0)
        ->and(payableOf($debt)[0]->allMinor)->toBe($expected[2]);
})->with([
    // 3 000 at 12 % with a fee of 5: 3 000 + 30 + 5.
    'an instalment with a fee' => [fn ($test): PersonalDebt => $test->debts->create($test->sam, new DebtDraft('Soffan', DebtKind::Instalment, Money::of(300000, 'SEK'), PersonalHome::month('2026-12'), new DebtRate(PersonalHome::month('2026-12'), '12', 500), PersonalHome::plan(minor: 50500), null, false)), [true, 50500, 303500, null]],
    // The bill holds its interest.
    'a card' => [fn ($test): PersonalDebt => PersonalHome::debt($test->sam, 'Kreditkort', DebtKind::Card, 1000000, plan: PersonalHome::plan(minor: 50000), percent: '18'), [true, 50000, 1000000, null]],
    // From October, due in December: three months of 120.
    'a quarter that is due' => [fn ($test): PersonalDebt => PersonalHome::debt($test->sam, 'Billånet', balance: 1200000, from: '2026-10', plan: PersonalHome::plan('2026-10', 300000, PaymentInterval::Quarter, '2026-12')), [true, 300000, 1236000, null]],
    // 40 000 at 14 % and 15 000 at 9 %: 466,67 and 112,50 in interest, and at least 900 and 400.
    'collected loans' => [fn ($test): PersonalDebt => PersonalHome::collected($test->sam, from: '2026-12'), [true, 180000, 5557917, 130000]],
]);

it('gives the lowest amounts only when every loan that owes has one', function (): void {
    $debt = PersonalHome::collected($this->sam, [PersonalHome::loan(balance: 50000), PersonalHome::loan('Lån B', 1500000, '9', 0)], from: '2026-12');
    openPaidMonths('2026-12');
    expect(payableOf($debt)[0]->lowestMinor)->toBeNull();

    // A loan that owes nothing asks for nothing, and none asks for more than it owes: 500 + 5,83.
    [$first, $second] = $debt->loans()->pluck('id')->all();
    resolve(LoanEditor::class)->setBalances($debt, PersonalHome::month('2026-12'), [$second => Money::of(0, 'SEK')]);
    expect(payableOf($debt)[0]->lowestMinor)->toBe(50583);
});

it('leaves the interest so far to the next quarterly payment', function (): void {
    // Due in January: nothing is due in December.
    $debt = carLoan(PaymentInterval::Quarter, '2027-01');
    openPaidMonths('2026-12');
    [$payable] = payableOf($debt);
    expect([$payable->due, $payable->plannedMinor, $payable->allMinor, $payable->interestWaits])->toBe([false, 0, 1200000, true]);

    putPaid($debt->id, ['amount_minor' => 1200000])->assertOk();
    $forecast = DebtView::find($this->sam, $debt->id)->forecast;
    $january = $forecast->month(PersonalHome::month('2027-01'));

    expect([$january?->owedMinor, $january?->interestMinor, $january?->plannedMinor, $january?->leftMinor])->toBe([0, 12000, 12000, 0])
        ->and($forecast->month(PersonalHome::month('2027-02')))->toBeNull();
});

it('says that interest waits only where some does', function (Closure $make, bool $waits): void {
    $debt = $make($this->sam);
    openPaidMonths('2026-12');
    expect(payableOf($debt)[0]->interestWaits)->toBe($waits);
})->with([
    'a payment is due' => [fn (User $sam): PersonalDebt => PersonalHome::debt($sam), false],
    'no interest' => [fn (User $sam): PersonalDebt => PersonalHome::debt($sam, plan: PersonalHome::plan(interval: PaymentInterval::Quarter, dueFrom: '2027-01'), percent: '0'), false],
    'a card' => [fn (User $sam): PersonalDebt => PersonalHome::debt($sam, 'Kreditkort', DebtKind::Card, plan: PersonalHome::plan(minor: 0, way: PaymentWay::Full)), false],
    'not due' => [fn (User $sam): PersonalDebt => PersonalHome::debt($sam, plan: PersonalHome::plan(interval: PaymentInterval::Quarter, dueFrom: '2027-01')), true],
]);

it('gives every open month with the debt in it, the present one first and then the latest', function (): void {
    $debt = carLoan();
    openPaidMonths('2026-11', '2026-12', '2027-01', '2027-02');
    $this->months->close(paidMonth('2027-01'), true);
    $months = fn (): array => array_map(fn (DebtPayable $payable): string => $payable->month->format('Y-m'), payableOf($debt));

    // November is before the debt.
    expect($months())->toBe(['2027-02', '2026-12']);

    // March is not opened, so there is no present month among them.
    $this->travelTo('2027-03-02 10:00:00');
    expect($months())->toBe(['2027-02', '2026-12']);

    $this->travelTo('2026-12-17 10:00:00');
    expect($months())->toBe(['2026-12', '2027-02']);
});

it('asks for no more the more debts and months there are', function (string $path): void {
    carLoan();
    openPaidMonths('2026-12');
    $count = function () use ($path): int {
        $queries = 0;
        DB::listen(function (QueryExecuted $query) use (&$queries): void {
            $queries++;
        });
        putPaid((string) Str::uuid7(), ['amount_minor' => 0])->assertNotFound();
        $before = $queries;
        test()->getJson('/api/v1/me/personal'.$path)->assertOk();

        return $queries - $before;
    };
    $few = $count();

    foreach (['Lån A', 'Lån B', 'Lån C'] as $name) {
        PersonalHome::debt($this->sam, $name);
    }
    openPaidMonths('2027-01', '2027-02');

    expect($count())->toBe($few);
})->with(['the list' => ['/debts'], 'a month' => ['/months/2026-12']]);

it('adds an extra payment in a month without a line', function (): void {
    $debt = carLoan(PaymentInterval::Quarter, '2027-01');
    openPaidMonths('2026-12');
    expect(paidLine($debt))->toBeNull();

    putPaid($debt->id, ['amount_minor' => 200000, 'note' => 'Skatteåterbäring'])->assertOk()
        ->assertJsonPath('data.payable.0', [
            'month' => '2026-12', 'due' => false, 'note' => 'Skatteåterbäring', 'planned' => ['minor' => 0, 'currency' => 'SEK'], 'actual' => ['minor' => 200000, 'currency' => 'SEK'],
            'all' => ['minor' => 1200000, 'currency' => 'SEK'], 'lowest' => null, 'interest_waits' => true,
        ]);

    expect(paidLine($debt)?->only(['actual_minor', 'actual_currency', 'note', 'due']))->toBe(['actual_minor' => 200000, 'actual_currency' => 'SEK', 'note' => 'Skatteåterbäring', 'due' => false])
        ->and(leftAfter($debt))->toBe(1000000);

    // Another amount changes the same line.
    putPaid($debt->id, ['amount_minor' => 300000])->assertOk();
    expect(paidLine($debt)?->only(['actual_minor', 'note']))->toBe(['actual_minor' => 300000, 'note' => 'Skatteåterbäring']);
});

it('keeps one line when two requests come at once', function (?string $dueFrom): void {
    $debt = $dueFrom === null ? carLoan() : carLoan(PaymentInterval::Quarter, $dueFrom);
    openPaidMonths('2026-12');

    anotherTabFirst(fn () => $this->months->payDebt(paidMonth(), $debt, ['amount' => Money::of(200000, 'SEK'), 'note' => 'Den andra fliken']));
    putPaid($debt->id, ['amount_minor' => 300000])->assertOk();

    expect(paidLine($debt)?->only(['actual_minor', 'note']))->toBe(['actual_minor' => 300000, 'note' => 'Den andra fliken']);
})->with(['a month with a line' => [null], 'a month without one' => ['2027-01']]);

it('adds the payment again when another tab took the line away', function (): void {
    $debt = carLoan(PaymentInterval::Quarter, '2027-01');
    openPaidMonths('2026-12');
    putPaid($debt->id, ['amount_minor' => 200000])->assertOk();

    anotherTabFirst(fn () => $this->months->removeLine(paidLine($debt) ?? throw new LogicException));
    putPaid($debt->id, ['amount_minor' => 300000])->assertOk();

    expect(paidLine($debt)?->actual_minor)->toBe(300000);
});

it('refuses an amount where nothing is owed, also on a line that is left for its comment', function (): void {
    $debt = carLoan();
    openPaidMonths('2026-12', '2027-01');
    $january = paidMonth('2027-01');
    $this->months->payDebt($january, $debt, ['note' => 'Fråga banken']);
    putPaid($debt->id, ['amount_minor' => 1212000])->assertOk();
    $line = fn (): ?array => paidLine($debt, '2027-01')?->only(['actual_minor', 'note', 'due']);
    expect($line())->toBe(['actual_minor' => null, 'note' => 'Fråga banken', 'due' => false]);

    putPaid($debt->id, ['amount_minor' => 7654321], '2027-01')->assertUnprocessable()->assertJsonPath('message', PersonalChangeRefused::outsideDebt()->getMessage());
    putPaid($debt->id, ['amount_minor' => 0], '2027-01')->assertUnprocessable();
    expect($line())->toBe(['actual_minor' => null, 'note' => 'Fråga banken', 'due' => false]);

    // The comment is still the owner's to change and to take away, and the line goes with it.
    putPaid($debt->id, ['amount_minor' => null, 'note' => 'Klart'], '2027-01')->assertOk();
    $this->months->payDebt($january, $debt, ['note' => 'Allt är klart']);
    expect($line())->toBe(['actual_minor' => null, 'note' => 'Allt är klart', 'due' => false]);
    putPaid($debt->id, ['amount_minor' => null, 'note' => null], '2027-01')->assertOk();
    expect($line())->toBeNull();
});

it('refuses a new amount on a line where nothing is owed, by its id too', function (): void {
    $debt = carLoan();
    openPaidMonths('2026-12', '2027-01');
    $this->months->payDebt(paidMonth('2027-01'), $debt, ['note' => 'Fråga banken']);
    putPaid($debt->id, ['amount_minor' => 1212000])->assertOk();
    $line = paidLine($debt, '2027-01') ?? throw new LogicException;
    $stored = fn (): ?array => paidLine($debt, '2027-01')?->only(['actual_minor', 'note']);
    $token = $this->sam->createToken('t', ['read', 'update', 'personal'])->plainTextToken;
    resolve('auth')->forgetGuards();
    $patch = fn (array $body): TestResponse => $this->patchJson("/api/v1/me/personal/months/2027-01/lines/{$line->id}", $body, ['Authorization' => 'Bearer '.$token]);
    $refused = 'The debt is already paid off this month, so no amount can be entered. If something is owed after all, enter it as a new balance.';

    foreach ([7654321, 0] as $minor) {
        $patch(['actual_minor' => $minor, 'actual_currency' => 'SEK', 'note' => 'Ny'])->assertUnprocessable()->assertExactJson(['message' => $refused, 'errors' => ['actual_minor' => [$refused]]]);
    }

    expect($stored())->toBe(['actual_minor' => null, 'note' => 'Fråga banken'])
        ->and(fn () => $this->months->setLine($line, Money::of(1, 'SEK'), null))->toThrow(PersonalChangeRefused::class, $refused);

    $patch(['actual_minor' => null, 'actual_currency' => null, 'note' => 'Klart'])->assertOk();
    expect($stored())->toBe(['actual_minor' => null, 'note' => 'Klart']);
    $patch(['note' => null])->assertOk();
    expect($stored())->toBeNull();
});

it('says why at the amount when a line of a debt that has moved or a card that has ended takes none', function (Closure $prepare, string $refused): void {
    $line = $prepare($this);

    try {
        $this->months->changeLine($line, ['actual' => Money::of(7654321, 'SEK')]);
        $this->fail('The amount was stored.');
    } catch (PersonalChangeRefused $personalChangeRefused) {
        expect($personalChangeRefused->getMessage())->toStartWith($refused)->not->toContain('7654321')
            ->and($personalChangeRefused->field)->toBe('actual_minor');
    }

    expect($line->refresh()->only(['actual_minor', 'note']))->toBe(['actual_minor' => null, 'note' => 'Fråga banken']);
})->with([
    'moved' => [function ($test): PersonalMonthLine {
        $debt = carLoan();
        openPaidMonths('2026-12', '2027-01');
        $test->months->payDebt(paidMonth('2027-01'), $debt, ['note' => 'Fråga banken']);
        PersonalHome::collected($test->sam, [PersonalHome::loan(cameWithMove: true)], moves: [$debt]);

        return paidLine($debt, '2027-01') ?? throw new LogicException;
    }, 'The debt has been moved to another one'],
    'a card that has ended and still owes' => [function ($test): PersonalMonthLine {
        $card = PersonalHome::debt($test->sam, 'Kreditkort', DebtKind::Card, 1000000, plan: PersonalHome::plan(minor: 0, way: PaymentWay::Full));
        openPaidMonths('2026-12', '2027-01');
        $test->months->payDebt(paidMonth('2027-01'), $card, ['note' => 'Fråga banken']);
        $test->debts->end($card, PersonalHome::month('2027-01'));
        $test->months->payDebt(paidMonth(), $card, ['amount' => Money::of(600000, 'SEK')]);

        return paidLine($card, '2027-01') ?? throw new LogicException;
    }, 'The month is outside the debt.'],
]);

it('keeps an amount that was entered before the debt was paid off earlier', function (): void {
    $debt = carLoan();
    openPaidMonths('2026-12', '2027-01');
    putPaid($debt->id, ['amount_minor' => 50000], '2027-01')->assertOk();
    putPaid($debt->id, ['amount_minor' => 1212000])->assertOk();

    $line = paidLine($debt, '2027-01') ?? throw new LogicException;

    $this->months->changeLine($line, ['actual' => Money::of(50000, 'SEK'), 'note' => 'För mycket']);
    $this->months->changeLine($line, ['note' => 'Får tillbaka']);
    expect(paidLine($debt, '2027-01')?->only(['actual_minor', 'note']))->toBe(['actual_minor' => 50000, 'note' => 'Får tillbaka'])
        ->and(fn () => $this->months->changeLine($line, ['actual' => Money::of(50001, 'SEK')]))->toThrow(PersonalChangeRefused::class);

    $this->months->changeLine($line, ['actual' => null, 'note' => null]);
    expect(paidLine($debt, '2027-01'))->toBeNull();
});

it('goes back to the plan', function (): void {
    $debt = carLoan();
    openPaidMonths('2026-12');
    putPaid($debt->id, ['amount_minor' => 0])->assertOk();
    putPaid($debt->id, ['amount_minor' => null])->assertOk()
        ->assertJsonPath('data.payable.0.actual', null)
        ->assertJsonPath('data.counted_from', '2026-12');

    expect(paidLine($debt)?->only(['actual_minor', 'actual_currency', 'planned_minor', 'due']))->toBe(['actual_minor' => null, 'actual_currency' => null, 'planned_minor' => 100000, 'due' => true])
        ->and(leftAfter($debt))->toBe(1112000);
});

it('takes away an extra payment without a comment', function (?string $note): void {
    $debt = carLoan(PaymentInterval::Quarter, '2027-01');
    openPaidMonths('2026-12');
    putPaid($debt->id, ['amount_minor' => 200000, 'note' => $note])->assertOk();
    putPaid($debt->id, ['amount_minor' => null])->assertOk();

    expect(paidLine($debt)?->note)->toBe($note)
        ->and(paidLine($debt)?->actual_minor)->toBeNull()
        ->and(paidMonth()->lines()->count())->toBe($note === null ? 0 : 1)
        ->and(leftAfter($debt))->toBe(1200000);
})->with(['without' => [null], 'with one' => ['Skatteåterbäring']]);

it('does nothing when there is no line to take an amount from', function (): void {
    $debt = carLoan(PaymentInterval::Quarter, '2027-01');
    openPaidMonths('2026-12');
    putPaid($debt->id, ['amount_minor' => null, 'note' => 'Bara en kommentar'])->assertOk()->assertJsonPath('data.payable.0.note', null);

    expect(paidLine($debt))->toBeNull();
});

it('leaves the comment when only the amount is given', function (): void {
    $debt = carLoan();
    openPaidMonths('2026-12');
    putPaid($debt->id, ['amount_minor' => 50000, 'note' => 'Halva'])->assertOk();
    putPaid($debt->id, ['amount_minor' => 100000])->assertOk();

    expect(paidLine($debt)?->only(['actual_minor', 'note']))->toBe(['actual_minor' => 100000, 'note' => 'Halva']);

    putPaid($debt->id, ['amount_minor' => 100000, 'note' => null])->assertOk();
    expect(paidLine($debt)?->note)->toBeNull();

    // And the amount when only the comment is.
    $this->months->payDebt(paidMonth(), $debt, ['note' => 'Igen']);
    expect(paidLine($debt)?->only(['actual_minor', 'note']))->toBe(['actual_minor' => 100000, 'note' => 'Igen']);
});

it('lets later open months follow', function (): void {
    $debt = carLoan();
    openPaidMonths('2026-12', '2027-01');
    putPaid($debt->id, ['amount_minor' => 0])->assertOk();
    // 12 120 + 121,20 - 1 000.
    expect(leftAfter($debt, '2027-01'))->toBe(1124120);

    // All but 500: with 5 in interest the last payment is 505.
    putPaid($debt->id, ['amount_minor' => 1162000])->assertOk();
    expect(paidLine($debt, '2027-01')?->planned_minor)->toBe(50500);

    // Nothing is left to pay, so the line goes, and nothing can be chosen there.
    putPaid($debt->id, ['amount_minor' => 1212000])->assertOk();
    expect(paidLine($debt, '2027-01'))->toBeNull()
        ->and(array_map(fn (DebtPayable $payable): string => $payable->month->format('Y-m'), payableOf($debt)))->toBe(['2026-12']);
    putPaid($debt->id, ['amount_minor' => 100], '2027-01')->assertUnprocessable();
});

it('refuses', function (Closure $prepare, int $status): void {
    $debt = carLoan();
    openPaidMonths('2026-12');
    [$id, $month, $abilities] = [...$prepare($this, $debt), null, null, null];
    $before = PersonalMonthLine::query()->orderBy('id')->get()->toArray();

    $answer = putPaid($id ?? $debt->id, ['amount_minor' => 7654321], $month ?? '2026-12', abilities: $abilities ?? ['create', 'update', 'personal'])->assertStatus($status);

    expect($answer->getContent())->not->toContain('7654321')
        ->and($answer->getContent())->not->toContain('Bill')
        ->and(PersonalMonthLine::query()->orderBy('id')->get()->toArray())->toBe($before);
})->with([
    'a closed month' => [function ($test): array {
        $test->months->close(paidMonth(), true);

        return [];
    }, 409],
    'a month that is not opened' => [fn (): array => [null, '2026-11'], 404],
    'no month' => [fn (): array => [null, '2026-13'], 404],
    "another's debt" => [fn ($test): array => [PersonalHome::debt($test->kim, 'Hemlig')->id], 404],
    'a debt that is none' => [fn (): array => [(string) Str::uuid7()], 404],
    'a debt that has moved' => [function ($test, PersonalDebt $debt): array {
        openPaidMonths('2027-01');
        PersonalHome::collected($test->sam, [PersonalHome::loan(cameWithMove: true)], moves: [$debt]);

        return [null, '2027-01'];
    }, 422],
    'a month before the debt' => [fn ($test): array => [PersonalHome::debt($test->sam, 'Lån A', from: '2027-01')->id], 422],
    'a token without create' => [fn (): array => [null, null, ['read', 'update', 'delete', 'personal']], 403],
    'a token without update' => [fn (): array => [null, null, ['read', 'create', 'delete', 'personal']], 403],
    'a token without personal' => [fn (): array => [null, null, ['read', 'create', 'update', 'delete']], 403],
]);

it('refuses another currency, a closed month and the debt of someone else in the editor too', function (?string $dueFrom): void {
    $debt = $dueFrom === null ? carLoan() : carLoan(PaymentInterval::Quarter, $dueFrom);
    openPaidMonths('2026-12');
    $pay = fn (PersonalDebt $debt, string $currency = 'SEK'): Closure => fn () => $this->months->payDebt(paidMonth(), $debt, ['amount' => Money::of(100, $currency)]);

    expect($pay($debt, 'EUR'))->toThrow(PersonalChangeRefused::class, 'Enter the amount in the currency of the debt.')
        ->and($pay(PersonalHome::debt($this->kim)))->toThrow(ModelNotFoundException::class);

    $this->months->close(paidMonth(), true);
    expect($pay($debt))->toThrow(MonthIsClosed::class);
})->with(['a month with a line' => [null], 'a month without one' => ['2027-01']]);

it('refuses what is not valid with a text, and never repeats it', function (array $body, string $field): void {
    $debt = carLoan();
    openPaidMonths('2026-12');
    $answer = putPaid($debt->id, $body)->assertUnprocessable()->assertJsonValidationErrors([$field]);

    expect($answer->getContent())->not->toContain('7654321')
        ->and(paidLine($debt)?->actual_minor)->toBeNull();
})->with([
    'no amount' => [['note' => 'x'], 'amount_minor'],
    'below zero' => [['amount_minor' => -7654321], 'amount_minor'],
    'a decimal number' => [['amount_minor' => 7654321.5], 'amount_minor'],
    'a text' => [['amount_minor' => 'a7654321'], 'amount_minor'],
    'too long a comment' => [['amount_minor' => 1, 'note' => str_repeat('7654321', 80)], 'note'],
]);

it('lets a debt be paid until the month it moves', function (): void {
    $debt = carLoan();
    openPaidMonths('2026-12', '2027-01');
    PersonalHome::collected($this->sam, [PersonalHome::loan(cameWithMove: true)], moves: [$debt]);

    expect(array_map(fn (DebtPayable $payable): string => $payable->month->format('Y-m'), payableOf($debt)))->toBe(['2026-12']);

    // Before the last payment the figures are those of the next one, and after it there is none.
    $shown = fn (): array => array_map(fn (string $path): mixed => $this->getJson('/api/v1/me/personal/debts/'.$debt->id)->assertOk()->json('data.'.$path), ['left.minor', 'counted_from', 'next_payment.month']);
    $this->travelTo('2026-12-17 10:00:00');
    putPaid($debt->id, ['amount_minor' => null])->assertOk();
    expect($shown())->toBe([1200000, '2026-12', '2026-12']);
    putPaid($debt->id, ['amount_minor' => 100000])->assertOk();
    expect($shown())->toBe([0, null, null]);
    putPaid($debt->id, ['amount_minor' => 100000], '2027-01')->assertUnprocessable();
});

it('tells the same on a line in an open month', function (): void {
    $debt = carLoan();
    PersonalHome::payment($this->sam, 'Gym', 30000);
    openPaidMonths('2026-12');
    putPaid($debt->id, ['amount_minor' => 50000, 'note' => 'Halva'])->assertOk();
    $month = fn (): array => array_column($this->getJson('/api/v1/me/personal/months/2026-12')->assertOk()->json('data.lines'), 'debt_payable', 'name');

    expect($month())->toBe(['Gym' => null, 'Billånet' => $this->getJson('/api/v1/me/personal/debts')->json('data.debts.0.payable')])
        ->and($month()['Billånet'][0]['actual']['minor'])->toBe(50000);

    // Nothing can be chosen in a closed month.
    $this->months->close(paidMonth(), true);
    expect($month())->toBe(['Gym' => null, 'Billånet' => null]);
});

it('tells a reader nothing of what can be paid', function (bool $expenses): void {
    $debt = carLoan();
    openPaidMonths('2026-12');
    PersonalShares::set($this->sam, $this->kim, ShareLevel::All, $expenses);
    resolve('auth')->forgetGuards();
    $headers = ['Authorization' => 'Bearer '.$this->kim->createToken('t', ['read', 'personal'])->plainTextToken];
    $shared = '/api/v1/me/personal/shared/'.$this->sam->id;

    foreach (['/debts', '/debts/'.$debt->id, '/months/2026-12', '/coming'] as $path) {
        $answer = (string) $this->getJson($shared.$path, $headers)->assertOk()->getContent();
        expect($answer)->toContain('Bill\u00e5net')
            ->and($answer)->not->toContain('payable')
            ->and($answer)->not->toContain('1212000');
    }
})->with(['with the expenses' => [true], 'without them' => [false]]);
