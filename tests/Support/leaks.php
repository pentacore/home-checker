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
use App\Http\Controllers\Web\StatisticsController;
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
use App\Personal\Debts\OlderBalance;
use App\Personal\Debts\OlderBalances;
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
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\AnswerWalk;
use Tests\Support\InvoiceFixtures;
use Tests\Support\PersonalHome;
use Tests\Support\SoftwarePasskey;
use Tests\TestCase;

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
 *   Stjärnkikaren, from October: 23 417,89 without interest, to be paid with 5 123,61 a month from January. In November
 *   26 138,47 is owed, of which 1 365,92 was borrowed, and in December nothing: it has no line in any month there is.
 *
 *   Left of them all 41 846,95 + 89 123,47 + 26 539,71 + 43 374,89 + 9 108,90 = 209 993,92, where Ballongturen is counted as
 *   Luftballongen, and paid in December 1 713,13 + 3 252,32 + 4 625,87 + 787,41 + 284,02 + 313,47 = 10 976,22.
 *
 * What only the history tells. Smygbåten is a new debt, and Orgellånet and Fakturaknippet have older balances:
 *
 *   November   26 138,47 - 23 417,89 - 1 365,92 = 1 354,66 is a correction on Stjärnkikaren.
 *   December   89 123,47 + 1 429,53 to be bought on Skuggkortet = 90 553,00 is new.
 *              Interest and fees are 383,79 + 533,95 + 479,87 + 264,69 + 96,91 + 242,21 = 2 001,42, all there are this year.
 *              41 846,95 + 86 405,10 + 23 823,24 + 31 434,88 + 8 921,79 + 11 512,35 = 203 944,31 is owed after it.
 *   Orgellånet has 1 713,13 - 1 639,27 = 73,86 paid above the plan.
 *   Vinterdäcken by itself goes down by 16 718,43 - 16 666,25 = 52,18 in December.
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
    'Stjärnkikaren', 'Syns bara på natten', 2341789, 512361, 2613847, 136592,
    // Borrowed with a balance of Vinterdäcken that is what the forecast has.
    841739,
    // All of them together.
    20999392, 1097622,
    ...LOANS,
];

/** What only the history of the debts tells: older balances, a correction, what is new, what it cost, what is owed, what is above the plan, and how a loan by itself changed. */
const HISTORY = [4581736, 3328614, 135466, 9055300, 200142, 20394431, 7386, 5218];

/** Of those, what is told of a loan by itself: a page asks the API for it, and has it not in its own answers. */
const HISTORY_OF_LOAN = [5218];

/**
 * Where the history is given. A page reads it by a second request, which AnswerWalk makes too and counts as `json`: the first
 * answer, `html`, never has any of it.
 */
const HISTORY_CHANNELS = ['json', 'api', 'mcp'];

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

/** What a debt has only for the owner: what undoes a move, and what can be entered as paid. */
const OWN_FIELDS = ['to_id', 'came_with_move', 'loan_ids', 'payable', 'debt_payable'];

/** What a debt has, and a payment has not. */
const DEBT_FIELDS = ['kind', 'loans', 'minimums', 'is_new', 'borrowed'];

/** What only a history has. */
const HISTORY_FIELDS = ['older', 'owed_before', 'corrections', 'above_plan', 'joins'];

/**
 * What not even the whole page shows: the pay before the first month, and what pays all of a debt in December, which is what is
 * owed with the interest and the fee. The bill of Skuggkortet is all of it, and is shown.
 *
 *   Orgellånet        43 176,29 + 264,52 + 119,27 = 43 560,08
 *   Smygbåten         89 123,47 + 392,42 + 141,53 = 89 657,42
 *   Fakturaknippet    31 957,60 + 144,68 + 120,01 = 32 222,29
 *   Skrivbordslådan   9 108,90 + 80,79 + 16,12 = 9 205,81
 *   Ballongturen      11 583,61 + 124,98 + 117,23 = 11 825,82
 */
const OWN_ONLY = [3141759, 4356008, 8965742, 3222229, 920581, 1182582];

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

/** Everything a leak test starts from: the household, those who ask, and the walk through every route, all on the test itself. */
function prepareLeaks(TestCase $test): void
{
    $test->travelTo('2026-11-17 10:00:00');
    Notification::fake();
    Storage::fake('local');

    $home = PersonalHome::make();
    $test->household = $home->household;
    $test->sam = $home->sam;
    $test->kim = $home->kim;
    $test->robin = $home->robin;
    // A second manager, who takes no part in the costs, so that the figures are those of PersonalHome.
    $test->alex = User::factory()->inHousehold($test->household)->create(['name' => 'Alex', 'locale' => 'en']);
    $test->alex->contributions()->sole()->update(['kind' => ContributionKind::None]);

    foreach (['2026-11-01', '2026-12-01', '2026-12-17'] as $day) {
        PersonalHome::euro($day, '11.0');
    }

    $parameters = householdParameters($test->household, $home->rent, $test->sam, $test->alex);
    // The months with something spent, before and after those of the household.
    $parameters['personal-pages.expenses:month'] = $parameters['personal-pages.shared-expenses:month'] = ['2026-10', '2026-12', '2027-02'];
    $spending = [[], ['month' => '2026-10'], ['month' => '2027-02']];
    $test->walk = new AnswerWalk($test, $parameters, [
        'personal-expenses.index' => $spending,
        'personal-overview.show' => $spending,
        'personal-shared.expenses' => $spending,
        'personal-shared.overview' => $spending,
        'statistics-pages.index' => array_map(fn (string $tab): array => ['tab' => $tab], StatisticsController::TABS),
        'statistics.changes' => [['since' => '2026-11']],
        'mortgage-projection.compare' => [['scenarios' => MortgageScenario::query()->orderBy('id')->pluck('id')->all()]],
    ]);
}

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
        'olderBalance' => [$none],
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
    enterHistory($sam);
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
        'personal-debt-history.show?loan' => [$tyres = DebtLoan::query()->where('name', 'Vinterdäcken')->sole()->id],
        'personal-shared.debt-history?loan' => [$tyres],
        'olderBalance' => [OlderBalance::query()->whereIn('personal_debt_id', $debts)->firstOrFail()->id],
        'payment' => [$fiddle->id],
        'price' => [$fiddle->prices()->firstOrFail()->id],
        'pay' => [$sam->personalPays()->firstOrFail()->id],
        'personalLine' => [$gift->id],
    ];
}

/**
 * What is entered for the history of the debts, which changes no other figure.
 */
function enterHistory(User $sam): void
{
    $editor = resolve(DebtEditor::class);
    $debt = fn (string $name): PersonalDebt => $sam->personalDebts()->where('name', $name)->sole();
    $editor->change($debt('Smygbåten'), ['is_new' => true]);
    resolve(OlderBalances::class)->put($debt('Orgellånet'), ['2026-08' => Money::of(4581736, 'SEK')]);
    resolve(OlderBalances::class)->put($debt('Fakturaknippet'), ['2026-07' => Money::of(3328614, 'SEK')]);

    $october = PersonalHome::month('2026-10');
    $telescope = $editor->create($sam, new DebtDraft('Stjärnkikaren', DebtKind::Loan, Money::of(2341789, 'SEK'), $october, new DebtRate($october, '0', 0), PersonalHome::plan('2026-10', 512361, dueFrom: '2027-01'), 'Syns bara på natten', false));
    $editor->setBalance($telescope, PersonalHome::month('2026-11'), Money::of(2613847, 'SEK'), Money::of(136592, 'SEK'));
    $editor->setBalance($telescope, PersonalHome::month('2026-12'), Money::zero('SEK'));

    $tyres = DebtLoan::query()->where('name', 'Vinterdäcken')->sole()->id;
    resolve(LoanEditor::class)->setBalances($debt('Fakturaknippet'), PersonalHome::month('2027-01'), [$tyres => Money::of(1666625, 'SEK')], [$tyres => Money::of(841739, 'SEK')]);
}

/**
 * What only the history has: its figures, and the ids of the older balances.
 *
 * @return list<int|string>
 */
function historySecrets(User $sam): array
{
    return [...HISTORY, ...OlderBalance::query()->whereIn('personal_debt_id', $sam->personalDebts()->select('id'))->pluck('id')->all()];
}

/**
 * What of it each channel that gives the history has to have.
 *
 * @param  list<int|string>  $history
 * @return array<string, list<int|string>>
 */
function historyByChannel(array $history): array
{
    return array_combine(HISTORY_CHANNELS, array_map(
        fn (string $channel): array => array_values($channel === 'json' ? array_diff($history, HISTORY_OF_LOAN) : $history),
        HISTORY_CHANNELS,
    ));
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
