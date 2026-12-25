<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Costs\ContributionKind;
use App\Costs\CostGroup;
use App\Costs\CostItem;
use App\Costs\CostItemVersion;
use App\Costs\SplitRule;
use App\Households\Household;
use App\Households\MemberIncome;
use App\Models\User;
use App\Money\Money;
use App\Personal\PaymentDirection;
use App\Personal\PaymentEditor;
use App\Personal\PaymentInterval;
use App\Personal\PaymentPrice;
use App\Personal\PersonalPayment;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * A household for the tests of the personal months, with round figures to count by hand.
 *
 * Its months cost 23 417,30. Sam pays the bills, Robin contributes a fixed 1 500 and Kim, who earns as much as Sam, a share:
 * half of 23 417,30 less half of 1 500 is 10 958,65, rounded up to whole kronor 10 959,00. Left for Sam is
 * 23 417,30 - 1 500 - 10 959,00 = 10 958,30. The incomes of Sam and Kim are 40 000 each.
 */
final readonly class PersonalHome
{
    private function __construct(
        public Household $household,
        public User $sam,
        public User $kim,
        public User $robin,
        public CostItem $rent,
    ) {}

    public static function make(): self
    {
        $household = Household::factory()->create(['name' => 'Home', 'transfer_rounding_minor' => 100]);
        $sam = User::factory()->inHousehold($household)->create(['name' => 'Sam', 'locale' => 'en']);
        $kim = User::factory()->inHousehold($household)->contributor()->create(['name' => 'Kim', 'locale' => 'en']);
        $robin = User::factory()->inHousehold($household)->contributor()->create(['name' => 'Robin', 'locale' => 'en']);
        $robin->contributions()->sole()->update(['kind' => ContributionKind::Fixed, 'amount_minor' => 150000]);
        $household->update(['payer_id' => $sam->id]);

        foreach ([$sam, $kim] as $member) {
            MemberIncome::factory()->for($member)->create(['amount' => Money::of(4000000, 'SEK'), 'valid_from' => '2026-01-01']);
        }

        return new self($household, $sam, $kim, $robin, self::cost($household, 2341730));
    }

    public static function cost(Household $household, int $minor, string $currency = 'SEK'): CostItem
    {
        $group = CostGroup::factory()->for($household)->create();
        $item = CostItem::factory()->for($household)->for($group, 'group')->create(['name' => 'Avgift '.$group->id, 'currency' => $currency]);
        CostItemVersion::factory()->for($item, 'item')->create(['amount_minor' => $minor, 'split_rule' => SplitRule::IncomeShare, 'valid_from' => '2026-01-01']);

        return $item;
    }

    /**
     * A payment of the owner, made through the editor.
     */
    public static function payment(User $owner, string $name, int $minor, string $from = '2026-01', PaymentInterval $interval = PaymentInterval::Month, string $currency = 'SEK', PaymentDirection $direction = PaymentDirection::Out, ?string $comment = null, ?string $lastMonth = null): PersonalPayment
    {
        return resolve(PaymentEditor::class)->create(
            $owner,
            $name,
            $direction,
            new PaymentPrice(self::month($from), Money::of($minor, $currency), $interval),
            $comment,
            false,
            $lastMonth === null ? null : self::month($lastMonth),
        );
    }

    public static function pay(User $owner, int $minor, string $from = '2026-01'): void
    {
        resolve(PaymentEditor::class)->setPay($owner, Money::of($minor, 'SEK'), self::month($from));
    }

    /**
     * What 1 euro is worth in kronor on a day. A rate that is stored is never fetched.
     */
    public static function euro(string $day, string $rate): void
    {
        DB::table('exchange_rates')->updateOrInsert(['date' => $day, 'base' => 'EUR', 'quote' => 'SEK'], ['rate' => $rate, 'source_date' => $day]);
    }

    public static function month(string $month): CarbonImmutable
    {
        return CarbonImmutable::parse($month.'-01');
    }
}
