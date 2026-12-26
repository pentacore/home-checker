<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Households\Household;
use App\Households\MemberIncome;
use App\Ledger\EntryKind;
use App\Ledger\EntryRecorder;
use App\Ledger\LedgerEntry;
use App\Ledger\Party;
use App\Ledger\PartyType;
use App\Ledger\SplitMode;
use App\Models\User;
use App\Money\Money;
use App\Personal\Debts\DebtKind;
use App\Personal\Debts\PaymentWay;
use App\Personal\Debts\PersonalDebt;
use App\Personal\Expenses\CardMarks;
use App\Personal\Expenses\ExpenseDraft;
use App\Personal\Expenses\ExpenseEditor;
use App\Personal\Expenses\PersonalExpense;
use App\Personal\PersonalMonth;
use App\Personal\PersonalMonthEditor;
use App\Personal\PersonalMonths;
use App\Personal\PersonalMonthView;
use Carbon\CarbonImmutable;
use LogicException;

/**
 * A household for the tests of the expenses, with the figures of their example: Sam and Alex earn the same and share 12 000 a
 * month, so that each carries 6 000. Sam's pay is 25 000 and Alex' 20 000.
 */
final readonly class SpendingHome
{
    private function __construct(public Household $household, public User $sam, public User $alex) {}

    public static function make(): self
    {
        $household = Household::factory()->create(['name' => 'Home', 'transfer_rounding_minor' => 100]);
        $sam = User::factory()->inHousehold($household)->create(['name' => 'Sam', 'locale' => 'en']);
        $alex = User::factory()->inHousehold($household)->create(['name' => 'Alex', 'locale' => 'en']);
        $household->update(['payer_id' => $sam->id]);

        foreach ([[$sam, 2500000], [$alex, 2000000]] as [$member, $pay]) {
            MemberIncome::factory()->for($member)->create(['amount' => Money::of(4000000, 'SEK'), 'valid_from' => '2026-01-01']);
            PersonalHome::pay($member, $pay);
        }

        PersonalHome::cost($household, 1200000);

        return new self($household, $sam, $alex);
    }

    /**
     * What else Sam has in December 2026: subscriptions for 640, 1 000 on a loan, and expenses of 3 200 and 850.
     */
    public function withExample(): self
    {
        PersonalHome::payment($this->sam, 'Abonnemang', 64000);
        PersonalHome::debt($this->sam);
        $this->expense(320000, '2026-12-05', 'Veckohandling');
        $this->expense(85000, '2026-12-10', 'Bio');

        return $this;
    }

    /**
     * An own expense, of Sam unless said.
     */
    public function expense(int $minor, string $day = '2026-12-05', string $description = 'Bio', string $currency = 'SEK', ?string $rate = null, ?PersonalDebt $card = null, ?User $owner = null): PersonalExpense
    {
        return resolve(ExpenseEditor::class)->create($owner ?? $this->sam, new ExpenseDraft(CarbonImmutable::parse($day), $description, Money::of($minor, $currency), $rate, null, $card));
    }

    /**
     * An entry of the ledger that Alex writes: an expense shared equally by the two, or a loan or repayment from one to the other.
     */
    public function entry(User $payer, int $minor = 60000, string $day = '2026-12-12', EntryKind $kind = EntryKind::Expense, string $currency = 'SEK', ?string $rate = null, ?PersonalDebt $card = null, ?int $categoryId = null): LedgerEntry
    {
        $entry = resolve(EntryRecorder::class)->record($this->household, $this->alex, $this->input($payer, $minor, $day, $kind, $currency, $rate, $categoryId));

        if ($card instanceof PersonalDebt) {
            resolve(CardMarks::class)->set($payer, $entry, $card);
        }

        return $entry;
    }

    /**
     * @return array{kind: EntryKind, occurred_on: string, description: string, payer: Party, total_minor: int, currency: string, rate: ?string, split: SplitMode, parts: list<array{party: Party}>, category_id: ?int}
     */
    public function input(User $payer, int $minor = 60000, string $day = '2026-12-12', EntryKind $kind = EntryKind::Expense, string $currency = 'SEK', ?string $rate = null, ?int $categoryId = null): array
    {
        $holders = array_filter([$this->sam, $this->alex], fn (User $member): bool => $kind === EntryKind::Expense || ! $member->is($payer));

        return [
            'kind' => $kind, 'occurred_on' => $day, 'description' => 'Middag', 'payer' => self::party($payer), 'total_minor' => $minor, 'currency' => $currency, 'rate' => $rate,
            'split' => SplitMode::Equal, 'parts' => array_map(fn (User $member): array => ['party' => self::party($member)], array_values($holders)), 'category_id' => $categoryId,
        ];
    }

    /**
     * A card nothing is owed on, in use from January 2026.
     */
    public function card(?User $owner = null, string $name = 'Kortet'): PersonalDebt
    {
        return PersonalHome::debt($owner ?? $this->sam, $name, DebtKind::Card, 0, '2026-01', PersonalHome::plan('2026-01', 0, way: PaymentWay::Full));
    }

    /**
     * The month of a person, stored or to come, read anew.
     */
    public function month(?User $owner = null, string $month = '2026-12'): PersonalMonthView
    {
        $reader = User::query()->findOrFail(($owner ?? $this->sam)->id);
        $first = PersonalHome::month($month);

        return $first->isFuture()
            ? array_find(PersonalMonths::coming($reader), fn (PersonalMonthView $view): bool => $view->month->equalTo($first)) ?? throw new LogicException('The month is not one of the coming.')
            : PersonalMonths::showOrFail($reader, $first);
    }

    /**
     * Opens a month of Sam's, or gives the one that is open.
     */
    public function open(string $month = '2026-12'): PersonalMonth
    {
        return resolve(PersonalMonthEditor::class)->open($this->sam, PersonalHome::month($month));
    }

    public function close(bool $confirmed = true): PersonalMonth
    {
        $month = $this->open();
        resolve(PersonalMonthEditor::class)->close($month, $confirmed);

        return $month->refresh();
    }

    public static function party(User $member): Party
    {
        return Party::of(PartyType::Member, $member->id);
    }
}
