<?php

declare(strict_types=1);

use App\Audit\Audit;
use App\Categories\DefaultCategories;
use App\Costs\Exceptions\MonthIsClosed;
use App\Households\MemberIncome;
use App\Ledger\EntryKind;
use App\Ledger\LedgerEntry;
use App\Ledger\LedgerShare;
use App\Ledger\Party;
use App\Ledger\PartyType;
use App\Ledger\SplitMode;
use App\Models\User;
use App\Money\Money;
use App\Personal\Debts\DebtEditor;
use App\Personal\Debts\DebtKind;
use App\Personal\Debts\PaymentWay;
use App\Personal\Debts\PersonalDebt;
use App\Personal\Exceptions\PersonalChangeRefused;
use App\Personal\Expenses\CardMark;
use App\Personal\Expenses\ExpenseDraft;
use App\Personal\Expenses\ExpenseEditor;
use App\Personal\Expenses\ExpenseSharer;
use App\Personal\Expenses\PersonalExpense;
use App\Personal\PersonalMonthEditor;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Support\PersonalHome;

beforeEach(function (): void {
    $this->travelTo('2026-12-17 10:00:00');

    $this->home = PersonalHome::make();
    $this->sam = $this->home->sam;
    $this->alex = User::factory()->inHousehold($this->home->household)->create(['name' => 'Alex', 'locale' => 'en']);
    // A month of the household is not known until everyone who shares its costs has an income.
    MemberIncome::factory()->for($this->alex)->create(['amount' => Money::of(4000000, 'SEK'), 'valid_from' => '2026-01-01']);
    DefaultCategories::seed($this->home->household);
    $this->food = $this->home->household->categories()->where('name', 'Mat')->sole();
    $this->sharer = resolve(ExpenseSharer::class);
    $this->editor = resolve(ExpenseEditor::class);
});

function ownDinner(?PersonalDebt $card = null, string $day = '2026-12-12'): PersonalExpense
{
    return test()->editor->create(test()->sam, new ExpenseDraft(CarbonImmutable::parse($day), 'Middag', Money::of(60000, 'SEK'), null, test()->food->id, $card));
}

/**
 * The entry of a dinner for 600 that Sam paid and shares equally with Alex, with anything overridden.
 *
 * @return array<string, mixed>
 */
function sharedDinner(mixed ...$overrides): array
{
    $party = fn (User $member): Party => Party::of(PartyType::Member, $member->id);

    return [
        'kind' => EntryKind::Expense, 'occurred_on' => '2026-12-12', 'description' => 'Middag ute', 'payer' => $party(test()->sam), 'total_minor' => 60000, 'currency' => 'SEK',
        'split' => SplitMode::Equal, 'parts' => [['party' => $party(test()->sam)], ['party' => $party(test()->alex)]],
        ...$overrides,
    ];
}

function sharedCard(): PersonalDebt
{
    return PersonalHome::debt(test()->sam, 'Kortet', DebtKind::Card, 0, '2026-10', PersonalHome::plan('2026-10', 0, way: PaymentWay::Full));
}

function closeSharedMonth(string $month): void
{
    $now = CarbonImmutable::now();
    test()->travelTo($month.'-17 10:00:00');
    $editor = resolve(PersonalMonthEditor::class);
    $editor->close($editor->open(test()->sam, PersonalHome::month($month)), true);

    test()->travelTo($now);
}

it('makes an entry of the expense, with its category and its card as a private mark', function (): void {
    $card = sharedCard();
    $expense = ownDinner($card);
    $audits = Audit::query()->max('id');

    $entry = $this->sharer->share($expense, $this->sam, sharedDinner());

    expect(PersonalExpense::query()->count())->toBe(0)
        ->and($entry->is(LedgerEntry::query()->sole()))->toBeTrue()
        ->and($entry->only(['description', 'base_total_minor', 'created_by', 'category_id']))->toBe(['description' => 'Middag ute', 'base_total_minor' => 60000, 'created_by' => $this->sam->id, 'category_id' => $this->food->id])
        ->and($entry->shares->pluck('amount_minor')->all())->toBe([30000, 30000])
        ->and(CardMark::query()->sole()->only(['user_id', 'ledger_entry_id', 'personal_debt_id']))->toBe(['user_id' => $this->sam->id, 'ledger_entry_id' => $entry->id, 'personal_debt_id' => $card->id]);

    $trail = Audit::query()->where('id', '>', $audits)->get();
    expect($trail->pluck('auditable_type')->unique()->sort()->values()->all())->toBe(['ledger_entry', 'ledger_share'])
        ->and((string) json_encode($trail))->not->toContain($card->id)
        ->not->toContain($expense->id)
        ->not->toContain('Kortet');
});

it('takes the category that is given, also none, and leaves no mark without a card', function (): void {
    expect($this->sharer->share(ownDinner(), $this->sam, sharedDinner(category_id: null))->category_id)->toBeNull()
        ->and(CardMark::query()->count())->toBe(0);
});

it('keeps the expense and makes no entry when something fails in the middle', function (string $model): void {
    $expense = ownDinner(sharedCard());
    $model::creating(fn (): never => throw new LogicException('In the middle.'));

    expect(fn () => $this->sharer->share($expense, $this->sam, sharedDinner()))->toThrow(LogicException::class)
        ->and($expense->fresh())->not->toBeNull()
        ->and([LedgerEntry::query()->count(), LedgerShare::query()->count(), CardMark::query()->count()])->toBe([0, 0, 0]);
})->with(['a share' => LedgerShare::class, 'the mark' => CardMark::class]);

it('refuses what is not the owners own expense', function (Closure $entry): void {
    $expense = ownDinner();

    expect(fn () => $this->sharer->share($expense, $this->sam, $entry()))->toThrow(PersonalChangeRefused::class)
        ->and($expense->fresh())->not->toBeNull()
        ->and(LedgerEntry::query()->count())->toBe(0);
})->with([
    'another payer' => [fn (): array => sharedDinner(payer: Party::of(PartyType::Member, test()->alex->id))],
    'a contact with the same id' => [fn (): array => sharedDinner(payer: Party::of(PartyType::Contact, test()->sam->id))],
    'a loan' => [fn (): array => sharedDinner(kind: EntryKind::Debt, parts: [['party' => Party::of(PartyType::Member, test()->alex->id)]])],
    'shares that do not add up' => [fn (): array => sharedDinner(split: SplitMode::Amounts, parts: [['party' => Party::of(PartyType::Member, test()->alex->id), 'amount_minor' => 1]])],
    'nobody else' => [fn (): array => sharedDinner(parts: [['party' => Party::of(PartyType::Member, test()->sam->id)]])],
]);

it('says why an entry is not valid in the words of the ledger, and logs nothing of it', function (): void {
    $expense = ownDinner();
    $message = null;

    $log = loggedDuring(function () use ($expense, &$message): void {
        try {
            $this->sharer->share($expense, $this->sam, sharedDinner(parts: []));
        } catch (Throwable $throwable) {
            $message = $throwable->getMessage();
            report($throwable);
        }
    });

    expect($message)->toBe('An entry needs at least one share.')->and($log)->toBe('');
});

it('knows no expense of someone else', function (): void {
    expect(fn () => $this->sharer->share(ownDinner(), $this->alex, sharedDinner(payer: Party::of(PartyType::Member, $this->alex->id))))->toThrow(ModelNotFoundException::class)
        ->and(LedgerEntry::query()->count())->toBe(0);
});

it('is refused in the closed month of the expense', function (): void {
    $expense = ownDinner(day: '2026-11-12');
    closeSharedMonth('2026-11');

    expect(fn () => $this->sharer->share($expense, $this->sam, sharedDinner()))->toThrow(MonthIsClosed::class)
        ->and($expense->fresh())->not->toBeNull()
        ->and(LedgerEntry::query()->count())->toBe(0);
});

it('is refused for the closed month of the entry only when there is a card to mark', function (): void {
    $card = sharedCard();
    closeSharedMonth('2026-11');
    $paid = ownDinner($card);

    expect(fn () => $this->sharer->share($paid, $this->sam, sharedDinner(occurred_on: '2026-11-12')))->toThrow(MonthIsClosed::class)
        ->and([PersonalExpense::query()->count(), LedgerEntry::query()->count()])->toBe([1, 0]);

    $this->sharer->share(ownDinner(), $this->sam, sharedDinner(occurred_on: '2026-11-12'));
    expect([PersonalExpense::query()->count(), LedgerEntry::query()->count()])->toBe([1, 1]);
});

it('is refused when the card is not in use on the day of the entry', function (): void {
    $card = sharedCard();
    $expense = ownDinner($card);
    resolve(DebtEditor::class)->end($card, PersonalHome::month('2027-01'));

    expect(fn () => $this->sharer->share($expense, $this->sam, sharedDinner(occurred_on: '2027-01-02')))->toThrow(PersonalChangeRefused::class, 'The card is not in use that month.')
        ->and([PersonalExpense::query()->count(), LedgerEntry::query()->count()])->toBe([1, 0]);
});

it('marks the card that is given instead of the one of the expense, or none', function (): void {
    $card = sharedCard();
    $other = sharedCard();
    $expense = ownDinner($card);
    resolve(DebtEditor::class)->end($card, PersonalHome::month('2027-01'));

    $entry = $this->sharer->share($expense, $this->sam, sharedDinner(occurred_on: '2027-01-02'), ['card' => null]);
    expect($entry->occurred_on->toDateString())->toBe('2027-01-02')->and(CardMark::query()->count())->toBe(0)->and(PersonalExpense::query()->count())->toBe(0);

    $this->sharer->share(ownDinner($card), $this->sam, sharedDinner(), ['card' => $other]);
    expect(CardMark::query()->sole()->personal_debt_id)->toBe($other->id);
});

it('shares into a closed month when no card is given, whatever the expense had', function (): void {
    $card = sharedCard();
    closeSharedMonth('2026-11');

    $this->sharer->share(ownDinner($card), $this->sam, sharedDinner(occurred_on: '2026-11-12'), ['card' => null]);
    expect([PersonalExpense::query()->count(), LedgerEntry::query()->count(), CardMark::query()->count()])->toBe([0, 1, 0]);
});

it('makes one entry at the most when the expense is shared twice, or deleted while it is shared', function (Closure $meanwhile, int $entries): void {
    $expense = ownDinner();
    $first = true;
    // The other request finishes while this one, which has read the expense already, waits for its rate.
    Http::fake(['*' => function () use ($expense, $meanwhile, &$first) {
        if ($first) {
            $first = false;
            $meanwhile($expense);
        }

        return Http::response('{"base":"EUR","date":"2026-12-12","rates":{"SEK":11}}');
    }]);

    expect(fn () => $this->sharer->share($expense, $this->sam, sharedDinner(currency: 'EUR')))->toThrow(ModelNotFoundException::class)
        ->and(LedgerEntry::query()->count())->toBe($entries)
        ->and(PersonalExpense::query()->count())->toBe(0);
})->with([
    'shared' => [fn (PersonalExpense $expense) => test()->sharer->share($expense, test()->sam, sharedDinner()), 1],
    'deleted' => [fn (PersonalExpense $expense) => test()->editor->delete($expense), 0],
]);

it('asks for the rate first, then locks the household and then the owner', function (): void {
    $expense = ownDinner(sharedCard());
    $order = [];
    DB::listen(function ($query) use (&$order): void {
        if (preg_match('/from "(\w+)".* for (no key update|key share|update)$/', $query->sql, $matches) === 1) {
            $order[] = $matches[1];
        }
    });
    Http::fake(['*' => function () use (&$order) {
        $order[] = 'rate';

        return Http::response('{"base":"EUR","date":"2026-12-12","rates":{"SEK":11}}');
    }]);

    $entry = $this->sharer->share($expense, $this->sam, sharedDinner(currency: 'EUR'));

    expect($entry->base_total_minor)->toBe(660000)
        ->and(array_slice($order, 0, 4))->toBe(['rate', 'households', 'users', 'personal_months'])
        ->and(count(array_keys($order, 'rate', true)))->toBe(1);
});

it('refuses a rate typed by hand by its field, and does not repeat it', function (string $currency, string $rate, string $message): void {
    $expense = ownDinner();

    expect(fn () => $this->sharer->share($expense, $this->sam, sharedDinner(currency: $currency, rate: $rate)))
        ->toThrow(function (PersonalChangeRefused $refused) use ($message): void {
            expect($refused->field)->toBe('rate')->and($refused->getMessage())->toBe($message);
        })
        ->and($expense->fresh())->not->toBeNull()
        ->and(LedgerEntry::query()->count())->toBe(0);
})->with([
    'no number' => ['EUR', 'elva', 'The rate must be a number above zero.'],
    'zero' => ['EUR', '0', 'The rate must be a number above zero.'],
    'for the base currency' => ['SEK', '1.5', 'A rate cannot be given for an amount in the base currency.'],
]);

it('refuses a rate that cannot be had without telling of the expense', function (): void {
    $expense = ownDinner();
    Http::fake(['*' => Http::response('', 404)]);

    expect(fn () => $this->sharer->share($expense, $this->sam, sharedDinner(currency: 'EUR')))
        ->toThrow(fn (PersonalChangeRefused $refused) => expect($refused->field)->toBe('rate')->and($refused->getMessage())->not->toContain('2026'))
        ->and($expense->fresh())->not->toBeNull();
});
