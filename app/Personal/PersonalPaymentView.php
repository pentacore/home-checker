<?php

declare(strict_types=1);

namespace App\Personal;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use SensitiveParameter;

/**
 * A payment as it is shown, with what its schedule says today. `price` is that of the next payment, or of the last one when
 * nothing more is due. `nextMonth` is the first month from the current one that a payment is due, and `lastPayment` the last
 * one when there is an end.
 *
 * `tellsCategory` is false for someone who may not know that there are any.
 */
final readonly class PersonalPaymentView
{
    private function __construct(
        public PersonalPayment $payment,
        #[SensitiveParameter] public PaymentPrice $price,
        public ?CarbonImmutable $nextMonth,
        public ?CarbonImmutable $lastPayment,
        public bool $tellsCategory = true,
    ) {}

    /**
     * A payment with its prices loaded; null for one that has none, which was deleted after it was read and before they were.
     */
    public static function of(PersonalPayment $payment): ?self
    {
        $month = CarbonImmutable::now()->startOfMonth();
        $schedule = $payment->schedule();
        $next = $schedule->nextDue($month);
        $last = $schedule->lastDue();
        // Without a month to go by it was paid once, which no price follows.
        $price = $schedule->dueIn($next ?? $last ?? $month) ?? $payment->prices->last()?->toPaymentPrice();

        return $price instanceof PaymentPrice ? new self($payment, $price, $next, $last) : null;
    }

    /**
     * Every payment and income of a person, in the order they were made.
     *
     * @return list<self>
     */
    public static function all(User $owner): array
    {
        return array_values(array_filter(array_map(self::of(...), $owner->personalPayments()->with('prices')->orderBy('id')->get()->all())));
    }

    /**
     * The same for someone the owner shares the whole page with, without the categories unless the share includes the expenses.
     *
     * @return list<self>
     */
    public static function allFor(PersonalShare $share): array
    {
        return array_map(fn (self $view): self => clone($view, ['tellsCategory' => $share->includesExpenses()]), self::all($share->owner));
    }

    /**
     * A payment as it is stored now.
     *
     * @throws ModelNotFoundException when it is gone
     */
    public static function stored(PersonalPayment $payment): self
    {
        return self::of(PersonalPayment::query()->with('prices')->findOrFail($payment->id)) ?? throw new ModelNotFoundException()->setModel(PersonalPayment::class);
    }
}
