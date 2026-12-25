<?php

declare(strict_types=1);

use App\Money\Money;
use App\Personal\PaymentInterval;
use App\Personal\PaymentPrice;
use App\Personal\PaymentSchedule;
use Carbon\CarbonImmutable;

function paymentMonth(string $month): CarbonImmutable
{
    return CarbonImmutable::parse($month.'-01');
}

function paymentPrice(string $from, PaymentInterval $interval, int $minor = 10000): PaymentPrice
{
    return new PaymentPrice(paymentMonth($from), Money::of($minor, 'SEK'), $interval);
}

/**
 * @param  list<PaymentPrice>  $prices
 */
function paymentSchedule(array $prices, ?string $lastMonth = null): PaymentSchedule
{
    return new PaymentSchedule($prices, $lastMonth === null ? null : paymentMonth($lastMonth));
}

it('has the stored values and months of the intervals', function (): void {
    expect(array_column(PaymentInterval::cases(), 'value'))->toBe(['month', 'quarter', 'half_year', 'year', 'once'])
        ->and(array_map(fn (PaymentInterval $interval): ?int => $interval->months(), PaymentInterval::cases()))->toBe([1, 3, 6, 12, null]);
});

it('is due by its interval over a year end', function (PaymentInterval $interval, string $from, string $due, string $notDue, string $next): void {
    $schedule = paymentSchedule([$price = paymentPrice($from, $interval)]);

    expect($schedule->dueIn(paymentMonth($from)))->toBe($price)
        ->and($schedule->dueIn(paymentMonth($due)))->toBe($price)
        ->and($schedule->dueIn(paymentMonth($notDue)))->toBeNull()
        ->and($schedule->nextDue(paymentMonth($notDue))?->format('Y-m'))->toBe($next);
})->with([
    'monthly' => [PaymentInterval::Month, '2026-12', '2027-01', '2026-11', '2026-12'],
    'quarterly' => [PaymentInterval::Quarter, '2026-11', '2027-02', '2027-01', '2027-02'],
    'half-yearly' => [PaymentInterval::HalfYear, '2026-09', '2027-03', '2027-02', '2027-03'],
    'yearly' => [PaymentInterval::Year, '2026-03', '2027-03', '2027-02', '2027-03'],
]);

it('restarts at the first month of a new price', function (): void {
    $old = paymentPrice('2026-03', PaymentInterval::Year);
    $new = paymentPrice('2027-01', PaymentInterval::Year, 12000);
    $schedule = paymentSchedule([$new, $old]);

    expect($schedule->dueIn(paymentMonth('2027-01')))->toBe($new)
        ->and($schedule->dueIn(paymentMonth('2028-01')))->toBe($new)
        ->and($schedule->dueIn(paymentMonth('2027-03')))->toBeNull()
        ->and($schedule->nextDue(paymentMonth('2026-04'))?->format('Y-m'))->toBe('2027-01')
        ->and($schedule->nextDue(paymentMonth('2027-02'))?->format('Y-m'))->toBe('2028-01');
});

it('covers the months up to the next payment', function (): void {
    $price = paymentPrice('2026-03', PaymentInterval::Year);
    $schedule = paymentSchedule([$price], '2027-03');

    expect($schedule->coveringIn(paymentMonth('2026-03')))->toBe($price)
        ->and($schedule->coveringIn(paymentMonth('2027-02')))->toBe($price)
        ->and($schedule->coveringIn(paymentMonth('2028-02')))->toBe($price)
        ->and($schedule->coveringIn(paymentMonth('2028-03')))->toBeNull()
        ->and($schedule->dueIn(paymentMonth('2028-03')))->toBeNull()
        ->and($schedule->nextDue(paymentMonth('2027-04')))->toBeNull();
});

it('does not cover a month before the first payment', function (): void {
    $schedule = paymentSchedule([paymentPrice('2026-03', PaymentInterval::Month)]);

    expect($schedule->coveringIn(paymentMonth('2026-02')))->toBeNull()
        ->and($schedule->dueIn(paymentMonth('2026-02')))->toBeNull()
        ->and($schedule->nextDue(paymentMonth('2025-01'))?->format('Y-m'))->toBe('2026-03');
});

it('names the last payment before a last month between two payments', function (): void {
    $schedule = paymentSchedule([paymentPrice('2026-01', PaymentInterval::Quarter)], '2026-06');

    expect($schedule->lastDue()?->toDateString())->toBe('2026-04-01')
        ->and($schedule->nextDue(paymentMonth('2026-04'))?->format('Y-m'))->toBe('2026-04')
        ->and($schedule->nextDue(paymentMonth('2026-05')))->toBeNull();
});

it('names no last payment without a last month or before the first payment', function (): void {
    $price = paymentPrice('2026-03', PaymentInterval::Month);

    expect(paymentSchedule([$price])->lastDue())->toBeNull()
        ->and(paymentSchedule([$price], '2026-02')->lastDue())->toBeNull();
});

it('is due once', function (): void {
    $price = paymentPrice('2026-05', PaymentInterval::Once);
    $schedule = paymentSchedule([$price]);

    expect($schedule->dueIn(paymentMonth('2026-05')))->toBe($price)
        ->and($schedule->coveringIn(paymentMonth('2026-05')))->toBe($price)
        ->and($schedule->dueIn(paymentMonth('2027-05')))->toBeNull()
        ->and($schedule->coveringIn(paymentMonth('2026-06')))->toBeNull()
        ->and($schedule->nextDue(paymentMonth('2026-05'))?->format('Y-m'))->toBe('2026-05')
        ->and($schedule->nextDue(paymentMonth('2026-06')))->toBeNull()
        ->and(paymentSchedule([$price], '2026-12')->lastDue()?->format('Y-m'))->toBe('2026-05');
});

it('keeps the old price until the new one starts', function (): void {
    $old = paymentPrice('2026-01', PaymentInterval::Quarter);
    $new = paymentPrice('2026-09', PaymentInterval::Month, 4000);
    $schedule = paymentSchedule([$old, $new]);

    expect($schedule->dueIn(paymentMonth('2026-07')))->toBe($old)
        ->and($schedule->coveringIn(paymentMonth('2026-08')))->toBe($old)
        ->and($schedule->dueIn(paymentMonth('2026-09')))->toBe($new)
        ->and($schedule->coveringIn(paymentMonth('2026-09')))->toBe($new)
        ->and($schedule->nextDue(paymentMonth('2026-08'))?->format('Y-m'))->toBe('2026-09');
});

it('never reaches a price that starts after the last month', function (): void {
    $old = paymentPrice('2026-01', PaymentInterval::Quarter);
    $late = paymentPrice('2026-09', PaymentInterval::Month, 4000);
    $schedule = paymentSchedule([$old, $late], '2026-08');

    expect($schedule->lastDue()?->format('Y-m'))->toBe('2026-07')
        ->and($schedule->nextDue(paymentMonth('2026-05'))?->format('Y-m'))->toBe('2026-07')
        ->and($schedule->nextDue(paymentMonth('2026-08')))->toBeNull()
        ->and($schedule->nextDue(paymentMonth('2026-09')))->toBeNull()
        ->and($schedule->dueIn(paymentMonth('2026-09')))->toBeNull();
});

it('ends with a one-off price after a recurring one', function (): void {
    $old = paymentPrice('2026-01', PaymentInterval::Month);
    $once = paymentPrice('2026-05', PaymentInterval::Once, 50000);
    $schedule = paymentSchedule([$old, $once]);

    expect($schedule->dueIn(paymentMonth('2026-04')))->toBe($old)
        ->and($schedule->coveringIn(paymentMonth('2026-05')))->toBe($once)
        ->and($schedule->coveringIn(paymentMonth('2026-06')))->toBeNull()
        ->and($schedule->dueIn(paymentMonth('2026-06')))->toBeNull()
        ->and($schedule->nextDue(paymentMonth('2026-06')))->toBeNull();
});

it('takes any day of a month as that month', function (): void {
    $price = new PaymentPrice(CarbonImmutable::parse('2026-03-17 13:00'), Money::of(10000, 'SEK'), PaymentInterval::Month);
    $schedule = new PaymentSchedule([$price], CarbonImmutable::parse('2026-05-02'));

    expect($price->from->format('Y-m-d H:i'))->toBe('2026-03-01 00:00')
        ->and($schedule->dueIn(CarbonImmutable::parse('2026-05-31 23:00')))->toBe($price)
        ->and($schedule->nextDue(CarbonImmutable::parse('2026-05-31'))?->toDateString())->toBe('2026-05-01')
        ->and($schedule->lastDue()?->toDateString())->toBe('2026-05-01');
});

it('rounds a monthly part half up', function (int $amount, PaymentInterval $interval, int $part): void {
    expect(PaymentSchedule::monthlyPart(Money::of($amount, 'SEK'), $interval)->equals(Money::of($part, 'SEK')))->toBeTrue();
})->with([
    'an even year' => [240000, PaymentInterval::Year, 20000],
    'a third down' => [10000, PaymentInterval::Year, 833],
    'a third of a quarter' => [10, PaymentInterval::Quarter, 3],
    'an exact half' => [9, PaymentInterval::HalfYear, 2],
    'a month' => [9, PaymentInterval::Month, 9],
    'once' => [9, PaymentInterval::Once, 9],
]);
