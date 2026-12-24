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
use App\Costs\MonthKey;
use App\Costs\MonthOpener;
use App\Costs\SplitRule;
use App\Costs\StoredMonthView;
use App\Households\ContributionEditor;
use App\Households\Household;
use App\Households\MemberContribution;
use App\Households\MemberIncome;
use App\Models\User;
use App\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

beforeEach(function (): void {
    $this->travelTo('2026-12-17 10:00:00');

    $this->household = Household::factory()->create(['name' => 'Home']);
    $this->sam = User::factory()->inHousehold($this->household)->create(['name' => 'Sam', 'locale' => 'en']);
    $this->alex = User::factory()->inHousehold($this->household)->create(['name' => 'Alex', 'locale' => 'sv']);
    $this->household->update(['payer_id' => $this->sam->id]);
    MemberIncome::factory()->for($this->sam)->create(['amount' => Money::of(3000000, 'SEK'), 'valid_from' => '2026-08-01']);
    MemberIncome::factory()->for($this->alex)->create(['amount' => Money::of(1000000, 'SEK'), 'valid_from' => '2026-08-01']);

    // The payer's contribution is dormant, and says nothing about sharing.
    $this->sam->contributions()->sole()->update(['kind' => ContributionKind::None]);
});

function changePayer(mixed $test, int $payerId, array $more = [])
{
    resolve('auth')->forgetGuards();

    return $test->withHeaders(['Authorization' => 'Bearer '.$test->sam->createToken('t', ['update'])->plainTextToken])
        ->patchJson('/api/v1/household', ['payer_id' => $payerId, ...$more]);
}

function payerMonth(Household $household, string $month): CostMonth
{
    return resolve(MonthOpener::class)->open($household->fresh(), CarbonImmutable::parse($month.'-01'));
}

/**
 * @return array<string, string>
 */
function payerContributions(User $member): array
{
    return $member->contributions()->orderBy('valid_from')->get()
        ->mapWithKeys(fn (MemberContribution $version): array => [$version->valid_from->toDateString() => $version->kind->value])
        ->all();
}

/**
 * A change of payer that is refused and leaves nothing in the history.
 */
function refusedPayer(mixed $test, int $payerId, array $more = [])
{
    $audits = Audit::query()->count();
    $response = changePayer($test, $payerId, $more)->assertUnprocessable();

    expect(Audit::query()->count())->toBe($audits);

    return $response;
}

it('gives the old payer a share from the first month not opened', function (): void {
    payerMonth($this->household, '2026-11');

    changePayer($this, $this->alex->id)->assertOk()->assertJsonPath('data.payer_id', $this->alex->id);

    expect(payerContributions($this->sam))->toBe(['2000-01-01' => 'none', '2026-12-01' => 'share'])
        ->and(payerContributions($this->alex))->toBe(['2000-01-01' => 'share']);

    $december = payerMonth($this->household, '2026-12');

    expect($december->payer_id)->toBe($this->alex->id)
        ->and($december->participants->map(fn (CostMonthMember $person): array => [$person->user_id, $person->kind])->all())->toBe([[$this->sam->id, ContributionKind::Share]]);

    // Back again: Alex shares from the month after December, and Sam's contribution is dormant as it stands.
    changePayer($this, $this->sam->id)->assertOk();

    expect(payerContributions($this->alex))->toBe(['2000-01-01' => 'share', '2027-01-01' => 'share'])
        ->and(payerContributions($this->sam))->toBe(['2000-01-01' => 'none', '2026-12-01' => 'share']);
});

it('gives the old payer a share from the current month when no month is stored', function (): void {
    changePayer($this, $this->alex->id)->assertOk();

    expect(payerContributions($this->sam))->toBe(['2000-01-01' => 'none', '2026-12-01' => 'share']);
});

it('removes later versions of the old payers dormant contribution', function (): void {
    payerMonth($this->household, '2026-11');
    MemberContribution::factory()->for($this->sam)->create(['kind' => ContributionKind::None, 'valid_from' => '2026-10-01']);
    MemberContribution::factory()->for($this->sam)->create(['kind' => ContributionKind::Fixed, 'amount_minor' => 100000, 'valid_from' => '2026-12-01']);
    MemberContribution::factory()->for($this->sam)->create(['kind' => ContributionKind::None, 'valid_from' => '2027-02-01']);

    changePayer($this, $this->alex->id)->assertOk();

    expect(payerContributions($this->sam))->toBe(['2000-01-01' => 'none', '2026-10-01' => 'none', '2026-12-01' => 'share'])
        ->and($this->sam->contributions()->where('valid_from', '2026-12-01')->sole()->amount_minor)->toBeNull()
        ->and(Audit::query()->where('auditable_type', 'member_contribution')->where('event', 'deleted')->count())->toBe(1);
});

it('leaves stored months with their payer', function (): void {
    $november = payerMonth($this->household, '2026-11');
    $december = payerMonth($this->household, '2026-12');
    $people = fn (): array => CostMonthMember::query()->orderBy('id')->get()->map->getAttributes()->all();
    $before = $people();

    changePayer($this, $this->alex->id)->assertOk();

    expect($november->fresh()->payer_id)->toBe($this->sam->id)
        ->and($december->fresh()->payer_id)->toBe($this->sam->id)
        ->and($people())->toBe($before)
        ->and(payerContributions($this->sam))->toBe(['2000-01-01' => 'none', '2027-01-01' => 'share']);
});

it('gives an old payer who never had a contribution a share from the start', function (): void {
    // As the command on the server makes the first member: the payer, with no contribution at all.
    $this->sam->contributions()->delete();
    $december = payerMonth($this->household, '2026-12');
    $people = fn (): array => CostMonthMember::query()->orderBy('id')->get()->map->getAttributes()->all();
    $before = $people();

    changePayer($this, $this->alex->id)->assertOk();

    expect(payerContributions($this->sam))->toBe([MonthKey::FIRST_DAY => 'share'])
        ->and($december->fresh()->payer_id)->toBe($this->sam->id)
        ->and($people())->toBe($before);

    // An earlier month that is opened only now has the new payer, and the old one shares it.
    $november = payerMonth($this->household, '2026-11');

    expect($november->payer_id)->toBe($this->alex->id)
        ->and($november->participants->map(fn (CostMonthMember $person): array => [$person->user_id, $person->kind])->all())->toBe([[$this->sam->id, ContributionKind::Share]]);

    // A later change goes through the stored months again, and December is Sam's as before.
    resolve(ContributionEditor::class)->set($this->alex, CarbonImmutable::parse('2026-11-01'), ContributionKind::Share, null);
    expect($december->participants()->pluck('user_id')->all())->toBe([$this->alex->id]);
});

it('lets only what the old payer had planned give way to the share from the start', function (): void {
    $this->sam->contributions()->delete();
    payerMonth($this->household, '2026-12');
    MemberContribution::factory()->for($this->sam)->create(['kind' => ContributionKind::None, 'valid_from' => '2027-01-01']);
    MemberContribution::factory()->for($this->sam)->create(['kind' => ContributionKind::None, 'valid_from' => '2027-03-01']);

    changePayer($this, $this->alex->id)->assertOk();

    expect(payerContributions($this->sam))->toBe([MonthKey::FIRST_DAY => 'share']);
});

it('leaves an old payer out of earlier months when they chose to contribute nothing', function (): void {
    payerMonth($this->household, '2026-12');
    changePayer($this, $this->alex->id)->assertOk();

    expect(payerContributions($this->sam))->toBe(['2000-01-01' => 'none', '2027-01-01' => 'share'])
        ->and(payerMonth($this->household, '2026-11')->participants()->count())->toBe(0);
});

it('leaves a received transfer as it is, since no stored month changes', function (): void {
    $group = CostGroup::factory()->for($this->household)->create();
    $rent = CostItem::factory()->for($this->household)->for($group, 'group')->create();
    CostItemVersion::factory()->for($rent, 'item')->create(['amount_minor' => 800000, 'split_rule' => SplitRule::IncomeShare, 'valid_from' => '2026-08-01']);
    $december = payerMonth($this->household, '2026-12');
    $december->participants()->sole()->update(['received_at' => now()]);
    $transfer = fn (): array => array_map(fn (MemberTransfer $transfer): array => [$transfer->userId, $transfer->effective->minor, $transfer->receivedAt instanceof CarbonImmutable], StoredMonthView::of($december->fresh())->split->transfers);

    changePayer($this, $this->alex->id)->assertOk();

    expect($transfer())->toBe([[$this->alex->id, 200000, true]]);
});

it('refuses a contributor or deactivated member as payer', function (string $state): void {
    $kim = User::factory()->inHousehold($this->household)->{$state}()->create(['name' => 'Kim']);
    MemberIncome::factory()->for($kim)->create();

    refusedPayer($this, $kim->id, ['transfer_rounding_minor' => 500])
        ->assertJsonPath('errors.payer_id.0', 'The payer must be an active manager of the household.');

    $household = $this->household->fresh();

    expect($household->payer_id)->toBe($this->sam->id)
        ->and($household->transfer_rounding_minor)->toBe(10000)
        ->and(payerContributions($this->sam))->toBe(['2000-01-01' => 'none']);
})->with(['contributor', 'deactivated']);

it('refuses when either lacks an income', function (string $name): void {
    $this->{strtolower($name)}->incomes()->delete();

    refusedPayer($this, $this->alex->id, ['transfer_rounding_minor' => 500])
        ->assertJsonPath('message', $name.' has no income in force for 2026-12. Add an income that starts on or before that month.');

    $household = $this->household->fresh();

    expect($household->payer_id)->toBe($this->sam->id)
        ->and($household->transfer_rounding_minor)->toBe(10000)
        ->and(payerContributions($this->sam))->toBe(['2000-01-01' => 'none']);
})->with(['Sam', 'Alex']);

it('refuses when the incomes add up to zero in the first month not opened', function (): void {
    payerMonth($this->household, '2026-12');
    MemberIncome::factory()->for($this->sam)->create(['amount' => Money::of(0, 'SEK'), 'valid_from' => '2027-01-01']);
    MemberIncome::factory()->for($this->alex)->create(['amount' => Money::of(0, 'SEK'), 'valid_from' => '2027-01-01']);

    refusedPayer($this, $this->alex->id)
        ->assertJsonPath('message', 'The incomes in force for 2027-01 add up to zero, so there is no income share to split by. Give a member an income above zero.');

    expect($this->household->fresh()->payer_id)->toBe($this->sam->id)
        ->and(payerContributions($this->sam))->toBe(['2000-01-01' => 'none']);
});

it('changes nothing when the present payer is chosen', function (): void {
    $this->sam->incomes()->delete();
    $audits = Audit::query()->count();

    changePayer($this, $this->sam->id)->assertOk()->assertJsonPath('data.payer_id', $this->sam->id);

    expect(payerContributions($this->sam))->toBe(['2000-01-01' => 'none'])
        ->and(Audit::query()->count())->toBe($audits);

    // The settings page sends both fields: the rounding still changes.
    changePayer($this, $this->sam->id, ['transfer_rounding_minor' => 500])->assertOk()->assertJsonPath('data.transfer_rounding.minor', 500);
});

it('sets the first payer of a household without one', function (): void {
    $this->household->update(['payer_id' => null]);
    $this->alex->incomes()->delete();

    // Alone in the costs, a payer needs no income.
    changePayer($this, $this->alex->id)->assertOk();
    expect(payerContributions($this->alex))->toBe(['2000-01-01' => 'share']);

    // With someone who shares, both the split and the rule ask for one.
    $this->household->refresh()->update(['payer_id' => null]);
    $this->sam->contributions()->sole()->update(['kind' => ContributionKind::Share]);
    refusedPayer($this, $this->alex->id);
    expect($this->household->fresh()->payer_id)->toBeNull();
});

it('starts the share after a month that was opened while it waited for the household', function (): void {
    $injected = false;

    DB::listen(function ($query) use (&$injected): void {
        if (! $injected && str_contains($query->sql, 'from "households"') && str_ends_with($query->sql, 'for update')) {
            $injected = true;
            DB::table('cost_months')->insert(['household_id' => $this->household->id, 'month' => '2026-12-01', 'status' => 'open', 'payer_id' => $this->sam->id, 'opened_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        }
    });

    changePayer($this, $this->alex->id)->assertOk();

    expect($injected)->toBeTrue()
        ->and(payerContributions($this->sam))->toBe(['2000-01-01' => 'none', '2027-01-01' => 'share']);
});
