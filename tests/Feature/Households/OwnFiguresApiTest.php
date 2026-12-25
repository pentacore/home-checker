<?php

declare(strict_types=1);

use App\Costs\ContributionKind;
use App\Costs\CostGroup;
use App\Costs\CostItem;
use App\Costs\CostItemVersion;
use App\Costs\CostMonth;
use App\Costs\MonthCloser;
use App\Costs\MonthOpener;
use App\Costs\SplitRule;
use App\Households\Contact;
use App\Households\Household;
use App\Households\MemberIncome;
use App\Invoices\InvoiceImport;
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
use Illuminate\Support\Facades\Http;

beforeEach(function (): void {
    $this->travelTo('2026-12-17 10:00:00');

    // Sam pays, Kim is on a share and earns as much, Robin pays 1 500 a month.
    $this->household = Household::factory()->create(['name' => 'Home', 'transfer_rounding_minor' => 100]);
    $this->sam = User::factory()->inHousehold($this->household)->create(['name' => 'Sam', 'locale' => 'en']);
    $this->kim = User::factory()->inHousehold($this->household)->contributor()->create(['name' => 'Kim', 'locale' => 'en']);
    $this->robin = User::factory()->inHousehold($this->household)->contributor()->create(['name' => 'Robin', 'locale' => 'en']);
    $this->robin->contributions()->sole()->update(['kind' => ContributionKind::Fixed, 'amount_minor' => 150000]);
    $this->household->update(['payer_id' => $this->sam->id]);
    MemberIncome::factory()->for($this->sam)->create(['amount' => Money::of(3000000, 'SEK'), 'valid_from' => '2026-08-01']);
    MemberIncome::factory()->for($this->kim)->create(['amount' => Money::of(3000000, 'SEK'), 'valid_from' => '2026-08-01']);

    $group = CostGroup::factory()->for($this->household)->create(['name' => 'Boende']);
    $this->rent = CostItem::factory()->for($this->household)->for($group, 'group')->create(['name' => 'Avgift']);
    CostItemVersion::factory()->for($this->rent, 'item')->create(['amount_minor' => 900000, 'split_rule' => SplitRule::IncomeShare, 'valid_from' => '2026-08-01']);

    $this->mormor = Contact::factory()->for($this->household)->create(['name' => 'Mormor']);
});

/**
 * @return array<string, string>
 */
function ownBearer(User $user, string ...$abilities): array
{
    // The test app is reused between requests; forget the user the last token resolved to.
    resolve('auth')->forgetGuards();

    return ['Authorization' => 'Bearer '.$user->createToken('t', array_values($abilities) ?: ['read'])->plainTextToken];
}

function openOwnMonth(Household $household, string $month): CostMonth
{
    return resolve(MonthOpener::class)->open($household, CarbonImmutable::parse($month.'-01'));
}

/**
 * Records an expense of the payer's household, split by the given amounts.
 *
 * @param  list<array{0: User|Contact, 1: int}>  $parts
 */
function ownEntry(User|Contact $payer, string $description, string $day, array $parts, EntryKind $kind = EntryKind::Expense): LedgerEntry
{
    $party = fn (User|Contact $person): Party => Party::of($person instanceof User ? PartyType::Member : PartyType::Contact, $person->id);

    return resolve(EntryRecorder::class)->record($payer->household()->firstOrFail(), test()->sam, [
        'kind' => $kind,
        'occurred_on' => $day,
        'description' => $description,
        'payer' => $party($payer),
        'total_minor' => array_sum(array_column($parts, 1)),
        'currency' => 'SEK',
        'split' => SplitMode::Amounts,
        'parts' => array_map(fn (array $part): array => ['party' => $party($part[0]), 'amount_minor' => $part[1]], $parts),
    ]);
}

it('shows a contributor on a share the total and nothing behind it', function (): void {
    openOwnMonth($this->household, '2026-12');

    // 9 000 less the 1 500 of Robin, by half.
    $this->getJson('/api/v1/me/transfers', ownBearer($this->kim))->assertOk()->assertExactJson(['data' => [[
        'month' => '2026-12',
        'status' => 'open',
        'payer_name' => 'Sam',
        'amount' => ['minor' => 375000, 'currency' => 'SEK'],
        'received_at' => null,
    ]]]);
});

it('shows the amount that counts, without saying it was set by hand', function (): void {
    $month = openOwnMonth($this->household, '2026-12');
    $month->participants()->where('user_id', $this->robin->id)->sole()->update([
        'override_minor' => 100000,
        'override_reason' => 'Away over Christmas',
        'received_at' => '2026-12-05 08:00:00',
    ]);

    $this->getJson('/api/v1/me/transfers', ownBearer($this->robin))->assertOk()->assertExactJson(['data' => [[
        'month' => '2026-12',
        'status' => 'open',
        'payer_name' => 'Sam',
        'amount' => ['minor' => 100000, 'currency' => 'SEK'],
        'received_at' => CarbonImmutable::parse('2026-12-05 08:00:00')->toIso8601String(),
    ]]]);
});

it('shows the planned month before it is opened', function (): void {
    $november = openOwnMonth($this->household, '2026-11');
    resolve(MonthCloser::class)->close($november, $this->sam);

    $this->getJson('/api/v1/me/transfers', ownBearer($this->robin))->assertOk()->assertExactJson(['data' => [
        ['month' => '2026-12', 'status' => 'planned', 'payer_name' => 'Sam', 'amount' => ['minor' => 150000, 'currency' => 'SEK'], 'received_at' => null],
        ['month' => '2026-11', 'status' => 'closed', 'payer_name' => 'Sam', 'amount' => ['minor' => 150000, 'currency' => 'SEK'], 'received_at' => null],
    ]]);
    expect(CostMonth::query()->count())->toBe(1);
});

it('lists only the months the caller takes part in', function (): void {
    openOwnMonth($this->household, '2026-10');
    // From November on Robin does not contribute, whether the month is stored or planned.
    $this->robin->contributions()->create(['kind' => ContributionKind::None, 'currency' => 'SEK', 'valid_from' => '2026-11-01']);
    openOwnMonth($this->household, '2026-11');

    $this->getJson('/api/v1/me/transfers', ownBearer($this->robin))->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.month', '2026-10');

    // A current month that is opened without them is not planned beside it.
    $this->robin->contributions()->where('valid_from', '2026-11-01')->delete();
    $this->robin->contributions()->sole()->update(['kind' => ContributionKind::None, 'amount_minor' => null]);
    openOwnMonth($this->household, '2026-12');
    $this->robin->contributions()->sole()->update(['kind' => ContributionKind::Fixed, 'amount_minor' => 150000]);
    $this->getJson('/api/v1/me/transfers', ownBearer($this->robin))->assertJsonCount(1, 'data')->assertJsonPath('data.0.month', '2026-10');

    // Who pays the bills transfers to nobody.
    $this->getJson('/api/v1/me/transfers', ownBearer($this->sam))->assertOk()->assertExactJson(['data' => []]);
});

it('names who paid then, also after someone else took over', function (): void {
    openOwnMonth($this->household, '2026-11');
    $alex = User::factory()->inHousehold($this->household)->create(['name' => 'Alex']);
    MemberIncome::factory()->for($alex)->create(['amount' => Money::of(3000000, 'SEK'), 'valid_from' => '2026-08-01']);
    $this->household->update(['payer_id' => $alex->id]);

    $this->getJson('/api/v1/me/transfers', ownBearer($this->robin))
        ->assertJsonPath('data.0.payer_name', 'Alex')
        ->assertJsonPath('data.1.payer_name', 'Sam');
});

it('lists at most 24 months, the current one first', function (): void {
    foreach (range(1, 25) as $back) {
        CostMonth::factory()->for($this->household)->closed()
            ->participant(['calculated_minor' => 1000], $this->kim)
            ->create(['month' => CarbonImmutable::parse('2026-12-01')->subMonths($back)->toDateString()]);
    }

    $months = $this->getJson('/api/v1/me/transfers', ownBearer($this->kim))->assertOk()->json('data.*.month');

    expect($months)->toHaveCount(24)
        ->and($months[0])->toBe('2026-12')
        ->and($months[1])->toBe('2026-11')
        ->and($months[23])->toBe('2025-01');
});

it('shows a month that cannot be worked out as not ready, and names nobody', function (bool $opened): void {
    if ($opened) {
        openOwnMonth($this->household, '2026-12');
    }

    $this->sam->incomes()->delete();

    $response = $this->getJson('/api/v1/me/transfers', ownBearer($this->kim))->assertOk()->assertExactJson(['data' => [[
        'month' => '2026-12',
        'status' => $opened ? 'open' : 'planned',
        'payer_name' => 'Sam',
        'amount' => null,
        'received_at' => null,
    ]]]);

    expect($response->getContent())->not->toContain('income');
})->with(['open' => true, 'planned' => false]);

it('shows a share as not ready while a cost waits for its exchange rate, and a fixed amount as it is', function (): void {
    $month = openOwnMonth($this->household, '2026-12');
    $month->lines()->sole()->update(['base_minor' => null]);

    $this->getJson('/api/v1/me/transfers', ownBearer($this->kim))->assertOk()->assertJsonPath('data.0.amount', null);
    $this->getJson('/api/v1/me/transfers', ownBearer($this->robin))->assertJsonPath('data.0.amount.minor', 150000);
});

it('lists nothing to transfer in a household without a payer', function (): void {
    $this->household->update(['payer_id' => null]);

    $this->getJson('/api/v1/me/transfers', ownBearer($this->kim))->assertOk()->assertExactJson(['data' => []]);
});

it('lists the own contributions, the latest first', function (): void {
    $this->robin->contributions()->create(['kind' => ContributionKind::Fixed, 'amount_minor' => 200000, 'currency' => 'SEK', 'valid_from' => '2027-01-01']);
    [$later, $first] = $this->robin->contributions()->orderByDesc('valid_from')->get()->all();

    $this->getJson('/api/v1/me/contributions', ownBearer($this->robin))->assertOk()->assertExactJson(['data' => [
        ['id' => $later->id, 'kind' => 'fixed', 'amount' => ['minor' => 200000, 'currency' => 'SEK'], 'valid_from' => '2027-01-01'],
        ['id' => $first->id, 'kind' => 'fixed', 'amount' => ['minor' => 150000, 'currency' => 'SEK'], 'valid_from' => '2000-01-01'],
    ]]);
});

it('hides other peoples shares and the total of a ledger entry', function (): void {
    $gift = ownEntry($this->sam, 'Gift', '2026-12-10', [[$this->sam, 30000], [$this->kim, 20000], [$this->mormor, 50000]]);
    $pizza = ownEntry($this->kim, 'Pizza', '2026-12-11', [[$this->kim, 7000], [$this->robin, 8000]]);

    $this->getJson('/api/v1/me/ledger/entries', ownBearer($this->kim))->assertOk()->assertJsonPath('data', [
        [
            'id' => $pizza->id,
            'kind' => 'expense',
            'occurred_on' => '2026-12-11',
            'description' => 'Pizza',
            'category_id' => null,
            'payer_name' => 'Kim',
            'own_share' => ['minor' => 7000, 'currency' => 'SEK'],
            'total' => ['minor' => 15000, 'currency' => 'SEK'],
        ],
        [
            'id' => $gift->id,
            'kind' => 'expense',
            'occurred_on' => '2026-12-10',
            'description' => 'Gift',
            'category_id' => null,
            'payer_name' => 'Sam',
            'own_share' => ['minor' => 20000, 'currency' => 'SEK'],
            'total' => null,
        ],
    ]);
});

it('lists only entries and balances the caller is part of', function (): void {
    ownEntry($this->sam, 'Between others', '2026-12-09', [[$this->robin, 12300]]);
    ownEntry($this->mormor, 'From Mormor', '2026-12-08', [[$this->kim, 4000]]);
    ownEntry($this->kim, 'Lunch for Sam', '2026-12-07', [[$this->sam, 9000]]);

    $entries = $this->getJson('/api/v1/me/ledger/entries', ownBearer($this->kim))->assertOk();

    expect($entries->json('data.*.description'))->toBe(['From Mormor', 'Lunch for Sam'])
        // Who paid for others holds nothing themselves.
        ->and($entries->json('data.1.own_share.minor'))->toBe(0)
        ->and($entries->json('data.1.total.minor'))->toBe(9000);

    $this->getJson('/api/v1/me/ledger/balances', ownBearer($this->kim))->assertOk()->assertExactJson(['data' => [
        ['name' => 'Sam', 'amount' => ['minor' => 9000, 'currency' => 'SEK']],
        ['name' => 'Mormor', 'amount' => ['minor' => -4000, 'currency' => 'SEK']],
    ]]);

    // No parameter widens the list to someone else's entries.
    foreach (['party=member:'.$this->robin->id, 'party=member:'.$this->sam->id.'&with=member:'.$this->robin->id] as $query) {
        expect($this->getJson('/api/v1/me/ledger/entries?'.$query, ownBearer($this->kim))->assertOk()->json('data.*.description'))
            ->toBe(['From Mormor', 'Lunch for Sam']);
    }
});

it('pages the own entries and refuses a cursor it did not hand out', function (): void {
    foreach (range(1, 51) as $number) {
        ownEntry($this->sam, 'Entry '.$number, '2026-12-01', [[$this->kim, 100]]);
    }

    $first = $this->getJson('/api/v1/me/ledger/entries', ownBearer($this->kim))->assertOk()->assertJsonCount(50, 'data');
    $this->getJson('/api/v1/me/ledger/entries?cursor='.$first->json('meta.next_cursor'), ownBearer($this->kim))
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.description', 'Entry 1');
    $this->getJson('/api/v1/me/ledger/entries?cursor=abc', ownBearer($this->kim))->assertJsonValidationErrorFor('cursor');
});

it('needs the read ability and a household', function (string $path): void {
    $this->getJson('/api/v1/me/'.$path, ownBearer($this->kim, 'create', 'update', 'delete'))->assertForbidden();

    $alone = User::factory()->contributor()->create();
    $this->getJson('/api/v1/me/'.$path, ownBearer($alone))->assertNotFound();
})->with(['transfers', 'contributions', 'ledger/entries', 'ledger/balances']);

it('shows an own amount that is known although the income of someone else is missing', function (bool $opened): void {
    if ($opened) {
        openOwnMonth($this->household, '2026-12');
    }

    $this->kim->incomes()->delete();

    $this->getJson('/api/v1/me/transfers', ownBearer($this->robin))->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.amount', ['minor' => 150000, 'currency' => 'SEK']);
    // Kim's own part has to be calculated, so it is the one that is not ready.
    $this->getJson('/api/v1/me/transfers', ownBearer($this->kim))->assertOk()->assertJsonPath('data.0.amount', null);
})->with(['open' => true, 'planned' => false]);

it('takes an override before the frozen amount, and either without calculating the month', function (): void {
    $month = openOwnMonth($this->household, '2026-12');
    $this->sam->incomes()->delete();
    $kim = $month->participants()->where('user_id', $this->kim->id)->sole();

    $kim->update(['override_minor' => 111100, 'override_reason' => 'Agreed']);
    $this->getJson('/api/v1/me/transfers', ownBearer($this->kim))->assertJsonPath('data.0.amount.minor', 111100);

    $kim->update(['calculated_minor' => 222200]);
    $this->getJson('/api/v1/me/transfers', ownBearer($this->kim))->assertJsonPath('data.0.amount.minor', 111100);

    $kim->update(['override_minor' => null, 'override_reason' => null]);
    $this->getJson('/api/v1/me/transfers', ownBearer($this->kim))->assertJsonPath('data.0.amount.minor', 222200);
});

it('shows a planned share as not ready and a fixed amount as it is when a foreign cost has no rate', function (): void {
    Http::fake(['api.frankfurter.dev/*' => Http::response('', 500)]);
    $streaming = CostItem::factory()->for($this->household)->for($this->rent->group, 'group')->create(['name' => 'Streaming', 'currency' => 'EUR']);
    CostItemVersion::factory()->for($streaming, 'item')->create(['amount_minor' => 1299, 'valid_from' => '2026-08-01']);

    $response = $this->getJson('/api/v1/me/transfers', ownBearer($this->kim))->assertOk()
        ->assertJsonPath('data.0.status', 'planned')
        ->assertJsonPath('data.0.amount', null);
    expect($response->getContent())->not->toContain('EUR')
        ->and(Http::recorded())->not->toBeEmpty();

    $this->getJson('/api/v1/me/transfers', ownBearer($this->robin))->assertOk()
        ->assertJsonPath('data.0.status', 'planned')
        ->assertJsonPath('data.0.amount.minor', 150000);
});

it('lists the current month once when it is opened while the list is read', function (): void {
    $headers = ownBearer($this->kim);
    $opened = false;

    // The month is opened right after the first look at the stored months.
    DB::listen(function ($query) use (&$opened): void {
        if (! $opened && str_contains((string) $query->sql, 'from "cost_months"')) {
            $opened = true;
            openOwnMonth(test()->household, '2026-12');
        }
    });

    expect($this->getJson('/api/v1/me/transfers', $headers)->assertOk()->json('data.*.month'))->toBe(['2026-12'])
        ->and($opened)->toBeTrue();
});

it('needs no more queries for many months than for few', function (): void {
    $count = function (): int {
        $headers = ownBearer($this->kim);
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->getJson('/api/v1/me/transfers', $headers)->assertOk();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
    MemberIncome::query()->update(['valid_from' => '2026-01-01']);
    CostItemVersion::query()->update(['valid_from' => '2026-01-01']);

    // Every month has a line with its own invoice.
    $open = fn (string $month): bool => openOwnMonth($this->household, $month)->lines()->sole()->update([
        'invoice_import_id' => InvoiceImport::factory()->for($this->household)->create()->id,
    ]);

    $open('2026-12');
    $open('2026-11');
    $two = $count();

    foreach (range(1, 10) as $month) {
        $open(sprintf('2026-%02d', $month));
    }

    expect($count())->toBe($two)
        ->and($this->getJson('/api/v1/me/transfers', ownBearer($this->kim))->json('data'))->toHaveCount(12);
});
