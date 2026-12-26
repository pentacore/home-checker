<?php

declare(strict_types=1);

use App\Audit\Audit;
use App\Costs\Exceptions\MonthIsClosed;
use App\Households\MemberIncome;
use App\Ledger\EntryKind;
use App\Ledger\EntryRecorder;
use App\Ledger\LedgerEntry;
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
use App\Personal\Expenses\CardMarks;
use App\Personal\Expenses\ExpenseDraft;
use App\Personal\Expenses\ExpenseEditor;
use App\Personal\PersonalMonthEditor;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Support\PersonalHome;

beforeEach(function (): void {
    $this->travelTo('2026-12-17 10:00:00');

    $this->home = PersonalHome::make();
    $this->sam = $this->home->sam;
    $this->alex = User::factory()->inHousehold($this->home->household)->create(['name' => 'Alex', 'locale' => 'en']);
    // A month of the household is not known until everyone who shares its costs has an income.
    MemberIncome::factory()->for($this->alex)->create(['amount' => Money::of(4000000, 'SEK'), 'valid_from' => '2026-01-01']);
    $this->marks = resolve(CardMarks::class);
    $this->debts = resolve(DebtEditor::class);
    $this->recorder = resolve(EntryRecorder::class);
});

function markedCard(User $owner, string $name = 'Kortet', string $from = '2026-11'): PersonalDebt
{
    return PersonalHome::debt($owner, $name, DebtKind::Card, 0, $from, PersonalHome::plan($from, 0, way: PaymentWay::Full));
}

/**
 * The input of a dinner for 600 that is shared equally between Sam and Alex.
 *
 * @return array<string, mixed>
 */
function dinner(User $payer, string $day = '2026-12-12', EntryKind $kind = EntryKind::Expense): array
{
    $party = fn (User $member): Party => Party::of(PartyType::Member, $member->id);
    $others = array_filter([test()->sam, test()->alex], fn (User $member): bool => $kind === EntryKind::Expense || ! $member->is($payer));

    return [
        'kind' => $kind, 'occurred_on' => $day, 'description' => 'Middag', 'payer' => $party($payer), 'total_minor' => 60000, 'currency' => 'SEK',
        'split' => SplitMode::Equal, 'parts' => array_map(fn (User $member): array => ['party' => $party($member)], array_values($others)),
    ];
}

function dinnerEntry(User $payer, string $day = '2026-12-12', EntryKind $kind = EntryKind::Expense): LedgerEntry
{
    return test()->recorder->record(test()->home->household, test()->alex, dinner($payer, $day, $kind));
}

/**
 * The cards by entry id.
 *
 * @return array<int, string>
 */
function marksOf(User $owner): array
{
    return CardMark::query()->where('user_id', $owner->id)->orderBy('ledger_entry_id')->pluck('personal_debt_id', 'ledger_entry_id')->all();
}

function closeMarksMonth(User $owner, string $month): void
{
    $now = CarbonImmutable::now();
    test()->travelTo($month.'-17 10:00:00');
    $editor = resolve(PersonalMonthEditor::class);
    $editor->close($editor->open($owner, PersonalHome::month($month)), true);

    test()->travelTo($now);
}

it('marks, moves and takes away, and tells the history nothing', function (): void {
    [$card, $other] = [markedCard($this->sam), markedCard($this->sam, 'Andra kortet')];
    $entry = dinnerEntry($this->sam);
    $stored = $entry->fresh()?->toArray();
    $audits = Audit::query()->count();

    $this->marks->set($this->sam, $entry, $card);
    expect(marksOf($this->sam))->toBe([$entry->id => $card->id]);
    $this->marks->set($this->sam, $entry, $other);
    expect(marksOf($this->sam))->toBe([$entry->id => $other->id]);
    $this->marks->set($this->sam, $entry, null);
    $this->marks->set($this->sam, $entry, null);

    expect(marksOf($this->sam))->toBe([])
        ->and(Audit::query()->count())->toBe($audits)
        ->and($entry->fresh()?->toArray())->toBe($stored);
});

it('lets a contributor mark what they paid', function (): void {
    $kim = $this->home->kim;
    $entry = dinnerEntry($kim);
    $this->marks->set($kim, $entry, $card = markedCard($kim));

    expect(marksOf($kim))->toBe([$entry->id => $card->id]);
});

it('takes only a card in use in the month of the purchase', function (): void {
    $card = markedCard($this->sam);
    $this->debts->end($card, PersonalHome::month('2027-02'));

    foreach ([[$card, '2026-10-31'], [$card, '2027-02-01'], [PersonalHome::debt($this->sam), '2026-12-12']] as [$debt, $day]) {
        expect(fn () => $this->marks->set($this->sam, dinnerEntry($this->sam, $day), $debt))->toThrow(PersonalChangeRefused::class, 'The card is not in use that month.');
    }

    foreach (['2026-11-01', '2027-01-31'] as $day) {
        $this->marks->set($this->sam, dinnerEntry($this->sam, $day), $card);
    }

    expect(marksOf($this->sam))->toHaveCount(2);
});

it('knows no entry the owner did not pay, nor the card of someone else', function (): void {
    $card = markedCard($this->sam);
    $other = PersonalHome::make();
    $gone = dinnerEntry($this->sam);
    $this->recorder->remove($gone);

    $foreign = LedgerEntry::factory()->paidBy(Party::of(PartyType::Member, $this->sam->id))->create(['household_id' => $other->household->id]);

    foreach ([dinnerEntry($this->alex), dinnerEntry($this->sam, kind: EntryKind::Debt), dinnerEntry($this->sam, kind: EntryKind::Payment), $foreign, $gone] as $entry) {
        expect(fn () => $this->marks->set($this->sam, $entry, $card))->toThrow(ModelNotFoundException::class)
            ->and(fn () => $this->marks->set($this->sam, $entry, null))->toThrow(ModelNotFoundException::class);
    }

    expect(fn () => $this->marks->set($this->sam, dinnerEntry($this->sam), markedCard($this->home->kim)))->toThrow(ModelNotFoundException::class)
        ->and(CardMark::query()->count())->toBe(0);
});

it('answers an entry deleted in the middle as one that is gone', function (): void {
    $card = markedCard($this->sam);
    $entry = dinnerEntry($this->sam);
    DB::listen(function ($query) use ($entry): void {
        // The last look at the marks before one is written.
        if (str_starts_with($query->sql, 'select') && str_contains($query->sql, 'personal_card_marks')) {
            DB::table('ledger_entries')->where('id', $entry->id)->delete();
        }
    });

    expect(fn () => $this->marks->set($this->sam, $entry, $card))->toThrow(ModelNotFoundException::class);
});

it('refuses a change of a mark in the closed month of its owner', function (): void {
    [$card, $other] = [markedCard($this->sam), markedCard($this->sam, 'Andra kortet')];
    [$marked, $unmarked] = [dinnerEntry($this->sam, '2026-11-12'), dinnerEntry($this->sam, '2026-11-13')];
    $this->marks->set($this->sam, $marked, $card);
    closeMarksMonth($this->sam, '2026-11');

    foreach ([[$marked, $other], [$marked, null], [$unmarked, $card]] as [$entry, $debt]) {
        expect(fn () => $this->marks->set($this->sam, $entry, $debt))->toThrow(MonthIsClosed::class);
    }

    // Nothing changes.
    $this->marks->set($this->sam, $marked, $card);
    $this->marks->set($this->sam, $unmarked, null);

    expect(marksOf($this->sam))->toBe([$marked->id => $card->id]);
});

it('answers a change by someone else the same, whatever the mark and the month', function (string $state, array $body): void {
    // The same change of an entry with nothing about it is what the answer is compared to.
    [$plain, $entry] = [dinnerEntry($this->sam, '2026-11-12'), dinnerEntry($this->sam, '2026-11-12')];

    if ($state !== 'nothing') {
        $this->marks->set($this->sam, $entry, $card = markedCard($this->sam));
    }

    if ($state === 'a mark that does not count') {
        foreach ([$plain, $entry] as $changed) {
            $this->recorder->replace($changed, $this->alex, dinner($this->alex, '2026-11-12'));
        }

        $this->debts->end($card, PersonalHome::month('2026-11')->addMonth());
    }

    $this->actingAs($this->alex);
    $party = fn (User $member): array => ['type' => 'member', 'id' => $member->id];
    $answer = function (LedgerEntry $changed) use ($body, $party): array {
        $uri = '/api/v1/ledger/entries/'.$changed->id;
        $response = $body === [] ? $this->deleteJson($uri) : $this->putJson($uri, [
            'kind' => 'expense', 'occurred_on' => $body['day'], 'description' => 'Middag', 'payer' => $party($body['payer'] === 'Alex' ? $this->alex : $this->sam),
            'total_minor' => 60000, 'currency' => 'SEK', 'split' => 'equal', 'parts' => [['party' => $party($this->sam)], ['party' => $party($this->alex)]],
        ]);

        return [$response->getStatusCode(), str_replace('"id":'.$changed->id.',', '"id":0,', (string) $response->getContent())];
    };

    $expected = $answer($plain);

    if ($state === 'marked and closed') {
        closeMarksMonth($this->sam, '2026-11');
    }

    expect($answer($entry))->toBe($expected)
        ->and($expected[0])->toBe($body === [] ? 204 : 200)
        ->and($entry->fresh()?->occurred_on->toDateString())->toBe($body['day'] ?? null)
        ->and(CardMark::query()->count())->toBe($state === 'nothing' || $body === [] ? 0 : 1);
})->with(['nothing', 'marked', 'marked and closed', 'a mark that does not count'])->with([
    'another payer' => [['payer' => 'Alex', 'day' => '2026-11-12']],
    'another month' => [['payer' => 'Sam', 'day' => '2026-12-01']],
    'a month without the card' => [['payer' => 'Sam', 'day' => '2025-01-01']],
    'deleted' => [[]],
]);

it('neither deletes a card with a purchase nor ends it before one, and does not name the purchase', function (bool $shared): void {
    $card = markedCard($this->sam);

    if ($shared) {
        $this->marks->set($this->sam, dinnerEntry($this->sam), $card);
    } else {
        resolve(ExpenseEditor::class)->create($this->sam, new ExpenseDraft(CarbonImmutable::parse('2026-12-12'), 'Middag', Money::of(60000, 'SEK'), null, null, $card));
    }

    foreach ([fn () => $this->debts->delete($card), fn () => $this->debts->end($card, PersonalHome::month('2026-12'))] as $change) {
        expect($change)->toThrow(fn (PersonalChangeRefused $refused) => expect($refused->getMessage())->toContain('marked')->not->toContain('Middag')
            ->not->toContain('600')
            ->not->toContain('2026')
            ->not->toContain('December'));
    }

    $this->debts->end($card, PersonalHome::month('2027-01'));
    expect($card->fresh()?->ended_from?->toDateString())->toBe('2027-01-01');
})->with(['an own expense' => false, 'a shared one' => true]);

it('lets a card go when someone else made its marks count for nothing', function (Closure $change): void {
    $card = markedCard($this->sam);
    $entry = dinnerEntry($this->sam);
    $this->marks->set($this->sam, $entry, $card);
    $this->recorder->replace($entry, $this->alex, $change());

    $this->debts->end($card, PersonalHome::month('2026-12'));
    $this->debts->resume($card);
    $this->debts->delete($card);
    DB::statement('SET CONSTRAINTS ALL IMMEDIATE');

    expect(PersonalDebt::query()->count())->toBe(0)->and(CardMark::query()->count())->toBe(0)->and($entry->fresh())->not->toBeNull();
})->with([
    'another payer' => [fn (): array => dinner(test()->alex)],
    'no expense any more' => [fn (): array => dinner(test()->sam, kind: EntryKind::Debt)],
    'before the card' => [fn (): array => dinner(test()->sam, '2026-10-31')],
]);

it('keeps one mark an entry and person, and no card goes from under it', function (): void {
    $card = markedCard($this->sam);
    $entry = dinnerEntry($this->sam);
    $this->marks->set($this->sam, $entry, $card);

    expect(fn () => DB::transaction(fn () => CardMark::factory()->create(['user_id' => $this->sam->id, 'ledger_entry_id' => $entry->id, 'personal_debt_id' => $card->id])))->toThrow(QueryException::class, 'personal_card_marks_user_id_ledger_entry_id_unique')
        ->and(fn () => DB::transaction(function () use ($card): void {
            $card->delete();
            DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
        }))->toThrow(QueryException::class, 'personal_card_marks_personal_debt_id_foreign');
});
