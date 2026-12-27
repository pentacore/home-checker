<?php

declare(strict_types=1);

namespace App\Personal\Debts;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use SensitiveParameter;

/**
 * The history of one debt, or of one loan of a collected debt, as it is shown: all in its own currency, so no rate is needed.
 *
 * When the debt has outgrown what can be counted, its months and its line end before that, and there is no sum that lacks the
 * rest: `period()`, `costsThisYear()` and `abovePlan()` are null.
 */
final readonly class DebtHistoryView
{
    /** @var list<HistoryMonth> up to the present one and the earliest first */
    public array $months;

    private bool $isKnown;

    private HistoryFigures $figures;

    /**
     * @param  list<OlderBalance>|null  $older  the earliest first; null for a loan, as they are those of the debt
     */
    private function __construct(
        DebtForecasts $forecasts,
        #[SensitiveParameter] PersonalDebt $debt,
        public string $currency,
        #[SensitiveParameter] private DebtHistory $history,
        public HistoryLine $line,
        #[SensitiveParameter] public ?array $older,
    ) {
        $unknown = $forecasts->unknownFrom($debt);
        $this->isKnown = ! $unknown instanceof CarbonImmutable || $unknown > $forecasts->now;
        $this->months = $history->months();
        $this->figures = new HistoryFigures($this->isKnown ? $this->months : null, $forecasts->now->startOfMonth());
    }

    /**
     * One debt of a person, or a loan of it, as it is stored now.
     *
     * @param  string|null  $loanId  in small letters; null for the whole debt
     *
     * @throws ModelNotFoundException when they have no such debt, or it has no such loan
     */
    public static function find(User $owner, string $id, ?string $loanId = null): self
    {
        $forecasts = DebtForecasts::for($owner);
        $debt = array_find($forecasts->debts(), fn (PersonalDebt $debt): bool => $debt->id === $id) ?? throw new ModelNotFoundException()->setModel(PersonalDebt::class);

        if ($loanId === null) {
            $history = DebtHistory::of($forecasts, $debt);

            return new self($forecasts, $debt, $debt->currency, $history, HistoryLine::ofDebt($forecasts, $debt, $history), array_values($debt->olderBalances->all()));
        }

        $loan = $debt->loans->find($loanId) ?? throw new ModelNotFoundException()->setModel(DebtLoan::class);
        $history = DebtHistory::ofLoan($forecasts, $loan);

        return new self($forecasts, $debt, $debt->currency, $history, HistoryLine::ofLoan($forecasts, $debt, $loan, $history), null);
    }

    /**
     * As `HistoryFigures::period()`.
     *
     * @return array{from: CarbonImmutable, change: int}|null
     */
    public function period(?int $months): ?array
    {
        return $this->figures->period($months);
    }

    public function costsThisYear(): ?int
    {
        return $this->figures->costsThisYear();
    }

    /**
     * What was paid beyond the plan since the start; always 0 for a loan, which has no plan of its own.
     */
    public function abovePlan(): ?int
    {
        return $this->isKnown ? $this->history->abovePlan() : null;
    }

    /**
     * @return list<CarbonImmutable> the months in which less was paid than planned, the earliest first
     */
    public function belowPlan(): array
    {
        return $this->history->belowPlan();
    }
}
