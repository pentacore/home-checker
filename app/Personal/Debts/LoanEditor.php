<?php

declare(strict_types=1);

namespace App\Personal\Debts;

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
use LogicException;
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

    public function __construct(private DebtChanges $changes) {}

    /**
     * Adds a collected debt with its first loans and plan. A payment it replaces ends before the first payment of the debt.
     *
     * @throws CurrencyMismatch when a loan is not in the currency of the debt
     * @throws PersonalChangeRefused when there are too many debts or loans, the plan or the category does not fit, a loan lacks a minimum, or the payment cannot be replaced
     * @throws ModelNotFoundException when the person or the payment is gone by now
     */
    public function create(User $owner, #[SensitiveParameter] CollectedDraft $draft, ?PersonalPayment $replaces = null): PersonalDebt
    {
        PersonalLimits::assertTexts($draft->name, $draft->comment);
        PersonalLimits::assertMonth($draft->month);
        DebtChanges::assertPlan($draft->plan);
        throw_unless($draft->plan->from->equalTo($draft->month), InvalidArgumentException::class, 'The first plan starts in the month of the balances.');
        $this->assertLoans($draft->loans);
        $this->assertCurrency($draft->currency, $draft->loans);

        return DB::transaction(function () use ($owner, $draft, $replaces): PersonalDebt {
            $debt = $this->changes->create($owner, $draft, DebtKind::Collected, $draft->currency);
            $this->putLoans($debt, $draft->month, $draft->loans);
            $this->assertCountable($debt, $draft->month);
            $this->refuseWithoutMinimum($debt, $draft->month, before: []);
            $this->changes->start($debt, $draft->plan->dueFrom, $replaces);

            return $debt;
        });
    }

    /**
     * Adds loans from a month on, after those there are.
     *
     * @param  non-empty-list<LoanDraft>  $loans
     * @return list<DebtLoan>
     *
     * @throws CurrencyMismatch when a loan is not in the currency of the debt
     * @throws PersonalChangeRefused when the debt is not collected or gets too many loans, the month is before it or its line is closed, or a loan would lack a minimum
     * @throws ModelNotFoundException when the debt is gone by now
     */
    public function add(PersonalDebt $debt, CarbonImmutable $month, #[SensitiveParameter] array $loans): array
    {
        $month = $month->startOfMonth();
        PersonalLimits::assertMonth($month);
        $this->assertLoans($loans);

        return DB::transaction(function () use ($debt, $month, $loans): array {
            $current = $this->collected($this->changes->lock($debt->id));
            $this->assertCurrency($current->currency, $loans);
            $this->changes->refuseBeforeStart($current, $month, 'month');
            $this->changes->refuseIfSettled($current, [$month->toDateString()], whenPaid: false);

            $before = $this->withoutMinimum($current, $month);
            $added = $this->putLoans($current, $month, $loans);
            $this->assertCountable($current, $month);
            $this->refuseWithoutMinimum($current, $month, $before);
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
     * Deletes a loan entered by mistake, with its balances and terms.
     *
     * @throws PersonalChangeRefused when it is the only one, the debt has a line that is closed or paid in its first month or later, or another loan would lack a minimum
     * @throws ModelNotFoundException when the loan is gone by now
     */
    public function remove(DebtLoan $loan): void
    {
        DB::transaction(function () use ($loan): void {
            $current = $this->changes->lockOf('loans', $loan->id);
            $stored = $current->loans()->findOrFail($loan->id);
            throw_if($current->loans()->count() === 1, PersonalChangeRefused::onlyLoan());
            $this->changes->refuseIfSettledSince($current, $stored->startsFrom(), PersonalChangeRefused::loanIsPaid());

            // Its minimum may have paid interest of the others.
            $before = $this->withoutMinimum($current, $stored->startsFrom());
            $stored->delete();
            $this->refuseWithoutMinimum($current, $stored->startsFrom(), $before);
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

            $before = $this->withoutMinimum($current, $terms->from, $stored);
            $put = $this->putTerms($stored, $terms);
            $this->refuseWithoutMinimum($current, $terms->from, $before);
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

            $before = $this->withoutMinimum($current, $stored->valid_from, $loan);
            $stored->delete();
            $this->refuseWithoutMinimum($current, $stored->valid_from, $before);
            $this->changes->follow($current);
        });
    }

    /**
     * Sets what is owed on some of the loans before the payment of a month, in place of balances of the same month. The loans
     * left out go on as they were. All are stored, or none.
     *
     * @param  array<string, Money>  $balances  by the loan's id
     *
     * @throws CurrencyMismatch when an amount is not in the currency of the debt
     * @throws PersonalChangeRefused when the debt is not collected, the month is before a loan or its line is closed, or a loan lacks a minimum
     * @throws ModelNotFoundException when the debt or a loan is gone by now, or a loan is that of another debt
     */
    public function setBalances(PersonalDebt $debt, CarbonImmutable $month, #[SensitiveParameter] array $balances): void
    {
        $month = $month->startOfMonth();
        PersonalLimits::assertMonth($month);
        array_walk($balances, fn (#[SensitiveParameter] Money $balance) => PersonalLimits::assertAmount($balance));

        DB::transaction(function () use ($debt, $month, $balances): void {
            $current = $this->collected($this->changes->lock($debt->id));
            $this->changes->refuseIfSettled($current, [$month->toDateString()], whenPaid: false);
            $loans = $current->loans()->with('terms')->get()->keyBy('id');
            $before = $this->withoutMinimum($current, $month, ...array_values($loans->only(array_keys($balances))->all()));

            foreach ($balances as $id => $balance) {
                $loan = $loans->get($id) ?? throw new ModelNotFoundException()->setModel(DebtLoan::class);
                $this->assertCurrency($current->currency, [$balance]);
                $this->changes->refuseBeforeStart($loan, $month, 'month');
                $this->putBalance($loan, $month, $balance);
            }

            $this->assertCountable($current, $month);
            $this->refuseWithoutMinimum($current, $month, $before);
            $this->changes->follow($current);
        });
    }

    /**
     * Deletes a balance, so that the loan goes on from the one before it.
     *
     * @throws PersonalChangeRefused when it is the first of the loan, the line of its month is closed, or a loan would lack a minimum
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

            $before = $this->withoutMinimum($current, $stored->month, $loan);
            $stored->delete();
            $this->assertCountable($current, $stored->month);
            $this->refuseWithoutMinimum($current, $stored->month, $before);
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
            $loan = $debt->loans()->create(['name' => $draft->name, 'position' => $position++, 'came_with_move' => false]);
            $this->putBalance($loan, $month, $draft->balance);
            $this->putTerms($loan, new LoanRate($month, $draft->percent, $draft->minimumMinor));
            $loans[] = $loan;
        }

        return $loans;
    }

    private function putBalance(DebtLoan $loan, CarbonImmutable $month, #[SensitiveParameter] Money $balance): void
    {
        $loan->balances()->updateOrCreate(['month' => $month->toDateString()], ['balance_minor' => $balance->minor]);
    }

    private function putTerms(DebtLoan $loan, #[SensitiveParameter] LoanRate $terms): DebtLoanTerms
    {
        return $loan->terms()->updateOrCreate(
            ['valid_from' => $terms->from->toDateString()],
            ['percent' => $terms->percent, 'minimum_minor' => $terms->minimumMinor],
        );
    }

    /**
     * The loans that owe something, from the month on, that the minimums never pay: asked before a change, which is not refused
     * for them. So loans that lack a minimum can get theirs one at a time. Those that are changed are left out, to be judged.
     *
     * @return list<string> their ids
     */
    private function withoutMinimum(PersonalDebt $debt, CarbonImmutable $from, DebtLoan ...$changed): array
    {
        $ids = array_map(fn (DebtLoan $loan): string => $loan->id, $changed);

        return array_values(array_diff(DebtForecasts::for($debt->user)->loansWithoutMinimum($debt, $from), $ids));
    }

    /**
     * After a change. The loans share one payment, so a change of one can leave another owing when the minimums take over.
     *
     * @param  list<string>  $before  what `withoutMinimum()` gave before it
     *
     * @throws PersonalChangeRefused when any other loan lacks a minimum
     */
    private function refuseWithoutMinimum(PersonalDebt $debt, CarbonImmutable $from, #[SensitiveParameter] array $before): void
    {
        throw_if(array_diff($this->withoutMinimum($debt, $from), $before) !== [], PersonalChangeRefused::loanNeedsMinimum());
    }

    /**
     * The loans together owe no more than can be counted in any month from the given one on that has a balance: the forecast
     * would end there. The others are as the month before left them, and count as nothing when that is not known.
     *
     * @throws InvalidArgumentException
     */
    private function assertCountable(PersonalDebt $debt, CarbonImmutable $from): void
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
            PersonalLimits::assertMinor(array_sum(array_map(fn (string $id): int => $balances[$id] ?? $forecast->loanIn($id, $before)->leftMinor ?? 0, $ids)));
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
            // A mark without the debt that moves would be a loan that cannot be told from a new one.
            throw_if($loan->cameWithMove, LogicException::class, 'Debts cannot be moved into a collected one yet.');
            PersonalLimits::assertTexts($loan->name, null);
            PersonalLimits::assertAmount($loan->balance);
            $this->assertPercentAndMinimum($loan->percent, $loan->minimumMinor);
        }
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
