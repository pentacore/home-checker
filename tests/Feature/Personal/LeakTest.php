<?php

declare(strict_types=1);

use App\Categories\Category;
use App\Costs\ContributionKind;
use App\Costs\CostItem;
use App\Costs\MonthCloser;
use App\Costs\MonthOpener;
use App\Households\Contact;
use App\Households\Household;
use App\Households\MemberLinks;
use App\Households\MemberManager;
use App\Http\Controllers\Web\PersonalController;
use App\Http\Controllers\Web\StatisticsController;
use App\Http\RouteAccess;
use App\Ledger\EntryKind;
use App\Ledger\EntryRecorder;
use App\Ledger\LedgerEntry;
use App\Ledger\Party;
use App\Ledger\PartyType;
use App\Ledger\SplitMode;
use App\Models\User;
use App\Money\Money;
use App\Mortgage\AmortisationRule;
use App\Mortgage\Mortgage;
use App\Mortgage\MortgagePart;
use App\Mortgage\MortgagePartTerm;
use App\Mortgage\MortgageScenario;
use App\Mortgage\Property;
use App\Mortgage\PropertyValuation;
use App\Personal\Debts\CollectedDraft;
use App\Personal\Debts\DebtDraft;
use App\Personal\Debts\DebtEditor;
use App\Personal\Debts\DebtKind;
use App\Personal\Debts\DebtLoan;
use App\Personal\Debts\DebtLoanBalance;
use App\Personal\Debts\DebtLoanTerms;
use App\Personal\Debts\DebtPlan;
use App\Personal\Debts\DebtRate;
use App\Personal\Debts\LoanDraft;
use App\Personal\Debts\LoanEditor;
use App\Personal\Debts\PaymentWay;
use App\Personal\Debts\PersonalDebt;
use App\Personal\Debts\PersonalDebtBalance;
use App\Personal\Debts\PersonalDebtPlan;
use App\Personal\Debts\PersonalDebtRate;
use App\Personal\Expenses\CardMarks;
use App\Personal\Expenses\ExpenseDraft;
use App\Personal\Expenses\ExpenseEditor;
use App\Personal\PaymentDirection;
use App\Personal\PaymentEditor;
use App\Personal\PaymentInterval;
use App\Personal\PaymentPrice;
use App\Personal\PersonalMonthEditor;
use App\Personal\PersonalMonthLine;
use App\Personal\PersonalPaymentPrice;
use App\Personal\PersonalShare;
use App\Personal\PersonalShares;
use App\Personal\ShareLevel;
use Carbon\CarbonImmutable;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\AnswerWalk;
use Tests\Support\InvoiceFixtures;
use Tests\Support\PersonalHome;
use Tests\Support\SoftwarePasskey;

/*
 * Nothing on Sam's personal page reaches anyone it is not shared with. Everything the application answers someone else with
 * is searched (AnswerWalk) for texts and amounts that occur nowhere but on that page.
 *
 * The figures of Sam's page, by hand. Sam's part of the household is 10 958,30 every month (PersonalHome), a euro is 11 kronor.
 *
 *   November, closed             in 33 019,71 (what the pay really was) + 3 876,53
 *                                out 10 958,30 + 1 234,57 + 2 187,43 (really paid)                  left 22 515,94
 *   December, open               in 32 718,43 + 3 876,53
 *                                out 10 958,30 + 1 301,39 (really paid) + 1 046,83 + 2 143,69
 *                                    + 2 170,41 (197,31 euro) + 5 432,19 + 913,27
 *                                    + 1 713,13 (really paid) + 3 252,32 + 4 625,87 on the debts
 *                                    + 787,41 + 284,02 on the collected loans + 313,47 on Ballongturen
 *                                                                                                   left 1 652,66
 *   January, to come             in 32 718,43 + 3 876,53
 *                                out 10 958,30 + 1 287,61 + 1 046,83 + 2 143,69 + 2 170,41
 *                                    + 1 639,27 + 4 152,39 on the debts
 *                                    + 787,41 + 284,02 on the collected loans                       left 12 125,03
 *   March, with Segelklubben     in 32 718,43 + 3 876,53
 *                                out 10 958,30 + 1 287,61 + 1 046,83 + 2 143,69 + 2 170,41 + 7 391,47
 *                                    + 1 639,27 + 4 001,25 + 3 422,36 on the debts
 *                                    + 787,41 + 284,02 on the collected loans                       left 1 462,34
 *
 * With what is not paid every month spread out, 7 391,47 / 12 = 615,96 a month from March 2026, 5 432,19 / 12 = 452,68 from
 * December and 3 252,32 / 3 = 1 084,11 from December to February:
 *
 *   November   22 515,94 - 615,96 = 21 899,98
 *   December   1 652,66 + 5 432,19 + 3 252,32 - 452,68 - 615,96 - 1 084,11 = 8 184,42
 *   January    12 125,03 - 452,68 - 615,96 - 1 084,11 = 9 972,28
 *
 * The debts, all from December:
 *
 *   Orgellånet, shown to others: 43 176,29 at 7,3519 % with a fee of 119,27, paid with 1 639,27 a month.
 *     December   interest 264,52; 1 713,13 is really paid, so 43 176,29 + 264,52 + 119,27 - 1 713,13 = 41 846,95 is left.
 *     After it   31 payments with 4 125,20 in interest.
 *   Smygbåten: 89 123,47 at 5,2837 % with a fee of 141,53, paid off by 2 718,37 a quarter.
 *     December   interest 392,42 for one month, so 2 718,37 + 392,42 + 141,53 = 3 252,32 is paid and 86 405,10 left.
 *     March      interest 3 x 380,45 = 1 141,35, so 4 001,25 is paid.
 *     In all     33 payments with 19 105,31 in interest.
 *   Skuggkortet: a bill of 26 539,71 at 18,7391 % with a fee of 137,67 and new purchases of 1 429,53 a month. 17,43 % of the
 *   bill is paid, at least 611,93.
 *     December   4 625,87 is paid, 21 913,84 left. With 342,20 in interest, the fee and the purchases the next bill is 23 823,24.
 *     January    17,43 % of it is 4 152,39, and in March 17,43 % of 19 634,91 is 3 422,36. In the end the bill stays at 9 709,72.
 *
 * The loans paid together, from December too, each with its interest and lowest amount:
 *
 *   Fakturaknippet, shown to others: 787,41 a month for Cykelkärran, 15 239,17 at 11,3927 % and at least 196,31, and
 *   Vinterdäcken, 16 718,43 at 8,6143 % and at least 172,19. From January Luftballongen too, 11 417,29 at 13,2761 % and at
 *   least 183,59, which was Ballongturen before.
 *     December   the lowest are 368,50. Cykelkärran has the higher interest and gets the rest, 787,41 - 172,19 = 615,22: with
 *                144,68 in interest 14 768,63 is left of it, and with 120,01 there is 16 666,25 left of Vinterdäcken, together
 *                31 434,88.
 *     January    the lowest are 552,09. Luftballongen gets the rest, 787,41 - 196,31 - 172,19 = 418,91, and with 126,31 in
 *                interest 11 124,69 is left of it, 14 712,53 of Cykelkärran and 16 613,70 of Vinterdäcken, together 42 450,92.
 *     In all     75 payments with 15 163,54 in interest.
 *   Skrivbordslådan: Dragspelet, 6 127,53 at 15,8219 % and at least 159,83, and Flygelpallen, 2 981,37 at 6,4871 % and at least
 *   124,19, paid by the lowest amounts, 284,02.
 *     December   80,79 and 16,12 in interest, so 6 048,49 and 2 873,30 are left, together 8 921,79.
 *     In all     54 payments with 2 685,53 in interest.
 *   Ballongturen: 11 583,61 at 12,9473 % with a fee of 117,23, paid with 313,47 in December and then moved to Fakturaknippet.
 *     December   124,98 in interest, so 11 512,35 is left.
 *
 *   Left of them all 41 846,95 + 89 123,47 + 26 539,71 + 43 374,89 + 9 108,90 = 209 993,92, where Ballongturen is counted as
 *   Luftballongen, and paid in December 1 713,13 + 3 252,32 + 4 625,87 + 787,41 + 284,02 + 313,47 = 10 976,22.
 */

/** What is seen with picked payments, and nothing else of it. */
const PICKED = [
    'Kvartsfiolen', 'Stråkar till fiolen', 128761,
    'Segelklubben', 'Båtplats i viken', 739147,
    'Körsångarna', 'Noter och körresa', 104683,
    // Of the debt nothing but its payment, which is no other figure.
    'Orgellånet', 'Piporna är redan stämda', 163927,
    'Fakturaknippet', 'Betalas i klump', 78741,
];

/** What falls due in December of the picked payments, 1 287,61 + 1 046,83 + 1 639,27 + 787,41: only shown to those they are picked for. */
const PICKED_SUM = 476112;

/** What the loans paid together tell, and the debt that one of them was. Of those of a picked payment nothing is told either. */
const LOANS = [
    'Cykelkärran', 1523917, '11.3927', 19631, 14468, 61522, 1476863, 1471253,
    'Vinterdäcken', 1671843, '8.6143', 17219, 12001, 1666625, 1661370,
    'Luftballongen', 1141729, '13.2761', 18359, 12631, 41891, 1112469,
    // The whole of Fakturaknippet: what is owed, left and at least paid.
    4337489, 3195760, 3143488, 4245092, 36850, 1516354,
    'Skrivbordslådan', 'Ligger längst ner',
    'Dragspelet', 612753, '15.8219', 15983, 604849,
    'Flygelpallen', 298137, '6.4871', 12419, 287330,
    910890, 892179, 28402, 268553,
    'Ballongturen', 'Såg aldrig havet', 1158361, '12.9473', 11723, 12498, 31347, 1151235,
];

/** What the debts tell besides the picked payment: all that is entered, and what is counted from it. */
const DEBTS = [
    // Orgellånet, of which only the payment is picked.
    4317629, '7.3519', 11927, 26452, 171313, 'Orgeln fick lite extra', 4184695, 412520,
    'Smygbåten', 'Göms i vassen', 8912347, '5.2837', 14153, 271837, 39242, 325232, 8640510, 114135, 400125, 1910531,
    'Skuggkortet', 'Används bara nattetid', 2653971, '18.7391', 13767, '17.43', 61193, 142953, 462587, 2191384, 34220, 2382324, 415239, 342236, 970972,
    // All of them together.
    20999392, 1097622,
    ...LOANS,
];

/** The rest of what is seen with the whole page. */
const UNPICKED = [
    // The payments that are not shown to others, and an earlier price of one that is.
    'Tystnadskursen', 'Berätta inte om kursen', 214369,
    'Nattfjärilen', 'Lampor mot skymningen', 19731, 217041,
    'Dolda försäkringen', 'Tecknad utan att fråga', 543219,
    'Hemliga hyresgästen', 'Betalar kontant', 387653,
    123457,
    // What was written on the months.
    130139, 'Fiolen lagades igen', 218743, 'Kursboken ingick',
    'Överraskningen', 'Gömd i garderoben', 91327,
    // The pay, and what is left.
    3271843, 3301971,
    2251594, 2189998, 165266, 818442, 1212503, 997228, 146234,
    ...DEBTS,
];

/** What a debt has only for the owner, so that a move can be undone. */
const OWN_FIELDS = ['to_id', 'came_with_move', 'loan_ids'];

/** What a debt has, and a payment has not. */
const DEBT_FIELDS = ['kind', 'loans', 'minimums'];

/** What not even the whole page shows: the pay before the first month. */
const OWN_ONLY = [3141759];

/** What a month takes of each payment that is not monthly is counted and never shown, to Sam either. */
const NEVER_SHOWN = [61596, 45268, 108411];

/** Sam's part of the household. The managers see it on the household's own pages, the contributors only on Sam's. */
const PART = 1095830;

/**
 * What Sam spends, each text and amount on a page of its own kind: before the first month, from an account, by card, in euro
 * (43,19 at 11 kronor), still to come this month, and in a later one.
 *
 *   December, not by card   6 182,73 + 475,09 + 1 732,91 = 8 390,73, and with the dinner 9 356,16
 *   Left                    1 652,66 - 8 390,73 - 965,43 for the dinner with Kim (ledgerOfSam) = -7 703,50
 *   Spread out              8 184,42 - 8 390,73 - 965,43 = -1 171,74
 */
const SPENT = [
    'Höstmörkret', 392641,
    'Smyckesskrinet', 618273,
    'Halsbandet', 294857,
    'Nattklubben', 47509,
    'Julhemligheten', 173291,
    'Vårresan', 815347,
    770350, 117174,
];

/** What went out in December: a manager is told it with the whole dinner, and a contributor what was Sam's own alone. */
const SPENT_WITH_DINNER = 935616;
const SPENT_ALONE = 839073;

beforeEach(function (): void {
    $this->travelTo('2026-11-17 10:00:00');
    Notification::fake();
    Storage::fake('local');

    $home = PersonalHome::make();
    $this->household = $home->household;
    $this->sam = $home->sam;
    $this->kim = $home->kim;
    $this->robin = $home->robin;
    // A second manager, who takes no part in the costs, so that the figures are those of PersonalHome.
    $this->alex = User::factory()->inHousehold($this->household)->create(['name' => 'Alex', 'locale' => 'en']);
    $this->alex->contributions()->sole()->update(['kind' => ContributionKind::None]);

    foreach (['2026-11-01', '2026-12-01', '2026-12-17'] as $day) {
        PersonalHome::euro($day, '11.0');
    }

    $parameters = householdParameters($this->household, $home->rent, $this->sam, $this->alex);
    // The months with something spent, before and after those of the household.
    $parameters['personal-pages.expenses:month'] = $parameters['personal-pages.shared-expenses:month'] = ['2026-10', '2026-12', '2027-02'];
    $spending = [[], ['month' => '2026-10'], ['month' => '2027-02']];
    $this->walk = new AnswerWalk($this, $parameters, [
        'personal-expenses.index' => $spending,
        'personal-overview.show' => $spending,
        'personal-shared.expenses' => $spending,
        'personal-shared.overview' => $spending,
        'statistics-pages.index' => array_map(fn (string $tab): array => ['tab' => $tab], StatisticsController::TABS),
        'statistics.changes' => [['since' => '2026-11']],
        'mortgage-projection.compare' => [['scenarios' => MortgageScenario::query()->orderBy('id')->pluck('id')->all()]],
    ]);
});

/**
 * A household with one of everything a route can ask for, a closed month and an open one, and the ids of it all.
 *
 * @return array<string, list<int|string>>
 */
function householdParameters(Household $household, CostItem $item, User $sam, User $alex): array
{
    $november = resolve(MonthOpener::class)->open($household, PersonalHome::month('2026-11'));
    resolve(MonthCloser::class)->close($november, $alex);
    test()->travelTo('2026-12-17 10:00:00');
    $december = resolve(MonthOpener::class)->open($household, PersonalHome::month('2026-12'));

    $property = Property::factory()->for($household)->create();
    $mortgage = Mortgage::factory()->for($household)->create();
    $part = MortgagePart::factory()->for($mortgage)->create();
    SoftwarePasskey::registerFor($sam);

    return [
        'month' => ['2026-11', '2026-12'],
        'member' => [$sam->id],
        'owner' => [$sam->id],
        'income' => [$sam->incomes()->sole()->id],
        'group' => [$item->cost_group_id],
        'category' => [Category::factory()->for($household)->create()->id],
        'contact' => [Contact::factory()->for($household)->create()->id],
        // Paid by Alex: what Sam pays counts in Sam's months.
        'entry' => [LedgerEntry::factory()->for($household)->create(['payer_id' => $alex->id])->id],
        'import' => [InvoiceFixtures::import($household)->id],
        'item' => [$item->id],
        'version' => [$item->versions()->sole()->id],
        'line' => [$december->lines()->firstOrFail()->id],
        'valuation' => [PropertyValuation::factory()->for($property)->create()->id],
        'part' => [$part->id],
        'term' => [MortgagePartTerm::factory()->for($part, 'part')->create()->id],
        'scenario' => [MortgageScenario::factory()->for($mortgage)->count(2)->create()->firstOrFail()->id],
        'rule' => [AmortisationRule::factory()->for($household)->create()->id],
        'passkey' => [$sam->passkeys()->sole()->id],
        'id' => [$sam->id],
        'hash' => [sha1((string) $sam->email)],
        'api-tokens.destroy:token' => [$sam->createToken('t')->accessToken->id],
        'member-links.show:token' => [$link = resolve(MemberLinks::class)->create($alex, $sam)],
        'member-links.store:token' => [$link],
        'password.reset:token' => ['none'],
        // Ids of nothing, until there is a personal page.
        'payment' => [$none = (string) Str::uuid7()],
        'price' => [$none],
        'pay' => [$none],
        'personalLine' => [$none],
        'expense' => [$none],
        'debt' => [$none],
        'debtBalance' => [$none],
        'debtRate' => [$none],
        'debtPlan' => [$none],
        'debtLoan' => [$none],
        'loanBalance' => [$none],
        'loanTerms' => [$none],
        'moveMonth' => ['2026-12'],
        'sharedDebt' => [$none],
    ];
}

/**
 * The payments that are shown to those who may see picked ones.
 */
function sharePicked(User $sam): void
{
    $editor = resolve(PaymentEditor::class);
    $fiddle = PersonalHome::payment($sam, 'Kvartsfiolen', 123457, comment: 'Stråkar till fiolen');
    $editor->setPrice($fiddle, new PaymentPrice(PersonalHome::month('2026-12'), Money::of(128761, 'SEK'), PaymentInterval::Month));
    $club = PersonalHome::payment($sam, 'Segelklubben', 739147, '2026-03', PaymentInterval::Year, comment: 'Båtplats i viken');
    $choir = PersonalHome::payment($sam, 'Körsångarna', 104683, '2026-12', comment: 'Noter och körresa');

    foreach ([$fiddle, $club, $choir] as $payment) {
        $editor->change($payment, ['shared' => true]);
    }

    leakDebt($sam, 'Orgellånet', DebtKind::Loan, 4317629, '7.3519', 11927, PersonalHome::plan(minor: 163927), 'Piporna är redan stämda', shared: true);
    leakLoans($sam, 'Fakturaknippet', [
        PersonalHome::loan('Cykelkärran', 1523917, '11.3927', 19631),
        PersonalHome::loan('Vinterdäcken', 1671843, '8.6143', 17219),
    ], PersonalHome::plan(minor: 78741), 'Betalas i klump', shared: true);
}

/**
 * A debt from December, with all that can be entered about it.
 */
function leakDebt(User $sam, string $name, DebtKind $kind, int $balance, string $percent, int $fee, DebtPlan $plan, string $comment, bool $shared = false): PersonalDebt
{
    $from = PersonalHome::month('2026-12');

    return resolve(DebtEditor::class)->create($sam, new DebtDraft($name, $kind, Money::of($balance, 'SEK'), $from, new DebtRate($from, $percent, $fee), $plan, $comment, $shared));
}

/**
 * Loans that are paid together from December.
 *
 * @param  non-empty-list<LoanDraft>  $loans
 */
function leakLoans(User $sam, string $name, array $loans, DebtPlan $plan, string $comment, bool $shared = false): void
{
    resolve(LoanEditor::class)->create($sam, new CollectedDraft($name, 'SEK', PersonalHome::month('2026-12'), $loans, $plan, $comment, $shared));
}

/**
 * Everything else of Sam's page, and the ids of all of it: November closed and December open, as after a month's use.
 *
 * @return array<string, list<int|string>> What the walk asks for of it.
 */
function keepToOneself(User $sam): array
{
    $months = resolve(PersonalMonthEditor::class);
    PersonalHome::payment($sam, 'Tystnadskursen', 214369, comment: 'Berätta inte om kursen');
    PersonalHome::payment($sam, 'Nattfjärilen', 19731, '2026-12', currency: 'EUR', comment: 'Lampor mot skymningen');
    PersonalHome::payment($sam, 'Dolda försäkringen', 543219, '2026-12', PaymentInterval::Year, comment: 'Tecknad utan att fråga');
    PersonalHome::payment($sam, 'Hemliga hyresgästen', 387653, direction: PaymentDirection::In, comment: 'Betalar kontant');
    leakDebt($sam, 'Smygbåten', DebtKind::Student, 8912347, '5.2837', 14153, PersonalHome::plan(minor: 271837, interval: PaymentInterval::Quarter, way: PaymentWay::Straight), 'Göms i vassen');
    leakDebt($sam, 'Skuggkortet', DebtKind::Card, 2653971, '18.7391', 13767, new DebtPlan(PersonalHome::month('2026-12'), PaymentWay::Lowest, 61193, '17.43', PaymentInterval::Month, PersonalHome::month('2026-12'), 142953), 'Används bara nattetid');
    leakLoans($sam, 'Skrivbordslådan', [
        PersonalHome::loan('Dragspelet', 612753, '15.8219', 15983),
        PersonalHome::loan('Flygelpallen', 298137, '6.4871', 12419),
    ], PersonalHome::plan(minor: 0, way: PaymentWay::Minimum), 'Ligger längst ner');
    // One more loan on the payment that is shown to others, which takes the place of a debt that is not.
    $balloon = leakDebt($sam, 'Ballongturen', DebtKind::Loan, 1158361, '12.9473', 11723, PersonalHome::plan(minor: 31347), 'Såg aldrig havet');
    resolve(LoanEditor::class)->add($sam->personalDebts()->where('name', 'Fakturaknippet')->sole(), PersonalHome::month('2027-01'), [
        PersonalHome::loan('Luftballongen', 1141729, '13.2761', 18359, cameWithMove: true),
    ], [$balloon]);
    PersonalHome::pay($sam, 3141759, '2026-01');
    PersonalHome::pay($sam, 3271843, '2026-11');

    test()->travelTo('2026-11-17 10:00:00');
    $november = $months->open($sam, PersonalHome::month('2026-11'));
    test()->travelTo('2026-12-17 10:00:00');
    $months->setPayActual($november, Money::of(3301971, 'SEK'));
    $months->setLine($november->lines()->where('name', 'Tystnadskursen')->sole(), Money::of(218743, 'SEK'), 'Kursboken ingick');
    $months->close($november, confirmed: true);

    $december = $months->open($sam, PersonalHome::month('2026-12'));
    $months->setLine($december->lines()->where('name', 'Kvartsfiolen')->sole(), Money::of(130139, 'SEK'), 'Fiolen lagades igen');
    $months->setLine($december->lines()->where('name', 'Orgellånet')->sole(), Money::of(171313, 'SEK'), 'Orgeln fick lite extra');

    $gift = $months->addLine($december, 'Överraskningen', PaymentDirection::Out, Money::of(91327, 'SEK'), 'Gömd i garderoben');

    $fiddle = $sam->personalPayments()->where('name', 'Kvartsfiolen')->sole();
    $debts = $sam->personalDebts()->pluck('id')->all();
    $loan = DebtLoan::query()->where('name', 'Luftballongen')->sole();

    return [
        'debt' => $debts,
        'sharedDebt' => $debts,
        'debtBalance' => [PersonalDebtBalance::query()->whereIn('personal_debt_id', $debts)->firstOrFail()->id],
        'debtRate' => [PersonalDebtRate::query()->whereIn('personal_debt_id', $debts)->firstOrFail()->id],
        'debtPlan' => [PersonalDebtPlan::query()->whereIn('personal_debt_id', $debts)->firstOrFail()->id],
        'debtLoan' => [$loan->id],
        'loanBalance' => [$loan->balances()->sole()->id],
        'loanTerms' => [$loan->terms()->sole()->id],
        'moveMonth' => ['2027-01'],
        'payment' => [$fiddle->id],
        'price' => [$fiddle->prices()->firstOrFail()->id],
        'pay' => [$sam->personalPays()->firstOrFail()->id],
        'personalLine' => [$gift->id],
    ];
}

/**
 * Two dinners Sam paid for in December, which are the household's: with Alex, and with Alex and Kim.
 */
function ledgerOfSam(Household $household, User $alex, User $sam, User $kim): void
{
    $party = fn (User $member): Party => Party::of(PartyType::Member, $member->id);

    foreach (['Middagen utan Kim' => [71834, [$sam, $alex]], 'Middagen med Kim' => [96543, [$sam, $alex, $kim]]] as $what => [$minor, $eaters]) {
        resolve(EntryRecorder::class)->record($household, $alex, [
            'kind' => EntryKind::Expense, 'occurred_on' => '2026-12-12', 'description' => $what, 'payer' => $party($sam), 'total_minor' => $minor, 'currency' => 'SEK', 'rate' => null,
            'split' => SplitMode::Equal, 'parts' => array_map(fn (User $eater): array => ['party' => $party($eater)], $eaters), 'category_id' => null,
        ]);
    }
}

/**
 * All that Sam alone knows of what they spend, on top of `keepToOneself()`: expenses, which card paid a dinner of the ledger, and
 * the categories of what is private.
 *
 * @return array{expense: list<string>}
 */
function spendAlone(User $sam): array
{
    $card = $sam->personalDebts()->where('name', 'Skuggkortet')->sole();
    $category = Category::query()->whereBelongsTo($sam->household)->firstOrFail()->id;
    $spend = fn (string $day, string $what, Money $total, ?string $rate = null, ?PersonalDebt $by = null): string => resolve(ExpenseEditor::class)
        ->create($sam, new ExpenseDraft(CarbonImmutable::parse($day), $what, $total, $rate, $category, $by))->id;
    $expenses = [
        $spend('2026-10-05', 'Höstmörkret', Money::of(392641, 'SEK')),
        $spend('2026-12-08', 'Smyckesskrinet', Money::of(618273, 'SEK')),
        $spend('2026-12-09', 'Halsbandet', Money::of(294857, 'SEK'), by: $card),
        $spend('2026-12-10', 'Nattklubben', Money::of(4319, 'EUR'), rate: '11'),
        $spend('2026-12-24', 'Julhemligheten', Money::of(173291, 'SEK')),
        $spend('2027-02-08', 'Vårresan', Money::of(815347, 'SEK')),
    ];

    resolve(CardMarks::class)->set($sam, LedgerEntry::query()->where('description', 'Middagen utan Kim')->sole(), $card);
    $sam->personalPayments()->update(['category_id' => $category]);
    $sam->personalDebts()->update(['category_id' => $category]);
    PersonalMonthLine::query()->where('name', 'Överraskningen')->update(['category_id' => $category]);

    return ['expense' => $expenses];
}

/**
 * The ids the whole page has of its payments, prices, debts, their loans, what is entered about them, and lines: with picked payments not even they are given.
 *
 * @return list<string>
 */
function personalIds(User $sam): array
{
    $payments = $sam->personalPayments()->pluck('id')->all();
    $debts = $sam->personalDebts()->pluck('id')->all();
    $loans = DebtLoan::query()->whereIn('personal_debt_id', $debts)->pluck('id')->all();

    return [
        ...$payments,
        ...$debts,
        ...PersonalDebtBalance::query()->whereIn('personal_debt_id', $debts)->pluck('id')->all(),
        ...PersonalDebtRate::query()->whereIn('personal_debt_id', $debts)->pluck('id')->all(),
        ...PersonalDebtPlan::query()->whereIn('personal_debt_id', $debts)->pluck('id')->all(),
        ...$loans,
        ...DebtLoanBalance::query()->whereIn('loan_id', $loans)->pluck('id')->all(),
        ...DebtLoanTerms::query()->whereIn('loan_id', $loans)->pluck('id')->all(),
        ...PersonalPaymentPrice::query()->whereIn('personal_payment_id', $payments)->pluck('id')->all(),
        ...PersonalMonthLine::query()->whereIn('personal_month_id', $sam->personalMonths()->select('id'))->pluck('id')->all(),
    ];
}

/**
 * An answer as a person or a program could read it, in small letters: without the escapes of HTML, of JSON (also of JSON
 * within JSON) and of addresses, and with one kind of space.
 */
function readable(string $answer): string
{
    $answer = html_entity_decode($answer, ENT_QUOTES | ENT_HTML5);
    $answer = (string) preg_replace_callback('/\\\\+u([0-9a-f]{4})/i', fn (array $escape): string => mb_chr((int) hexdec($escape[1])), $answer);
    $answer = (string) preg_replace('/\\\\+[nrt]/', ' ', $answer);

    if (str_contains($answer, '%')) {
        $answer .= "\n".rawurldecode($answer);
    }

    return mb_strtolower(mb_scrub(str_replace(["\u{a0}", "\u{2009}", "\u{202f}"], ' ', $answer)));
}

/**
 * Which of the texts and amounts are in an answer. An amount is given in minor units, and found as 1234567, 12345.67,
 * 12 345,67 and 12,345.67, whichever space is in it. A percent is given as the decimal string it is, and found with a point or
 * a comma, and with zeros after it.
 *
 * @param  list<int|string>  $secrets
 * @return list<int|string>
 */
function findIn(string $answer, array $secrets): array
{
    $answer = readable($answer);
    $amounts = array_map(fn (int $amount): string => implode('[ .,]?', str_split((string) $amount)), array_filter($secrets, is_int(...)));
    // Not a part of a longer number, or of a token.
    preg_match_all('/(?<![0-9a-z])(?:'.implode('|', $amounts === [] ? ['(?!)'] : $amounts).')(?![0-9a-z])/', $answer, $matches);
    $found = array_map(fn (string $amount): int => (int) str_replace([' ', '.', ','], '', $amount), $matches[0]);

    return array_values(array_filter($secrets, fn (int|string $secret): bool => match (true) {
        is_int($secret) => in_array($secret, $found, true),
        is_numeric($secret) => preg_match('/(?<![0-9a-z.,])'.str_replace('.', '[.,]', $secret).'0*(?![0-9a-z])/', $answer) === 1,
        default => str_contains($answer, mb_strtolower($secret)),
    }));
}

/**
 * What of the secrets the answers hold, as "where: what", but for the id that was asked for.
 *
 * @param  list<array{route: string, by: string, label: string, status: int, text: string, body: string}>  $answers
 * @param  list<int|string>  $secrets
 * @param  list<int|string>  $shared  What the routes about the owner may hold.
 * @return list<string>
 */
function leaks(array $answers, array $secrets, array $shared = [], string $only = '*'): array
{
    $leaks = [];

    foreach ($answers as $answer) {
        $allowed = isAboutOwner($answer['route']) && Str::is($only, $answer['route']) ? $shared : [];

        // An id in the address is what the caller asked with, and is kept in their own session as the page before.
        $asked = array_filter(findIn($answer['label'], $secrets), fn (int|string $secret): bool => Str::isUuid($secret));

        foreach (array_diff(findIn($answer['text'], $secrets), $allowed, $asked) as $secret) {
            $leaks[] = $answer['label'].' ('.$answer['status'].'): '.$secret;
        }
    }

    return $leaks;
}

/**
 * Which of these fields the records and tools about someone else's page have, as "where: field".
 *
 * @param  list<array{route: string, by: string, label: string, status: int, text: string, body: string}>  $answers
 * @param  list<string>  $fields
 * @return list<string>
 */
function fieldsIn(array $answers, array $fields): array
{
    return fieldsOf(array_filter($answers, fn (array $answer): bool => $answer['by'] !== 'html' && isAboutOwner($answer['route'])), $fields);
}

/**
 * Which of these fields the answers have, whoever they are about, as "where: field".
 *
 * @param  array<array{route: string, by: string, label: string, status: int, text: string, body: string}>  $answers
 * @param  list<string>  $fields
 * @return list<string>
 */
function fieldsOf(array $answers, array $fields): array
{
    $found = [];

    foreach ($answers as $answer) {
        // A tool gives its JSON as a text within JSON.
        $body = str_replace('\\', '', $answer['body']);

        foreach ($fields as $field) {
            if (str_contains($body, '"'.$field.'":')) {
                $found[] = $answer['label'].': '.$field;
            }
        }
    }

    return $found;
}

function isAboutOwner(string $name): bool
{
    return in_array('owner', Route::getRoutes()->getByName($name)?->parameterNames() ?? [], true);
}

/**
 * What of the secrets is found in the answers of each channel.
 *
 * @param  list<array{route: string, by: string, label: string, status: int, text: string, body: string}>  $answers
 * @param  list<int|string>  $secrets
 * @return array<string, list<int|string>>
 */
function foundBy(array $answers, array $secrets): array
{
    $found = [];

    foreach (AnswerWalk::CHANNELS as $by) {
        $texts = array_column(array_filter($answers, fn (array $answer): bool => $answer['by'] === $by), 'text');
        $found[$by] = findIn(implode("\n", $texts), $secrets);
    }

    return $found;
}

/**
 * The body of each answer, by what was asked for. Left out are the challenges for a passkey and the mark of the sign-in,
 * which are new each time.
 *
 * @param  list<array{route: string, by: string, label: string, status: int, text: string, body: string}>  $answers
 * @return array<string, string>
 */
function bodies(array $answers): array
{
    $random = ['passkey.login-options', 'passkey.confirm-options', 'passkey.registration-options'];
    $answers = array_filter($answers, fn (array $answer): bool => ! in_array($answer['route'], $random, true));

    return array_combine(array_column($answers, 'label'), array_map(
        fn (array $answer): string => $answer['status'].' '.preg_replace('/(signInMark(?:"|&quot;):(?:"|&quot;)|name="sign-in-mark" content=")[A-Za-z0-9]+/', '$1', $answer['body']),
        $answers,
    ));
}

/**
 * @param  array<string, string>  $before
 * @param  array<string, string>  $after
 * @return list<string> What was asked for where the answers differ.
 */
function differences(array $before, array $after): array
{
    return array_keys(array_diff_assoc($before, $after) + array_diff_assoc($after, $before));
}

it('finds a text and an amount however they are written', function (string $answer, array $found): void {
    expect(findIn($answer, ['Överraskningen', 1262888]))->toBe($found);
})->with([
    'minor units' => ['{"minor":1262888}', [1262888]],
    'Swedish' => ['12 628,88 kr', [1262888]],
    'Swedish, hard space' => ["12\u{a0}628,88\u{a0}kr", [1262888]],
    'Swedish, narrow space' => ["12\u{202f}628,88", [1262888]],
    'decimal' => ['12628.88', [1262888]],
    'English' => ['SEK 12,628.88', [1262888]],
    'escaped in JSON' => ['"12\u00a0628,88 \u00d6verraskningen"', ['Överraskningen', 1262888]],
    'escaped in JSON within JSON' => [json_encode(json_encode(['name' => 'Överraskningen'])), ['Överraskningen']],
    'escaped in HTML' => ['&Ouml;verraskningen 12&nbsp;628,88', ['Överraskningen', 1262888]],
    'in an address' => ['/x?name=%C3%96verraskningen', ['Överraskningen']],
    'in a sentence' => ['Raden "överraskningen" finns.', ['Överraskningen']],
    'a longer number' => ['11262888 12628880', []],
    'a part of a token' => ['a1262888 1262888f', []],
]);

it('finds a percent however it is written', function (string $answer, bool $found): void {
    expect(findIn($answer, ['7.3519']))->toBe($found ? ['7.3519'] : []);
})->with([
    'a string' => ['{"percent":"7.3519"}', true],
    'Swedish' => ['7,3519 %', true],
    'with all its decimals' => ['"7.351900"', true],
    'a longer number' => ['17.3519 7.35191 1.7.3519', false],
]);

it('asks for every route, and gets an answer worth searching', function (): void {
    // The walk goes by the router, so all it can miss is what it leaves out itself: that must not be a route of RouteAccess.
    $names = array_map(fn (RoutingRoute $route): string => (string) $route->getName(), AnswerWalk::routes());
    expect(array_values(array_diff([...RouteAccess::CONTRIBUTOR, ...RouteAccess::MANAGER], $names)))->toBe([]);

    sharePicked($this->sam);
    // One's own debt is read by its id, and that of someone else by theirs.
    $walk = $this->walk->with([...keepToOneself($this->sam), 'debt' => [PersonalHome::debt($this->alex)->id]]);
    PersonalShares::set($this->sam, $this->alex, ShareLevel::All, true);
    $answers = $walk->reads($this->alex);
    $asked = array_unique(array_column($answers, 'route'));
    $answered = array_column(array_filter($answers, fn (array $answer): bool => $answer['status'] === 200), 'route');

    // A manager with whom the whole page is shared gets every page and record, and not an error that would say nothing.
    expect(array_values(array_diff($asked, $answered)))->toEqualCanonicalizing([
        // Lead on to another page, or have no body.
        'home', 'settings', 'sanctum.csrf-cookie',
        // For those who are not signed in, or have not confirmed their address or set up two-factor authentication.
        'login', 'password.request', 'password.reset', 'passkey.login-options', 'two-factor.login', 'two-factor.secret-key',
        'verification.notice', 'verification.verify',
    ]);
});

it('knows every personal route', function (): void {
    $visited = array_map(fn (RoutingRoute $route): string => (string) $route->getName(), AnswerWalk::routes());
    $personal = array_filter(Route::getRoutes()->getRoutes(), fn (RoutingRoute $route): bool => $route->getControllerClass() === PersonalController::class
        || Str::startsWith((string) $route->getControllerClass(), 'App\Http\Controllers\Api\Personal\\'));

    expect(count($personal))->toBeGreaterThan(30);

    foreach ($personal as $route) {
        // By their name the tests tell them from those of the household.
        expect($visited)->toContain($route->getName())
            ->and($route->getName())->toStartWith('personal-');
    }
});

it('finds all of it in what the owner gets, on the pages, in the API and through MCP', function (): void {
    sharePicked($this->sam);
    $walk = $this->walk->with(keepToOneself($this->sam));
    $all = [...PICKED, ...UNPICKED, ...OWN_ONLY, PART, ...personalIds($this->sam), ...$this->sam->personalPays()->pluck('id')->all()];
    $answers = $walk->reads($this->sam);

    expect(foundBy($answers, $all))->toBe(array_fill_keys(AnswerWalk::CHANNELS, $all))
        ->and(leaks($answers, [...NEVER_SHOWN, PICKED_SUM]))->toBe([]);

    // By these names someone else must not find them.
    $debts = array_values(array_filter($answers, fn (array $answer): bool => $answer['route'] === 'personal-debts.show' && $answer['by'] !== 'html'));
    expect($debts)->not->toBe([]);

    foreach ([...OWN_FIELDS, ...DEBT_FIELDS] as $field) {
        expect(implode("\n", fieldsOf($debts, [$field])))->toContain(': '.$field);
    }

    // And only on the personal pages: not on those of the household, for the owner either.
    $household = array_values(array_filter($answers, fn (array $answer): bool => ! str_starts_with($answer['route'], 'personal-')));
    expect(leaks($household, array_values(array_diff($all, [PART]))))->toBe([]);
});

it('gives someone else only what is shared with them', function (string $viewer): void {
    sharePicked($this->sam);
    $walk = $this->walk->with(keepToOneself($this->sam));
    $viewer = $this->{$viewer};
    $ids = personalIds($this->sam);
    $own = [...OWN_ONLY, ...$this->sam->personalPays()->pluck('id')->all()];
    // A manager sees Sam's part of the household on the household's pages: only for a contributor does it tell anything.
    $part = $viewer->isManager() ? [] : [PART];
    $secrets = [...PICKED, PICKED_SUM, ...UNPICKED, ...NEVER_SHOWN, ...$own, ...$ids, ...$part];

    // Nothing is shared: also when it is with someone else.
    PersonalShares::set($this->sam, $this->robin, ShareLevel::All, true);
    expect(leaks([...$walk->reads($viewer), ...$walk->writes($viewer)], $secrets))->toBe([], 'with no sharing');

    // Picked payments: on the two routes for them, and nothing else there.
    $picked = [...PICKED, PICKED_SUM];
    PersonalShares::set($this->sam, $viewer, ShareLevel::Picked);
    $answers = [...$walk->reads($viewer), ...$walk->writes($viewer)];
    expect(leaks($answers, $secrets, $picked, only: '*payments'))->toBe([], 'with picked payments')
        // Nor by a name that one of them is a debt, or made of loans.
        ->and(fieldsIn($answers, [...OWN_FIELDS, ...DEBT_FIELDS]))->toBe([])
        ->and(foundBy($answers, $picked))->toBe(array_fill_keys(AnswerWalk::CHANNELS, $picked));

    // The whole page: all that the owner sees of it, on the routes about the owner.
    $whole = [...PICKED, ...UNPICKED, ...$ids, ...$part];
    PersonalShares::set($this->sam, $viewer, ShareLevel::All, true);
    $answers = [...$walk->reads($viewer), ...$walk->writes($viewer)];
    expect(leaks($answers, $secrets, $whole))->toBe([], 'with the whole page')
        ->and(foundBy($answers, $whole))->toBe(array_fill_keys(AnswerWalk::CHANNELS, $whole))
        // What moved, so that a move can be undone, is for the owner.
        ->and(fieldsIn($answers, OWN_FIELDS))->toBe([]);

    // Lowered to picked payments: the next answers have no more than those.
    PersonalShares::set($this->sam, $viewer, ShareLevel::Picked);
    $answers = [...$walk->reads($viewer), ...$walk->writes($viewer)];
    expect(leaks($answers, $secrets, $picked, only: '*payments'))->toBe([], 'after the sharing was lowered')
        ->and(fieldsIn($answers, [...OWN_FIELDS, ...DEBT_FIELDS]))->toBe([])
        ->and(foundBy($answers, $picked))->toBe(array_fill_keys(AnswerWalk::CHANNELS, $picked));

    PersonalShares::set($this->sam, $viewer, null);
    expect(leaks($walk->reads($viewer), $secrets))->toBe([], 'after the sharing ended');
})->with(['another manager' => 'alex', 'a contributor' => 'kim']);

it('tells of a picked debt what it tells of a payment, and not that it is a debt', function (): void {
    sharePicked($this->sam);
    keepToOneself($this->sam);
    PersonalShares::set($this->sam, $this->kim, ShareLevel::Picked);
    $token = $this->kim->createToken('t', ['read', 'personal'])->plainTextToken;
    $payments = $this->getJson("/api/v1/me/personal/shared/{$this->sam->id}/payments", ['Authorization' => 'Bearer '.$token])->assertOk()->json('data.payments');
    $payments = array_column($payments, null, 'name');

    expect(array_keys($payments))->toBe(['Kvartsfiolen', 'Segelklubben', 'Körsångarna', 'Orgellånet', 'Fakturaknippet'])
        // Though more was really paid.
        ->and($payments['Orgellånet'])->toEqual([
            'name' => 'Orgellånet',
            'amount' => ['minor' => 163927, 'currency' => 'SEK'],
            'interval' => 'month',
            'next_month' => '2026-12',
            'last_payment' => null,
            'comment' => 'Piporna är redan stämda',
        ])
        // Nor that it pays several loans, or that one of them came later.
        ->and($payments['Fakturaknippet'])->toEqual([
            'name' => 'Fakturaknippet',
            'amount' => ['minor' => 78741, 'currency' => 'SEK'],
            'interval' => 'month',
            'next_month' => '2026-12',
            'last_payment' => null,
            'comment' => 'Betalas i klump',
        ])
        ->and(array_keys($payments['Orgellånet']))->toBe(array_keys($payments['Körsångarna']))
        ->and(array_keys($payments['Fakturaknippet']))->toBe(array_keys($payments['Körsångarna']));
});

it('gives nothing personal to a token without the ability for it', function (array $abilities): void {
    ledgerOfSam($this->household, $this->alex, $this->sam, $this->kim);
    $walk = $this->walk->withAbilities($abilities)->withTokensOf($this->sam, $this->alex);
    // The pages go by the session, and not by the token.
    $read = fn (User $caller, array $ids): array => array_values(array_filter(
        [...$walk->with($ids)->reads($caller), ...$walk->with($ids)->writes($caller)],
        fn (array $answer): bool => in_array($answer['by'], ['api', 'mcp'], true),
    ));

    DB::beginTransaction();
    sharePicked($this->sam);
    $ids = [...keepToOneself($this->sam), ...spendAlone($this->sam)];
    PersonalShares::set($this->sam, $this->alex, ShareLevel::All, true);
    $secrets = [...PICKED, PICKED_SUM, ...UNPICKED, ...NEVER_SHOWN, ...OWN_ONLY, ...SPENT, SPENT_WITH_DINNER, SPENT_ALONE, ...$ids['expense'], ...personalIds($this->sam), ...$this->sam->personalPays()->pluck('id')->all()];
    $with = [$read($this->sam, $ids), $read($this->alex, $ids)];
    DB::rollBack();

    // Neither of one's own page, nor of one that is shared, nor by any difference that there is one.
    foreach ([$this->sam, $this->alex] as $index => $caller) {
        $answers = $with[$index];
        expect(differences(bodies($read($caller, $ids)), bodies($answers)))->toBe([]);
        $personal = array_filter($answers, fn (array $answer): bool => str_starts_with($answer['route'], 'personal-'));

        expect(leaks($answers, $secrets))->toBe([])
            ->and(count($personal))->toBeGreaterThan(30)
            ->and(array_filter($personal, fn (array $answer): bool => $answer['by'] === 'api' && $answer['status'] !== 403))->toBe([]);
    }
})->with([
    'all the others' => [['read', 'create', 'update', 'delete']],
    'the wildcard' => [['*']],
]);

it('gives nothing to someone who was deactivated, or is of another household', function (): void {
    sharePicked($this->sam);
    ledgerOfSam($this->household, $this->alex, $this->sam, $this->kim);
    $walk = $this->walk->with([...keepToOneself($this->sam), ...$spent = spendAlone($this->sam)]);
    $secrets = [...PICKED, PICKED_SUM, ...UNPICKED, ...NEVER_SHOWN, ...OWN_ONLY, ...SPENT, SPENT_WITH_DINNER, SPENT_ALONE, ...$spent['expense'], PART, ...personalIds($this->sam), ...$this->sam->personalPays()->pluck('id')->all()];
    PersonalShares::set($this->sam, $this->alex, ShareLevel::All, true);

    // With their session and with a token: they get in nowhere, also after they were shared with.
    resolve(MemberManager::class)->deactivate($this->sam, $this->alex, PersonalHome::month('2026-12'));
    $answers = [...$walk->reads($this->alex->fresh()), ...$walk->writes($this->alex->fresh())];
    $in = array_filter($answers, fn (array $answer): bool => $answer['status'] === 200);
    expect(leaks($answers, $secrets))->toBe([])
        ->and(array_values(array_unique(array_column($in, 'by'))))->toEqualCanonicalizing(['html', 'json'])
        // What a guest may ask for.
        ->and(array_values(array_unique(array_column($in, 'route'))))->toEqualCanonicalizing(['login', 'password.request', 'password.reset', 'passkey.login-options', 'well-known.passkeys']);

    // Back again, with nothing shared.
    resolve(MemberManager::class)->reactivate($this->sam, $this->alex->fresh());
    expect(leaks($walk->reads($this->alex->fresh()), array_values(array_diff($secrets, [PART]))))->toBe([]);

    $stranger = User::factory()->inHousehold(Household::factory()->create())->create(['locale' => 'en']);
    expect(leaks([...$walk->reads($stranger), ...$walk->writes($stranger)], $secrets))->toBe([]);
});

it('finds what was spent in what the owner gets, on the pages, in the API and through MCP', function (): void {
    ledgerOfSam($this->household, $this->alex, $this->sam, $this->kim);
    sharePicked($this->sam);
    $walk = $this->walk->with([...keepToOneself($this->sam), ...$spent = spendAlone($this->sam)]);
    $answers = $walk->reads($this->sam);
    $all = [...SPENT, SPENT_WITH_DINNER, ...$spent['expense']];

    expect(foundBy($answers, $all))->toBe(array_fill_keys(AnswerWalk::CHANNELS, $all))
        ->and(leaks(array_values(array_filter($answers, fn (array $answer): bool => ! str_starts_with($answer['route'], 'personal-'))), $all))->toBe([]);
});

/*
 * Whole answers are compared here, and not only searched: a figure, a count, an id, an order or a status can tell too. Each
 * page, record and tool is asked for twice, with what Sam keeps to themselves and without it, and everything else the same.
 */
it('answers someone else the same whatever Sam has that is not shared with them', function (string $viewer, ?ShareLevel $level, ?bool $answer): void {
    $viewer = $this->{$viewer};
    ledgerOfSam($this->household, $this->alex, $this->sam, $this->kim);
    $ids = [];

    // What they may see is there both times.
    if ($level instanceof ShareLevel) {
        sharePicked($this->sam);
        PersonalShares::set($this->sam, $viewer, $level);
        PersonalShare::query()->update(['includes_expenses' => $answer]);
    }

    if ($level === ShareLevel::All) {
        $ids = keepToOneself($this->sam);
    }

    $walk = $this->walk->withTokensOf($viewer);
    $read = fn (array $ids): array => [...$walk->with($ids)->reads($viewer), ...$walk->with($ids)->writes($viewer)];

    DB::beginTransaction();

    if (! $level instanceof ShareLevel) {
        sharePicked($this->sam);
        PersonalShares::set($this->sam, $this->robin, ShareLevel::All, true);
    }

    $ids = [...$ids, ...$level === ShareLevel::All ? [] : keepToOneself($this->sam), ...spendAlone($this->sam)];
    $with = $read($ids);
    DB::rollBack();
    $without = $read($ids);

    $includes = $answer === true;
    $different = differences(bodies($without), bodies($with));
    $aboutOwner = array_column(array_filter($with, fn (array $given): bool => isAboutOwner($given['route'])), 'label');
    expect($with)->not->toBeEmpty()
        // With a yes, only the routes about Sam have it.
        ->and(array_values(array_diff($different, $includes ? $aboutOwner : [])))->toBe([]);

    $shown = $includes ? [...SPENT, $viewer->isManager() ? SPENT_WITH_DINNER : SPENT_ALONE, ...$ids['expense']] : [];
    expect(leaks($with, [...SPENT, SPENT_WITH_DINNER, SPENT_ALONE, ...$ids['expense']], $shown))->toBe([])
        ->and(foundBy($with, $shown))->toBe(array_fill_keys(AnswerWalk::CHANNELS, $shown));

    // The owner alone is told that the ledger has changed since a month was closed.
    expect(fieldsIn($with, ['ledger_change']))->toBe([]);

    if (! $includes) {
        // Whether the ledger counts says that there are expenses.
        expect(fieldsIn($with, ['counts_ledger']))->toBe([]);
    }

    if (! $viewer->isManager()) {
        // Nothing of an entry they have no part in, nor the figures from which one could be worked out.
        expect(leaks($with, ['Middagen utan Kim', 71834]))->toBe([])
            ->and(fieldsIn($with, ['moves', 'moves_out', 'covered', 'explanation']))->toBe([]);
    }
})->with(['another manager' => 'alex', 'a contributor' => 'kim'])->with([
    'nothing shared' => [null, null],
    'picked payments' => [ShareLevel::Picked, false],
    'the whole page, not asked' => [ShareLevel::All, null],
    'the whole page, with a no' => [ShareLevel::All, false],
    'the whole page, with a yes' => [ShareLevel::All, true],
]);

it('leaves everything of the household as it was when someone uses their page', function (): void {
    $household = function (): array {
        $answers = [];

        foreach (['sam', 'alex', 'kim', 'robin'] as $name) {
            foreach (bodies($this->walk->reads($this->{$name})) as $label => $body) {
                $answers[$name.' '.$label] = $body;
            }
        }

        // The personal pages of Sam are what changes.
        return array_filter($answers, fn (string $label): bool => ! str_contains($label, 'personal') || ! str_starts_with($label, 'sam'), ARRAY_FILTER_USE_KEY);
    };
    // Every table there is but those of the personal pages, and those the walk itself writes in.
    $tables = array_values(array_filter(Schema::getTableListing(schemaQualified: false), fn (string $table): bool => ! str_starts_with($table, 'personal_') && ! in_array($table, ['sessions', 'cache', 'cache_locks'], true)));
    $rows = fn (): array => array_combine($tables, array_map(fn (string $table): array => DB::table($table)->get()->map(fn (stdClass $row): string => json_encode($row, JSON_THROW_ON_ERROR))->sort()->values()->all(), $tables));
    expect($tables)->toContain('audits', 'member_notices', 'cost_months', 'cost_month_lines', 'cost_month_members', 'ledger_entries', 'ledger_shares', 'categories');
    ledgerOfSam($this->household, $this->alex, $this->sam, $this->kim);
    [$before, $stored] = [$household(), $rows()];

    sharePicked($this->sam);
    keepToOneself($this->sam);
    spendAlone($this->sam);
    $this->artisan('homechecker:open-personal-months')->assertSuccessful();

    expect($this->sam->personalMonths()->count())->toBe(2)
        ->and(differences($before, $household()))->toBe([])
        ->and($rows())->toBe($stored);
});
