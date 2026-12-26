<?php

declare(strict_types=1);

use App\Personal\Expenses\CardCover;

it('covers purchases by what is paid from the month after them', function (array $purchases, array $payments, array $covered): void {
    expect(CardCover::of($purchases, $payments))->toBe($covered);
})->with([
    'the example' => [['2026-12' => 200000], ['2027-01' => 150000, '2027-02' => 150000], ['2027-01' => 150000, '2027-02' => 50000]],
    'not in the month of the purchase' => [['2026-12' => 200000], ['2026-12' => 150000, '2027-01' => 200000], ['2026-12' => 0, '2027-01' => 200000]],
    'no purchases' => [[], ['2026-12' => 150000, '2027-01' => 0], ['2026-12' => 0, '2027-01' => 0]],
    'a payment of nothing' => [['2026-11' => 70000], ['2026-12' => 0, '2027-01' => 90000], ['2026-12' => 0, '2027-01' => 70000]],
    'a month without a payment in between' => [['2026-10' => 70000, '2026-12' => 10000], ['2027-01' => 90000], ['2027-01' => 80000]],
    'whatever order they are given in' => [['2026-12' => 100, '2026-11' => 200], ['2027-01' => 50, '2026-12' => 300], ['2026-12' => 200, '2027-01' => 50]],
    'nothing at all' => [[], [], []],
]);

it('tells what waits after the last month', function (array $purchases, array $payments, int $waiting): void {
    expect(CardCover::waiting($purchases, $payments))->toBe($waiting);
})->with([
    'a bill paid in part' => [['2026-12' => 200000], ['2027-01' => 150000], 50000],
    'a bill paid in full' => [['2026-12' => 200000], ['2027-01' => 250000], 0],
    'bought in the month of the payment' => [['2027-01' => 70000], ['2027-01' => 150000], 70000],
    'bought after the last payment' => [['2026-12' => 200000, '2027-03' => 30000], ['2027-01' => 150000], 80000],
    'no payments' => [['2026-12' => 200000], [], 200000],
    'nothing at all' => [[], [], 0],
]);

it('never covers more than was paid or bought before', function (): void {
    $seed = random_int(1, PHP_INT_MAX);
    mt_srand($seed);

    foreach (range(1, 300) as $ignored) {
        [$purchases, $payments] = [[], []];

        foreach (range(1, 12) as $number) {
            $month = sprintf('2026-%02d', $number);

            if (mt_rand(0, 2) > 0) {
                $purchases[$month] = mt_rand(0, 5) * 1000 + mt_rand(0, 99);
            }

            if (mt_rand(0, 2) > 0) {
                $payments[$month] = mt_rand(0, 5) * 1000 + mt_rand(0, 99);
            }
        }

        $covered = CardCover::of($purchases, $payments);
        expect(array_keys($covered))->toBe(array_keys($payments), 'Seed '.$seed)
            // What is not covered waits.
            ->and(array_sum($covered) + CardCover::waiting($purchases, $payments))->toBe(array_sum($purchases), 'Seed '.$seed);
        $sum = 0;

        foreach ($covered as $month => $minor) {
            $sum += $minor;
            $bought = array_sum(array_filter($purchases, fn (string $bought): bool => $bought < $month, ARRAY_FILTER_USE_KEY));
            expect($minor)->toBeGreaterThanOrEqual(0, 'Seed '.$seed)->toBeLessThanOrEqual($payments[$month], 'Seed '.$seed)
                ->and($sum)->toBeLessThanOrEqual($bought, 'Seed '.$seed)
                // What could be covered is: the payment is used up, or nothing waits.
                ->and($minor === $payments[$month] || $sum === $bought)->toBeTrue('Seed '.$seed);
        }
    }
});
