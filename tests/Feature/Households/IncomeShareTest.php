<?php

declare(strict_types=1);

use App\Costs\MonthSplitter;
use App\Costs\SplitRule;
use App\Households\Household;
use App\Households\IncomeShare;
use App\Households\IncomeShareUnavailable;
use App\Households\MemberIncome;
use App\Models\User;
use App\Money\CurrencyMismatch;
use App\Money\Money;
use Illuminate\Support\Facades\Date;

/**
 * @return array{household: Household, payer: User, partner: User}
 */
function householdWithIncomes(int $payerMinor = 3640000, int $partnerMinor = 2480000, string $from = '2026-08-01'): array
{
    $household = Household::factory()->create();
    $payer = User::factory()->create(['household_id' => $household->id]);
    $partner = User::factory()->create(['household_id' => $household->id]);
    $household->update(['payer_id' => $payer->id]);

    MemberIncome::factory()->for($payer)->create(['amount' => Money::of($payerMinor, 'SEK'), 'valid_from' => $from]);
    MemberIncome::factory()->for($partner)->create(['amount' => Money::of($partnerMinor, 'SEK'), 'valid_from' => $from]);

    return ['household' => $household, 'payer' => $payer, 'partner' => $partner];
}

it('splits 36400 kr and 24800 kr into 59.5 and 40.5 percent', function (): void {
    ['household' => $household, 'payer' => $payer, 'partner' => $partner] = householdWithIncomes();

    $share = IncomeShare::forMonth($household, Date::parse('2026-10-01'));

    expect($share)->toBe([
        $payer->id => '0.5947712418',
        $partner->id => '0.4052287582',
    ]);
});

it('uses the income in force on the first day of the month', function (): void {
    ['household' => $household, 'payer' => $payer, 'partner' => $partner] = householdWithIncomes();
    MemberIncome::factory()->for($partner)->create(['amount' => Money::of(4360000, 'SEK'), 'valid_from' => '2026-11-01']);

    $beforeRaise = IncomeShare::forMonth($household, Date::parse('2026-10-31'));
    $afterRaise = IncomeShare::forMonth($household, Date::parse('2026-11-01'));

    expect($beforeRaise)->toBe([$payer->id => '0.5947712418', $partner->id => '0.4052287582'])
        ->and($afterRaise)->toBe([$payer->id => '0.4550000000', $partner->id => '0.5450000000']);
});

it('treats any day of a month as that month', function (): void {
    ['household' => $household, 'payer' => $payer, 'partner' => $partner] = householdWithIncomes();
    MemberIncome::factory()->for($partner)->create(['amount' => Money::of(4360000, 'SEK'), 'valid_from' => '2026-11-01']);

    expect(IncomeShare::forMonth($household, Date::parse('2026-11-30')))
        ->toBe([$payer->id => '0.4550000000', $partner->id => '0.5450000000']);
});

it('gives the last member the remainder so the ratios sum to exactly one', function (): void {
    ['household' => $household] = householdWithIncomes(payerMinor: 100, partnerMinor: 200);

    $share = IncomeShare::forMonth($household, Date::parse('2026-09-01'));

    expect(array_values($share))->toBe(['0.3333333333', '0.6666666667'])
        ->and(array_reduce($share, fn (string $sum, string $ratio): string => bcadd($sum, $ratio, 10), '0'))
        ->toBe('1.0000000000');
});

it('gives a lone member the whole share', function (): void {
    $household = Household::factory()->create();
    $member = User::factory()->create(['household_id' => $household->id]);
    MemberIncome::factory()->for($member)->create(['valid_from' => '2026-08-01']);

    expect(IncomeShare::forMonth($household, Date::parse('2026-08-01')))->toBe([$member->id => '1.0000000000']);
});

it('refuses to mix currencies', function (): void {
    ['household' => $household, 'partner' => $partner] = householdWithIncomes();
    $partner->incomes()->update(['currency' => 'EUR']);

    IncomeShare::forMonth($household, Date::parse('2026-10-01'));
})->throws(CurrencyMismatch::class);

it('refuses a month before a member has any income', function (): void {
    ['household' => $household] = householdWithIncomes(from: '2026-08-01');

    IncomeShare::forMonth($household, Date::parse('2026-07-31'));
})->throws(IncomeShareUnavailable::class, 'has no income');

it('refuses a month where every income is zero', function (): void {
    ['household' => $household] = householdWithIncomes(payerMinor: 0, partnerMinor: 0);

    IncomeShare::forMonth($household, Date::parse('2026-10-01'));
})->throws(IncomeShareUnavailable::class, 'zero');

it('picks the latest income per member, not per household', function (): void {
    ['household' => $household, 'payer' => $payer, 'partner' => $partner] = householdWithIncomes();
    MemberIncome::factory()->for($payer)->create(['amount' => Money::of(5300000, 'SEK'), 'valid_from' => '2026-09-01']);

    $effective = MemberIncome::query()->effectiveOn(Date::parse('2026-10-01'))->orderBy('user_id')->get();

    expect($effective)->toHaveCount(2)
        ->and($effective->pluck('amount.minor', 'user_id')->all())->toBe([$payer->id => 5300000, $partner->id => 2480000])
        ->and(IncomeShare::forMonth($household, Date::parse('2026-10-01')))
        ->toBe([$payer->id => '0.6812339332', $partner->id => '0.3187660668']);
});

it('never gives ratios above one together, whoever has next to no income', function (array $incomes, array $expected): void {
    $household = Household::factory()->create();
    $members = User::factory()->count(count($incomes))->create(['household_id' => $household->id]);

    foreach ($members as $position => $member) {
        MemberIncome::factory()->for($member)->create(['amount' => Money::of($incomes[$position], 'SEK'), 'valid_from' => '2026-08-01']);
    }

    $shares = IncomeShare::forMonth($household, Date::parse('2026-08-01'));
    $ids = $members->modelKeys();

    expect(array_values($shares))->toBe($expected)
        ->and(array_reduce($shares, fn (string $sum, string $ratio): string => bcadd($sum, $ratio, 10), '0'))->toBe('1.0000000000');

    // Whoever of them pays, the line takes the ratios and the parts add up to the cost.
    foreach ($ids as $payerId) {
        $line = MonthSplitter::line(Money::of(784550, 'SEK'), Money::zero('SEK'), SplitRule::IncomeShare->ratios($shares, $ids, $payerId));

        expect(array_sum(array_map(fn (Money $part): int => $part->minor, $line->parts)) + $line->payerPart->minor)->toBe(784550);
    }
})->with([
    // Both shares end in a half at the eleventh decimal and round up: 1.0000000001 without the correction.
    'a last member without income' => [[1, 2047, 0], ['0.0004882813', '0.9995117187', '0.0000000000']],
    'three who round up before the last' => [[4, 1, 1, 0], ['0.6666666666', '0.1666666667', '0.1666666667', '0.0000000000']],
    'a first member without income' => [[0, 1, 2047], ['0.0000000000', '0.0004882813', '0.9995117187']],
    'two people, one without income' => [[3640000, 0], ['1.0000000000', '0.0000000000']],
]);
