<?php

declare(strict_types=1);

namespace App\Personal;

use App\Money\AsMoney;
use App\Money\Money;
use App\Personal\Debts\DebtMonth;
use App\Personal\Debts\PersonalDebt;
use Carbon\CarbonImmutable;
use Database\Factories\PersonalMonthLineFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Override;
use SensitiveParameter;

/**
 * One payment or income in a personal month: that of a payment or a debt due then, or one added to the month by itself, which
 * has neither and is paid once. Write the money through `planned` and `actual`, which set an amount and its currency together.
 *
 * `payment_comment` is the comment of the payment or debt, copied, and `note` what the person wrote about this month. `due` is
 * false for a line that is kept for what was typed on it, though its payment or debt is not due that month any more, and for
 * an extra payment of a debt. `base_minor`, `rate`, `rate_date` and `debt_left_minor`, what is owed after the payment, are
 * frozen when the month closes, and null while it is open.
 *
 * `category_id` is only for a line of its own; the others have that of their payment or debt (`categoryId()`).
 *
 * It is private, so it is not `Audited`. Only `PersonalMonthEditor` and `OpenMonthSync` write it.
 *
 * @property string $id
 * @property int $personal_month_id
 * @property string|null $personal_payment_id
 * @property string|null $personal_debt_id
 * @property string $name
 * @property string|null $payment_comment
 * @property PaymentDirection $direction
 * @property PaymentInterval $interval
 * @property int $planned_minor
 * @property string $currency
 * @property Money $planned
 * @property int|null $actual_minor
 * @property string|null $actual_currency
 * @property Money|null $actual
 * @property string|null $note
 * @property bool $due
 * @property int|null $base_minor
 * @property string|null $rate
 * @property CarbonImmutable|null $rate_date
 * @property int|null $debt_left_minor
 * @property int $sort_order
 * @property int|null $category_id
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read PersonalMonth $month
 * @property-read PersonalPayment|null $payment
 * @property-read PersonalDebt|null $debt
 */
#[Fillable(['personal_payment_id', 'personal_debt_id', 'name', 'payment_comment', 'direction', 'interval', 'planned', 'actual', 'note', 'due', 'base_minor', 'rate', 'rate_date', 'debt_left_minor', 'sort_order', 'category_id'])]
#[UseFactory(PersonalMonthLineFactory::class)]
class PersonalMonthLine extends Model
{
    /** @use HasFactory<PersonalMonthLineFactory> */
    use HasFactory;

    use HasUuids;

    /**
     * The database's default, so that a line just made has it too.
     *
     * @var array<string, mixed>
     */
    #[Override]
    protected $attributes = [
        'due' => true,
    ];

    /**
     * The line a payment makes in a month it is due, not saved.
     */
    public static function forPayment(PersonalPayment $payment, #[SensitiveParameter] PaymentPrice $price, int $sortOrder): self
    {
        $line = new self(['personal_payment_id' => $payment->id, 'direction' => $payment->direction, 'sort_order' => $sortOrder]);

        return $line->setRelation('payment', $payment)->follow($payment, $price);
    }

    /**
     * Takes over what a payment says now. Without a price it is not due any more, and the amount stays to be shown. Not saved.
     */
    public function follow(PersonalPayment $payment, #[SensitiveParameter] ?PaymentPrice $price): self
    {
        $this->fill(['name' => $payment->name, 'payment_comment' => $payment->comment, 'due' => $price instanceof PaymentPrice]);

        if ($price instanceof PaymentPrice) {
            $this->fill(['planned' => $price->amount, 'interval' => $price->interval]);
        }

        return $this;
    }

    /**
     * The line a debt makes in a month, not saved.
     */
    public static function forDebt(PersonalDebt $debt, #[SensitiveParameter] DebtMonth $month, int $sortOrder): self
    {
        $line = new self(['personal_debt_id' => $debt->id, 'direction' => PaymentDirection::Out, 'sort_order' => $sortOrder]);

        return $line->setRelation('debt', $debt)->followDebt($debt, $month);
    }

    /**
     * Takes over what a debt says now. Without a month it is not due any more: the planned amount stays to be shown, and what
     * is paid then is an extra payment. Not saved.
     */
    public function followDebt(PersonalDebt $debt, #[SensitiveParameter] ?DebtMonth $month): self
    {
        $this->fill(['name' => $debt->name, 'payment_comment' => $debt->comment, 'due' => $month instanceof DebtMonth, 'interval' => PaymentInterval::Once]);

        if ($month instanceof DebtMonth) {
            $this->fill(['planned' => Money::of($month->plannedMinor, $debt->currency), 'interval' => $debt->planIn($month->month)->interval]);
        }

        return $this;
    }

    /**
     * Makes the line an extra payment of a debt, with the actual amount and the note it has. Not saved.
     */
    public function asExtraPayment(PersonalDebt $debt): self
    {
        return $this->followDebt($debt, null)->fill([
            'personal_payment_id' => null,
            'personal_debt_id' => $debt->id,
            'direction' => PaymentDirection::Out,
            'planned' => Money::zero($debt->currency),
        ]);
    }

    /**
     * Whether the line is in the figures of its month: something is due, or was really paid.
     */
    public function counts(): bool
    {
        return $this->due || $this->actual_minor !== null;
    }

    /**
     * Whether the line was added to the month by itself, and is not that of a payment or a debt.
     */
    public function isOwn(): bool
    {
        return $this->personal_payment_id === null && $this->personal_debt_id === null;
    }

    /**
     * What the money goes to: the category its payment or debt has today, also in a closed month. Load those two first where
     * there are many lines.
     */
    public function categoryId(): ?int
    {
        return match (true) {
            $this->isOwn() => $this->category_id,
            $this->personal_payment_id !== null => $this->payment?->category_id,
            default => $this->debt?->category_id,
        };
    }

    /**
     * What the line counts, if it does: the actual amount when one was entered, else the planned one.
     */
    public function effective(): Money
    {
        return $this->actual ?? $this->planned;
    }

    /**
     * @return BelongsTo<PersonalMonth, $this>
     */
    public function month(): BelongsTo
    {
        return $this->belongsTo(PersonalMonth::class, 'personal_month_id');
    }

    /**
     * @return BelongsTo<PersonalPayment, $this>
     */
    public function payment(): BelongsTo
    {
        return $this->belongsTo(PersonalPayment::class, 'personal_payment_id');
    }

    /**
     * @return BelongsTo<PersonalDebt, $this>
     */
    public function debt(): BelongsTo
    {
        return $this->belongsTo(PersonalDebt::class, 'personal_debt_id');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'direction' => PaymentDirection::class,
            'interval' => PaymentInterval::class,
            'planned' => AsMoney::class.':planned_minor,currency',
            'actual' => AsMoney::class.':actual_minor,actual_currency',
            'due' => 'boolean',
            'rate_date' => 'immutable_date',
            'category_id' => 'integer',
        ];
    }
}
