<?php

declare(strict_types=1);

use App\Audit\Audit;
use App\Categories\Category;
use App\Costs\ContributionKind;
use App\Costs\CostGroup;
use App\Costs\CostItem;
use App\Costs\CostMonth;
use App\Costs\CostMonthLine;
use App\Costs\CostMonthMember;
use App\Households\Household;
use App\Mcp\ToolManifest;
use App\Models\User;
use App\Mortgage\Mortgage;
use App\Mortgage\MortgageActual;
use App\Mortgage\MortgagePart;
use App\Mortgage\MortgagePartTerm;
use App\Mortgage\MortgageScenario;
use App\Utilities\UtilityReading;
use Illuminate\Contracts\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

beforeEach(function (): void {
    $this->travelTo('2026-12-17 10:00:00');

    $this->household = Household::factory()->create(['name' => 'Home', 'base_currency' => 'SEK']);
    $this->sam = User::factory()->inHousehold($this->household)->create(['name' => 'Sam', 'locale' => 'en']);
    $this->alex = User::factory()->inHousehold($this->household)->create(['name' => 'Alex', 'locale' => 'sv']);
    $this->household->update(['payer_id' => $this->sam->id]);

    $this->otherHousehold = Household::factory()->create(['name' => 'Other', 'base_currency' => 'SEK']);
    $this->stranger = User::factory()->inHousehold($this->otherHousehold)->create(['name' => 'Stranger']);
    $this->otherHousehold->update(['payer_id' => $this->stranger->id]);
    $strangerPartner = User::factory()->inHousehold($this->otherHousehold)->create(['name' => 'Stranger partner']);

    // Another household's closed months must never show up in any figure.
    $this->strangerPartner = $strangerPartner;
    statMonth($this->otherHousehold, '2026-11', [['name' => 'Secret', 'group' => 'Hidden', 'base' => 99999999, 'partner' => 1]]);
});

/**
 * @return array<string, string>
 */
function statBearer(User $user, string ...$abilities): array
{
    // The test app is reused between requests; forget the user the last token resolved to.
    resolve('auth')->forgetGuards();

    return ['Authorization' => 'Bearer '.$user->createToken('t', array_values($abilities))->plainTextToken];
}

/**
 * A stored month of the household with its lines: closed and frozen like MonthCloser leaves it, unless `open` is set.
 *
 * Each line is `name`, `group`, `base` (minor units, SEK) and optionally `partner` (its frozen partner part), `savings`, `currency`, `original`
 * (its amount in its own currency), `item` (a CostItem) and `rate`. The month's shared total and calculated transfer
 * follow the lines; the shared total can be given in `$attributes`, and so can an
 * override with its reason (`override_minor`, `override_reason`).
 *
 * @param  list<array<string, mixed>>  $lines
 * @param  array<string, mixed>  $attributes
 */
function statMonth(Household $household, string $month, array $lines, array $attributes = []): CostMonth
{
    $open = (bool) ($attributes['open'] ?? false);
    unset($attributes['open']);
    $transfer = array_intersect_key($attributes, ['override_minor' => true, 'override_reason' => true]);
    $attributes = array_diff_key($attributes, $transfer);

    $shared = array_sum(array_map(fn (array $line): int => $line['base'] - ($line['savings'] ?? 0), $lines));
    $partner = array_sum(array_map(fn (array $line): int => $line['partner'] ?? 0, $lines));

    $factory = CostMonth::factory()->for($household)->participant($open ? $transfer : ['calculated_minor' => $partner, ...$transfer]);
    $row = $factory->create([
        'month' => $month.'-01',
        ...($open ? [] : ['shared_total_minor' => $shared]),
        ...$attributes,
    ]);

    if (! $open) {
        $row->forceFill(['status' => 'closed', 'closed_at' => now(), 'closed_by' => $row->payer_id])->save();
    }

    foreach ($lines as $position => $line) {
        $factory = CostMonthLine::factory()->for($row, 'month');
        ($open ? $factory : $factory->frozen('0.5000000000', $line['partner'] ?? 0))->create([
            'cost_item_id' => isset($line['item']) ? $line['item']->id : null,
            'item_name' => $line['name'],
            'group_name' => $line['group'],
            'currency' => $line['currency'] ?? 'SEK',
            'planned_minor' => $line['original'] ?? $line['base'],
            'actual_minor' => null,
            'base_minor' => $line['base'],
            'from_savings_minor' => $line['savings'] ?? 0,
            'rate' => $line['rate'] ?? null,
            'sort_order' => $position,
        ]);
    }

    return $row;
}

/**
 * Closed months with a few lines, enough to make every statistic show something.
 */
function statHousehold(Household $household): void
{
    statMonth($household, '2026-08', [
        ['name' => 'Avgift', 'group' => 'Boende', 'base' => 784550, 'partner' => 290000],
        ['name' => 'El', 'group' => 'Boende', 'base' => 120000, 'partner' => 45000, 'savings' => 20000],
        ['name' => 'Mat', 'group' => 'Mat', 'base' => 500000, 'partner' => 250000],
    ]);
    statMonth($household, '2026-09', [
        ['name' => 'Avgift', 'group' => 'Boende', 'base' => 784550, 'partner' => 290000],
        ['name' => 'El', 'group' => 'Boende', 'base' => 150000, 'partner' => 56000],
        ['name' => 'Mat', 'group' => 'Mat', 'base' => 520000, 'partner' => 260000],
    ]);
}

it('returns nothing for a household without closed months', function (): void {
    $response = $this->withHeaders(statBearer($this->sam, 'read'))
        ->getJson('/api/v1/statistics/overview')
        ->assertOk()
        ->assertJsonPath('data.from', null)
        ->assertJsonPath('data.to', null)
        ->assertJsonPath('data.months', [])
        ->assertJsonPath('data.totals.months', [])
        ->assertJsonPath('data.totals.total', ['minor' => 0, 'currency' => 'SEK'])
        ->assertJsonPath('data.payer_id', $this->sam->id)
        ->assertJsonPath('data.people', [])
        ->assertJsonPath('data.totals.members', []);

    expect($response->json('data.totals.groups'))->toBe([]);

    foreach (['items', 'utilities'] as $statistic) {
        $this->withHeaders(statBearer($this->sam, 'read'))
            ->getJson('/api/v1/statistics/'.$statistic)
            ->assertOk()
            ->assertJsonPath('data.months', [])
            ->assertJsonPath('data.items', []);
    }

    $this->withHeaders(statBearer($this->sam, 'read'))
        ->getJson('/api/v1/statistics/year-over-year')
        ->assertOk()
        ->assertJsonPath('data.year', null)
        ->assertJsonPath('data.months_compared', 0)
        ->assertJsonPath('data.months', [])
        ->assertJsonPath('data.groups', []);

    $this->withHeaders(statBearer($this->sam, 'read'))
        ->getJson('/api/v1/statistics/interest')
        ->assertOk()
        ->assertJsonPath('data.months', [])
        ->assertJsonPath('data.parts', []);
});

it('only counts closed months', function (): void {
    statHousehold($this->household);
    statMonth($this->household, '2026-10', [['name' => 'Avgift', 'group' => 'Boende', 'base' => 999999]], ['open' => true]);

    $response = $this->withHeaders(statBearer($this->sam, 'read'))
        ->getJson('/api/v1/statistics/overview')
        ->assertOk()
        ->assertJsonPath('data.from', '2026-08')
        ->assertJsonPath('data.to', '2026-09')
        ->assertJsonPath('data.totals.months', ['2026-08', '2026-09']);

    expect(array_column($response->json('data.months'), 'month'))->toBe(['2026-08', '2026-09'])
        ->and($response->json('data.totals.total.minor'))->toBe(1404550 + 1454550);

    $this->withHeaders(statBearer($this->sam, 'read'))
        ->getJson('/api/v1/statistics/items')
        ->assertOk()
        ->assertJsonCount(3, 'data.items');
});

it('shows the months of the overview with their groups, parts and transfer', function (): void {
    statHousehold($this->household);

    $response = $this->withHeaders(statBearer($this->sam, 'read'))
        ->getJson('/api/v1/statistics/overview')
        ->assertOk();

    expect($response->json('data.months.0'))->toBe([
        'month' => '2026-08',
        'total' => ['minor' => 1404550, 'currency' => 'SEK'],
        'from_savings' => ['minor' => 20000, 'currency' => 'SEK'],
        'shared' => ['minor' => 1384550, 'currency' => 'SEK'],
        'groups' => [
            ['name' => 'Boende', 'total' => ['minor' => 904550, 'currency' => 'SEK']],
            ['name' => 'Mat', 'total' => ['minor' => 500000, 'currency' => 'SEK']],
        ],
        'payer_id' => $this->sam->id,
        'members' => [
            [
                'member_id' => $this->sam->id,
                'role' => 'payer',
                'amount' => ['minor' => 1384550 - 585000, 'currency' => 'SEK'],
                'calculated' => null,
                'parts_unrounded' => null,
                'overridden' => false,
                'override_reason' => null,
            ],
            [
                'member_id' => $this->alex->id,
                'role' => 'share',
                'amount' => ['minor' => 585000, 'currency' => 'SEK'],
                'calculated' => ['minor' => 585000, 'currency' => 'SEK'],
                'parts_unrounded' => ['minor' => 585000, 'currency' => 'SEK'],
                'overridden' => false,
                'override_reason' => null,
            ],
        ],
    ]);

    expect($response->json('data.people'))->toBe([
        ['member_id' => $this->sam->id, 'name' => 'Sam'],
        ['member_id' => $this->alex->id, 'name' => 'Alex'],
    ]);

    expect($response->json('data.totals.groups'))->toBe([
        ['name' => 'Boende', 'total' => ['minor' => 904550 + 934550, 'currency' => 'SEK']],
        ['name' => 'Mat', 'total' => ['minor' => 1020000, 'currency' => 'SEK']],
    ])
        ->and($response->json('data.totals.shared.minor'))->toBe(1384550 + 1454550)
        ->and($response->json('data.totals.members.1.amount.minor'))->toBe(585000 + 606000)
        ->and($response->json('data.totals.members.1.calculated.minor'))->toBe(585000 + 606000)
        ->and($response->json('data.totals.members.1.parts_unrounded.minor'))->toBe(585000 + 606000)
        ->and($response->json('data.totals.members.1.overridden_months'))->toBe([]);
});

it('shows the transfer override and flags it', function (): void {
    statMonth($this->household, '2026-09', [
        ['name' => 'Avgift', 'group' => 'Boende', 'base' => 800000, 'partner' => 300000],
    ], ['override_minor' => 250000, 'override_reason' => 'Alex paid the rest in cash']);
    statMonth($this->household, '2026-10', [
        ['name' => 'Avgift', 'group' => 'Boende', 'base' => 800000, 'partner' => 300000],
    ]);

    $response = $this->withHeaders(statBearer($this->sam, 'read'))
        ->getJson('/api/v1/statistics/overview')
        ->assertOk();

    // Alex's amount is the override, and the payer carries the rest: the two add up to the shared amount.
    expect($response->json('data.months.0.members.1.amount'))->toBe(['minor' => 250000, 'currency' => 'SEK'])
        ->and($response->json('data.months.0.members.1.calculated'))->toBe(['minor' => 300000, 'currency' => 'SEK'])
        ->and($response->json('data.months.0.members.1.overridden'))->toBeTrue()
        ->and($response->json('data.months.0.members.1.override_reason'))->toBe('Alex paid the rest in cash')
        ->and($response->json('data.months.0.members.0.amount'))->toBe(['minor' => 550000, 'currency' => 'SEK'])
        ->and($response->json('data.months.0.members.0.overridden'))->toBeFalse()
        ->and($response->json('data.months.0.shared'))->toBe(['minor' => 800000, 'currency' => 'SEK'])
        ->and($response->json('data.months.0.members.1.parts_unrounded'))->toBe(['minor' => 300000, 'currency' => 'SEK'])
        ->and($response->json('data.months.1.members.0.amount'))->toBe(['minor' => 500000, 'currency' => 'SEK'])
        ->and($response->json('data.totals.members.0.amount'))->toBe(['minor' => 1050000, 'currency' => 'SEK'])
        ->and($response->json('data.totals.members.1.amount'))->toBe(['minor' => 550000, 'currency' => 'SEK'])
        ->and($response->json('data.totals.members.1.calculated'))->toBe(['minor' => 600000, 'currency' => 'SEK'])
        ->and($response->json('data.months.1.members.1.amount'))->toBe(['minor' => 300000, 'currency' => 'SEK'])
        ->and($response->json('data.months.1.members.1.overridden'))->toBeFalse()
        ->and($response->json('data.totals.members.1.overridden_months'))->toBe(['2026-09']);
});

it('sums items back to the month total exactly', function (): void {
    statHousehold($this->household);
    // A gap (no October) and a one-off line with a currency of its own.
    statMonth($this->household, '2026-11', [
        ['name' => 'Avgift', 'group' => 'Boende', 'base' => 784550, 'partner' => 290000],
        ['name' => 'Tandläkare', 'group' => 'Övrigt', 'base' => 123456, 'partner' => 61728, 'currency' => 'EUR', 'original' => 11000, 'rate' => '11.22327273'],
        ['name' => 'Tandläkare', 'group' => 'Övrigt', 'base' => 111, 'partner' => 55],
    ]);

    $overview = $this->withHeaders(statBearer($this->sam, 'read'))->getJson('/api/v1/statistics/overview')->assertOk();
    $items = $this->withHeaders(statBearer($this->sam, 'read'))->getJson('/api/v1/statistics/items')->assertOk();

    expect($overview->json('data.totals.months'))->toBe(['2026-08', '2026-09', '2026-11']);

    $perMonth = [];

    foreach ($items->json('data.items') as $item) {
        expect($item['months'])->toBe(array_column($item['series'], 'month'));

        foreach ($item['series'] as $point) {
            $perMonth[$point['month']] = ($perMonth[$point['month']] ?? 0) + $point['amount']['minor'];
        }
    }

    foreach ($overview->json('data.months') as $month) {
        $groups = array_sum(array_map(fn (array $group): int => $group['total']['minor'], $month['groups']));

        expect($perMonth[$month['month']])->toBe($month['total']['minor'])
            ->and($groups)->toBe($month['total']['minor'])
            ->and($month['shared']['minor'])->toBe($month['total']['minor'] - $month['from_savings']['minor']);
    }

    expect(array_sum($perMonth))->toBe($overview->json('data.totals.total.minor'));

    // Two lines with the same names in a month are one item in that month.
    $dentist = collect($items->json('data.items'))->firstWhere('name', 'Tandläkare');

    expect($dentist['series'])->toHaveCount(1)
        ->and($dentist['series'][0]['amount']['minor'])->toBe(123567)
        ->and($dentist['group'])->toBe('Övrigt');
});

it('groups by snapshot names after a rename or a move', function (): void {
    $group = CostGroup::factory()->for($this->household)->create(['name' => 'Current group']);
    $item = CostItem::factory()->for($this->household)->for($group, 'group')->create(['name' => 'Current name']);

    // The same item under three names and two groups, as the months froze it, and a one-off with another name.
    statMonth($this->household, '2026-08', [['name' => 'Old name', 'group' => 'Old group', 'base' => 100000, 'item' => $item]]);
    statMonth($this->household, '2026-09', [['name' => 'Old name', 'group' => 'New group', 'base' => 110000, 'item' => $item]]);
    statMonth($this->household, '2026-10', [
        ['name' => 'Current name', 'group' => 'New group', 'base' => 120000, 'item' => $item],
        ['name' => 'Engångs', 'group' => 'New group', 'base' => 5000],
    ]);

    $response = $this->withHeaders(statBearer($this->sam, 'read'))->getJson('/api/v1/statistics/items')->assertOk();

    $keys = array_map(fn (array $item): string => $item['group'].'/'.$item['name'], $response->json('data.items'));
    sort($keys);

    expect($keys)->toBe(['New group/Current name', 'New group/Engångs', 'New group/Old name', 'Old group/Old name'])
        ->and(collect($response->json('data.items'))->firstWhere('name', 'Current name')['series'])->toHaveCount(1);

    $this->withHeaders(statBearer($this->sam, 'read'))
        ->getJson('/api/v1/statistics/items?group=Old+group')
        ->assertOk()
        ->assertJsonCount(1, 'data.items')
        ->assertJsonPath('data.items.0.name', 'Old name')
        ->assertJsonPath('data.items.0.months', ['2026-08']);

    $this->withHeaders(statBearer($this->sam, 'read'))
        ->getJson('/api/v1/statistics/items?group=Nothing')
        ->assertOk()
        ->assertJsonPath('data.items', []);

    // The groups of the overview are the snapshot groups too.
    $overview = $this->withHeaders(statBearer($this->sam, 'read'))->getJson('/api/v1/statistics/overview')->assertOk();

    expect(array_column($overview->json('data.months.0.groups'), 'name'))->toBe(['Old group'])
        ->and(array_column($overview->json('data.months.2.groups'), 'name'))->toBe(['New group']);
});

it('gives each item its first and last month and the change between them', function (): void {
    statMonth($this->household, '2026-06', [['name' => 'El', 'group' => 'Boende', 'base' => 80000]]);
    statMonth($this->household, '2026-07', [['name' => 'Mat', 'group' => 'Mat', 'base' => 1000]]);
    statMonth($this->household, '2026-09', [['name' => 'El', 'group' => 'Boende', 'base' => 100000]]);
    statMonth($this->household, '2026-10', [['name' => 'El', 'group' => 'Boende', 'base' => 99999], ['name' => 'Mat', 'group' => 'Mat', 'base' => 0]]);

    $response = $this->withHeaders(statBearer($this->sam, 'read'))->getJson('/api/v1/statistics/items')->assertOk();

    $electricity = collect($response->json('data.items'))->firstWhere('name', 'El');
    $food = collect($response->json('data.items'))->firstWhere('name', 'Mat');

    expect($electricity['first_month'])->toBe('2026-06')
        ->and($electricity['last_month'])->toBe('2026-10')
        ->and($electricity['first_amount'])->toBe(['minor' => 80000, 'currency' => 'SEK'])
        ->and($electricity['last_amount'])->toBe(['minor' => 99999, 'currency' => 'SEK'])
        ->and($electricity['change'])->toBe(['minor' => 19999, 'currency' => 'SEK'])
        ->and($electricity['change_percent'])->toBe('25.00')
        ->and($electricity['total'])->toBe(['minor' => 279999, 'currency' => 'SEK'])
        // A series is sparse: the month with no line (08) is not invented.
        ->and($electricity['months'])->toBe(['2026-06', '2026-09', '2026-10'])
        // A first amount of 0 (or none) has no percentage.
        ->and($food['change'])->toBe(['minor' => -1000, 'currency' => 'SEK'])
        ->and($food['change_percent'])->toBe('-100.00');

    // The first amount of 0 gives null.
    statMonth($this->household, '2026-11', [['name' => 'Ny', 'group' => 'Övrigt', 'base' => 0]]);
    statMonth($this->household, '2026-12', [['name' => 'Ny', 'group' => 'Övrigt', 'base' => 500]]);

    $new = collect($this->withHeaders(statBearer($this->sam, 'read'))->getJson('/api/v1/statistics/items')->json('data.items'))->firstWhere('name', 'Ny');

    expect($new['change_percent'])->toBeNull();
});

it('reads the latest twelve closed months unless a range is asked for', function (): void {
    foreach (range(1, 12) as $number) {
        statMonth($this->household, sprintf('2025-%02d', $number), [['name' => 'A', 'group' => 'G', 'base' => 100 * $number]]);
    }

    statMonth($this->household, '2026-02', [['name' => 'A', 'group' => 'G', 'base' => 1300]]);
    statMonth($this->household, '2026-04', [['name' => 'A', 'group' => 'G', 'base' => 1400]]);

    $default = $this->withHeaders(statBearer($this->sam, 'read'))->getJson('/api/v1/statistics/overview')->assertOk();

    // The twelve latest closed months, with the gaps of the calendar left as they are.
    expect($default->json('data.totals.months'))->toHaveCount(12)
        ->and($default->json('data.from'))->toBe('2025-03')
        ->and($default->json('data.to'))->toBe('2026-04');

    $ranged = $this->withHeaders(statBearer($this->sam, 'read'))->getJson('/api/v1/statistics/overview?from=2025-03&to=2025-06')->assertOk();

    expect($ranged->json('data.totals.months'))->toBe(['2025-03', '2025-04', '2025-05', '2025-06'])
        ->and($ranged->json('data.totals.total.minor'))->toBe(300 + 400 + 500 + 600);

    // Only `to`: the twelve latest closed months up to it; only `from`: everything from it to the latest closed month.
    $until = $this->withHeaders(statBearer($this->sam, 'read'))->getJson('/api/v1/statistics/overview?to=2025-06')->assertOk();
    $since = $this->withHeaders(statBearer($this->sam, 'read'))->getJson('/api/v1/statistics/overview?from=2026-01')->assertOk();

    expect($until->json('data.totals.months'))->toBe(['2025-01', '2025-02', '2025-03', '2025-04', '2025-05', '2025-06'])
        ->and($since->json('data.totals.months'))->toBe(['2026-02', '2026-04'])
        ->and($since->json('data.from'))->toBe('2026-01')
        ->and($since->json('data.to'))->toBe('2026-04');
});

it('classes changes since a month correctly', function (): void {
    $euro = fn (int $original, int $base): array => ['currency' => 'EUR', 'original' => $original, 'base' => $base];

    statMonth($this->household, '2026-08', [
        ['name' => 'Same', 'group' => 'Boende', 'base' => 100000],
        ['name' => 'Up', 'group' => 'Boende', 'base' => 100000],
        ['name' => 'Down', 'group' => 'Mat', 'base' => 50000],
        ['name' => 'Gone', 'group' => 'Mat', 'base' => 30000],
        ['name' => 'Euro up', 'group' => 'Övrigt', ...$euro(10000, 110000)],
        ['name' => 'Euro down', 'group' => 'Övrigt', ...$euro(10000, 110000)],
        ['name' => 'Euro more', 'group' => 'Övrigt', ...$euro(10000, 110000)],
        ['name' => 'Zero', 'group' => 'Övrigt', 'base' => 0],
    ]);
    // A month in between that the comparison ignores.
    statMonth($this->household, '2026-09', [['name' => 'Up', 'group' => 'Boende', 'base' => 999999]]);
    statMonth($this->household, '2026-11', [
        ['name' => 'Same', 'group' => 'Boende', 'base' => 100000],
        ['name' => 'Up', 'group' => 'Boende', 'base' => 125000],
        ['name' => 'Down', 'group' => 'Mat', 'base' => 40000],
        ['name' => 'Fresh', 'group' => 'Mat', 'base' => 70000],
        ['name' => 'Euro up', 'group' => 'Övrigt', ...$euro(10000, 112000)],
        ['name' => 'Euro down', 'group' => 'Övrigt', ...$euro(10000, 109000)],
        ['name' => 'Euro more', 'group' => 'Övrigt', ...$euro(12000, 135000)],
        ['name' => 'Zero', 'group' => 'Övrigt', 'base' => 1000],
    ]);
    // An open month after the latest closed one is not the latest.
    statMonth($this->household, '2026-12', [['name' => 'Fresh', 'group' => 'Mat', 'base' => 1]], ['open' => true]);

    $response = $this->withHeaders(statBearer($this->sam, 'read'))
        ->getJson('/api/v1/statistics/changes?since=2026-08')
        ->assertOk()
        ->assertJsonPath('data.since', '2026-08')
        ->assertJsonPath('data.latest', '2026-11');

    $rows = collect($response->json('data.rows'))->keyBy('name');
    $summary = fn (string $name): array => [
        $rows[$name]['status'],
        $rows[$name]['change']['minor'],
        $rows[$name]['change_percent'],
        $rows[$name]['rate_only'],
    ];

    expect($summary('Same'))->toBe(['unchanged', 0, '0.00', false])
        ->and($summary('Up'))->toBe(['increased', 25000, '25.00', false])
        ->and($summary('Down'))->toBe(['decreased', -10000, '-20.00', false])
        ->and($summary('Gone'))->toBe(['ended', -30000, '-100.00', false])
        ->and($summary('Fresh'))->toBe(['new', 70000, null, false])
        // The same amount in the item's own currency whose base amount moved only through the rate.
        ->and($summary('Euro up'))->toBe(['increased', 2000, '1.82', true])
        ->and($summary('Euro down'))->toBe(['decreased', -1000, '-0.91', true])
        // A bigger amount in euro is a real change, not the rate.
        ->and($summary('Euro more'))->toBe(['increased', 25000, '22.73', false])
        ->and($summary('Zero'))->toBe(['increased', 1000, null, false])
        ->and($rows['Up']['before'])->toBe(['minor' => 100000, 'currency' => 'SEK'])
        ->and($rows['Up']['after'])->toBe(['minor' => 125000, 'currency' => 'SEK'])
        ->and($rows['Up']['group'])->toBe('Boende')
        ->and($rows['Fresh']['before'])->toBe(['minor' => 0, 'currency' => 'SEK'])
        ->and($rows['Gone']['after'])->toBe(['minor' => 0, 'currency' => 'SEK'])
        ->and($rows['Up']['months'])->toBe(['2026-08', '2026-11']);

    // Sorted by the size of the change, the largest first, and the total change is what the rows add up to.
    $changes = array_map(fn (array $row): int => abs($row['change']['minor']), $response->json('data.rows'));
    $sorted = $changes;
    rsort($sorted);

    expect($changes)->toBe($sorted)
        ->and($response->json('data.rows.0.name'))->toBe('Fresh')
        ->and($response->json('data.total_change'))->toBe(['minor' => array_sum(array_column(array_column($response->json('data.rows'), 'change'), 'minor')), 'currency' => 'SEK'])
        ->and($response->json('data.total_before.minor'))->toBe(610000)
        ->and($response->json('data.total_after.minor') - $response->json('data.total_before.minor'))->toBe($response->json('data.total_change.minor'));
});

it('compares with itself when since is the latest closed month', function (): void {
    statHousehold($this->household);

    $response = $this->withHeaders(statBearer($this->sam, 'read'))
        ->getJson('/api/v1/statistics/changes?since=2026-09')
        ->assertOk();

    expect(array_unique(array_column($response->json('data.rows'), 'status')))->toBe(['unchanged'])
        ->and($response->json('data.total_change.minor'))->toBe(0);
});

it('rejects a since month that is not closed', function (): void {
    statHousehold($this->household);
    statMonth($this->household, '2026-10', [['name' => 'A', 'group' => 'G', 'base' => 1]], ['open' => true]);

    foreach (['2026-10', '2026-07', '2026-12', '2026-13', '2026-8', 'abc', '', '2026-08-01', '1899-12', '2101-01'] as $since) {
        $this->withHeaders(statBearer($this->sam, 'read'))
            ->getJson('/api/v1/statistics/changes?since='.$since)
            ->assertStatus(422)
            ->assertJsonValidationErrors('since');
    }

    $this->withHeaders(statBearer($this->sam, 'read'))
        ->getJson('/api/v1/statistics/changes')
        ->assertStatus(422)
        ->assertJsonValidationErrors('since');

    // Another household's closed month is not this household's.
    $this->withHeaders(statBearer($this->stranger, 'read'))->getJson('/api/v1/statistics/changes?since=2026-11')->assertOk();
    $this->withHeaders(statBearer($this->sam, 'read'))->getJson('/api/v1/statistics/changes?since=2026-11')->assertStatus(422);
});

it('compares the same months of two years and counts them', function (): void {
    foreach (['01' => 1000, '02' => 1100, '03' => 1200] as $month => $amount) {
        statMonth($this->household, '2025-'.$month, [
            ['name' => 'Avgift', 'group' => 'Boende', 'base' => $amount],
            ['name' => 'Mat', 'group' => 'Mat', 'base' => 500],
        ]);
    }

    // 2026 has Feb, Mar and Apr closed and May open: only Feb and Mar are closed in both years.
    statMonth($this->household, '2026-02', [['name' => 'Avgift', 'group' => 'Boende', 'base' => 1300], ['name' => 'Bil', 'group' => 'Bil', 'base' => 200]]);
    statMonth($this->household, '2026-03', [['name' => 'Avgift', 'group' => 'Boende', 'base' => 1250], ['name' => 'Mat', 'group' => 'Mat', 'base' => 450]]);
    statMonth($this->household, '2026-04', [['name' => 'Avgift', 'group' => 'Boende', 'base' => 5000]]);
    statMonth($this->household, '2026-05', [['name' => 'Avgift', 'group' => 'Boende', 'base' => 7000]], ['open' => true]);

    foreach (['/api/v1/statistics/year-over-year', '/api/v1/statistics/year-over-year?year=2026'] as $url) {
        $response = $this->withHeaders(statBearer($this->sam, 'read'))->getJson($url)->assertOk();

        expect($response->json('data.year'))->toBe(2026)
            ->and($response->json('data.previous_year'))->toBe(2025)
            ->and($response->json('data.months_compared'))->toBe(2)
            ->and($response->json('data.months'))->toBe([
                [
                    'month' => '2026-02',
                    'previous_month' => '2025-02',
                    'total' => ['minor' => 1500, 'currency' => 'SEK'],
                    'previous_total' => ['minor' => 1600, 'currency' => 'SEK'],
                    'difference' => ['minor' => -100, 'currency' => 'SEK'],
                    'change_percent' => '-6.25',
                ],
                [
                    'month' => '2026-03',
                    'previous_month' => '2025-03',
                    'total' => ['minor' => 1700, 'currency' => 'SEK'],
                    'previous_total' => ['minor' => 1700, 'currency' => 'SEK'],
                    'difference' => ['minor' => 0, 'currency' => 'SEK'],
                    'change_percent' => '0.00',
                ],
            ])
            ->and($response->json('data.groups'))->toBe([
                ['name' => 'Boende', 'total' => ['minor' => 2550, 'currency' => 'SEK'], 'previous_total' => ['minor' => 2300, 'currency' => 'SEK'], 'difference' => ['minor' => 250, 'currency' => 'SEK'], 'change_percent' => '10.87'],
                ['name' => 'Mat', 'total' => ['minor' => 450, 'currency' => 'SEK'], 'previous_total' => ['minor' => 1000, 'currency' => 'SEK'], 'difference' => ['minor' => -550, 'currency' => 'SEK'], 'change_percent' => '-55.00'],
                ['name' => 'Bil', 'total' => ['minor' => 200, 'currency' => 'SEK'], 'previous_total' => ['minor' => 0, 'currency' => 'SEK'], 'difference' => ['minor' => 200, 'currency' => 'SEK'], 'change_percent' => null],
            ])
            ->and($response->json('data.totals'))->toBe([
                'months' => ['2026-02', '2026-03'],
                'previous_months' => ['2025-02', '2025-03'],
                'total' => ['minor' => 3200, 'currency' => 'SEK'],
                'previous_total' => ['minor' => 3300, 'currency' => 'SEK'],
                'difference' => ['minor' => -100, 'currency' => 'SEK'],
                'change_percent' => '-3.03',
            ]);
    }

    // The group differences add up to the difference of the totals.
    $groups = $this->withHeaders(statBearer($this->sam, 'read'))->getJson('/api/v1/statistics/year-over-year')->json('data.groups');

    expect(array_sum(array_map(fn (array $group): int => $group['difference']['minor'], $groups)))->toBe(-100);

    // 2025 against 2024: nothing is closed in 2024.
    $this->withHeaders(statBearer($this->sam, 'read'))
        ->getJson('/api/v1/statistics/year-over-year?year=2025')
        ->assertOk()
        ->assertJsonPath('data.months_compared', 0)
        ->assertJsonPath('data.months', [])
        ->assertJsonPath('data.totals.total.minor', 0);
});

it('lists utility readings and closed amounts', function (): void {
    $group = CostGroup::factory()->for($this->household)->create(['name' => 'Boende']);
    $electricity = CostItem::factory()->for($this->household)->for($group, 'group')->electricity()->create(['name' => 'El']);
    $water = CostItem::factory()->for($this->household)->for($group, 'group')->metered()->create(['name' => 'Vatten', 'utility_unit' => 'm³']);
    $rent = CostItem::factory()->for($this->household)->for($group, 'group')->create(['name' => 'Avgift']);

    statMonth($this->household, '2026-08', [
        ['name' => 'El', 'group' => 'Boende', 'base' => 120000, 'item' => $electricity],
        ['name' => 'Vatten', 'group' => 'Boende', 'base' => 30000, 'item' => $water],
        ['name' => 'Avgift', 'group' => 'Boende', 'base' => 784550, 'item' => $rent],
    ]);
    statMonth($this->household, '2026-09', [
        ['name' => 'El nu', 'group' => 'Boende', 'base' => 150000, 'item' => $electricity],
    ]);
    statMonth($this->household, '2026-10', [['name' => 'El', 'group' => 'Boende', 'base' => 999, 'item' => $electricity]], ['open' => true]);

    UtilityReading::factory()->for($electricity, 'item')->create(['month' => '2026-08-01', 'inputs' => ['spot_ore' => '50.25', 'variable_ore' => '6.25', 'markup_ore' => '3.5', 'kwh' => '1000.5', 'grid_fee_minor' => 21000], 'total_minor' => 118000]);
    UtilityReading::factory()->for($electricity, 'item')->create(['month' => '2026-09-01', 'inputs' => ['spot_ore' => '70', 'variable_ore' => '6.25', 'markup_ore' => '3.5', 'kwh' => '1200', 'grid_fee_minor' => 21000], 'total_minor' => 152000]);
    // The reading of an open month and of a month with no stored month do not count.
    UtilityReading::factory()->for($electricity, 'item')->create(['month' => '2026-10-01', 'total_minor' => 5]);
    UtilityReading::factory()->for($electricity, 'item')->create(['month' => '2026-07-01', 'total_minor' => 6]);
    UtilityReading::factory()->for($water, 'item')->create(['month' => '2026-08-01', 'inputs' => ['unit_price_minor' => 10960, 'quantity' => '2.75'], 'total_minor' => 30140]);

    $response = $this->withHeaders(statBearer($this->sam, 'read'))
        ->getJson('/api/v1/statistics/utilities')
        ->assertOk()
        ->assertJsonPath('data.months', ['2026-08', '2026-09'])
        ->assertJsonCount(2, 'data.items');

    $items = collect($response->json('data.items'))->keyBy('name');

    // The rent is no utility; the name is the one of the latest closed line.
    expect($items->keys()->sort()->values()->all())->toBe(['El nu', 'Vatten'])
        ->and($items['El nu']['item_id'])->toBe($electricity->id)
        ->and($items['El nu']['kind'])->toBe('electricity')
        ->and($items['El nu']['currency'])->toBe('SEK')
        ->and($items['El nu']['months'])->toBe(['2026-08', '2026-09'])
        ->and($items['El nu']['readings'])->toBe([
            ['month' => '2026-08', 'used_month' => '2026-08', 'inputs' => ['spot_ore' => '50.25', 'variable_ore' => '6.25', 'markup_ore' => '3.5', 'kwh' => '1000.5', 'grid_fee_minor' => 21000], 'total' => ['minor' => 118000, 'currency' => 'SEK']],
            ['month' => '2026-09', 'used_month' => '2026-09', 'inputs' => ['spot_ore' => '70', 'variable_ore' => '6.25', 'markup_ore' => '3.5', 'kwh' => '1200', 'grid_fee_minor' => 21000], 'total' => ['minor' => 152000, 'currency' => 'SEK']],
        ])
        ->and($items['El nu']['amounts'])->toBe([
            ['month' => '2026-08', 'amount' => ['minor' => 120000, 'currency' => 'SEK']],
            ['month' => '2026-09', 'amount' => ['minor' => 150000, 'currency' => 'SEK']],
        ])
        ->and($items['El nu']['average_amount'])->toBe(['minor' => 135000, 'currency' => 'SEK'])
        ->and($items['El nu']['average_reading_total'])->toBe(['minor' => 135000, 'currency' => 'SEK'])
        ->and($items['Vatten']['unit'])->toBe('m³')
        ->and($items['Vatten']['kind'])->toBe('metered')
        ->and($items['Vatten']['readings'][0]['inputs'])->toBe(['unit_price_minor' => 10960, 'quantity' => '2.75'])
        ->and($items['Vatten']['average_amount'])->toBe(['minor' => 30000, 'currency' => 'SEK'])
        ->and($items['Vatten']['months'])->toBe(['2026-08']);

    // A range that holds one of the months.
    $this->withHeaders(statBearer($this->sam, 'read'))
        ->getJson('/api/v1/statistics/utilities?from=2026-09&to=2026-09')
        ->assertOk()
        ->assertJsonCount(1, 'data.items')
        ->assertJsonPath('data.items.0.average_amount.minor', 150000);
});

it('shows the use of a utility paid the month after in the month it was used', function (): void {
    $group = CostGroup::factory()->for($this->household)->create(['name' => 'Boende']);
    $electricity = CostItem::factory()->for($this->household)->for($group, 'group')->electricity()->create(['name' => 'El', 'paid_month_after' => true]);

    statMonth($this->household, '2026-01', [['name' => 'El', 'group' => 'Boende', 'base' => 120000, 'item' => $electricity]]);
    statMonth($this->household, '2026-02', [['name' => 'El', 'group' => 'Boende', 'base' => 150000, 'item' => $electricity]]);

    foreach (['2026-01-01' => 118000, '2026-02-01' => 152000, '2026-03-01' => 5] as $month => $total) {
        UtilityReading::factory()->for($electricity, 'item')->create(['month' => $month, 'total_minor' => $total]);
    }

    $item = $this->withHeaders(statBearer($this->sam, 'read'))
        ->getJson('/api/v1/statistics/utilities')
        ->assertOk()
        // The months are the closed ones the costs count in; March is not closed, so what was used in February is left out.
        ->assertJsonPath('data.months', ['2026-01', '2026-02'])
        ->json('data.items.0');

    expect(array_map(fn (array $reading): array => [$reading['used_month'], $reading['month'], $reading['total']['minor']], $item['readings']))
        ->toBe([['2025-12', '2026-01', 118000], ['2026-01', '2026-02', 152000]])
        ->and(array_map(fn (array $point): array => [$point['month'], $point['amount']['minor']], $item['amounts']))->toBe([['2026-01', 120000], ['2026-02', 150000]])
        ->and($item['months'])->toBe(['2026-01', '2026-02']);

    // The range goes by the months the costs count in.
    expect($this->withHeaders(statBearer($this->sam, 'read'))
        ->getJson('/api/v1/statistics/utilities?from=2026-01&to=2026-01')
        ->json('data.items.0.readings.*.used_month'))->toBe(['2025-12']);
});

it('returns interest from actuals and from the projection with the actual flag', function (): void {
    $mortgage = Mortgage::factory()->for($this->household)->create(['name' => 'Bolånet']);
    $part = MortgagePart::factory()->for($mortgage, 'mortgage')->create(['name' => 'Bunden', 'opening_month' => '2026-08-01', 'opening_balance_minor' => 247000000]);
    MortgagePartTerm::factory()->for($part, 'part')->create(['valid_from' => '2026-08-01', 'rate' => '2.9500', 'monthly_amortisation_minor' => 475000]);
    $second = MortgagePart::factory()->for($mortgage, 'mortgage')->create(['name' => 'Rörlig', 'opening_month' => '2026-08-01', 'opening_balance_minor' => 100000000]);
    MortgagePartTerm::factory()->for($second, 'part')->create(['valid_from' => '2026-08-01', 'rate' => '4.0000', 'monthly_amortisation_minor' => 100000]);
    // The bank reported August for the first part only.
    MortgageActual::factory()->for($part, 'part')->create(['month' => '2026-08-01', 'interest_minor' => 590000, 'amortisation_minor' => 475000]);

    $response = $this->withHeaders(statBearer($this->sam, 'read'))
        ->getJson('/api/v1/statistics/interest?from=2026-08&to=2026-10')
        ->assertOk()
        ->assertJsonPath('data.currency', 'SEK')
        ->assertJsonPath('data.from', '2026-08')
        ->assertJsonPath('data.to', '2026-10')
        ->assertJsonPath('data.parts', [['id' => $part->id, 'name' => 'Bunden'], ['id' => $second->id, 'name' => 'Rörlig']]);

    $months = collect($response->json('data.months'))->keyBy('month');

    // August: the actual of the first part and the calculated figures of the second (balance x 4 / 100 / 12 = 333 333).
    expect(array_keys($months->all()))->toBe(['2026-08', '2026-09', '2026-10'])
        ->and($months['2026-08']['interest'])->toBe(['minor' => 590000 + 333333, 'currency' => 'SEK'])
        ->and($months['2026-08']['amortisation'])->toBe(['minor' => 575000, 'currency' => 'SEK'])
        ->and($months['2026-08']['payment'])->toBe(['minor' => 590000 + 333333 + 575000, 'currency' => 'SEK'])
        ->and($months['2026-08']['actual'])->toBeFalse()
        ->and($months['2026-08']['parts'][0])->toBe(['part_id' => $part->id, 'interest' => ['minor' => 590000, 'currency' => 'SEK'], 'amortisation' => ['minor' => 475000, 'currency' => 'SEK'], 'actual' => true])
        ->and($months['2026-08']['parts'][1]['actual'])->toBeFalse()
        ->and($months['2026-08']['parts'][1]['interest']['minor'])->toBe(333333)
        ->and($months['2026-09']['parts'][0]['actual'])->toBeFalse()
        ->and($months['2026-09']['actual'])->toBeFalse();

    // Once the second part reports too, the month as a whole is actual.
    MortgageActual::factory()->for($second, 'part')->create(['month' => '2026-08-01', 'interest_minor' => 330000, 'amortisation_minor' => 100000]);

    $again = $this->withHeaders(statBearer($this->sam, 'read'))->getJson('/api/v1/statistics/interest?from=2026-08&to=2026-08')->assertOk();

    expect($again->json('data.months.0.actual'))->toBeTrue()
        ->and($again->json('data.months.0.interest.minor'))->toBe(920000)
        ->and($again->json('data.totals.interest.minor'))->toBe(920000)
        ->and($again->json('data.totals.amortisation.minor'))->toBe(575000)
        ->and($again->json('data.totals.months'))->toBe(['2026-08'])
        ->and($again->json('data.totals.actual_months'))->toBe(['2026-08']);

    // The projection runs into the future, up to `to`.
    $future = $this->withHeaders(statBearer($this->sam, 'read'))->getJson('/api/v1/statistics/interest?from=2027-01&to=2027-03')->assertOk();

    expect(array_column($future->json('data.months'), 'month'))->toBe(['2027-01', '2027-02', '2027-03'])
        ->and(array_unique(array_column($future->json('data.months'), 'actual')))->toBe([false]);
});

it('reads interest around the current month by default and writes nothing', function (): void {
    $mortgage = Mortgage::factory()->for($this->household)->create(['name' => 'Bolånet']);
    $part = MortgagePart::factory()->for($mortgage, 'mortgage')->create(['name' => 'Bunden', 'opening_month' => '2026-01-01', 'opening_balance_minor' => 247000000]);
    MortgagePartTerm::factory()->for($part, 'part')->create(['valid_from' => '2026-01-01', 'rate' => '2.9500', 'monthly_amortisation_minor' => 475000]);
    // A mortgage with no baseline row: reading must not make one.
    MortgageScenario::query()->where('mortgage_id', $mortgage->id)->delete();

    $scenarios = MortgageScenario::query()->count();
    $audits = Audit::query()->count();

    $response = $this->withHeaders(statBearer($this->sam, 'read'))
        ->getJson('/api/v1/statistics/interest')
        ->assertOk()
        ->assertJsonPath('data.from', '2025-12')
        ->assertJsonPath('data.to', '2027-12');

    // The part opens in 2026-01: from then to the end of the window.
    expect($response->json('data.months.0.month'))->toBe('2026-01')
        ->and(array_column($response->json('data.months'), 'month'))->toHaveCount(24)
        ->and(MortgageScenario::query()->count())->toBe($scenarios)
        ->and(Audit::query()->count())->toBe($audits);

    $this->withHeaders(statBearer($this->sam, 'read'))->getJson('/api/v1/statistics/interest?to=2026-12')
        ->assertOk()
        ->assertJsonPath('data.from', '2024-12')
        ->assertJsonPath('data.to', '2026-12');

    $this->withHeaders(statBearer($this->sam, 'read'))->getJson('/api/v1/statistics/interest?from=2027-01')
        ->assertOk()
        ->assertJsonPath('data.from', '2027-01')
        ->assertJsonPath('data.to', '2029-01');
});

it('runs a fixed number of queries for any range', function (): void {
    $group = CostGroup::factory()->for($this->household)->create(['name' => 'Boende']);
    $electricity = CostItem::factory()->for($this->household)->for($group, 'group')->electricity()->create(['name' => 'El']);
    $mortgage = Mortgage::factory()->for($this->household)->create(['name' => 'Bolånet']);
    $part = MortgagePart::factory()->for($mortgage, 'mortgage')->create(['opening_month' => '2025-01-01', 'opening_balance_minor' => 247000000]);
    MortgagePartTerm::factory()->for($part, 'part')->create(['valid_from' => '2025-01-01', 'rate' => '2.9500', 'monthly_amortisation_minor' => 475000]);

    $endpoints = [
        '/api/v1/statistics/overview?from=2025-01&to=2026-12',
        '/api/v1/statistics/items?from=2025-01&to=2026-12',
        '/api/v1/statistics/changes?since=2025-01',
        '/api/v1/statistics/year-over-year?year=2026',
        '/api/v1/statistics/utilities?from=2025-01&to=2026-12',
        '/api/v1/statistics/interest?from=2025-01&to=2026-12',
    ];

    $count = function (string $url): int {
        $headers = statBearer($this->sam, 'read');
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->withHeaders($headers)->getJson($url)->assertOk();
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $queries;
    };

    // One closed month, then twenty-four with an item each and a reading each.
    statMonth($this->household, '2025-01', [['name' => 'El', 'group' => 'Boende', 'base' => 1000, 'item' => $electricity]]);
    UtilityReading::factory()->for($electricity, 'item')->create(['month' => '2025-01-01']);

    foreach ($endpoints as $url) {
        $count($url);
    }

    $before = array_map($count, $endpoints);

    foreach (range(2, 24) as $number) {
        $month = sprintf('%d-%02d', 2025 + intdiv($number - 1, 12), ($number - 1) % 12 + 1);
        statMonth($this->household, $month, [
            ['name' => 'El', 'group' => 'Boende', 'base' => 1000 + $number, 'item' => $electricity],
            ['name' => 'Mat '.$number, 'group' => 'Mat '.($number % 3), 'base' => 500],
        ]);
        UtilityReading::factory()->for($electricity, 'item')->create(['month' => $month.'-01']);
    }

    $after = array_map($count, $endpoints);

    expect($after)->toBe($before);
});

it('never mixes households', function (): void {
    statHousehold($this->household);
    statMonth($this->household, '2025-09', [['name' => 'Avgift', 'group' => 'Boende', 'base' => 700000, 'partner' => 1]]);
    $group = CostGroup::factory()->for($this->household)->create(['name' => 'Boende']);
    $electricity = CostItem::factory()->for($this->household)->for($group, 'group')->electricity()->create(['name' => 'El']);
    UtilityReading::factory()->for($electricity, 'item')->create(['month' => '2026-09-01', 'total_minor' => 150000]);

    // The other household has closed months in the same months (and a year earlier) under its own names, a utility with readings,
    // and a mortgage with parts and the bank's figures.
    foreach (['2025-09', '2026-08', '2026-09'] as $month) {
        statMonth($this->otherHousehold, $month, [['name' => 'Secret '.$month, 'group' => 'Hidden', 'base' => 88888888, 'partner' => 1]], $month === '2026-08' ? ['override_minor' => 5, 'override_reason' => 'Hemlig orsak'] : []);
    }

    $theirGroup = CostGroup::factory()->for($this->otherHousehold)->create(['name' => 'Hidden']);
    $theirWater = CostItem::factory()->for($this->otherHousehold)->for($theirGroup, 'group')->metered()->create(['name' => 'Secret water']);
    statMonth($this->otherHousehold, '2026-07', [['name' => 'Secret water', 'group' => 'Hidden', 'base' => 77777777, 'item' => $theirWater]]);
    UtilityReading::factory()->for($theirWater, 'item')->create(['month' => '2026-07-01', 'total_minor' => 77777777]);
    $theirMortgage = Mortgage::factory()->for($this->otherHousehold)->create(['name' => 'Secret loan']);
    $theirPart = MortgagePart::factory()->for($theirMortgage, 'mortgage')->create(['name' => 'Secret part', 'opening_month' => '2026-01-01', 'opening_balance_minor' => 999000000]);
    MortgagePartTerm::factory()->for($theirPart, 'part')->create(['valid_from' => '2026-01-01', 'rate' => '5.0000', 'monthly_amortisation_minor' => 123456]);
    MortgageActual::factory()->for($theirPart, 'part')->create(['month' => '2026-08-01', 'interest_minor' => 4242424, 'amortisation_minor' => 5353535]);

    $urls = [
        'overview' => '/api/v1/statistics/overview',
        'items' => '/api/v1/statistics/items',
        'changes' => '/api/v1/statistics/changes?since=2026-08',
        'year over year' => '/api/v1/statistics/year-over-year?year=2026',
        'utilities' => '/api/v1/statistics/utilities?from=2026-01&to=2026-12',
        'interest' => '/api/v1/statistics/interest?from=2026-01&to=2026-12',
    ];

    foreach ($urls as $label => $url) {
        $body = $this->withHeaders(statBearer($this->sam, 'read'))->getJson($url)->assertOk()->getContent();

        foreach (['Secret', 'Hidden', 'Hemlig', '88888888', '77777777', '4242424', '5353535', 'Stranger'] as $needle) {
            expect(str_contains((string) $body, $needle))->toBeFalse('The '.$label.' statistic leaked '.$needle);
        }
    }

    // Their mortgage is not ours, and what we have of ours is.
    $this->withHeaders(statBearer($this->sam, 'read'))->getJson($urls['interest'])->assertOk()->assertJsonPath('data.parts', [])->assertJsonPath('data.months', []);
    $this->withHeaders(statBearer($this->sam, 'read'))->getJson($urls['year over year'])->assertOk()
        ->assertJsonPath('data.months_compared', 1)
        ->assertJsonPath('data.totals.previous_total.minor', 700000);

    $theirs = $this->withHeaders(statBearer($this->stranger, 'read'))->getJson('/api/v1/statistics/overview?from=2026-01&to=2026-12')->assertOk();

    expect($theirs->json('data.totals.months'))->toBe(['2026-07', '2026-08', '2026-09', '2026-11'])
        ->and(array_column($theirs->json('data.people'), 'member_id'))->toBe([$this->stranger->id, $this->strangerPartner->id]);

    $this->withHeaders(statBearer($this->stranger, 'read'))->getJson($urls['interest'])->assertOk()->assertJsonPath('data.parts.0.name', 'Secret part');
    expect($this->withHeaders(statBearer($this->stranger, 'read'))->getJson($urls['utilities'])->assertOk()->json('data.items.0.name'))->toBe('Secret water');
});

/**
 * A closed month of the household with one line of its whole shared amount and what each person besides the payer was asked
 * for; people not listed took no part.
 *
 * @param  list<array{User, array<string, mixed>}>  $participants
 */
function statSharedMonth(Household $household, string $month, int $shared, array $participants, ?User $payer = null): CostMonth
{
    $factory = CostMonth::factory()->for($household)->closed();

    foreach ($participants as [$user, $attributes]) {
        $factory = $factory->participant($attributes, $user);
    }

    $row = $factory->create(['month' => $month.'-01', 'shared_total_minor' => $shared, ...($payer instanceof User ? ['payer_id' => $payer->id] : [])]);
    // The factory gives a month the household's first other member; drop whoever was not asked for.
    $row->participants()->whereNotIn('user_id', array_map(fn (array $participant): int => $participant[0]->id, $participants))->delete();
    CostMonthLine::factory()->for($row, 'month')->create(['planned_minor' => $shared, 'base_minor' => $shared]);

    return $row;
}

it('gives a series per person who took part', function (): void {
    $kim = User::factory()->inHousehold($this->household)->create(['name' => 'Kim']);
    User::factory()->inHousehold($this->household)->create(['name' => 'Robin']);

    statSharedMonth($this->household, '2026-10', 1000000, [
        [$this->alex, ['calculated_minor' => 300000]],
        [$kim, ['kind' => ContributionKind::Fixed, 'fixed_minor' => 250000, 'calculated_minor' => 250000]],
    ]);
    statSharedMonth($this->household, '2026-11', 1000000, []);

    $response = $this->withHeaders(statBearer($this->sam, 'read'))->getJson('/api/v1/statistics/overview')->assertOk();

    // Robin is in the household but took no part in the range.
    expect($response->json('data.people'))->toBe([
        ['member_id' => $this->sam->id, 'name' => 'Sam'],
        ['member_id' => $this->alex->id, 'name' => 'Alex'],
        ['member_id' => $kim->id, 'name' => 'Kim'],
    ])
        ->and(array_column($response->json('data.months.0.members'), 'role'))->toBe(['payer', 'share', 'fixed'])
        ->and(array_column($response->json('data.months.1.members'), 'member_id'))->toBe([$this->sam->id])
        ->and($response->json('data.months.0.members.2.calculated.minor'))->toBe(250000)
        ->and($response->json('data.months.0.members.2.parts_unrounded.minor'))->toBe(0)
        ->and(array_column($response->json('data.totals.members'), 'member_id'))->toBe([$this->sam->id, $this->alex->id, $kim->id])
        ->and($response->json('data.totals.members.*.amount.minor'))->toBe([450000 + 1000000, 300000, 250000]);
});

it('includes a deactivated member', function (): void {
    $kim = User::factory()->inHousehold($this->household)->create(['name' => 'Kim']);
    statSharedMonth($this->household, '2026-10', 1000000, [[$kim, ['calculated_minor' => 200000]]]);
    $kim->forceFill(['deactivated_at' => now()])->save();

    $this->withHeaders(statBearer($this->sam, 'read'))->getJson('/api/v1/statistics/overview')
        ->assertOk()
        ->assertJsonPath('data.people', [['member_id' => $this->sam->id, 'name' => 'Sam'], ['member_id' => $kim->id, 'name' => 'Kim']])
        ->assertJsonPath('data.totals.members.*.amount.minor', [800000, 200000]);
});

it('adds up to the shared amount in every month and in total', function (): void {
    $kim = User::factory()->inHousehold($this->household)->create(['name' => 'Kim']);
    $robin = User::factory()->inHousehold($this->household)->create(['name' => 'Robin']);

    statSharedMonth($this->household, '2026-09', 1000001, [
        [$this->alex, ['calculated_minor' => 333400]],
        [$kim, ['calculated_minor' => 333400, 'override_minor' => 100001, 'override_reason' => 'Paid in cash']],
        [$robin, ['kind' => ContributionKind::Fixed, 'fixed_minor' => 50000, 'calculated_minor' => 50000]],
    ]);
    statSharedMonth($this->household, '2026-10', 100000, [[$this->alex, ['calculated_minor' => 150000]]]);
    statSharedMonth($this->household, '2026-11', 777777, [[$robin, ['calculated_minor' => 70000]]]);

    $response = $this->withHeaders(statBearer($this->sam, 'read'))->getJson('/api/v1/statistics/overview')->assertOk();
    $amounts = fn (array $members): int => array_sum(array_map(fn (array $member): int => $member['amount']['minor'], $members));

    foreach ($response->json('data.months') as $month) {
        expect($amounts($month['members']))->toBe($month['shared']['minor'], $month['month']);
    }

    // The payer carries less than nothing when the others transferred more than was shared.
    expect($response->json('data.months.1.members.0.amount.minor'))->toBe(-50000)
        ->and($amounts($response->json('data.totals.members')))->toBe($response->json('data.totals.shared.minor'))
        ->and($response->json('data.totals.members.2.overridden_months'))->toBe(['2026-09'])
        ->and($response->json('data.totals.members.1.overridden_months'))->toBe([]);
});

it('follows a change of payer inside the range', function (): void {
    statSharedMonth($this->household, '2026-10', 1000000, [[$this->sam, ['calculated_minor' => 400000]]], $this->alex);
    statSharedMonth($this->household, '2026-11', 1000000, [[$this->alex, ['calculated_minor' => 300000]]]);

    $response = $this->withHeaders(statBearer($this->sam, 'read'))->getJson('/api/v1/statistics/overview')->assertOk();

    // Sam pays the bills today and is listed first, though Alex paid them in October.
    expect(array_column($response->json('data.people'), 'member_id'))->toBe([$this->sam->id, $this->alex->id])
        ->and($response->json('data.months.0.payer_id'))->toBe($this->alex->id)
        ->and(array_column($response->json('data.months.0.members'), 'role'))->toBe(['share', 'payer'])
        ->and($response->json('data.months.0.members.*.amount.minor'))->toBe([400000, 600000])
        ->and($response->json('data.months.1.members.*.amount.minor'))->toBe([700000, 300000])
        ->and($response->json('data.totals.members.*.amount.minor'))->toBe([1100000, 900000])
        // What was transferred counts only the months the person transferred in.
        ->and($response->json('data.totals.members.*.calculated.minor'))->toBe([400000, 300000]);

    $this->household->update(['payer_id' => $this->alex->id]);
    $after = $this->withHeaders(statBearer($this->sam, 'read'))->getJson('/api/v1/statistics/overview')->assertOk();

    expect(array_column($after->json('data.people'), 'member_id'))->toBe([$this->alex->id, $this->sam->id]);

    $this->household->update(['payer_id' => null]);
    $none = $this->withHeaders(statBearer($this->sam, 'read'))->getJson('/api/v1/statistics/overview')->assertOk()->assertJsonPath('data.payer_id', null);

    expect(array_column($none->json('data.people'), 'member_id'))->toBe([$this->sam->id, $this->alex->id]);
});

it('runs the same number of queries for one month and for twenty four, and for one person more', function (): void {
    $kim = User::factory()->inHousehold($this->household)->create(['name' => 'Kim']);
    $month = fn (int $number): CostMonth => statSharedMonth($this->household, sprintf('%d-%02d', 2025 + intdiv($number - 1, 12), ($number - 1) % 12 + 1), 1000000, [
        [$this->alex, ['calculated_minor' => 300000]],
        [$kim, ['calculated_minor' => 200000]],
    ]);

    $count = function (int $people = 3): int {
        $headers = statBearer($this->sam, 'read');
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->withHeaders($headers)->getJson('/api/v1/statistics/overview?from=2025-01&to=2026-12')->assertOk()->assertJsonCount($people, 'data.people');
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $queries;
    };

    $month(1);
    $count();
    $before = $count();

    array_map($month, range(2, 24));

    expect($count())->toBe($before);

    $robin = User::factory()->inHousehold($this->household)->create(['name' => 'Robin']);

    foreach (CostMonth::query()->get() as $stored) {
        CostMonthMember::factory()->for($stored, 'month')->for($robin)->create(['calculated_minor' => 100000]);
    }

    expect($count(people: 4))->toBe($before);
});

it('never refuses a request without a range, however far apart the closed months are', function (): void {
    foreach (range(1, 11) as $number) {
        statMonth($this->household, sprintf('2000-%02d', $number), [['name' => 'A', 'group' => 'G', 'base' => 100]]);
    }

    statMonth($this->household, '2026-11', [['name' => 'A', 'group' => 'G', 'base' => 500]]);
    statMonth($this->household, '2026-12', [['name' => 'A', 'group' => 'G', 'base' => 600]]);

    foreach (['overview', 'items', 'utilities'] as $statistic) {
        $this->withHeaders(statBearer($this->sam, 'read'))->getJson('/api/v1/statistics/'.$statistic)
            ->assertOk()
            ->assertJsonPath('data.from', '2007-01')
            ->assertJsonPath('data.to', '2026-12');
    }

    // The cut keeps the end; the old months are out of the range.
    $overview = $this->withHeaders(statBearer($this->sam, 'read'))->getJson('/api/v1/statistics/overview')->assertOk();

    expect($overview->json('data.totals.months'))->toBe(['2026-11', '2026-12']);

    // `to` alone is no more refused than nothing, but a range the caller spelled out still is.
    $this->withHeaders(statBearer($this->sam, 'read'))->getJson('/api/v1/statistics/overview?to=2026-12')->assertOk()->assertJsonPath('data.from', '2007-01');
    $this->withHeaders(statBearer($this->sam, 'read'))->getJson('/api/v1/statistics/overview?from=2000-01')->assertStatus(422);
});

it('refuses text that is not utf-8 with a 422 and never a 500', function (string $url): void {
    statHousehold($this->household);

    $this->withHeaders(statBearer($this->sam, 'read'))->getJson($url)->assertStatus(422);
})->with([
    'group' => ['/api/v1/statistics/items?group=%FF'],
    'group after text' => ['/api/v1/statistics/items?group=Bo%C3%A9%E9nde'],
    // No rule reads these, so without the middleware each would be a 200: only it refuses them.
    'a parameter nothing reads' => ['/api/v1/statistics/overview?from=2026-08&unread=%FF'],
    'a key' => ['/api/v1/statistics/items?gr%FFoup=Boende'],
    'an array element' => ['/api/v1/statistics/overview?unread[]=%C0%AF'],
]);

it('reads a group with text that is valid utf-8', function (): void {
    statMonth($this->household, '2026-08', [['name' => 'Fika', 'group' => 'Överskott åt Åsa', 'base' => 100]]);

    $this->withHeaders(statBearer($this->sam, 'read'))
        ->getJson('/api/v1/statistics/items?group='.rawurlencode('Överskott åt Åsa'))
        ->assertOk()
        ->assertJsonCount(1, 'data.items');
});

it('requires the read ability', function (): void {
    statHousehold($this->household);

    foreach (['overview', 'items', 'changes?since=2026-08', 'year-over-year', 'utilities', 'interest', 'categories'] as $statistic) {
        $this->withHeaders(statBearer($this->sam, 'create', 'update', 'delete'))
            ->getJson('/api/v1/statistics/'.$statistic)
            ->assertForbidden();

        resolve('auth')->forgetGuards();
        $this->flushHeaders()->getJson('/api/v1/statistics/'.$statistic)->assertUnauthorized();
    }
});

it('is exposed as mcp tools', function (): void {
    $manifest = resolve(ToolManifest::class);

    $tools = [
        'homechecker_statistics_overview' => ['statistics.overview', ['from', 'to']],
        'homechecker_statistics_items' => ['statistics.items', ['from', 'to', 'group']],
        'homechecker_statistics_changes' => ['statistics.changes', ['since']],
        'homechecker_statistics_year_over_year' => ['statistics.year-over-year', ['year']],
        'homechecker_statistics_utilities' => ['statistics.utilities', ['from', 'to']],
        'homechecker_statistics_interest' => ['statistics.interest', ['from', 'to']],
        'homechecker_statistics_categories' => ['statistics.categories', ['from', 'to']],
    ];

    foreach ($tools as $name => [$route, $query]) {
        $tool = $manifest->tool($name);

        expect($tool['route'] ?? null)->toBe($route)
            ->and($tool['annotations']['readOnlyHint'] ?? null)->toBeTrue()
            ->and($tool['annotations']['destructiveHint'] ?? null)->toBeFalse()
            ->and(array_keys($tool['inputSchema']['properties'] ?? []))->toBe($query)
            ->and($tool['description'] ?? '')->not->toBe('');
    }

    expect($manifest->tool('homechecker_statistics_changes')['inputSchema']['required'] ?? null)->toBe(['since']);

    statHousehold($this->household);

    resolve('auth')->forgetGuards();
    $call = $this->postJson('/mcp', [
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => 'tools/call',
        'params' => ['name' => 'homechecker_statistics_overview', 'arguments' => ['from' => '2026-08']],
    ], [...statBearer($this->sam, 'read'), 'Accept' => 'application/json'])->assertOk();

    $payload = json_decode((string) $call->json('result.content.0.text'), true, flags: JSON_THROW_ON_ERROR);

    expect($call->json('result.isError'))->toBeFalse()
        ->and($payload['data']['totals']['months'])->toBe(['2026-08', '2026-09']);

    // A bad argument is the API's 422 as a tool result.
    resolve('auth')->forgetGuards();
    $bad = $this->postJson('/mcp', [
        'jsonrpc' => '2.0',
        'id' => 2,
        'method' => 'tools/call',
        'params' => ['name' => 'homechecker_statistics_changes', 'arguments' => ['since' => '2026-10']],
    ], [...statBearer($this->sam, 'read'), 'Accept' => 'application/json'])->assertOk();

    expect($bad->json('result.isError'))->toBeTrue();
});

it('refuses a query that is not valid with a 422 and never a 500', function (string $url, string $field): void {
    statHousehold($this->household);

    $this->withHeaders(statBearer($this->sam, 'read'))
        ->getJson($url)
        ->assertStatus(422)
        ->assertJsonValidationErrors($field);
})->with([
    'from is no month' => ['/api/v1/statistics/overview?from=2026-13', 'from'],
    'from is a date' => ['/api/v1/statistics/overview?from=2026-08-01', 'from'],
    'from is an array' => ['/api/v1/statistics/overview?from[]=2026-08', 'from'],
    'from is nested' => ['/api/v1/statistics/overview?from[a][b]=2026-08', 'from'],
    'from is empty text' => ['/api/v1/statistics/overview?from=%20', 'from'],
    'from before 1900' => ['/api/v1/statistics/items?from=1899-12', 'from'],
    'to after 2100' => ['/api/v1/statistics/items?to=2101-01', 'to'],
    'to is an array' => ['/api/v1/statistics/utilities?to[]=2026-08', 'to'],
    'from after to' => ['/api/v1/statistics/overview?from=2026-09&to=2026-08', 'to'],
    'more than 240 months' => ['/api/v1/statistics/overview?from=2000-01&to=2020-01', 'to'],
    'more than 240 months to the latest closed month' => ['/api/v1/statistics/overview?from=2000-01', 'from'],
    'interest more than 240 months' => ['/api/v1/statistics/interest?from=2000-01&to=2020-01', 'to'],
    'interest from after to' => ['/api/v1/statistics/interest?from=2026-09&to=2026-08', 'to'],
    'interest to is an array' => ['/api/v1/statistics/interest?to[]=2026-08', 'to'],
    'categories more than 240 months' => ['/api/v1/statistics/categories?from=2000-01&to=2020-01', 'to'],
    'categories from after to' => ['/api/v1/statistics/categories?from=2026-09&to=2026-08', 'to'],
    'categories from is an array' => ['/api/v1/statistics/categories?from[]=2026-08', 'from'],
    'categories to is empty text' => ['/api/v1/statistics/categories?to=%20', 'to'],
    'group is an array' => ['/api/v1/statistics/items?group[]=Boende', 'group'],
    'group is too long' => ['/api/v1/statistics/items?group='.str_repeat('a', 256), 'group'],
    'year is text' => ['/api/v1/statistics/year-over-year?year=abc', 'year'],
    'year is a decimal' => ['/api/v1/statistics/year-over-year?year=2026.0', 'year'],
    'year is signed' => ['/api/v1/statistics/year-over-year?year=%2B2026', 'year'],
    'year is below 1900' => ['/api/v1/statistics/year-over-year?year=1899', 'year'],
    'year is above 2100' => ['/api/v1/statistics/year-over-year?year=2101', 'year'],
    'year is huge' => ['/api/v1/statistics/year-over-year?year=99999999999999999999999', 'year'],
    'year is an array' => ['/api/v1/statistics/year-over-year?year[]=2026', 'year'],
    'since is an array' => ['/api/v1/statistics/changes?since[]=2026-08', 'since'],
]);

it('answers with 422 and never a 500 at the edges of the months of the categories', function (string $query): void {
    expect($this->withHeaders(statBearer($this->sam, 'read'))->getJson('/api/v1/statistics/categories?'.$query)->getStatusCode())->toBeIn([200, 422]);
})->with(['from=1900-01', 'to=1900-01', 'from=2100-12', 'to=2100-12', 'from=2100-12&to=2100-12']);

it('tells where the money of the household went, in open and closed months', function (): void {
    $food = Category::factory()->for($this->household)->create(['name' => 'Mat']);
    $item = CostItem::factory()->for($this->household)->create(['category_id' => $food->id]);
    statMonth($this->household, '2026-10', [['name' => 'El', 'group' => 'Boende', 'base' => 90000, 'item' => $item], ['name' => 'Målning', 'group' => 'Boende', 'base' => 50000, 'savings' => 20000]]);
    statMonth($this->household, '2026-12', [['name' => 'El', 'group' => 'Boende', 'base' => 70000, 'item' => $item]], ['open' => true]);
    // Before the twelve months up to the present one.
    statMonth($this->household, '2025-12', [['name' => 'El', 'group' => 'Boende', 'base' => 1000, 'item' => $item]]);

    $read = fn (string $query = ''): array => $this->withHeaders(statBearer($this->sam, 'read'))->getJson('/api/v1/statistics/categories'.$query)->assertOk()->json('data');
    $money = fn (int $minor): array => ['minor' => $minor, 'currency' => 'SEK'];
    $all = $read();

    expect($all)->toBe([
        'currency' => 'SEK',
        'from' => '2026-01',
        'to' => '2026-12',
        'months' => [
            ['month' => '2026-10', 'closed' => true, 'total' => $money(140000), 'from_savings' => $money(20000), 'incomplete' => false,
                'rows' => [['category_id' => $food->id, 'amount' => $money(90000)], ['category_id' => null, 'amount' => $money(50000)]]],
            ['month' => '2026-12', 'closed' => false, 'total' => $money(70000), 'from_savings' => $money(0), 'incomplete' => false,
                'rows' => [['category_id' => $food->id, 'amount' => $money(70000)]]],
        ],
    ])
        ->and(array_column($read('?to=2026-10')['months'], 'month'))->toBe(['2025-12', '2026-10'])
        ->and($read('?from=2026-11'))->toMatchArray(['from' => '2026-11', 'to' => '2027-10'])
        ->and($read('?from=2026-10&to=2026-10')['months'])->toBe([$all['months'][0]]);

    // A cost whose rate is not known yet counts as nothing, and the month says so.
    CostMonthLine::query()->whereHas('month', fn (Builder $month) => $month->where('month', '2026-12-01'))->update(['base_minor' => null]);
    expect($read('?from=2026-12&to=2026-12')['months'][0])->toMatchArray(['total' => $money(0), 'incomplete' => true, 'rows' => []]);
});

it('keeps the categories from a contributor', function (): void {
    $kim = User::factory()->inHousehold($this->household)->contributor()->create(['locale' => 'en']);

    $this->withHeaders(statBearer($kim, 'read'))->getJson('/api/v1/statistics/categories')->assertForbidden();
});

it('strips a NUL byte from a month', function (): void {
    statHousehold($this->household);

    $this->withHeaders(statBearer($this->sam, 'read'))
        ->getJson('/api/v1/statistics/changes?since=2026-08%00')
        ->assertOk();
});

it('refuses a query on a household-less user cleanly', function (): void {
    $loner = User::factory()->create(['name' => 'Loner']);

    $this->withHeaders(statBearer($loner, 'read'))->getJson('/api/v1/statistics/overview')->assertNotFound();
});

it('caps the items at 500 series and says so', function (): void {
    $lines = [];

    foreach (range(1, 505) as $number) {
        $lines[] = ['name' => 'Line '.$number, 'group' => 'Many', 'base' => $number];
    }

    statMonth($this->household, '2026-08', $lines);

    $response = $this->withHeaders(statBearer($this->sam, 'read'))->getJson('/api/v1/statistics/items')->assertOk();

    expect($response->json('data.items'))->toHaveCount(500)
        ->and($response->json('data.total_items'))->toBe(505)
        ->and($response->json('data.truncated'))->toBeTrue()
        // The largest first, so what is left out is the smallest.
        ->and($response->json('data.items.0.name'))->toBe('Line 505')
        ->and(array_column($response->json('data.items'), 'name'))->not->toContain('Line 1');
});

it('counts each persons own parts when their transfer was not frozen', function (): void {
    $kim = User::factory()->inHousehold($this->household)->create(['name' => 'Kim']);
    $month = CostMonth::factory()->for($this->household)->closed()
        ->participant(['calculated_minor' => 30000])
        ->participant(user: $kim)
        ->create(['month' => '2026-08-01', 'shared_total_minor' => 100000]);
    CostMonthLine::factory()->for($month, 'month')
        ->frozen('0.2500000000', 25000, $this->alex)
        ->frozen('0.1000000000', 10000, $kim)
        ->create(['planned_minor' => 100000, 'base_minor' => 100000]);

    // Alex at the frozen 300 kronor and Kim at Kim's own 100, not at the 350 of both.
    $this->withHeaders(statBearer($this->sam, 'read'))
        ->getJson('/api/v1/statistics/overview')
        ->assertOk()
        ->assertJsonPath('data.months.0.members.*.amount.minor', [60000, 30000, 10000])
        ->assertJsonPath('data.months.0.members.*.parts_unrounded.minor', [null, 25000, 10000]);
});
