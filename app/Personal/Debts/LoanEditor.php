<?php

declare(strict_types=1);

namespace App\Personal\Debts;

use App\Costs\LineConverter;
use App\Models\User;
use App\Money\CurrencyMismatch;
use App\Money\Money;
use App\Personal\Exceptions\PersonalChangeRefused;
use App\Personal\PersonalLimits;
use App\Personal\PersonalPayment;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use SensitiveParameter;

/**
 * The only way to change the loans of a collected debt, with their balances and terms, and to make such a debt. Its name, its
 * plans and its end are changed with `DebtEditor`, as those of any other.
 *
 * Each change is one transaction, locked, followed and refused as `DebtEditor` says, with the same care for what is logged.
 */
final readonly class LoanEditor
{
    /** The most loans a debt may have. The text of `PersonalChangeRefused::tooManyLoans()` has the same number. */
    public const int MAX_LOANS = 20;

    public function __construct(private DebtChanges $changes, private DebtMoves $moves) {}

    /**
     * Adds a collected debt with its first loans and plan. A payment it replaces ends before the first payment of the debt, and
     * so do the debts that move into it.
     *
     * @param  list<PersonalDebt>  $moves  the debts that the loans marked `cameWithMove` were before; none when none is
     *
     * @throws CurrencyMismatch when a loan is not in the currency of the debt
     * @throws PersonalChangeRefused when there are too many debts or loans, the loans are too large together, the plan or the category does not fit, a loan lacks a minimum, the payment cannot be replaced, a debt cannot move or lacks a loan, or a loan that came with a move is marked as new
     * @throws ModelNotFoundException when the person, the payment or a debt that moves is gone by now
     */
    public function create(User $owner, #[SensitiveParameter] CollectedDraft $draft, ?PersonalPayment $replaces = null, #[SensitiveParameter] array $moves = []): PersonalDebt
    {
        PersonalLimits::assertTexts($draft->name, $draft->comment);
        PersonalLimits::assertMonth($draft->month);
        DebtChanges::assertPlan($draft->plan);
        throw_unless($draft->plan->from->equalTo($draft->month), InvalidArgumentException::class, 'The first plan starts in the month of the balances.');
        $this->assertLoans($draft->loans);
        $this->assertCurrency($draft->currency, $draft->loans);
        $this->refuseUnlessMarked($draft->loans, $moves);

        return DB::transaction(function () use ($owner, $draft, $replaces, $moves): PersonalDebt {
            $debt = $this->changes->create($owner, $draft, DebtKind::Collected, $draft->currency);
            $this->putLoans($debt, $draft->month, $draft->loans);
            $this->moves->move($debt, $draft->month, $moves);
            $this->refuseIfTooLarge($debt, $draft->month);
            $this->changes->refuseWithoutMinimum($debt, $draft->month, before: []);
            $this->changes->start($debt, $draft->plan->dueFrom, $replaces);

            return $debt;
        });
    }

    /**
     * Adds loans from a month on, after those there are, and moves the debts that some of them were before.
     *
     * @param  non-empty-list<LoanDraft>  $loans
     * @param  list<PersonalDebt>  $moves  as in `create()`
     * @return list<DebtLoan>
     *
     * @throws CurrencyMismatch when a loan is not in the currency of the debt
     * @throws PersonalChangeRefused when the debt is not collected or gets too many loans, or too large ones together, the month is before it or its line is closed, a loan would lack a minimum, a debt cannot move or lacks a loan, or a loan that came with a move is marked as new
     * @throws ModelNotFoundException when the debt, or one that moves, is gone by now
     */
    public function add(PersonalDebt $debt, CarbonImmutable $month, #[SensitiveParameter] array $loans, #[SensitiveParameter] array $moves = []): array
    {
        $month = $month->startOfMonth();
        PersonalLimits::assertMonth($month);
        $this->assertLoans($loans);
        $this->refuseUnlessMarked($loans, $moves);

        return DB::transaction(function () use ($debt, $month, $loans, $moves): array {
            $current = $this->collected($this->changes->lock($debt->id));
            $this->assertCurrency($current->currency, $loans);
            $this->changes->refuseBeforeStart($current, $month, 'month');
            $this->changes->refuseIfSettled($current, [$month->toDateString()], whenPaid: false);

            $before = $this->changes->withoutMinimum($current, $month);
            $added = $this->putLoans($current, $month, $loans);
            $this->moves->move($current, $month, $moves);
            $this->refuseIfTooLarge($current, $month);
            $this->changes->refuseWithoutMinimum($current, $month, $before);
            $this->changes->follow($current);

            return $added;
        });
    }

    /**
     * @throws ModelNotFoundException when the loan is gone by now
     */
    public function rename(DebtLoan $loan, #[SensitiveParameter] string $name): void
    {
        PersonalLimits::assertTexts($name, null);

        DB::transaction(function () use ($loan, $name): void {
            $current = $this->changes->lockOf('loans', $loan->id);
            $current->loans()->findOrFail($loan->id)->update(['name' => $name]);
            $this->changes->follow($current);
        });
    }

    /**
     * Tells whether the loan was taken in its first month, and not only followed from then. It is only for the history, so it can
     * be changed whatever is closed, and no line follows it.
     *
     * The older balances of the debt have in them what was owed on the loans it began with, so none of those is marked as new
     * while there are any. A loan added later is in none of them.
     *
     * @throws PersonalChangeRefused when it would be new, but came with a move or is in older balances
     * @throws ModelNotFoundException when the loan is gone by now
     */
    public function mark(DebtLoan $loan, bool $isNew): void
    {
        DB::transaction(function () use ($loan, $isNew): void {
            $current = $this->changes->lockOf('loans', $loan->id);
            $stored = $current->loans()->findOrFail($loan->id);

            if ($isNew && ! $stored->is_new) {
                throw_if($stored->came_with_move, PersonalChangeRefused::loanCameWithMoveIsNotNew());
                throw_if($current->firstLoans()->contains($stored) && $current->olderBalances()->exists(), PersonalChangeRefused::newDebtHasOlder(isMarked: true));
            }

            $stored->update(['is_new' => $isNew]);
        });
    }

    /**
     * Deletes a loan entered by mistake, with its balances and terms.
     *
     * @throws PersonalChangeRefused when it is the only one, or the only one that came with a move, the debt has a line that is closed or paid in its first month or later, it is the last one that the older balances are about, or another loan would lack a minimum
     * @throws ModelNotFoundException when the loan is gone by now
     */
    public function remove(DebtLoan $loan): void
    {
        DB::transaction(function () use ($loan): void {
            $current = $this->changes->lockOf('loans', $loan->id);
            $stored = $current->loans()->findOrFail($loan->id);
            throw_if($stored->came_with_move && count($this->moves->loansFrom($current, $stored->startsFrom())) === 1, PersonalChangeRefused::loanCameWithMove());
            throw_if($current->loans()->count() === 1, PersonalChangeRefused::onlyLoan());
            $this->changes->refuseIfSettledSince($current, $stored->startsFrom(), PersonalChangeRefused::loanIsPaid());

            // Its minimum may have paid interest of the others.
            $before = $this->changes->withoutMinimum($current, $stored->startsFrom());
            $stored->delete();
            throw_if($current->load('loans')->loansWithOlder()->isEmpty() && $current->olderBalances()->exists(), PersonalChangeRefused::loanHasOlder());
            $this->changes->refuseWithoutMinimum($current, $stored->startsFrom(), $before);
            $this->changes->follow($current);
        });
    }

    /**
     * Sets the interest and the minimum of a loan from a month on, in place of terms that start in the same month.
     *
     * @throws PersonalChangeRefused when the month is before the loan or settled, or a loan would lack a minimum
     * @throws ModelNotFoundException when the loan is gone by now
     */
    public function setTerms(DebtLoan $loan, #[SensitiveParameter] LoanRate $terms): DebtLoanTerms
    {
        $this->assertTerms($terms);

        return DB::transaction(function () use ($loan, $terms): DebtLoanTerms {
            $current = $this->changes->lockOf('loans', $loan->id);
            $stored = $current->loans()->findOrFail($loan->id);
            $this->changes->refuseBeforeStart($stored, $terms->from, 'from');
            $this->changes->refuseIfSettled($current, [$terms->from->toDateString()], whenPaid: true);

            $before = $this->changes->withoutMinimum($current, $terms->from, $stored);
            $put = $this->putTerms($stored, $terms);
            $this->changes->refuseWithoutMinimum($current, $terms->from, $before);
            $this->changes->follow($current);

            return $put;
        });
    }

    /**
     * Deletes terms, so that the ones before them apply from their month on.
     *
     * @throws PersonalChangeRefused when they are the first of the loan, their month is settled, or a loan would lack a minimum
     * @throws ModelNotFoundException when the terms are gone by now
     */
    public function removeTerms(DebtLoanTerms $terms): void
    {
        DB::transaction(function () use ($terms): void {
            $current = $this->changes->lockOf('loans.terms', $terms->id);
            $loan = $current->loans()->findOrFail($terms->loan_id);
            $stored = $loan->terms()->findOrFail($terms->id);
            throw_if($loan->terms()->firstOrFail()->is($stored), PersonalChangeRefused::onlyEntry());
            $this->changes->refuseIfSettled($current, [$stored->valid_from->toDateString()], whenPaid: true);

            $before = $this->changes->withoutMinimum($current, $stored->valid_from, $loan);
            $stored->delete();
            $this->changes->refuseWithoutMinimum($current, $stored->valid_from, $before);
            $this->changes->follow($current);
        });
    }

    /**
     * Sets what is owed on some of the loans before the payment of a month, in place of balances of the same month and what was
     * borrowed with those. The loans left out go on as they were. All are stored, or none.
     *
     * @param  array<string, Money>  $balances  by the loan's id
     * @param  array<string, Money>  $borrowed  by the loan's id, for loans in `$balances`: how much of the balance is new borrowing, for the history alone
     * @return bool whether any was added, and not only put in place of another
     *
     * @throws CurrencyMismatch when an amount is not in the currency of the debt
     * @throws PersonalChangeRefused when the debt is not collected, the month is before a loan or its line is closed, the loans are too large together, one lacks a minimum, or something is borrowed with the first balance of a loan or above its balance
     * @throws ModelNotFoundException when the debt or a loan is gone by now, or a loan is that of another debt
     */
    public function setBalances(PersonalDebt $debt, CarbonImmutable $month, #[SensitiveParameter] array $balances, #[SensitiveParameter] array $borrowed = []): bool
    {
        $month = $month->startOfMonth();
        PersonalLimits::assertMonth($month);
        throw_if(array_diff_key($borrowed, $balances) !== [], InvalidArgumentException::class, 'What is borrowed is part of a balance.');

        foreach ([...array_values($balances), ...array_values($borrowed)] as $amount) {
            PersonalLimits::assertAmount($amount);
        }

        return DB::transaction(function () use ($debt, $month, $balances, $borrowed): bool {
            $current = $this->collected($this->changes->lock($debt->id));
            $this->changes->refuseIfSettled($current, [$month->toDateString()], whenPaid: false);
            $loans = $current->loans()->with('terms')->get()->keyBy('id');
            $before = $this->changes->withoutMinimum($current, $month, ...array_values($loans->only(array_keys($balances))->all()));
            $places = array_flip(array_keys($balances));
            $isAdded = false;

            foreach ($balances as $id => $balance) {
                $loan = $loans->get($id) ?? throw new ModelNotFoundException()->setModel(DebtLoan::class);
                $this->assertCurrency($current->currency, [$balance]);
                $this->changes->refuseBeforeStart($loan, $month, 'month');
                $this->changes->refuseUnlessCanBorrow($loan, $month, $balance, $borrowed[$id] ?? null, $places[$id]);
                $isAdded = $this->putBalance($loan, $month, $balance, $borrowed[$id] ?? null)->wasRecentlyCreated || $isAdded;
            }

            $this->refuseIfTooLarge($current, $month);
            $this->changes->refuseWithoutMinimum($current, $month, $before);
            $this->changes->follow($current);

            return $isAdded;
        });
    }

    /**
     * Deletes a balance, so that the loan goes on from the one before it.
     *
     * @throws PersonalChangeRefused when it is the first of the loan, the line of its month is closed, the loans would be too large together, or one would lack a minimum
     * @throws ModelNotFoundException when the balance is gone by now
     */
    public function removeBalance(DebtLoanBalance $balance): void
    {
        DB::transaction(function () use ($balance): void {
            $current = $this->changes->lockOf('loans.balances', $balance->id);
            $loan = $current->loans()->findOrFail($balance->loan_id);
            $stored = $loan->balances()->findOrFail($balance->id);
            throw_if($loan->balances()->firstOrFail()->is($stored), PersonalChangeRefused::onlyEntry());
            $this->changes->refuseIfSettled($current, [$stored->month->toDateString()], whenPaid: false);

            $before = $this->changes->withoutMinimum($current, $stored->month, $loan);
            $stored->delete();
            $this->refuseIfTooLarge($current, $stored->month);
            $this->changes->refuseWithoutMinimum($current, $stored->month, $before);
            $this->changes->follow($current);
        });
    }

    /**
     * @throws PersonalChangeRefused
     */
    private function collected(PersonalDebt $debt): PersonalDebt
    {
        throw_unless($debt->kind === DebtKind::Collected, PersonalChangeRefused::notCollected());

        return $debt;
    }

    /**
     * @param  list<LoanDraft>  $drafts
     * @return list<DebtLoan>
     *
     * @throws PersonalChangeRefused when there are too many
     */
    private function putLoans(PersonalDebt $debt, CarbonImmutable $month, #[SensitiveParameter] array $drafts): array
    {
        throw_if($debt->loans()->count() + count($drafts) > self::MAX_LOANS, PersonalChangeRefused::tooManyLoans());

        $last = $debt->loans()->max('position');
        $position = is_int($last) ? $last + 1 : 0;
        $loans = [];

        foreach ($drafts as $draft) {
            $loan = $debt->loans()->create(['name' => $draft->name, 'position' => $position++, 'came_with_move' => $draft->cameWithMove, 'is_new' => $draft->isNew]);
            $this->putBalance($loan, $month, $draft->balance);
            $this->putTerms($loan, new LoanRate($month, $draft->percent, $draft->minimumMinor));
            $loans[] = $loan;
        }

        return $loans;
    }

    private function putBalance(DebtLoan $loan, CarbonImmutable $month, #[SensitiveParameter] Money $balance, #[SensitiveParameter] ?Money $borrowed = null): DebtLoanBalance
    {
        return $loan->balances()->updateOrCreate(['month' => $month->toDateString()], ['balance_minor' => $balance->minor, 'borrowed_minor' => $borrowed->minor ?? 0]);
    }

    private function putTerms(DebtLoan $loan, #[SensitiveParameter] LoanRate $terms): DebtLoanTerms
    {
        return $loan->terms()->updateOrCreate(
            ['valid_from' => $terms->from->toDateString()],
            ['percent' => $terms->percent, 'minimum_minor' => $terms->minimumMinor],
        );
    }

    /**
     * The loans together owe no more than can be counted in any month from the given one on that has a balance: the forecast
     * would end there. The others are as the month before left them, and count as nothing when that is not known.
     *
     * @throws PersonalChangeRefused
     */
    private function refuseIfTooLarge(PersonalDebt $debt, CarbonImmutable $from): void
    {
        $forecast = DebtForecasts::for($debt->user)->loans($debt);
        $entered = [];

        foreach ($debt->loans()->with('balances')->get() as $loan) {
            foreach ($loan->balances->where('month', '>=', $from) as $balance) {
                $entered[$balance->month->toDateString()][$loan->id] = $balance->balance_minor;
            }
        }

        $ids = $debt->loans()->pluck('id')->all();

        foreach ($entered as $month => $balances) {
            $before = CarbonImmutable::parse($month)->subMonth();
            $together = array_sum(array_map(fn (string $id): int => $balances[$id] ?? $forecast->loanIn($id, $before)->leftMinor ?? 0, $ids));
            throw_if($together > LineConverter::MAX_BASE_MINOR, PersonalChangeRefused::loansTooLarge());
        }
    }

    /**
     * @param  list<LoanDraft|Money>  $balances
     *
     * @throws CurrencyMismatch
     */
    private function assertCurrency(string $currency, #[SensitiveParameter] array $balances): void
    {
        foreach ($balances as $balance) {
            $amount = $balance instanceof LoanDraft ? $balance->balance : $balance;
            throw_if($amount->currency !== $currency, CurrencyMismatch::between($currency, $amount->currency));
        }
    }

    /**
     * @param  list<LoanDraft>  $loans
     */
    private function assertLoans(#[SensitiveParameter] array $loans): void
    {
        throw_if($loans === [], InvalidArgumentException::class, 'A collected debt needs a loan.');

        foreach ($loans as $loan) {
            PersonalLimits::assertTexts($loan->name, null);
            PersonalLimits::assertAmount($loan->balance);
            $this->assertPercentAndMinimum($loan->percent, $loan->minimumMinor);
        }
    }

    /**
     * A mark without a debt that moves would be a loan that cannot be told from a new one, and a debt without a loan would be
     * gone. One that came with a move was a debt before, so it is not new.
     *
     * @param  list<LoanDraft>  $loans
     * @param  list<PersonalDebt>  $moves
     *
     * @throws PersonalChangeRefused
     */
    private function refuseUnlessMarked(#[SensitiveParameter] array $loans, #[SensitiveParameter] array $moves): void
    {
        throw_if(array_any($loans, fn (LoanDraft $loan): bool => $loan->cameWithMove) === ($moves === []), PersonalChangeRefused::moveNeedsLoan());
        $refused = array_find_key($loans, fn (LoanDraft $loan): bool => $loan->cameWithMove && $loan->isNew);
        throw_if($refused !== null, PersonalChangeRefused::loanCameWithMoveIsNotNew($refused));
    }

    private function assertTerms(#[SensitiveParameter] LoanRate $terms): void
    {
        PersonalLimits::assertMonth($terms->from);
        $this->assertPercentAndMinimum($terms->percent, $terms->minimumMinor);
    }

    private function assertPercentAndMinimum(#[SensitiveParameter] string $percent, #[SensitiveParameter] int $minimumMinor): void
    {
        PersonalLimits::assertPercent($percent, 4);
        PersonalLimits::assertMinor($minimumMinor);
    }
}
