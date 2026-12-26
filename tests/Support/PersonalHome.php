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
use App\Personal\Debts\CollectedDraft;
use App\Personal\Debts\DebtDraft;
use App\Personal\Debts\DebtEditor;
use App\Personal\Debts\DebtKind;
use App\Personal\Debts\DebtPlan;
use App\Personal\Debts\DebtRate;
use App\Personal\Debts\LoanDraft;
use App\Personal\Debts\LoanEditor;
use App\Personal\Debts\PaymentWay;
use App\Personal\Debts\PersonalDebt;
use App\Personal\PaymentDirection;
use App\Personal\PaymentEditor;
use App\Personal\PaymentInterval;
use App\Personal\PaymentPrice;
use App\Personal\PersonalPayment;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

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

    /**
     * A debt of the owner, made through the editor: 20 000 at 12 % from December 2026, paid with 1 000 a month, unless said.
     */
    public static function debt(User $owner, string $name = 'Privatlån', DebtKind $kind = DebtKind::Loan, int $balance = 2000000, string $from = '2026-12', ?DebtPlan $plan = null, string $percent = '12', string $currency = 'SEK', ?string $comment = null, ?PersonalPayment $replaces = null): PersonalDebt
    {
        return resolve(DebtEditor::class)->create($owner, new DebtDraft(
            $name,
            $kind,
            Money::of($balance, $currency),
            self::month($from),
            new DebtRate(self::month($from), $percent, 0),
            $plan ?? self::plan($from),
            $comment,
            false,
        ), $replaces);
    }

    public static function plan(string $from = '2026-12', int $minor = 100000, PaymentInterval $interval = PaymentInterval::Month, ?string $dueFrom = null, PaymentWay $way = PaymentWay::Same, int $purchases = 0): DebtPlan
    {
        return new DebtPlan(self::month($from), $way, $minor, null, $interval, self::month($dueFrom ?? $from), $purchases);
    }

    /**
     * Loans that the owner pays together, made through the editor: Lån A, 40 000 at 14 % with a minimum of 900, and Lån B,
     * 15 000 at 9 % with a minimum of 400, from January 2027, paid with 1 800 a month, unless said.
     *
     * @param  non-empty-list<LoanDraft>|null  $loans
     * @param  list<PersonalDebt>  $moves  that move into it
     */
    public static function collected(User $owner, ?array $loans = null, ?DebtPlan $plan = null, string $from = '2027-01', string $name = 'Samlingslånet', string $currency = 'SEK', ?PersonalPayment $replaces = null, array $moves = []): PersonalDebt
    {
        return resolve(LoanEditor::class)->create($owner, new CollectedDraft(
            $name,
            $currency,
            self::month($from),
            $loans ?? [self::loan(), self::loan('Lån B', 1500000, '9', 40000)],
            $plan ?? self::plan($from, 180000),
            null,
            false,
        ), $replaces, $moves);
    }

    public static function loan(string $name = 'Lån A', int $balance = 4000000, string $percent = '14', int $minimum = 90000, string $currency = 'SEK', bool $cameWithMove = false): LoanDraft
    {
        return new LoanDraft($name, Money::of($balance, $currency), $percent, $minimum, $cameWithMove);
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

    /**
     * The answer about one month or more, without what is told differently to its owner and to others: SharedExpensesTest has that.
     */
    public static function figures(TestResponse $answer): mixed
    {
        $data = $answer->assertOk()->json('data');
        $strip = fn (array $month): array => [
            ...array_diff_key($month, array_flip(['moves', 'moves_out', 'ledger_change', 'ledger', 'left_before_expenses'])),
            // What can be entered as paid on a debt is told to its owner alone: DebtPaidTest has that.
            'lines' => array_map(fn (array $line): array => array_diff_key($line, ['debt_payable' => null]), $month['lines']),
        ];

        return array_is_list($data) ? array_map($strip, $data) : $strip($data);
    }

    public static function month(string $month): CarbonImmutable
    {
        return CarbonImmutable::parse($month.'-01');
    }
}
