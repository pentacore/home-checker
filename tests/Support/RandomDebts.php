<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Models\User;
use App\Money\Money;
use App\Personal\Debts\CollectedDraft;
use App\Personal\Debts\DebtDraft;
use App\Personal\Debts\DebtEditor;
use App\Personal\Debts\DebtKind;
use App\Personal\Debts\DebtMoves;
use App\Personal\Debts\DebtRate;
use App\Personal\Debts\LoanDraft;
use App\Personal\Debts\LoanEditor;
use App\Personal\Debts\PaymentWay;
use App\Personal\Debts\PersonalDebt;
use App\Personal\Exceptions\PersonalChangeRefused;
use App\Personal\PaymentInterval;
use App\Personal\PersonalMonth;
use App\Personal\PersonalMonthEditor;
use Closure;
use Random\Engine\Mt19937;
use Random\Randomizer;

/**
 * More debts for a `RandomHome`, decided by the same seed: quarterly and new ones, cards with bills and an end, and loans paid
 * together that some of them moved into, with balances, borrowing and payments of every size. All goes through the editors, and
 * what they refuse is left out.
 */
final readonly class RandomDebts
{
    private const array MONTHS = ['2026-07', '2026-08', '2026-09', '2026-10', '2026-11', '2026-12'];

    private Randomizer $random;

    private function __construct(private User $owner, int $seed)
    {
        $this->random = new Randomizer(new Mt19937($seed));
    }

    public static function addTo(User $owner, int $seed): void
    {
        $debts = new self($owner, $seed);
        $debts->single();
        $debts->collected();
        $debts->entries();
        $debts->payments();
        $debts->endedOwing();
    }

    private function single(): void
    {
        foreach (['Lån 1', 'Lån 2', 'Kort 3'] as $name) {
            $isCard = $name === 'Kort 3';
            $from = $this->one(self::MONTHS);
            $quarterly = ! $isCard && $this->chance(40);
            $due = $quarterly ? PersonalHome::month($from)->addMonths($this->random->getInt(0, 2))->format('Y-m') : $from;
            $debt = resolve(DebtEditor::class)->create($this->owner, new DebtDraft(
                $name,
                $isCard ? DebtKind::Card : DebtKind::Loan,
                $this->money($this->one([0, 30000, 900000, 5000000])),
                PersonalHome::month($from),
                new DebtRate(PersonalHome::month($from), $this->one(['0', '7.35', '23.9']), $this->one([0, 2900])),
                PersonalHome::plan($from, $this->amount(200000), $quarterly ? PaymentInterval::Quarter : PaymentInterval::Month, $due, $isCard ? PaymentWay::Full : PaymentWay::Same, $isCard ? $this->amount(80000) : 0),
                null,
                false,
                isNew: $this->chance(30),
            ));

            if ($isCard && $this->chance(50)) {
                $this->unlessRefused(fn () => resolve(DebtEditor::class)->end($debt, PersonalHome::month('2026-12')));
            }
        }
    }

    private function collected(): void
    {
        $able = resolve(DebtMoves::class)->movable(array_values($this->owner->personalDebts()->where('currency', 'SEK')->with('balances')->orderBy('id')->get()->all()));
        $moving = array_slice($this->random->shuffleArray($able), 0, $this->random->getInt(0, 2));
        $month = $moving === [] ? PersonalHome::month($this->one(self::MONTHS)) : max(array_column($moving, 'from'));
        $loans = [];

        foreach (range(1, $this->random->getInt(1, 3)) as $number) {
            $came = $moving !== [] && ($number === 1 || $this->chance(30));
            $loans[] = $this->loan('Lån '.chr(64 + $number), $came);
        }

        $this->unlessRefused(fn (): PersonalDebt => resolve(LoanEditor::class)->create($this->owner, new CollectedDraft(
            'Samlingslånet',
            'SEK',
            $month,
            $loans,
            PersonalHome::plan($month->format('Y-m'), $this->amount(300000), way: $this->one([PaymentWay::Same, PaymentWay::Minimum])),
            null,
            false,
        ), null, array_column($moving, 'debt')));
    }

    private function entries(): void
    {
        foreach ($this->owner->personalDebts()->orderBy('id')->get() as $debt) {
            foreach (self::MONTHS as $key) {
                if (! $this->chance(35)) {
                    continue;
                }

                $month = PersonalHome::month($key);
                $balance = $this->one([0, $this->amount(60000), $this->amount(3000000)]);
                $borrowed = $debt->kind->isCard() || $this->chance(50) ? 0 : $this->random->getInt(0, $balance);
                $currency = $debt->currency;
                $this->unlessRefused(function () use ($debt, $month, $balance, $borrowed, $currency): void {
                    if ($debt->kind === DebtKind::Collected) {
                        $loan = $this->one(array_values($debt->loans()->get()->all()));
                        resolve(LoanEditor::class)->setBalances($debt, $month, [$loan->id => $this->money($balance)], [$loan->id => $this->money($borrowed)]);
                    } else {
                        resolve(DebtEditor::class)->setBalance($debt, $month, Money::of($balance, $currency), Money::of($borrowed, $currency));
                    }
                });

                if ($debt->kind === DebtKind::Collected && $this->chance(30)) {
                    $this->unlessRefused(fn (): array => resolve(LoanEditor::class)->add($debt, $month, [$this->loan('Lån '.$key, false)]));
                }
            }
        }
    }

    private function payments(): void
    {
        $months = resolve(PersonalMonthEditor::class);

        foreach ($this->owner->personalMonths()->where('status', 'open')->orderByDesc('month')->get() as $month) {
            foreach ($this->owner->personalDebts()->orderBy('id')->get() as $debt) {
                if ($this->chance(50)) {
                    $amount = Money::of($this->one([0, $this->amount(100000), $this->amount(1500000)]), $debt->currency);
                    $this->unlessRefused(fn () => $months->payDebt($month, $debt, ['amount' => $amount]));
                }
            }

            if ($this->chance(30)) {
                $this->unlessRefused(fn () => $months->close($month, true));
            }
        }
    }

    /**
     * Two cards that ended and still owe, as nothing was paid in their only month: seldom made by the others, as a bill that is
     * paid in full makes up for it. One of them moves the month after its end. Only where a month before the present one is open.
     */
    private function endedOwing(): void
    {
        $open = $this->owner->personalMonths()->where('status', 'open')->where('month', '<', '2026-12-01')->orderByDesc('month')->first();

        if (! $open instanceof PersonalMonth) {
            return;
        }

        $debts = resolve(DebtEditor::class);

        foreach (['Kort 4' => 123400, 'Kort 5' => 67800] as $name => $minor) {
            $card = $debts->create($this->owner, new DebtDraft($name, DebtKind::Card, $this->money($minor), $open->month, new DebtRate($open->month, '18', 0), PersonalHome::plan($open->month->format('Y-m'), way: PaymentWay::Full), null, false));
            $debts->end($card, $open->month->addMonth());
            resolve(PersonalMonthEditor::class)->payDebt($open, $card, ['amount' => $this->money(0)]);
        }

        $moved = $open->month->addMonths(2)->format('Y-m');
        $this->unlessRefused(fn (): PersonalDebt => PersonalHome::collected($this->owner, [PersonalHome::loan('Kortlån', 67800, '9', 5000, cameWithMove: true)], PersonalHome::plan($moved, 5000), $moved, 'Kort i lån', moves: [$card]));
    }

    private function loan(string $name, bool $cameWithMove): LoanDraft
    {
        return new LoanDraft($name, $this->money($this->amount(2000000)), $this->one(['0', '9', '14.25']), $this->amount(50000), $cameWithMove, ! $cameWithMove && $this->chance(40));
    }

    private function unlessRefused(Closure $change): void
    {
        try {
            $change();
        } catch (PersonalChangeRefused) {
            // Some of what is made at random cannot be entered.
        }
    }

    private function money(int $minor): Money
    {
        return Money::of($minor, 'SEK');
    }

    private function chance(int $percent): bool
    {
        return $this->random->getInt(1, 100) <= $percent;
    }

    private function amount(int $most): int
    {
        return $this->random->getInt(1, $most);
    }

    /**
     * @template T
     *
     * @param  non-empty-list<T>  $choices
     * @return T
     */
    private function one(array $choices): mixed
    {
        return $choices[$this->random->getInt(0, count($choices) - 1)];
    }
}
