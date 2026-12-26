<?php

declare(strict_types=1);

use App\Costs\ContributionKind;
use App\Costs\CostGroup;
use App\Costs\CostItem;
use App\Costs\CostItemVersion;
use App\Costs\CostMonth;
use App\Costs\MonthCloser;
use App\Costs\MonthOpener;
use App\Costs\MonthPlanner;
use App\Costs\MonthSplit;
use App\Costs\SplitRule;
use App\Costs\StoredMonthView;
use App\Households\Contact;
use App\Households\Household;
use App\Households\MemberIncome;
use App\Households\MemberRole;
use App\Ledger\EntryKind;
use App\Ledger\EntryRecorder;
use App\Ledger\LedgerEntry;
use App\Ledger\Party;
use App\Ledger\PartyType;
use App\Ledger\SplitMode;
use App\Models\User;
use App\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * What a contributor gets on the home page and in the ledger: their own part, at the same addresses where a manager gets
 * the household's.
 */

beforeEach(function (): void {
    $this->travelTo('2026-12-17 10:00:00');

    // Sam pays the bills, Alex and Kim are on a share and Robin pays a fixed amount. No two figures are alike.
    $this->household = Household::factory()->create(['name' => 'Villa Utsikten', 'transfer_rounding_minor' => 100]);
    $this->sam = User::factory()->inHousehold($this->household)->create(['name' => 'Sam', 'email' => 'sam@example.com', 'locale' => 'en']);
    $this->alex = User::factory()->inHousehold($this->household)->create(['name' => 'Alex', 'email' => 'alex@example.com', 'locale' => 'en']);
    $this->kim = User::factory()->inHousehold($this->household)->contributor()->create(['name' => 'Kim', 'email' => 'kim@example.com', 'locale' => 'en']);
    $this->robin = User::factory()->inHousehold($this->household)->contributor()->create(['name' => 'Robin', 'email' => 'robin@example.com', 'locale' => 'en']);
    $this->robin->contributions()->sole()->update(['kind' => ContributionKind::Fixed, 'amount_minor' => 137900]);
    $this->household->update(['payer_id' => $this->sam->id]);

    foreach ([[$this->sam, 3912345], [$this->alex, 2834567], [$this->kim, 1123456]] as [$member, $income]) {
        MemberIncome::factory()->for($member)->create(['amount' => Money::of($income, 'SEK'), 'valid_from' => '2026-08-01']);
    }

    $group = CostGroup::factory()->for($this->household)->create(['name' => 'Boendet']);
    $rent = CostItem::factory()->for($this->household)->for($group, 'group')->create(['name' => 'Månadsavgiften']);
    CostItemVersion::factory()->for($rent, 'item')->create(['amount_minor' => 987654, 'split_rule' => SplitRule::IncomeShare, 'valid_from' => '2026-08-01']);
});

function contributorMonth(Household $household, string $month): CostMonth
{
    return resolve(MonthOpener::class)->open($household, CarbonImmutable::parse($month.'-01'));
}

/**
 * @param  list<array{0: User|Contact, 1: int}>  $parts
 */
function contributorEntry(User|Contact $payer, string $description, string $day, array $parts): LedgerEntry
{
    $party = fn (User|Contact $person): Party => Party::of($person instanceof User ? PartyType::Member : PartyType::Contact, $person->id);

    return resolve(EntryRecorder::class)->record(test()->household, test()->sam, [
        'kind' => EntryKind::Expense,
        'occurred_on' => $day,
        'description' => $description,
        'payer' => $party($payer),
        'total_minor' => array_sum(array_column($parts, 1)),
        'currency' => 'SEK',
        'split' => SplitMode::Amounts,
        'parts' => array_map(fn (array $part): array => ['party' => $party($part[0]), 'amount_minor' => $part[1]], $parts),
    ]);
}

/**
 * What the split of a month says that Kim must not learn: everything in it but Kim's own transfer.
 *
 * @return list<int>
 */
function figuresOfOthers(MonthSplit $split, User $caller): array
{
    $figures = [$split->shared->minor, $split->payerRemainder->minor];

    foreach ($split->transfers as $transfer) {
        if ($transfer->userId !== $caller->id) {
            $figures = [...$figures, $transfer->effective->minor, $transfer->calculated->minor];
        }
    }

    return array_values(array_unique(array_filter($figures)));
}

/**
 * The payload of a partial reload, as the client asks for one.
 */
function partially(TestResponse $first, string $path, string $component, string $props): TestResponse
{
    return test()->get($path, [
        'X-Inertia' => 'true',
        'X-Inertia-Version' => $first->inertiaPage()['version'],
        'X-Inertia-Partial-Component' => $component,
        'X-Inertia-Partial-Data' => $props,
    ])->assertOk();
}

it('shows a contributor their amount, payer and status', function (): void {
    $november = contributorMonth($this->household, '2026-11');
    $november->participants()->where('user_id', $this->robin->id)->sole()->update(['received_at' => '2026-11-28 09:00:00']);
    resolve(MonthCloser::class)->close($november->refresh(), $this->sam);

    $this->actingAs($this->robin)->get('/dashboard')->assertOk()->assertInertia(fn (Assert $page): Assert => $page
        ->component('own/Home')
        ->where('currentMonth', '2026-12')
        ->where('transfers', [
            ['month' => '2026-12', 'status' => 'planned', 'payer_name' => 'Sam', 'amount' => ['minor' => 137900, 'currency' => 'SEK'], 'received_at' => null],
            ['month' => '2026-11', 'status' => 'closed', 'payer_name' => 'Sam', 'amount' => ['minor' => 137900, 'currency' => 'SEK'], 'received_at' => CarbonImmutable::parse('2026-11-28 09:00:00')->toIso8601String()],
        ])
        ->missingAll(['month', 'previous', 'members', 'problem']));
});

it('shows a contributor their balances and entries, read only', function (): void {
    contributorEntry($this->sam, 'Skor', '2026-12-10', [[$this->kim, 45600], [$this->alex, 78900]]);
    contributorEntry($this->sam, 'Not for Kim', '2026-12-11', [[$this->alex, 65400]]);

    $this->actingAs($this->kim)->get('/ledger')->assertOk()->assertInertia(fn (Assert $page): Assert => $page
        ->component('own/Ledger')
        ->where('balances', [['name' => 'Sam', 'amount' => ['minor' => -45600, 'currency' => 'SEK']]])
        ->has('entries.data', 1)
        ->where('entries.data.0.description', 'Skor')
        ->where('entries.data.0.own_share.minor', 45600)
        ->where('entries.data.0.total', null)
        ->missingAll(['parties', 'filters', 'baseCurrency', 'today']));
});

it('sends no other persons figure in the page props', function (bool $opened): void {
    $mormor = Contact::factory()->for($this->household)->create(['name' => 'Mormor']);

    if ($opened) {
        $november = contributorMonth($this->household, '2026-11');
        $november->participants()->where('user_id', $this->alex->id)->sole()->update(['override_minor' => 246800, 'override_reason' => 'Alex var bortrest']);
        resolve(MonthCloser::class)->close($november->refresh(), $this->sam);
        contributorMonth($this->household, '2026-12');
    }

    contributorEntry($this->sam, 'Skor', '2026-12-10', [[$this->kim, 45600], [$this->alex, 78900], [$mormor, 32100]]);
    contributorEntry($this->alex, 'Hemlig present', '2026-12-11', [[$this->sam, 65400], [$this->robin, 21300]]);

    $splits = $opened
        ? CostMonth::query()->get()->map(fn (CostMonth $month): MonthSplit => StoredMonthView::of($month)->split)->all()
        : [MonthPlanner::for($this->household)->plan(CarbonImmutable::parse('2026-12-01'))->split];
    $secrets = [
        // Of the costs and the others' contributions, and what is left for the payer.
        ...array_merge(...array_map(fn (MonthSplit $split): array => figuresOfOthers($split, $this->kim), $splits)),
        987654, 137900, 246800,
        // Incomes, Kim's own included: the pages have no use for it.
        3912345, 2834567, 1123456,
        // The ledger: the others' shares, the totals and what they owe each other.
        78900, 32100, 45600 + 78900 + 32100, 65400, 21300, 65400 + 21300, abs(78900 - 65400),
        // Names and texts. Sam is named: the amount goes to Sam.
        'Alex', 'Robin', 'Mormor', 'Villa Utsikten', 'Boendet', 'Månadsavgiften', 'bortrest', 'Hemlig present',
        'sam@example.com', 'alex@example.com', 'robin@example.com',
    ];

    // Would be found: a manager's pages do hold them.
    $managers = $this->actingAs($this->sam)->get('/dashboard')->assertOk()->inertiaPage();
    expect(json_encode($managers['props']['month'], JSON_UNESCAPED_UNICODE))->toContain('987654')->toContain('Månadsavgiften');

    // Relations that happen to be loaded must not reach the page either.
    $this->kim->load('household.members.incomes', 'household.contacts');
    $this->actingAs($this->kim);
    $payloads = [];

    foreach (['/dashboard' => ['own/Home', 'Dashboard'], '/ledger' => ['own/Ledger', 'ledger/Index']] as $path => [$own, $managers]) {
        $first = $this->get($path)->assertOk()->assertInertia(fn (Assert $page): Assert => $page->component($own));
        $payloads[$path] = (string) $first->getContent();
        $payloads[$path.' decoded'] = (string) json_encode($first->inertiaPage(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $asked = [...array_keys($first->inertiaPage()['props']), 'month', 'previous', 'members', 'problem', 'parties', 'filters', 'auth.user.household', 'transfers.0.lines'];

        // One prop at a time, and also as the page of a manager, which an old tab could still hold.
        foreach ($asked as $prop) {
            foreach ([$own, $managers] as $component) {
                $payloads["{$path} {$component} {$prop}"] = (string) json_encode(partially($first, $path, $component, $prop)->json(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            }
        }
    }

    // Asking for more than the page offers gives nothing more.
    foreach (['party=member:'.$this->alex->id, 'party=member:'.$this->sam->id.'&with=member:'.$this->alex->id, 'kind=expense', 'month=2026-11'] as $query) {
        $payloads['/ledger?'.$query] = (string) json_encode($this->get('/ledger?'.$query)->assertOk()->inertiaPage()['props']['entries']['data'], JSON_UNESCAPED_UNICODE);
        $payloads['/dashboard?'.$query] = (string) json_encode($this->get('/dashboard?'.$query)->assertOk()->inertiaPage()['props']['transfers'], JSON_UNESCAPED_UNICODE);
    }

    $found = [];

    foreach ($payloads as $request => $payload) {
        foreach ($secrets as $secret) {
            // A figure as a whole number: 21300 is not in 121300.
            if (is_int($secret) ? preg_match('/(?<!\d)'.$secret.'(?!\d)/', $payload) === 1 : str_contains($payload, $secret)) {
                $found[] = "{$request}: {$secret}";
            }
        }
    }

    expect($found)->toBe([])
        ->and($payloads['/dashboard'])->toContain('Sam');
})->with(['opened months' => true, 'a planned month' => false]);

it('reads nothing of the household for a contributor that it does not show', function (): void {
    contributorMonth($this->household, '2026-12');
    contributorEntry($this->sam, 'Skor', '2026-12-10', [[$this->robin, 45600]]);

    foreach (['/dashboard' => ['ledger_entries', 'contacts'], '/ledger' => ['member_incomes', 'cost_months', 'cost_items', 'cost_month_lines']] as $path => $tables) {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->actingAs($this->robin)->get($path)->assertOk();
        $queries = implode("\n", array_column(DB::getQueryLog(), 'query'));
        DB::disableQueryLog();

        foreach ($tables as $table) {
            expect(str_contains($queries, '"'.$table.'"'))->toBeFalse($path.' reads '.$table);
        }
    }
});

it('shows an empty state without a contribution', function (): void {
    $this->robin->contributions()->sole()->update(['kind' => ContributionKind::None, 'amount_minor' => null]);

    $this->actingAs($this->robin)->get('/dashboard')->assertOk()->assertInertia(fn (Assert $page): Assert => $page
        ->component('own/Home')
        ->where('transfers', [])
        ->where('currentMonth', '2026-12'));
});

it('explains when the month cannot be planned without naming an income', function (bool $opened): void {
    if ($opened) {
        contributorMonth($this->household, '2026-12');
    }

    $this->alex->incomes()->delete();

    $response = $this->actingAs($this->kim)->get('/dashboard')->assertOk()->assertInertia(fn (Assert $page): Assert => $page
        ->component('own/Home')
        ->has('transfers', 1)
        ->where('transfers.0.month', '2026-12')
        ->where('transfers.0.payer_name', 'Sam')
        ->where('transfers.0.amount', null));
    $own = $response->inertiaPage()['props'];
    unset($own['translations']);

    expect(mb_strtolower((string) json_encode($own)))->not->toContain('income')->not->toContain('alex');
})->with(['open' => true, 'planned' => false]);

it('gives anyone who is not a manager the own pages, also outside a household', function (): void {
    $alone = User::factory()->contributor()->create();

    $this->actingAs($alone)->get('/dashboard')->assertOk()->assertInertia(fn (Assert $page): Assert => $page->component('own/Home')->where('transfers', []));
    $this->get('/ledger')->assertNotFound();
});

it('keeps the household pages for a manager, and follows a change of role at once', function (): void {
    $this->actingAs($this->alex)->get('/dashboard')->assertInertia(fn (Assert $page): Assert => $page->component('Dashboard')->has('month'));
    $this->get('/ledger')->assertInertia(fn (Assert $page): Assert => $page->component('ledger/Index')->has('parties'));

    $this->alex->forceFill(['role' => MemberRole::Contributor])->save();

    $this->actingAs($this->alex->fresh())->get('/dashboard')->assertInertia(fn (Assert $page): Assert => $page->component('own/Home'));
    $this->get('/ledger')->assertInertia(fn (Assert $page): Assert => $page->component('own/Ledger'));
});

it('pages the own entries, and drops a cursor it did not hand out', function (): void {
    foreach (range(1, 51) as $number) {
        contributorEntry($this->sam, 'Entry '.$number, '2026-12-01', [[$this->kim, 100]]);
    }

    $first = $this->actingAs($this->kim)->get('/ledger')->assertOk()->inertiaPage()['props']['entries'];
    expect($first['data'])->toHaveCount(50);

    $this->get('/ledger?cursor='.$first['meta']['next_cursor'])->assertOk()->assertInertia(fn (Assert $page): Assert => $page
        ->has('entries.data', 1)
        ->where('entries.data.0.description', 'Entry 1'));
    $this->get('/ledger?cursor=abc')->assertRedirect('/ledger');
});
