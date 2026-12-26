<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\Personal;

use App\Costs\MonthKey;
use App\Personal\Debts\DebtKind;
use App\Personal\Debts\DebtPlan;
use App\Personal\Debts\PaymentWay;
use App\Personal\Debts\PersonalDebt;
use App\Personal\PaymentInterval;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;

/**
 * How a debt is paid, as the request says it: the same whether it is stored with a new debt, stored later or only tried.
 *
 * @phpstan-require-extends FormRequest
 */
trait ReadsDebtPlan
{
    private function planFrom(CarbonImmutable $from): DebtPlan
    {
        return new DebtPlan(
            $from,
            PaymentWay::from($this->string('way')->toString()),
            $this->integer('amount_minor'),
            $this->filled('lowest_percent') ? $this->string('lowest_percent')->toString() : null,
            // Only collected loans may leave these out: they are paid every month from the first.
            $this->filled('interval') ? PaymentInterval::from($this->string('interval')->toString()) : PaymentInterval::Month,
            $this->filled('due_from') ? MonthKey::parse($this->string('due_from')->toString()) : $from,
            $this->integer('purchases_minor'),
        );
    }

    /**
     * Whether the debt of the route is a card.
     */
    private function isForCard(): bool
    {
        $debt = $this->route('debt');

        return $debt instanceof PersonalDebt && $debt->kind->isCard();
    }

    /**
     * Whether the debt of the route is made of loans.
     */
    private function isForLoans(): bool
    {
        $debt = $this->route('debt');

        return $debt instanceof PersonalDebt && $debt->kind === DebtKind::Collected;
    }
}
