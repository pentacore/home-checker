<?php

declare(strict_types=1);

use App\Categories\Category;
use App\Households\Contact;
use App\Ledger\EntryKind;
use App\Ledger\EntryRecorder;
use App\Ledger\LedgerEntry;
use App\Ledger\LedgerShare;
use App\Ledger\MemberEntries;
use App\Ledger\MemberEntry;
use App\Ledger\Party;
use App\Ledger\PartyType;
use App\Ledger\SplitMode;
use App\Models\User;
use App\Personal\Debts\DebtEditor;
use App\Personal\Expenses\MonthSpending;
use App\Personal\Expenses\PersonalExpense;
use App\Personal\Expenses\SpendingOfMonth;
use App\Personal\PersonalMonth;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Support\PersonalHome;
use Tests\Support\SpendingHome;

beforeEach(function (): void {
    $this->travelTo('2026-12-17 10:00:00');

    $this->home = SpendingHome::make();
    $this->sam = $this->home->sam;
    $this->alex = $this->home->alex;
});

/**
 * @return list<MemberEntry>
 */
function entriesOf(User $member, string $from = '2026-12-01', string $to = '2026-12-31'): array
{
    return MemberEntries::of($member, CarbonImmutable::parse($from), CarbonImmutable::parse($to));
}

function spendingOf(User $owner, string $month = '2026-12'): SpendingOfMonth
{
    return MonthSpending::for(User::query()->findOrFail($owner->id), PersonalHome::month($month), PersonalHome::month($month))->in(PersonalHome::month($month));
}

/**
 * @return array{int, int, int, int} expenses, moves, upcoming, on card
 */
function sumsOf(SpendingOfMonth $spending): array
{
    return [$spending->expensesMinor, $spending->movesMinor, $spending->upcomingMinor, $spending->onCardMinor];
}

it('reads the entries a member paid or holds a share of, in the base currency', function (): void {
    $category = Category::factory()->for($this->home->household)->create();
    $loan = $this->home->entry($this->alex, 10000, '2026-12-31', EntryKind::Debt);
    $dinner = $this->home->entry($this->sam, 6001, '2026-12-01', currency: 'EUR', rate: '10', categoryId: $category->id);
    $this->home->entry($this->sam, 100, '2026-11-30');
    $this->home->entry($this->sam, 100, '2027-01-01');

    $rows = fn (User $member): array => array_map(fn (MemberEntry $entry): array => [$entry->id, $entry->kind, $entry->occurredOn->toDateString(), $entry->description, $entry->categoryId, $entry->paidByMember, $entry->totalMinor, $entry->shareMinor], entriesOf($member));
    $sams = $rows($this->sam);
    $alexs = $rows($this->alex);

    expect($sams)->toBe([
        [$dinner->id, EntryKind::Expense, '2026-12-01', 'Middag', $category->id, true, 60010, $dinner->shares[0]->base_amount_minor],
        [$loan->id, EntryKind::Debt, '2026-12-31', 'Middag', null, false, 10000, 10000],
    ])
        ->and($alexs)->toBe([
            [$dinner->id, EntryKind::Expense, '2026-12-01', 'Middag', $category->id, false, 60010, $dinner->shares[1]->base_amount_minor],
            [$loan->id, EntryKind::Debt, '2026-12-31', 'Middag', null, true, 10000, 0],
        ])
        ->and($sams[0][7] + $alexs[0][7])->toBe(60010);

    $this->sam->forceFill(['deactivated_at' => now()])->save();
    expect($rows($this->sam))->toBe($sams);
});

it('reads no entry the member has nothing in', function (): void {
    $household = $this->home->household;
    // A contact can have the id of a member.
    $robin = Party::of(PartyType::Contact, Contact::factory()->for($household)->create(['id' => $this->sam->id])->id);
    $entry = [...$this->home->input($this->alex), 'split' => SplitMode::Amounts];
    $recorder = resolve(EntryRecorder::class);

    $recorder->record($household, $this->alex, [...$entry, 'parts' => [['party' => $robin, 'amount_minor' => 60000], ['party' => SpendingHome::party($this->sam), 'amount_minor' => 0]]]);
    $recorder->record($household, $this->alex, [...$entry, 'payer' => $robin, 'parts' => [['party' => SpendingHome::party($this->alex), 'amount_minor' => 60000]]]);

    $foreign = LedgerEntry::factory()->paidBy(SpendingHome::party($this->sam))->create(['household_id' => PersonalHome::make()->household->id, 'occurred_on' => '2026-12-12']);
    LedgerShare::factory()->for($foreign, 'entry')->create(['party_type' => PartyType::Member, 'party_id' => $this->sam->id]);

    expect(entriesOf($this->sam))->toBe([])->and(entriesOf($this->alex))->toHaveCount(2);
});

it('sums what left the money of the owner, what a card paid and what was lent', function (): void {
    $card = $this->home->card();
    $own = [$this->home->expense(1000, '2026-12-01'), $this->home->expense(200, '2026-12-31'), $this->home->expense(30000, card: $card)];
    $this->home->expense(7, owner: $this->alex);
    $this->home->expense(7, '2026-11-30');
    $this->home->expense(7, '2027-01-01');

    $shared = [
        $this->home->entry($this->sam, 4000, '2026-12-02'),
        $this->home->entry($this->sam, 60000, '2026-12-03', card: $card),
        $this->home->entry($this->alex, 9000, '2026-12-04'),
        $this->home->entry($this->sam, 500, '2026-12-30'),
        $this->home->entry($this->sam, 90000, '2026-12-31', card: $card),
    ];
    $moves = [
        $this->home->entry($this->sam, 700, '2026-12-05', EntryKind::Debt),
        $this->home->entry($this->alex, 100, '2026-12-06', EntryKind::Payment),
        $this->home->entry($this->alex, 20, '2026-12-28', EntryKind::Debt),
        $this->home->entry($this->sam, 3, '2026-12-28', EntryKind::Payment),
    ];

    $sams = spendingOf($this->sam);
    expect(sumsOf($sams))->toBe([5700, -583, 700, 180000])
        ->and(array_map(fn (PersonalExpense $expense): string => $expense->id, $sams->own))->toEqualCanonicalizing(array_column($own, 'id'))
        ->and(array_map(fn (MemberEntry $entry): int => $entry->id, $sams->shared))->toBe(array_column($shared, 'id'))
        ->and(array_map(fn (MemberEntry $entry): int => $entry->id, $sams->moves))->toBe(array_column($moves, 'id'))
        ->and(sumsOf(spendingOf($this->alex)))->toBe([9007, 583, 0, 0])
        ->and([$sams->movesOutMinor, spendingOf($this->alex)->movesOutMinor])->toBe([703, 120]);
});

it('stops calling an expense coming when its day is there, and changes no sum', function (): void {
    $this->home->expense(1000, '2026-12-20');
    $this->home->entry($this->sam, 500, '2026-12-20');

    expect(sumsOf(spendingOf($this->sam)))->toBe([1500, 0, 1500, 0]);
    $this->travelTo('2026-12-20 00:00:00');
    expect(sumsOf(spendingOf($this->sam)))->toBe([1500, 0, 0, 0]);
});

it('goes by a card mark only as long as it counts', function (): void {
    $entry = $this->home->entry($this->sam, card: $this->home->card());
    $replace = fn (array $data): LedgerEntry => resolve(EntryRecorder::class)->replace($entry, $this->alex, $data);
    expect(sumsOf(spendingOf($this->sam)))->toBe([0, 0, 0, 60000]);

    // Alex paid it after all, whose own mark does not say anything about Sam.
    $replace($this->home->input($this->alex));
    expect(sumsOf(spendingOf($this->sam)))->toBe([0, 0, 0, 0])
        ->and(sumsOf(spendingOf($this->alex)))->toBe([60000, 0, 0, 0]);

    $replace($this->home->input($this->sam, kind: EntryKind::Payment));
    expect(sumsOf(spendingOf($this->sam)))->toBe([0, -60000, 0, 0]);

    $replace($this->home->input($this->sam, day: '2025-12-12'));
    expect(sumsOf(spendingOf($this->sam, '2025-12')))->toBe([60000, 0, 0, 0]);

    $replace($this->home->input($this->sam));
    expect(sumsOf(spendingOf($this->sam)))->toBe([0, 0, 0, 60000]);
});

it('counts a purchase on a card that is ended later', function (): void {
    $card = $this->home->card();
    $this->home->expense(1000, card: $card);
    $this->home->entry($this->sam, card: $card);

    resolve(DebtEditor::class)->end($card, PersonalHome::month('2027-01'));

    expect(sumsOf(spendingOf($this->sam)))->toBe([0, 0, 0, 61000]);
});

it('leaves the ledger out of a month opened before the upgrade, and of no other', function (): void {
    PersonalMonth::factory()->for($this->sam)->create(['month' => '2026-11-01', 'counts_ledger' => false]);
    PersonalMonth::factory()->for($this->sam)->create(['month' => '2026-12-01']);
    PersonalMonth::factory()->for($this->alex)->create(['month' => '2026-12-01', 'counts_ledger' => false]);

    foreach (['2026-10-12', '2026-11-12', '2026-12-12'] as $day) {
        $this->home->expense(1000, $day, card: $day === '2026-11-12' ? $this->home->card() : null);
        $this->home->entry($this->sam, day: $day);
        $this->home->entry($this->sam, 500, $day, EntryKind::Payment);
    }

    $spending = MonthSpending::for($this->sam, PersonalHome::month('2026-10'), PersonalHome::month('2026-12'));
    $november = $spending->in(PersonalHome::month('2026-11'));

    expect(sumsOf($spending->in(PersonalHome::month('2026-10'))))->toBe([61000, -500, 0, 0])
        ->and(sumsOf($november))->toBe([0, 0, 0, 1000])
        ->and([$november->shared, $november->moves, count($november->own)])->toBe([[], [], 1])
        ->and(sumsOf($spending->in(PersonalHome::month('2026-12'))))->toBe([61000, -500, 0, 0]);
});

it('takes any day of a month, and knows only the months it has read', function (): void {
    $this->home->expense(1000, '2026-11-30');
    $spending = MonthSpending::for($this->sam, CarbonImmutable::parse('2026-11-20'), CarbonImmutable::parse('2026-12-02'));

    expect($spending->in(CarbonImmutable::parse('2026-11-05'))->expensesMinor)->toBe(1000)
        ->and($spending->in(CarbonImmutable::parse('2026-12-31'))->expensesMinor)->toBe(0)
        ->and(fn (): SpendingOfMonth => $spending->in(PersonalHome::month('2026-10')))->toThrow(InvalidArgumentException::class)
        ->and(fn (): SpendingOfMonth => $spending->in(PersonalHome::month('2027-01')))->toThrow(InvalidArgumentException::class);
});

it('asks the same few queries however many months and entries there are', function (): void {
    // A new card each time, or one that is loaded for each mark would not show.
    $fill = function (string $day): void {
        $card = $this->home->card();
        $this->home->expense(1000, $day, card: $card);
        $this->home->entry($this->sam, day: $day, card: $card);
        $this->home->entry($this->alex, day: $day, kind: EntryKind::Debt);
    };
    $queries = function (string $from): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $spending = MonthSpending::for(User::query()->findOrFail($this->sam->id), PersonalHome::month($from), PersonalHome::month('2026-12'));

        for ($month = PersonalHome::month($from); $month <= PersonalHome::month('2026-12'); $month = $month->addMonth()) {
            expect($spending->in($month)->onCardMinor)->toBeGreaterThan(0);
        }

        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };

    $fill('2026-12-12');
    $one = $queries('2026-12');

    foreach (range(1, 11) as $month) {
        $fill(sprintf('2026-%02d-12', $month));
        $fill(sprintf('2026-%02d-13', $month));
    }

    expect($queries('2026-01'))->toBe($one)->and($one)->toBeLessThan(12);
});
