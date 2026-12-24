<?php

declare(strict_types=1);

use App\Audit\Audit;
use App\Costs\ContributionKind;
use App\Costs\CostMonth;
use App\Costs\CostMonthLine;
use App\Costs\CostMonthLineShare;
use App\Costs\CostMonthMember;
use App\Costs\Exceptions\MonthCannotBePlanned;
use App\Costs\HouseholdParticipants;
use App\Costs\MonthParties;
use App\Costs\Participant;
use App\Households\Household;
use App\Households\MemberContribution;
use App\Households\MemberRole;
use App\Models\User;
use App\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

beforeEach(function (): void {
    $this->household = Household::factory()->create();
    $this->sam = User::factory()->inHousehold($this->household)->create(['name' => 'Sam']);
    $this->alex = User::factory()->inHousehold($this->household)->create(['name' => 'Alex']);
    $this->household->update(['payer_id' => $this->sam->id]);
});

function contributes(User $user, ContributionKind $kind, string $from, ?int $minor = null): MemberContribution
{
    return MemberContribution::factory()->create(['user_id' => $user->id, 'kind' => $kind, 'amount_minor' => $minor, 'valid_from' => $from]);
}

/**
 * @return list<array{int, ContributionKind, int|null}>
 */
function taking(MonthParties $parties): array
{
    return array_map(fn (Participant $participant): array => [$participant->userId, $participant->kind, $participant->fixed?->minor], $parties->participants);
}

it('takes the payer and every member on a share', function (): void {
    $kim = User::factory()->inHousehold($this->household)->create();
    $robin = User::factory()->inHousehold($this->household)->notContributing()->create();
    contributes($robin, ContributionKind::Fixed, '2026-01-01', 180000);

    $parties = HouseholdParticipants::for($this->household)->inMonth(CarbonImmutable::parse('2027-01-01'));

    expect($parties->payer->id)->toBe($this->sam->id)
        ->and(taking($parties))->toBe([
            [$this->alex->id, ContributionKind::Share, null],
            [$kim->id, ContributionKind::Share, null],
            [$robin->id, ContributionKind::Fixed, 180000],
        ])
        ->and($parties->participants[2]->fixed)->toEqual(Money::of(180000, 'SEK'))
        ->and($parties->sharers()->pluck('id')->all())->toBe([$this->sam->id, $this->alex->id, $kim->id]);
});

it('takes another payer when one is named', function (): void {
    $parties = HouseholdParticipants::for($this->household)->inMonth(CarbonImmutable::parse('2027-01-01'), $this->alex);

    expect($parties->payer->id)->toBe($this->alex->id)
        ->and(taking($parties))->toBe([[$this->sam->id, ContributionKind::Share, null]])
        ->and($parties->sharers()->pluck('id')->all())->toBe([$this->sam->id, $this->alex->id])
        ->and($parties->partner->id)->toBe($this->sam->id);
});

it('refuses a household without a payer among its members', function (): void {
    $this->household->update(['payer_id' => null]);

    HouseholdParticipants::for($this->household)->inMonth(CarbonImmutable::parse('2027-01-01'));
})->throws(MonthCannotBePlanned::class);

it('uses the contribution in force on the first of the month', function (): void {
    contributes($this->alex, ContributionKind::Fixed, '2027-02-01', 150000);
    contributes($this->alex, ContributionKind::None, '2027-04-01');
    $participants = HouseholdParticipants::for($this->household);

    // A date inside a month means that month.
    expect(taking($participants->inMonth(CarbonImmutable::parse('2027-01-31'))))->toBe([[$this->alex->id, ContributionKind::Share, null]])
        ->and(taking($participants->inMonth(CarbonImmutable::parse('2027-02-01'))))->toBe([[$this->alex->id, ContributionKind::Fixed, 150000]])
        ->and(taking($participants->inMonth(CarbonImmutable::parse('2027-03-15'))))->toBe([[$this->alex->id, ContributionKind::Fixed, 150000]])
        ->and(taking($participants->inMonth(CarbonImmutable::parse('2027-04-01'))))->toBe([]);
});

it('ignores the payers own contribution', function (): void {
    contributes($this->sam, ContributionKind::Fixed, '2026-01-01', 180000);

    $parties = HouseholdParticipants::for($this->household)->inMonth(CarbonImmutable::parse('2027-01-01'));

    expect(taking($parties))->toBe([[$this->alex->id, ContributionKind::Share, null]])
        ->and($parties->sharers()->pluck('id')->all())->toBe([$this->sam->id, $this->alex->id]);
});

it('leaves out a member without a contribution or with none', function (): void {
    // Kim has no contribution at all, Robin has stopped, and Alex has not started yet in 1999.
    User::factory()->create(['household_id' => $this->household->id]);
    User::factory()->inHousehold($this->household)->notContributing()->create();
    $participants = HouseholdParticipants::for($this->household);

    expect(taking($participants->inMonth(CarbonImmutable::parse('2027-01-01'))))->toBe([[$this->alex->id, ContributionKind::Share, null]])
        ->and(taking($participants->inMonth(CarbonImmutable::parse('1999-12-01'))))->toBe([]);
});

it('has no partner to name when not exactly one other person takes part', function (): void {
    User::factory()->inHousehold($this->household)->create();

    $parties = HouseholdParticipants::for($this->household)->inMonth(CarbonImmutable::parse('2027-01-01'));

    expect(fn (): string => $parties->partner->name)->toThrow(MonthCannotBePlanned::class);
});

it('costs the same two queries for one month and for twenty four', function (int $months): void {
    DB::enableQueryLog();

    $participants = HouseholdParticipants::for($this->household);

    foreach (range(0, $months - 1) as $offset) {
        $participants->inMonth(CarbonImmutable::parse('2027-01-01')->addMonths($offset))->sharers();
    }

    expect(DB::getQueryLog())->toHaveCount(2);
})->with([1, 24]);

it('refuses a fixed contribution without an amount in the database', function (): void {
    contributes($this->alex, ContributionKind::Fixed, '2027-01-01');
})->throws(QueryException::class, 'member_contributions_amount_only_when_fixed');

it('refuses other impossible contributions in the database', function (array $values, string $constraint): void {
    expect(fn (): bool => DB::table('member_contributions')->insert([
        'user_id' => $this->alex->id, 'kind' => 'fixed', 'amount_minor' => 100, 'currency' => 'SEK', 'valid_from' => '2027-01-01', ...$values,
    ]))->toThrow(QueryException::class, $constraint);
})->with([
    'an amount on a share' => [['kind' => 'share'], 'member_contributions_amount_only_when_fixed'],
    'an amount of zero' => [['amount_minor' => 0], 'member_contributions_amount_positive'],
    'a start inside a month' => [['valid_from' => '2027-01-02'], 'member_contributions_valid_from_first_of_month'],
    'an unknown kind' => [['kind' => 'other', 'amount_minor' => null], 'member_contributions_kind_known'],
    'a second one from the same month' => [['valid_from' => '2000-01-01'], 'member_contributions_user_id_valid_from_unique'],
]);

it('audits a contribution in the members household', function (): void {
    $contribution = contributes($this->alex, ContributionKind::Fixed, '2027-01-01', 150000);

    $audit = Audit::query()->where('auditable_type', 'member_contribution')->where('auditable_id', $contribution->id)->sole();

    expect($audit->household_id)->toBe($this->household->id)
        ->and($audit->new_values)->toMatchArray(['kind' => 'fixed', 'amount_minor' => 150000, 'valid_from' => '2027-01-01'])
        ->and($this->alex->contributions()->count())->toBe(2);
});

it('makes a member a manager who is active, unless told otherwise', function (): void {
    $kim = User::factory()->inHousehold($this->household)->contributor()->deactivated()->create();

    expect($this->sam->role)->toBe(MemberRole::Manager)
        ->and($this->sam->isManager())->toBeTrue()
        ->and($this->sam->isActive())->toBeTrue()
        ->and($this->sam->fresh()->isManager())->toBeTrue()
        ->and($kim->fresh()->isManager())->toBeFalse()
        ->and($kim->fresh()->isActive())->toBeFalse()
        ->and($kim->contributions()->sole()->kind)->toBe(ContributionKind::None);
});

it('keeps the role and the two dates of an account out of mass assignment', function (): void {
    $user = new User(['role' => 'contributor', 'deactivated_at' => now(), 'sessions_revoked_at' => now()]);

    expect($user->role)->toBe(MemberRole::Manager)
        ->and($user->deactivated_at)->toBeNull()
        ->and($user->sessions_revoked_at)->toBeNull();
});

it('refuses an unknown role in the database', function (): void {
    DB::table('users')->where('id', $this->alex->id)->update(['role' => 'owner']);
})->throws(QueryException::class, 'users_role_known');

it('keeps the people of a stored month by user id, audited, each as a participant', function (): void {
    $month = CostMonth::factory()->for($this->household)->create();
    $kim = User::factory()->inHousehold($this->household)->create();
    $fixed = CostMonthMember::factory()->create(['cost_month_id' => $month->id, 'user_id' => $kim->id, 'kind' => ContributionKind::Fixed, 'fixed_minor' => 180000]);
    CostMonthMember::factory()->create([
        'cost_month_id' => $month->id, 'user_id' => $this->alex->id, 'calculated_minor' => 700000,
        'override_minor' => 650000, 'override_reason' => 'Rounded', 'received_at' => '2026-12-24 10:00:00',
    ]);

    [$alex, $other] = $month->participants()->get()->map(fn (CostMonthMember $member): Participant => $member->toParticipant('SEK'))->all();

    expect($alex)->toEqual(new Participant(
        $this->alex->id,
        ContributionKind::Share,
        null,
        Money::of(650000, 'SEK'),
        'Rounded',
        $alex->receivedAt,
        Money::of(700000, 'SEK'),
    ))
        ->and($alex->receivedAt?->format('Y-m-d H:i'))->toBe('2026-12-24 10:00')
        ->and($other)->toEqual(new Participant($kim->id, ContributionKind::Fixed, Money::of(180000, 'SEK')))
        ->and(Audit::query()->where('auditable_type', 'cost_month_member')->where('auditable_id', $fixed->id)->sole()->household_id)->toBe($this->household->id);
});

it('refuses impossible people of a month in the database', function (array $values, string $constraint): void {
    $month = CostMonth::factory()->for($this->household)->create();
    CostMonthMember::factory()->create(['cost_month_id' => $month->id, 'user_id' => $this->alex->id]);

    expect(fn (): bool => DB::table('cost_month_members')->insert([
        'cost_month_id' => $month->id, 'user_id' => $this->sam->id, 'kind' => 'share', ...array_map(fn (mixed $value): mixed => $value === 'alex' ? $this->alex->id : $value, $values),
    ]))->toThrow(QueryException::class, $constraint);
})->with([
    'the kind none' => [['kind' => 'none'], 'cost_month_members_kind_known'],
    'a fixed one without its amount' => [['kind' => 'fixed'], 'cost_month_members_fixed_only_when_fixed'],
    'a share with a fixed amount' => [['fixed_minor' => 100], 'cost_month_members_fixed_only_when_fixed'],
    'an override without a reason' => [['override_minor' => 100], 'cost_month_members_override_with_reason'],
    'a negative override' => [['override_minor' => -1, 'override_reason' => 'x'], 'cost_month_members_override_not_negative'],
    'the same person twice' => [['user_id' => 'alex'], 'cost_month_members_cost_month_id_user_id_unique'],
]);

it('keeps one share per person on a line, outside the audit trail', function (): void {
    $month = CostMonth::factory()->for($this->household)->create();
    $line = CostMonthLine::factory()->create(['cost_month_id' => $month->id]);
    $audits = Audit::query()->count();

    $line->shares()->create(['user_id' => $this->alex->id, 'ratio' => '0.3333333333', 'part_minor' => 100]);

    expect($line->shares()->sole()->ratio)->toBe('0.3333333333')
        ->and($line->shares()->sole()->part_minor)->toBe(100)
        ->and(Audit::query()->count())->toBe($audits)
        ->and(fn (): CostMonthLineShare => $line->shares()->create(['user_id' => $this->alex->id, 'ratio' => '0.5', 'part_minor' => 1]))
        ->toThrow(QueryException::class, 'cost_month_line_shares_cost_month_line_id_user_id_unique');
});
