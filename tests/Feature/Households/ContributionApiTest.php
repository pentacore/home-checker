<?php

declare(strict_types=1);

use App\Audit\Audit;
use App\Costs\ContributionKind;
use App\Costs\CostGroup;
use App\Costs\CostItem;
use App\Costs\CostItemVersion;
use App\Costs\CostMonth;
use App\Costs\CostMonthMember;
use App\Costs\MemberTransfer;
use App\Costs\MonthCloser;
use App\Costs\MonthOpener;
use App\Costs\SplitRule;
use App\Costs\StoredMonthView;
use App\Households\ContributionEditor;
use App\Households\Exceptions\ContributionRefused;
use App\Households\Household;
use App\Households\MemberContribution;
use App\Households\MemberIncome;
use App\Households\PayerChanger;
use App\Models\User;
use App\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

beforeEach(function (): void {
    $this->travelTo('2026-12-17 10:00:00');

    $this->household = Household::factory()->create(['name' => 'Home', 'transfer_rounding_minor' => 100]);
    $this->sam = User::factory()->inHousehold($this->household)->create(['name' => 'Sam', 'locale' => 'en']);
    $this->alex = User::factory()->inHousehold($this->household)->create(['name' => 'Alex', 'locale' => 'sv']);
    $this->kim = User::factory()->inHousehold($this->household)->notContributing()->create(['name' => 'Kim', 'locale' => 'en']);
    $this->household->update(['payer_id' => $this->sam->id]);
    MemberIncome::factory()->for($this->sam)->create(['amount' => Money::of(3000000, 'SEK'), 'valid_from' => '2026-08-01']);
    MemberIncome::factory()->for($this->alex)->create(['amount' => Money::of(1000000, 'SEK'), 'valid_from' => '2026-08-01']);

    $group = CostGroup::factory()->for($this->household)->create(['name' => 'Boende']);
    $this->rent = CostItem::factory()->for($this->household)->for($group, 'group')->create(['name' => 'Avgift']);
    CostItemVersion::factory()->for($this->rent, 'item')->create(['amount_minor' => 800000, 'split_rule' => SplitRule::IncomeShare, 'valid_from' => '2026-08-01']);
});

/**
 * @return array<string, string>
 */
function contributionBearer(User $user, string ...$abilities): array
{
    // The test app is reused between requests; forget the user the last token resolved to.
    resolve('auth')->forgetGuards();

    return ['Authorization' => 'Bearer '.$user->createToken('t', array_values($abilities))->plainTextToken];
}

function putContribution(mixed $test, User $member, string $month, array $body, ?User $by = null)
{
    return $test->withHeaders(contributionBearer($by ?? $test->sam, 'update'))->putJson('/api/v1/members/'.$member->id.'/contributions/'.$month, $body);
}

function deleteContribution(mixed $test, User $member, string $month)
{
    return $test->withHeaders(contributionBearer($test->sam, 'delete'))->deleteJson('/api/v1/members/'.$member->id.'/contributions/'.$month);
}

function contributionMonth(Household $household, string $month): CostMonth
{
    return resolve(MonthOpener::class)->open($household->fresh(), CarbonImmutable::parse($month.'-01'));
}

/**
 * The people of a stored month as they are now, by name.
 *
 * @return array<string, array{string, int|null}>
 */
function peopleOf(CostMonth $month): array
{
    return $month->participants()->with('user')->get()
        ->mapWithKeys(fn (CostMonthMember $person): array => [$person->user->name => [$person->kind->value, $person->fixed_minor]])
        ->all();
}

/**
 * A member's contributions as `start => kind`, the earliest first.
 *
 * @return array<string, string>
 */
function contributionsOf(User $member): array
{
    return $member->contributions()->orderBy('valid_from')->get()
        ->mapWithKeys(fn (MemberContribution $version): array => [$version->valid_from->toDateString() => $version->kind->value])
        ->all();
}

/**
 * Runs a request that is refused, and checks that it left nothing in the history.
 *
 * @template T
 *
 * @param  Closure(): T  $request
 * @return T
 */
function refusedContribution(Closure $request): mixed
{
    $audits = Audit::query()->count();
    $response = $request();

    expect(Audit::query()->count())->toBe($audits);

    return $response;
}

it('lists the contributions of a member, the latest first', function (): void {
    MemberContribution::factory()->for($this->alex)->create(['kind' => ContributionKind::Fixed, 'amount_minor' => 150000, 'valid_from' => '2027-01-01']);
    $this->alex->contributions()->where('valid_from', '2000-01-01')->sole()->update(['valid_from' => '1000-01-01']);

    $this->withHeaders(contributionBearer($this->sam, 'read'))
        ->getJson('/api/v1/members/'.$this->alex->id.'/contributions')
        ->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('data.0.kind', 'fixed')
        ->assertJsonPath('data.0.amount', ['minor' => 150000, 'currency' => 'SEK'])
        ->assertJsonPath('data.0.valid_from', '2027-01-01')
        ->assertJsonPath('data.1.kind', 'share')
        ->assertJsonPath('data.1.amount', null)
        ->assertJsonPath('data.1.valid_from', '1000-01-01');
});

it('adds a fixed contribution and replans the open months from then', function (): void {
    $october = contributionMonth($this->household, '2026-10');
    $november = contributionMonth($this->household, '2026-11');
    $december = contributionMonth($this->household, '2026-12');

    putContribution($this, $this->kim, '2026-11', ['kind' => 'fixed', 'amount_minor' => 150000])
        ->assertCreated()
        ->assertJsonPath('data.kind', 'fixed')
        ->assertJsonPath('data.amount', ['minor' => 150000, 'currency' => 'SEK'])
        ->assertJsonPath('data.valid_from', '2026-11-01');

    expect(peopleOf($october))->toBe(['Alex' => ['share', null]])
        ->and(peopleOf($november))->toBe(['Alex' => ['share', null], 'Kim' => ['fixed', 150000]])
        ->and(peopleOf($december))->toBe(['Alex' => ['share', null], 'Kim' => ['fixed', 150000]]);

    // Alex has a quarter of 8 000 kronor, less a quarter of Kim's 1 500.
    $this->withHeaders(contributionBearer($this->sam, 'read'))->getJson('/api/v1/months/2026-12')
        ->assertOk()
        ->assertJsonPath('data.transfers.0.effective.minor', 162500)
        ->assertJsonPath('data.transfers.1.effective.minor', 150000)
        ->assertJsonPath('data.totals.payer_remainder.minor', 487500);

    // The history has both the rule and the person who joined each month.
    expect(Audit::query()->where('auditable_type', 'member_contribution')->sole()->event)->toBe('created')
        ->and(Audit::query()->where('auditable_type', 'cost_month_member')->where('event', 'created')->whereJsonContains('new_values->user_id', $this->kim->id)->count())->toBe(2);
});

it('replaces the contribution of the same month', function (): void {
    $december = contributionMonth($this->household, '2026-12');
    putContribution($this, $this->kim, '2026-12', ['kind' => 'fixed', 'amount_minor' => 150000])->assertCreated();
    $december->participants()->where('user_id', $this->kim->id)->sole()->update(['override_minor' => 140000, 'override_reason' => 'Agreed']);

    putContribution($this, $this->kim, '2026-12', ['kind' => 'fixed', 'amount_minor' => 200000])
        ->assertOk()
        ->assertJsonPath('data.amount.minor', 200000);

    $person = $december->participants()->where('user_id', $this->kim->id)->sole();

    expect(contributionsOf($this->kim))->toBe(['2000-01-01' => 'none', '2026-12-01' => 'fixed'])
        ->and($person->fixed_minor)->toBe(200000)
        ->and($person->override_minor)->toBe(140000)
        ->and($person->override_reason)->toBe('Agreed');

    // Another kind takes the amount away, keeps the override, and `none` takes the person out of the month.
    putContribution($this, $this->kim, '2026-12', ['kind' => 'share', 'income_minor' => 2000000])->assertOk()->assertJsonPath('data.amount', null);

    expect($person->fresh()->only(['kind', 'fixed_minor', 'override_minor']))->toBe(['kind' => ContributionKind::Share, 'fixed_minor' => null, 'override_minor' => 140000]);

    putContribution($this, $this->kim, '2026-12', ['kind' => 'none'])->assertOk();

    expect(peopleOf($december))->toBe(['Alex' => ['share', null]]);
});

it('leaves a later version in force from its own month', function (): void {
    $november = contributionMonth($this->household, '2026-11');
    $december = contributionMonth($this->household, '2026-12');
    putContribution($this, $this->kim, '2026-12', ['kind' => 'fixed', 'amount_minor' => 200000])->assertCreated();
    putContribution($this, $this->kim, '2026-11', ['kind' => 'fixed', 'amount_minor' => 100000])->assertCreated();

    expect(peopleOf($november)['Kim'])->toBe(['fixed', 100000])
        ->and(peopleOf($december)['Kim'])->toBe(['fixed', 200000]);
});

it('refuses a start in or before the latest closed month', function (string $month): void {
    $october = contributionMonth($this->household, '2026-10');
    resolve(MonthCloser::class)->close(contributionMonth($this->household, '2026-11'), $this->sam);

    refusedContribution(fn () => putContribution($this, $this->kim, $month, ['kind' => 'fixed', 'amount_minor' => 150000]))
        ->assertConflict()
        ->assertJsonPath('message', 'A contribution can only change from a month after the latest closed one. Reopen the closed month first, or choose a later month.');

    expect(contributionsOf($this->kim))->toBe(['2000-01-01' => 'none'])
        ->and(peopleOf($october))->toBe(['Alex' => ['share', null]]);

    putContribution($this, $this->kim, '2026-12', ['kind' => 'fixed', 'amount_minor' => 150000])->assertCreated();
})->with(['the closed month' => '2026-11', 'an open month before it' => '2026-10', 'the first month there is' => '1000-01']);

it('asks for an income for a share, and takes it with the contribution', function (): void {
    $december = contributionMonth($this->household, '2026-12');

    refusedContribution(fn () => putContribution($this, $this->kim, '2026-12', ['kind' => 'share']))
        ->assertUnprocessable()
        ->assertJsonPath('message', 'Kim has no income in force for 2026-12. Add an income that starts on or before that month.');

    expect(contributionsOf($this->kim))->toBe(['2000-01-01' => 'none']);

    putContribution($this, $this->kim, '2026-12', ['kind' => 'share', 'income_minor' => 1000000])->assertCreated();

    $income = $this->kim->incomes()->sole();

    expect($income->amount->minor)->toBe(1000000)
        ->and($income->amount->currency)->toBe('SEK')
        ->and($income->valid_from->toDateString())->toBe('2026-12-01')
        ->and(peopleOf($december))->toBe(['Alex' => ['share', null], 'Kim' => ['share', null]]);

    // One income per date: a second one from the same month is refused with everything else.
    refusedContribution(fn () => putContribution($this, $this->kim, '2026-12', ['kind' => 'share', 'income_minor' => 1200000]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('income_minor');

    expect($this->kim->incomes()->sole()->amount->minor)->toBe(1000000);
});

it('names the payer when the payer lacks the income', function (): void {
    $this->sam->incomes()->delete();

    refusedContribution(fn () => putContribution($this, $this->alex, '2027-01', ['kind' => 'share']))
        ->assertUnprocessable()
        ->assertJsonPath('message', 'Sam has no income in force for 2027-01. Add an income that starts on or before that month.')
        // The field by which a page knows that an income would mend it.
        ->assertJsonValidationErrors('income');

    // A fixed amount and nothing at all need no income.
    putContribution($this, $this->alex, '2027-01', ['kind' => 'fixed', 'amount_minor' => 100000])->assertCreated();
    putContribution($this, $this->alex, '2027-01', ['kind' => 'none'])->assertOk();
});

it('asks for the income of the payer a stored month has, not only of the payer now', function (): void {
    $alone = Household::factory()->create();
    $robin = User::factory()->inHousehold($alone)->create(['name' => 'Robin', 'locale' => 'en']);
    $alone->update(['payer_id' => $robin->id]);
    contributionMonth($alone, '2026-12');
    $kim = User::factory()->inHousehold($alone)->notContributing()->create(['name' => 'Kim']);
    MemberIncome::factory()->for($kim)->create();
    $alex = User::factory()->inHousehold($alone)->notContributing()->create(['name' => 'Alex']);
    MemberIncome::factory()->for($alex)->create();
    $alone->update(['payer_id' => $alex->id]);

    refusedContribution(function () use ($kim): void {
        expect(fn () => resolve(ContributionEditor::class)->set($kim, CarbonImmutable::parse('2026-12-01'), ContributionKind::Share, null))
            ->toThrow(ContributionRefused::class, 'Robin');
    });
});

it('refuses a share that leaves an open month with no income to split by', function (): void {
    $this->alex->contributions()->sole()->update(['kind' => ContributionKind::None]);
    $this->sam->incomes()->sole()->update(['amount' => Money::of(0, 'SEK')]);
    $december = contributionMonth($this->household, '2026-12');

    refusedContribution(fn () => putContribution($this, $this->kim, '2026-12', ['kind' => 'share', 'income_minor' => 0]))->assertUnprocessable();

    expect(peopleOf($december))->toBe([])
        ->and(contributionsOf($this->kim))->toBe(['2000-01-01' => 'none'])
        ->and($this->kim->incomes()->count())->toBe(0);
});

it('refuses a share that leaves the first month not opened with no income to split by', function (): void {
    $this->alex->contributions()->sole()->update(['kind' => ContributionKind::None]);
    $this->sam->incomes()->sole()->update(['amount' => Money::of(0, 'SEK')]);

    refusedContribution(fn () => putContribution($this, $this->kim, '2027-01', ['kind' => 'share', 'income_minor' => 0]))
        ->assertUnprocessable()
        ->assertJsonPath('message', 'The incomes in force for 2027-01 add up to zero, so there is no income share to split by. Give a member an income above zero.');

    expect(contributionsOf($this->kim))->toBe(['2000-01-01' => 'none'])
        ->and($this->kim->incomes()->count())->toBe(0);

    putContribution($this, $this->kim, '2027-01', ['kind' => 'share', 'income_minor' => 100])->assertCreated();
});

it('refuses to change a received transfer and changes nothing', function (array $body): void {
    $november = contributionMonth($this->household, '2026-11');
    $december = contributionMonth($this->household, '2026-12');
    putContribution($this, $this->kim, '2026-11', ['kind' => 'fixed', 'amount_minor' => 150000])->assertCreated();
    $december->participants()->where('user_id', $this->kim->id)->sole()->update(['received_at' => now()]);
    $incomes = MemberIncome::query()->count();
    $contributions = MemberContribution::query()->count();

    refusedContribution(fn () => putContribution($this, $this->kim, '2026-11', $body))
        ->assertConflict()
        ->assertJsonPath('message', 'The transfer of Kim for 2026-12 is marked as received. Remove the mark before changing the contribution.');

    expect(MemberIncome::query()->count())->toBe($incomes)
        ->and(MemberContribution::query()->count())->toBe($contributions)
        ->and($this->kim->contributions()->where('valid_from', '2026-11-01')->sole()->amount_minor)->toBe(150000)
        ->and(peopleOf($november)['Kim'])->toBe(['fixed', 150000])
        ->and(peopleOf($december)['Kim'])->toBe(['fixed', 150000]);
})->with([
    'another amount' => [['kind' => 'fixed', 'amount_minor' => 200000]],
    'another kind, with an income' => [['kind' => 'share', 'income_minor' => 1000000]],
    'nothing' => [['kind' => 'none']],
]);

it('keeps a received transfer when the terms are the same or someone else changes', function (): void {
    $december = contributionMonth($this->household, '2026-12');
    putContribution($this, $this->kim, '2026-12', ['kind' => 'fixed', 'amount_minor' => 150000])->assertCreated();
    $december->participants()->where('user_id', $this->kim->id)->sole()->update(['received_at' => now()]);

    putContribution($this, $this->kim, '2026-12', ['kind' => 'fixed', 'amount_minor' => 150000])->assertOk();
    putContribution($this, $this->alex, '2026-12', ['kind' => 'fixed', 'amount_minor' => 90000])->assertCreated();

    expect(peopleOf($december))->toBe(['Alex' => ['fixed', 90000], 'Kim' => ['fixed', 150000]])
        ->and($december->participants()->where('user_id', $this->kim->id)->sole()->received_at)->not->toBeNull();
});

/**
 * December with Alex's transfer of 2 000 kronor, a quarter of the rent, marked as received.
 */
function receivedDecember(mixed $test): CostMonth
{
    $december = contributionMonth($test->household, '2026-12');
    $december->participants()->where('user_id', $test->alex->id)->sole()->update(['received_at' => now()]);

    return $december;
}

/**
 * What each person of a month transfers, by name.
 *
 * @return array<string, int>
 */
function transfersOf(CostMonth $month): array
{
    $names = User::query()->pluck('name', 'id');

    return collect(StoredMonthView::of($month->fresh())->split->transfers)
        ->mapWithKeys(fn (MemberTransfer $transfer): array => [$names[$transfer->userId] => $transfer->effective->minor])
        ->all();
}

const RECEIVED_AMOUNT_CHANGES = 'The transfer of Alex for 2026-12 is marked as received, and this change would give it another amount. Remove the mark first, or let the change start after that month.';

it('refuses a contribution that changes the received transfer of someone on a share', function (?array $before, array $body): void {
    if ($before !== null) {
        putContribution($this, $this->kim, '2026-11', $before)->assertCreated();
    }

    $november = contributionMonth($this->household, '2026-11');
    $december = receivedDecember($this);
    $months = [$november, $december];
    $state = fn (): array => [contributionsOf($this->kim), $this->kim->incomes()->count(), array_map(peopleOf(...), $months), array_map(transfersOf(...), $months)];
    $was = $state();

    // November comes first and is changed before December refuses.
    refusedContribution(fn () => putContribution($this, $this->kim, '2026-11', $body))
        ->assertConflict()
        ->assertJsonPath('message', RECEIVED_AMOUNT_CHANGES);

    expect($state())->toBe($was);

    // The two ways out: a later start, and removing the mark.
    putContribution($this, $this->kim, '2027-01', $body)->assertCreated();
    expect(transfersOf($december))->toBe($was[3][1]);

    $december->participants()->update(['received_at' => null]);
    putContribution($this, $this->kim, '2026-11', $body)->assertSuccessful();
    expect(transfersOf($december)['Alex'])->not->toBe($was[3][1]['Alex']);
})->with([
    'a new fixed amount' => [null, ['kind' => 'fixed', 'amount_minor' => 180000]],
    'a new share' => [null, ['kind' => 'share', 'income_minor' => 4000000]],
    'another fixed amount' => [['kind' => 'fixed', 'amount_minor' => 180000], ['kind' => 'fixed', 'amount_minor' => 100000]],
    'a fixed amount that ends' => [['kind' => 'fixed', 'amount_minor' => 180000], ['kind' => 'none']],
    'a share that ends' => [['kind' => 'share', 'income_minor' => 4000000], ['kind' => 'none']],
]);

it('refuses to delete a contribution that a received transfer was calculated with', function (): void {
    putContribution($this, $this->kim, '2026-12', ['kind' => 'fixed', 'amount_minor' => 180000])->assertCreated();
    $december = receivedDecember($this);

    refusedContribution(fn () => deleteContribution($this, $this->kim, '2026-12'))
        ->assertConflict()
        ->assertJsonPath('message', RECEIVED_AMOUNT_CHANGES);

    expect(contributionsOf($this->kim))->toBe(['2000-01-01' => 'none', '2026-12-01' => 'fixed'])
        ->and(transfersOf($december))->toBe(['Alex' => 155000, 'Kim' => 180000]);
});

it('takes a change that leaves the received transfer at its amount', function (): void {
    $december = receivedDecember($this);

    // A quarter of one krona is taken off, and rounding up to the krona gives it back.
    putContribution($this, $this->kim, '2026-12', ['kind' => 'fixed', 'amount_minor' => 100])->assertCreated();
    expect(transfersOf($december))->toBe(['Alex' => 200000, 'Kim' => 100]);

    // An amount set by hand is what was transferred, whatever the calculated one becomes.
    $december->participants()->where('user_id', $this->alex->id)->sole()->update(['override_minor' => 190000, 'override_reason' => 'Agreed']);
    putContribution($this, $this->kim, '2026-12', ['kind' => 'fixed', 'amount_minor' => 180000])->assertOk();
    expect(transfersOf($december))->toBe(['Alex' => 190000, 'Kim' => 180000]);
});

it('refuses nothing for a received transfer when the people of the month stay as they are', function (): void {
    putContribution($this, $this->kim, '2026-12', ['kind' => 'fixed', 'amount_minor' => 180000])->assertCreated();
    $december = receivedDecember($this);

    putContribution($this, $this->kim, '2026-12', ['kind' => 'fixed', 'amount_minor' => 180000])->assertOk();
    // The payer's own contribution is dormant.
    putContribution($this, $this->sam, '2026-12', ['kind' => 'none'])->assertCreated();
    // The month follows a cost that changes, as it always has: only a change of the people is refused.
    CostItemVersion::factory()->for($this->rent, 'item')->create(['amount_minor' => 900000, 'split_rule' => SplitRule::IncomeShare, 'valid_from' => '2026-12-01']);
    putContribution($this, $this->kim, '2026-12', ['kind' => 'fixed', 'amount_minor' => 180000])->assertOk();

    expect(transfersOf($december))->toBe(['Alex' => 180000, 'Kim' => 180000]);
});

it('can mend a month that cannot be split although a transfer in it is received', function (): void {
    putContribution($this, $this->kim, '2026-12', ['kind' => 'share', 'income_minor' => 4000000])->assertCreated();
    $december = receivedDecember($this);
    // No route does this: the month has no amounts to compare with.
    $this->kim->incomes()->delete();

    putContribution($this, $this->kim, '2026-12', ['kind' => 'none'])->assertOk();

    expect(transfersOf($december))->toBe(['Alex' => 200000]);
});

it('keeps the people a reopened month was closed with', function (): void {
    putContribution($this, $this->kim, '2026-11', ['kind' => 'fixed', 'amount_minor' => 150000])->assertCreated();
    $november = contributionMonth($this->household, '2026-11');
    resolve(MonthCloser::class)->close($november, $this->sam);

    resolve(ContributionEditor::class)->end($this->kim, CarbonImmutable::parse('2026-11-01'));
    resolve(PayerChanger::class)->change($this->household, $this->alex);
    resolve(MonthCloser::class)->reopen($november);

    // A cost, an income: neither looks at who takes part.
    CostItemVersion::factory()->for($this->rent, 'item')->create(['amount_minor' => 900000, 'split_rule' => SplitRule::IncomeShare, 'valid_from' => '2026-11-01']);
    $this->withHeaders(contributionBearer($this->sam, 'create'))
        ->postJson('/api/v1/members/'.$this->alex->id.'/incomes', ['amount_minor' => 1100000, 'currency' => 'SEK', 'valid_from' => '2026-11-01'])
        ->assertCreated();

    expect($november->lines()->sole()->planned_minor)->toBe(900000)
        ->and(peopleOf($november))->toBe(['Alex' => ['share', null], 'Kim' => ['fixed', 150000]])
        ->and($november->fresh()->payer_id)->toBe($this->sam->id);
});

it('keeps the other people of a reopened month when one persons contribution changes later', function (): void {
    putContribution($this, $this->kim, '2026-11', ['kind' => 'fixed', 'amount_minor' => 150000])->assertCreated();
    $november = contributionMonth($this->household, '2026-11');
    resolve(MonthCloser::class)->close($november, $this->sam);
    resolve(PayerChanger::class)->change($this->household, $this->alex);

    $december = contributionMonth($this->household, '2026-12');
    resolve(MonthCloser::class)->reopen($november);

    putContribution($this, $this->kim, '2026-12', ['kind' => 'fixed', 'amount_minor' => 200000])->assertCreated();

    expect(peopleOf($november))->toBe(['Alex' => ['share', null], 'Kim' => ['fixed', 150000]])
        ->and($november->fresh()->payer_id)->toBe($this->sam->id)
        ->and(peopleOf($december))->toBe(['Sam' => ['share', null], 'Kim' => ['fixed', 200000]])
        ->and($december->fresh()->payer_id)->toBe($this->alex->id);

    // From the reopened month itself, only the person who changes does.
    putContribution($this, $this->kim, '2026-11', ['kind' => 'fixed', 'amount_minor' => 170000])->assertOk();

    expect(peopleOf($november))->toBe(['Alex' => ['share', null], 'Kim' => ['fixed', 170000]])
        ->and($november->fresh()->payer_id)->toBe($this->sam->id)
        ->and(peopleOf($december)['Kim'])->toBe(['fixed', 200000]);
});

it('leaves the months a member pays for alone, and syncs the ones with another payer', function (): void {
    $november = contributionMonth($this->household, '2026-11');
    resolve(PayerChanger::class)->change($this->household, $this->alex);
    $december = contributionMonth($this->household, '2026-12');

    expect(peopleOf($november))->toBe(['Alex' => ['share', null]])
        ->and(peopleOf($december))->toBe(['Sam' => ['share', null]]);

    // Alex pays now, and paid nothing in November: the contribution is dormant from December on.
    putContribution($this, $this->alex, '2026-11', ['kind' => 'fixed', 'amount_minor' => 120000])->assertCreated();

    expect(peopleOf($november))->toBe(['Alex' => ['fixed', 120000]])
        ->and(peopleOf($december))->toBe(['Sam' => ['share', null]]);
});

it('takes a dormant share of the payer without an income', function (): void {
    $this->sam->incomes()->delete();

    putContribution($this, $this->sam, '2027-01', ['kind' => 'share'])->assertCreated();

    expect(contributionsOf($this->sam))->toBe(['2000-01-01' => 'share', '2027-01-01' => 'share']);
});

it('deletes a contribution and lets the one before it apply', function (): void {
    $december = contributionMonth($this->household, '2026-12');
    putContribution($this, $this->alex, '2026-12', ['kind' => 'fixed', 'amount_minor' => 90000])->assertCreated();

    deleteContribution($this, $this->alex, '2026-12')->assertNoContent();

    expect(peopleOf($december))->toBe(['Alex' => ['share', null]])
        ->and(contributionsOf($this->alex))->toBe(['2000-01-01' => 'share'])
        ->and(Audit::query()->where('auditable_type', 'member_contribution')->where('event', 'deleted')->count())->toBe(1);

    // No contribution starts there any more.
    deleteContribution($this, $this->alex, '2026-12')->assertNotFound();
});

it('refuses to delete a contribution a closed month or a received transfer rests on', function (): void {
    $november = contributionMonth($this->household, '2026-11');
    $december = contributionMonth($this->household, '2026-12');
    putContribution($this, $this->kim, '2026-11', ['kind' => 'fixed', 'amount_minor' => 150000])->assertCreated();
    $december->participants()->where('user_id', $this->kim->id)->sole()->update(['received_at' => now()]);

    refusedContribution(fn () => deleteContribution($this, $this->kim, '2026-11'))->assertConflict();

    $december->participants()->where('user_id', $this->kim->id)->sole()->update(['received_at' => null]);
    resolve(MonthCloser::class)->close($november, $this->sam);

    refusedContribution(fn () => deleteContribution($this, $this->kim, '2026-11'))->assertConflict();

    expect(contributionsOf($this->kim))->toBe(['2000-01-01' => 'none', '2026-11-01' => 'fixed'])
        ->and(peopleOf($november)['Kim'])->toBe(['fixed', 150000])
        ->and(peopleOf($december)['Kim'])->toBe(['fixed', 150000]);
});

it('refuses to delete a contribution when the share before it lacks an income', function (): void {
    putContribution($this, $this->alex, '2027-01', ['kind' => 'none'])->assertCreated();
    $this->alex->incomes()->delete();

    refusedContribution(fn () => deleteContribution($this, $this->alex, '2027-01'))
        ->assertUnprocessable()
        ->assertJsonPath('message', 'Alex has no income in force for 2027-01. Add an income that starts on or before that month.');

    expect(contributionsOf($this->alex))->toBe(['2000-01-01' => 'share', '2027-01-01' => 'none']);
});

it('refuses a deactivated member, whose contribution can still be ended', function (): void {
    $december = contributionMonth($this->household, '2026-12');
    putContribution($this, $this->kim, '2026-12', ['kind' => 'fixed', 'amount_minor' => 150000])->assertCreated();
    putContribution($this, $this->kim, '2027-03', ['kind' => 'fixed', 'amount_minor' => 200000])->assertCreated();
    $this->kim->forceFill(['deactivated_at' => now()])->save();
    $message = 'Kim is deactivated and cannot contribute. Reactivate the member first.';

    refusedContribution(fn () => putContribution($this, $this->kim, '2027-01', ['kind' => 'fixed', 'amount_minor' => 100000]))->assertUnprocessable()->assertJsonPath('message', $message);

    resolve(ContributionEditor::class)->end($this->kim, CarbonImmutable::parse('2026-11-15'));

    expect(contributionsOf($this->kim))->toBe(['2000-01-01' => 'none', '2026-12-01' => 'none'])
        ->and(peopleOf($december))->toBe(['Alex' => ['share', null]]);

    // Deleting the end would bring the contribution before it back.
    refusedContribution(fn () => deleteContribution($this, $this->kim, '2026-12'))->assertUnprocessable()->assertJsonPath('message', $message);
});

it('ends a contribution after its last month', function (): void {
    $november = contributionMonth($this->household, '2026-11');
    $december = contributionMonth($this->household, '2026-12');
    $editor = resolve(ContributionEditor::class);

    // Kim contributes nothing, now or later: there is nothing to end, not even in a closed month.
    resolve(MonthCloser::class)->close($november, $this->sam);
    $editor->end($this->kim, CarbonImmutable::parse('2026-09-01'));
    expect(contributionsOf($this->kim))->toBe(['2000-01-01' => 'none']);

    refusedContribution(function () use ($editor): void {
        expect(fn () => $editor->end($this->alex, CarbonImmutable::parse('2026-10-01')))->toThrow(ContributionRefused::class);
    });

    $editor->end($this->alex, CarbonImmutable::parse('2026-11-01'));

    expect(contributionsOf($this->alex))->toBe(['2000-01-01' => 'share', '2026-12-01' => 'none'])
        ->and(peopleOf($november))->toBe(['Alex' => ['share', null]])
        ->and(peopleOf($december))->toBe([]);

    // A contribution that has not begun is ended too.
    putContribution($this, $this->kim, '2027-02', ['kind' => 'fixed', 'amount_minor' => 100000])->assertCreated();
    $editor->end($this->kim, CarbonImmutable::parse('2026-12-01'));
    expect(contributionsOf($this->kim))->toBe(['2000-01-01' => 'none', '2027-01-01' => 'none']);
});

it('does not touch a member of another household', function (): void {
    $other = Household::factory()->create();
    $stranger = User::factory()->inHousehold($other)->create(['name' => 'Robin']);

    $this->withHeaders(contributionBearer($this->sam, 'read'))->getJson('/api/v1/members/'.$stranger->id.'/contributions')->assertNotFound();
    putContribution($this, $stranger, '2027-01', ['kind' => 'none'])->assertNotFound();
    deleteContribution($this, $stranger, '2000-01')->assertNotFound();

    expect(contributionsOf($stranger))->toBe(['2000-01-01' => 'share']);
});

it('takes only the fields that belong to the kind', function (array $body, string $field): void {
    refusedContribution(fn () => putContribution($this, $this->kim, '2027-01', $body))->assertUnprocessable()->assertJsonValidationErrors($field);

    expect(contributionsOf($this->kim))->toBe(['2000-01-01' => 'none']);
})->with([
    'no kind' => [[], 'kind'],
    'an unknown kind' => [['kind' => 'half'], 'kind'],
    'fixed without an amount' => [['kind' => 'fixed'], 'amount_minor'],
    'fixed at zero' => [['kind' => 'fixed', 'amount_minor' => 0], 'amount_minor'],
    'fixed above the limit' => [['kind' => 'fixed', 'amount_minor' => 1000000000001], 'amount_minor'],
    'a share with an amount' => [['kind' => 'share', 'amount_minor' => 100], 'amount_minor'],
    'none with an amount' => [['kind' => 'none', 'amount_minor' => 100], 'amount_minor'],
    'fixed with an income' => [['kind' => 'fixed', 'amount_minor' => 100, 'income_minor' => 100], 'income_minor'],
    'an income below zero' => [['kind' => 'share', 'income_minor' => -1], 'income_minor'],
]);

it('asks for the ability each operation needs, and a month', function (): void {
    $path = '/api/v1/members/'.$this->alex->id.'/contributions';

    $this->withHeaders(contributionBearer($this->sam, 'create', 'update', 'delete'))->getJson($path)->assertForbidden();
    $this->withHeaders(contributionBearer($this->sam, 'read', 'create', 'delete'))->putJson($path.'/2027-01', ['kind' => 'none'])->assertForbidden();
    $this->withHeaders(contributionBearer($this->sam, 'read', 'create', 'update'))->deleteJson($path.'/2000-01')->assertForbidden();
    putContribution($this, $this->alex, '2027-13', ['kind' => 'none'])->assertNotFound();
});

it('takes in a month that was opened or closed while it waited for the household', function (string $status): void {
    $injected = false;

    // Another request stores December after this one was routed and before it holds the lock.
    DB::listen(function ($query) use (&$injected, $status): void {
        if (! $injected && str_contains($query->sql, 'from "households"') && str_ends_with($query->sql, 'for update')) {
            $injected = true;
            DB::table('cost_months')->insert(['household_id' => $this->household->id, 'month' => '2026-12-01', 'status' => $status, 'payer_id' => $this->sam->id, 'opened_at' => now(), 'closed_at' => $status === 'closed' ? now() : null, 'closed_by' => $status === 'closed' ? $this->sam->id : null, 'created_at' => now(), 'updated_at' => now()]);
        }
    });

    $audits = Audit::query()->count();
    $response = putContribution($this, $this->kim, '2026-12', ['kind' => 'fixed', 'amount_minor' => 150000]);

    expect($injected)->toBeTrue();

    if ($status === 'closed') {
        $response->assertConflict();
        expect(contributionsOf($this->kim))->toBe(['2000-01-01' => 'none'])
            ->and(Audit::query()->count())->toBe($audits);

        return;
    }

    $response->assertCreated();
    expect(peopleOf($this->household->costMonths()->sole()))->toBe(['Alex' => ['share', null], 'Kim' => ['fixed', 150000]]);
})->with(['open', 'closed']);
