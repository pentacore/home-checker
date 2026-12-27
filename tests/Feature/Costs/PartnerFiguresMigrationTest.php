<?php

declare(strict_types=1);

use App\Costs\CostMonth;
use App\Costs\Exceptions\MonthCannotBePlanned;
use App\Costs\MonthOpener;
use App\Households\Household;
use App\Households\MemberIncome;
use App\Models\User;
use App\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

beforeEach(function (): void {
    $this->travelTo('2026-12-17 10:00:00');
    // The rows of a test are not committed, so the later key to a category would wait for its check and hold the table.
    DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
    $this->migration = require database_path('migrations/2026_12_24_110000_move_partner_figures_to_month_members.php');
    expect($this->migration)->toBeInstanceOf(Migration::class);

    $this->household = Household::factory()->create(['name' => 'Home']);
    // As 1.2.0 left them: members without a contribution.
    $this->sam = User::factory()->create(['household_id' => $this->household->id, 'name' => 'Sam', 'locale' => 'en']);
    $this->alex = User::factory()->create(['household_id' => $this->household->id, 'name' => 'Alex']);
    $this->household->update(['payer_id' => $this->sam->id]);

    $this->migration->down();
});

/**
 * Another household as 1.2.0 stored it; the factory writes the new columns.
 */
function householdOf120(): int
{
    return DB::table('households')->insertGetId(['name' => 'Other', 'base_currency' => 'SEK', 'partner_rounding_minor' => 10000]);
}

/**
 * A month as 1.2.0 stored it, each line as its base amount, savings, ratio and frozen part.
 *
 * @param  list<array{int|null, int, string|null, int|null}>  $lines
 * @param  array<string, mixed>  $values
 */
function monthOf120(string $month, array $lines, array $values = []): int
{
    $test = test();
    $id = DB::table('cost_months')->insertGetId([
        'household_id' => $test->household->id, 'month' => $month.'-01', 'status' => 'open', 'payer_id' => $test->sam->id, 'partner_id' => $test->alex->id,
        'opened_at' => $month.'-01 02:30:00', 'created_at' => $month.'-01 02:30:00', 'updated_at' => $month.'-01 02:30:00', ...$values,
    ]);

    foreach ($lines as $position => [$base, $savings, $ratio, $part]) {
        DB::table('cost_month_lines')->insert([
            'cost_month_id' => $id, 'source' => 'manual', 'item_name' => 'Line '.$position, 'group_name' => 'Boende', 'split_rule' => 'income_share', 'currency' => 'SEK',
            'planned_minor' => $base ?? 100, 'occurred_on' => $month.'-01', 'base_minor' => $base, 'from_savings_minor' => $savings, 'partner_ratio' => $ratio, 'partner_part_minor' => $part, 'sort_order' => $position,
        ]);
    }

    return $id;
}

/**
 * @return array<string, mixed>
 */
function closedBy120(int $shared, int $transfer): array
{
    return ['status' => 'closed', 'closed_at' => '2026-12-01 09:00:00', 'closed_by' => test()->sam->id, 'shared_total_minor' => $shared, 'calculated_transfer_minor' => $transfer];
}

/**
 * @return list<array{int, string}> The members of the household with the month their contribution starts.
 */
function startsOfContributions(int $householdId): array
{
    $contributions = DB::table('member_contributions as c')->join('users as u', 'u.id', '=', 'c.user_id')
        ->where('u.household_id', $householdId)->orderBy('u.id')->orderBy('c.valid_from')
        ->get(['u.id', 'c.kind', 'c.amount_minor', 'c.currency', 'c.valid_from']);

    foreach ($contributions as $contribution) {
        expect([$contribution->kind, $contribution->amount_minor, $contribution->currency])->toBe(['share', null, 'SEK']);
    }

    return $contributions->map(fn (object $row): array => [$row->id, $row->valid_from])->all();
}

it('moves open, closed, overridden and received months without changing a figure', function (): void {
    $closed = monthOf120('2026-09', [[784550, 0, '0.4052287582', 317922], [39900, 10000, '0.5000000000', 14950]], closedBy120(814450, 340000));
    $overridden = monthOf120('2026-10', [[784550, 0, '0.4052287582', 317922]], [
        ...closedBy120(784550, 320000), 'transfer_override_minor' => 305000, 'transfer_override_reason' => 'Agreed', 'transfer_received_at' => '2026-10-28 08:15:00',
    ]);
    $received = monthOf120('2026-11', [[784550, 0, null, null], [null, 0, null, null]], ['transfer_received_at' => '2026-11-28 08:15:00']);
    $open = monthOf120('2026-12', [[784550, 0, null, null]], ['transfer_override_minor' => 0, 'transfer_override_reason' => 'Nothing this month']);
    $months = DB::table('cost_months')->orderBy('id')->get()->all();
    $lines = DB::table('cost_month_lines')->orderBy('id')->get()->all();
    // By month: the ids of the new rows need not follow the order of the months.
    $instants = fn (string $table, string $monthId, string $column): array => DB::table($table)->whereNotNull($column)->orderBy($monthId)->selectRaw(sprintf('%s as month_id, extract(epoch from %s) as at', $monthId, $column))->pluck('at', 'month_id')->all();
    $receivedAt = $instants('cost_months', 'id', 'transfer_received_at');

    $this->migration->up();

    $people = DB::table('cost_month_members')->orderBy('cost_month_id')->get();

    expect($people->map(fn (object $row): array => [$row->cost_month_id, $row->user_id, $row->kind, $row->fixed_minor, $row->calculated_minor, $row->override_minor, $row->override_reason, $row->received_at !== null])->all())->toBe([
        [$closed, $this->alex->id, 'share', null, 340000, null, null, false],
        [$overridden, $this->alex->id, 'share', null, 320000, 305000, 'Agreed', true],
        [$received, $this->alex->id, 'share', null, null, null, null, true],
        [$open, $this->alex->id, 'share', null, null, 0, 'Nothing this month', false],
    ])
        ->and($instants('cost_month_members', 'cost_month_id', 'received_at'))->toBe($receivedAt)
        ->and(DB::table('cost_month_line_shares as s')->join('cost_month_lines as l', 'l.id', '=', 's.cost_month_line_id')->orderBy('l.id')->get(['l.cost_month_id', 's.user_id', 's.ratio', 's.part_minor'])->map(fn (object $row): array => array_values((array) $row))->all())->toBe([
            [$closed, $this->alex->id, '0.4052287582', 317922],
            [$closed, $this->alex->id, '0.5000000000', 14950],
            [$overridden, $this->alex->id, '0.4052287582', 317922],
        ])
        ->and(DB::table('cost_months')->orderBy('id')->pluck('shared_total_minor')->all())->toBe([814450, 784550, null, null])
        ->and(DB::table('households')->where('id', $this->household->id)->value('transfer_rounding_minor'))->toBe(10000)
        ->and(array_intersect(['partner_id', 'calculated_transfer_minor', 'transfer_override_minor', 'transfer_override_reason', 'transfer_received_at'], Schema::getColumnListing('cost_months')))->toBe([])
        ->and(array_intersect(['partner_ratio', 'partner_part_minor'], Schema::getColumnListing('cost_month_lines')))->toBe([]);

    // Down gives the old rows back, and going up once more gives the same people and no second contribution.
    $this->migration->down();

    expect(DB::table('cost_months')->orderBy('id')->get()->all())->toEqual($months)
        ->and(DB::table('cost_month_lines')->orderBy('id')->get()->all())->toEqual($lines)
        ->and(DB::table('cost_month_members')->count() + DB::table('cost_month_line_shares')->count())->toBe(0);

    $this->migration->up();

    expect(DB::table('cost_month_members')->orderBy('cost_month_id')->get()->map(fn (object $row): array => array_diff_key((array) $row, ['id' => true]))->all())
        ->toBe($people->map(fn (object $row): array => array_diff_key((array) $row, ['id' => true]))->all())
        ->and(DB::table('member_contributions')->count())->toBe(2);
});

it('stops and changes nothing when a figure differs', function (Closure $break, string $message): void {
    monthOf120('2026-10', [[784550, 0, '0.4052287582', 317922]], closedBy120(784550, 320000));
    $month = monthOf120('2026-11', [[784550, 0, '0.4052287582', 317922], [20000, 5000, '0.5000000000', 7500]], closedBy120(799550, 330000));
    $break($month);
    $months = DB::table('cost_months')->orderBy('id')->get()->all();

    // The migrator runs a migration in a transaction; this savepoint stands for it.
    expect(fn () => DB::transaction(fn () => $this->migration->up()))->toThrow(RuntimeException::class, $message);

    expect(DB::table('cost_months')->orderBy('id')->get()->all())->toEqual($months)
        ->and(DB::table('cost_month_lines')->sum('partner_part_minor'))->toEqual(317922 * 2 + 7500)
        ->and(DB::table('member_contributions')->count())->toBe(0)
        ->and(Schema::hasColumn('households', 'partner_rounding_minor'))->toBeTrue();
})->with([
    'the shared total' => [
        fn (int $month) => DB::table('cost_months')->where('id', $month)->update(['shared_total_minor' => 799551]),
        'the shared total of the closed month 2026-11 in household',
    ],
    'the shared total, with both figures' => [
        fn (int $month) => DB::table('cost_months')->where('id', $month)->update(['shared_total_minor' => 799551]),
        'is 799550 minor units after the move and was 799551 before it',
    ],
    'a shared total without a transfer' => [
        fn (int $month) => DB::table('cost_months')->where('id', $month)->update(['calculated_transfer_minor' => null]),
        'the closed month 2026-11 in household',
    ],
    'a shared total without a transfer, with both figures' => [
        fn (int $month) => DB::table('cost_months')->where('id', $month)->update(['calculated_transfer_minor' => null]),
        'has a shared total of 799550 minor units and a calculated transfer of none',
    ],
    'a transfer without a shared total' => [
        fn (int $month) => DB::table('cost_months')->where('id', $month)->update(['shared_total_minor' => null]),
        'has a shared total of none and a calculated transfer of 330000 minor units',
    ],
    'the transfer' => [
        fn (int $month) => DB::table('cost_month_members')->insert(['cost_month_id' => $month, 'user_id' => test()->sam->id, 'kind' => 'share', 'calculated_minor' => 1]),
        'is 330001 minor units after the move and was 330000 before it',
    ],
    'the line parts' => [
        fn (int $month) => DB::table('cost_month_line_shares')->insert(['cost_month_line_id' => DB::table('cost_month_lines')->where('cost_month_id', $month)->min('id'), 'user_id' => test()->sam->id, 'ratio' => '0.1', 'part_minor' => 1]),
        'is 325423 minor units after the move and was 325422 before it',
    ],
]);

it('starts contributions at the first month there is, whatever months and incomes are stored', function (): void {
    monthOf120('2026-10', []);
    MemberIncome::factory()->for($this->alex)->create(['amount' => Money::of(2480000, 'SEK'), 'valid_from' => '2026-08-25']);

    $this->migration->up();

    expect(startsOfContributions($this->household->id))->toBe([[$this->sam->id, '1000-01-01'], [$this->alex->id, '1000-01-01']]);
});

it('refuses a month from before the first income of a migrated household and stores nothing', function (string $month): void {
    MemberIncome::factory()->for($this->sam)->create(['amount' => Money::of(3640000, 'SEK'), 'valid_from' => '2026-08-01']);
    MemberIncome::factory()->for($this->alex)->create(['amount' => Money::of(2480000, 'SEK'), 'valid_from' => '2026-08-01']);
    monthOf120('2026-09', []);
    $this->migration->up();
    $household = Household::query()->findOrFail($this->household->id);

    expect(fn (): CostMonth => resolve(MonthOpener::class)->open($household, CarbonImmutable::parse($month.'-01')))
        ->toThrow(MonthCannotBePlanned::class, 'has no income in force for '.$month);

    $this->withHeaders(['Authorization' => 'Bearer '.$this->sam->createToken('t', ['create'])->plainTextToken])
        ->postJson('/api/v1/months', ['month' => $month])
        ->assertUnprocessable()
        ->assertJsonPath('message', 'Sam has no income in force for '.$month.'. Add an income that starts on or before that month.');

    expect(DB::table('cost_months')->pluck('month')->all())->toBe(['2026-09-01']);
})->with([
    'just before the first income' => '2026-07',
    'long before' => '1999-12',
    // MonthKey::PATTERN takes no earlier one.
    'the first month there is' => '1000-01',
]);

it('shows a migrated closed month through the API with the figures it closed with', function (): void {
    MemberIncome::factory()->for($this->sam)->create(['amount' => Money::of(3640000, 'SEK'), 'valid_from' => '2026-08-01']);
    MemberIncome::factory()->for($this->alex)->create(['amount' => Money::of(2480000, 'SEK'), 'valid_from' => '2026-08-01']);
    // Closed at a step of 10 kronor; at today's step of 500 the same parts would give 3 500 kronor. One line has no frozen part.
    monthOf120('2026-11', [[784550, 0, '0.4052287582', 317922], [49900, 10000, null, null]], closedBy120(824450, 335000));
    DB::table('households')->where('id', $this->household->id)->update(['partner_rounding_minor' => 50000]);

    $this->migration->up();

    $this->withHeaders(['Authorization' => 'Bearer '.$this->sam->createToken('t', ['read'])->plainTextToken])
        ->getJson('/api/v1/months/2026-11')
        ->assertOk()
        ->assertJsonPath('data.status', 'closed')
        ->assertJsonPath('data.transfers.0.member_id', $this->alex->id)
        ->assertJsonPath('data.totals.shared.minor', 824450)
        ->assertJsonPath('data.transfers.0.calculated.minor', 335000)
        ->assertJsonPath('data.transfers.0.effective.minor', 335000)
        ->assertJsonPath('data.totals.payer_remainder.minor', 489450)
        ->assertJsonPath('data.lines.0.shares.1.part.minor', 317922)
        // 399 kronor at the income share of 40,52287582 %, as a line without a frozen part was shown before.
        ->assertJsonPath('data.lines.1.shares.1.part.minor', 16169)
        ->assertJsonPath('data.transfers.0.parts.minor', 334091);
});

it('keeps the contributions a member already has', function (): void {
    monthOf120('2026-10', []);
    DB::table('member_contributions')->insert(['user_id' => $this->alex->id, 'kind' => 'share', 'currency' => 'SEK', 'valid_from' => '2026-11-01']);

    $this->migration->up();

    expect(startsOfContributions($this->household->id))->toBe([[$this->sam->id, '1000-01-01'], [$this->alex->id, '2026-11-01']]);
});

it('handles a household with one member and no months', function (): void {
    $alone = householdOf120();
    $kim = User::factory()->create(['household_id' => $alone]);
    $loner = User::factory()->create(['household_id' => null]);

    $this->migration->up();

    expect(startsOfContributions($alone))->toBe([[$kim->id, '1000-01-01']])
        ->and(DB::table('member_contributions')->where('user_id', $loner->id)->count())->toBe(0)
        ->and(DB::table('cost_month_members')->count())->toBe(0);
});

it('does not round old transfers again after the rounding step was changed', function (): void {
    // Closed at a step of 100 kronor; the household counts in steps of 500 now.
    $month = monthOf120('2026-11', [[784550, 0, '0.4052287582', 317922]], closedBy120(784550, 320000));
    DB::table('households')->where('id', $this->household->id)->update(['partner_rounding_minor' => 50000]);

    $this->migration->up();

    expect(DB::table('cost_month_members')->where('cost_month_id', $month)->value('calculated_minor'))->toBe(320000)
        ->and(DB::table('households')->where('id', $this->household->id)->value('transfer_rounding_minor'))->toBe(50000);
});

it('leaves a closed month without frozen figures as it is', function (): void {
    $month = monthOf120('2026-11', [[784550, 0, null, null]], ['status' => 'closed', 'closed_at' => '2026-12-01 09:00:00']);

    $this->migration->up();

    expect(DB::table('cost_month_members')->where('cost_month_id', $month)->value('calculated_minor'))->toBeNull()
        ->and(DB::table('cost_month_line_shares')->count())->toBe(0);
});

it('does not go back while a month has other people than one on a share', function (Closure $change): void {
    $month = monthOf120('2026-11', []);
    $this->migration->up();
    $change($month);

    expect(fn () => DB::transaction(fn () => $this->migration->down()))->toThrow(RuntimeException::class, 'The month 2026-11');

    expect(Schema::hasColumn('cost_months', 'partner_id'))->toBeFalse();
})->with([
    'nobody' => [fn (int $month) => DB::table('cost_month_members')->where('cost_month_id', $month)->delete()],
    'two people' => [fn (int $month) => DB::table('cost_month_members')->insert(['cost_month_id' => $month, 'user_id' => test()->sam->id, 'kind' => 'share'])],
    'a fixed amount' => [fn (int $month) => DB::table('cost_month_members')->where('cost_month_id', $month)->update(['kind' => 'fixed', 'fixed_minor' => 100])],
]);
