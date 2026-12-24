<?php

declare(strict_types=1);

use App\Households\Contact;
use App\Households\Household;
use App\Ledger\EntryKind;
use App\Ledger\EntryRecorder;
use App\Ledger\LedgerEntry;
use App\Ledger\Party;
use App\Ledger\PartyType;
use App\Ledger\SplitMode;
use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function (): void {
    $this->travelTo('2026-12-17 10:00:00');

    $this->household = Household::factory()->create(['name' => 'Home']);
    $this->sam = User::factory()->inHousehold($this->household)->create(['name' => 'Sam', 'locale' => 'en']);
    $this->alex = User::factory()->inHousehold($this->household)->create(['name' => 'Alex', 'locale' => 'sv']);
    $this->household->update(['payer_id' => $this->sam->id]);
    $this->mormor = Contact::factory()->for($this->household)->create(['name' => 'Mormor']);

    $this->otherHousehold = Household::factory()->create(['name' => 'Other']);
    $this->stranger = User::factory()->inHousehold($this->otherHousehold)->create(['name' => 'Stranger']);
    $this->strangerContact = Contact::factory()->for($this->otherHousehold)->create(['name' => 'Granny']);
});

/**
 * Records an entry through the recorder, paid by `$payer` for the given amounts of the parties.
 *
 * @param  list<array{party: Party, amount_minor: int}>  $parts
 */
function pageEntry(User $payer, int $total, array $parts, string $description, EntryKind $kind = EntryKind::Expense, string $day = '2026-12-10'): LedgerEntry
{
    return resolve(EntryRecorder::class)->record($payer->householdOrFail(), $payer, [
        'kind' => $kind,
        'occurred_on' => $day,
        'description' => $description,
        'payer' => Party::of(PartyType::Member, $payer->id),
        'total_minor' => $total,
        'currency' => 'SEK',
        'split' => SplitMode::Amounts,
        'parts' => $parts,
    ]);
}

/**
 * Alex paid 1000 kr for a gift (Mormor 400, Sam 300, Alex 300) and Sam 200 kr for dinner (100 each).
 */
function pageGiftAndDinner(): void
{
    $sam = User::query()->where('name', 'Sam')->firstOrFail();
    $alex = User::query()->where('name', 'Alex')->firstOrFail();
    $mormor = Contact::query()->where('name', 'Mormor')->firstOrFail();

    pageEntry($alex, 100000, [
        ['party' => Party::of(PartyType::Contact, $mormor->id), 'amount_minor' => 40000],
        ['party' => Party::of(PartyType::Member, $sam->id), 'amount_minor' => 30000],
        ['party' => Party::of(PartyType::Member, $alex->id), 'amount_minor' => 30000],
    ], 'Gift', day: '2026-12-08');
    pageEntry($sam, 20000, [
        ['party' => Party::of(PartyType::Member, $sam->id), 'amount_minor' => 10000],
        ['party' => Party::of(PartyType::Member, $alex->id), 'amount_minor' => 10000],
    ], 'Dinner', day: '2026-12-10');
}

it('renders balances, entries and parties', function (): void {
    pageGiftAndDinner();

    $this->actingAs($this->sam)
        ->get('/ledger')
        ->assertOk()
        ->assertInertia(fn (Assert $page): Assert => $page
            ->component('ledger/Index')
            ->has('balances', 2)
            ->where('balances.0.creditor.name', 'Alex')
            ->where('balances.0.debtor.name', 'Mormor')
            ->where('balances.0.amount', ['minor' => 40000, 'currency' => 'SEK'])
            ->where('balances.1.debtor.name', 'Sam')
            ->where('balances.1.amount', ['minor' => 20000, 'currency' => 'SEK'])
            ->has('entries.data', 2)
            ->where('entries.data.0.description', 'Dinner')
            ->where('entries.data.0.payer.name', 'Sam')
            ->where('entries.data.1.description', 'Gift')
            ->has('entries.data.1.shares', 3)
            ->where('entries.meta.next_cursor', null)
            ->where('parties', [
                ['type' => 'member', 'id' => $this->alex->id, 'name' => 'Alex', 'active' => true],
                ['type' => 'member', 'id' => $this->sam->id, 'name' => 'Sam', 'active' => true],
                ['type' => 'contact', 'id' => $this->mormor->id, 'name' => 'Mormor', 'active' => true],
            ])
            ->where('filters', ['kind' => null, 'party' => null, 'with' => null, 'from' => null, 'to' => null])
            ->where('baseCurrency', 'SEK')
            ->where('today', '2026-12-17'));
});

it('renders an empty ledger', function (): void {
    $this->actingAs($this->sam)
        ->get('/ledger')
        ->assertOk()
        ->assertInertia(fn (Assert $page): Assert => $page
            ->component('ledger/Index')
            ->where('balances', [])
            ->where('entries.data', [])
            ->has('parties', 3));
});

it('filters the entries by a party pair', function (): void {
    pageGiftAndDinner();

    // Alex is owed 100 kr by Sam after the dinner and the gift: his share of the gift less his dinner share.
    $this->actingAs($this->sam)
        ->get("/ledger?party=member:{$this->alex->id}&with=member:{$this->sam->id}")
        ->assertOk()
        ->assertInertia(fn (Assert $page): Assert => $page
            ->component('ledger/Index')
            ->has('entries.data', 2)
            ->where('entries.data.0.description', 'Dinner')
            ->where('entries.data.0.pair_effect', ['minor' => -10000, 'currency' => 'SEK'])
            ->where('entries.data.1.description', 'Gift')
            ->where('entries.data.1.pair_effect', ['minor' => 30000, 'currency' => 'SEK'])
            ->where('filters.party', "member:{$this->alex->id}")
            ->where('filters.with', "member:{$this->sam->id}")
            // The balances are the household's, whatever the filter.
            ->has('balances', 2));

    $this->actingAs($this->sam)
        ->get('/ledger?kind=payment')
        ->assertOk()
        ->assertInertia(fn (Assert $page): Assert => $page
            ->has('entries.data', 0)
            ->where('filters.kind', 'payment'));

    $this->actingAs($this->sam)
        ->get('/ledger?from=2026-12-09&to=2026-12-31')
        ->assertOk()
        ->assertInertia(fn (Assert $page): Assert => $page
            ->has('entries.data', 1)
            ->where('entries.data.0.description', 'Dinner'));
});

it('drops a filter the api would refuse by redirecting to the page without it', function (): void {
    $this->actingAs($this->sam)
        ->get('/ledger?kind=gift&from=2026-12-01')
        ->assertRedirect('/ledger?from=2026-12-01');

    // `with` needs `party`.
    $this->actingAs($this->sam)
        ->get("/ledger?with=member:{$this->sam->id}")
        ->assertRedirect('/ledger');
});

it('pages the entries with a cursor', function (): void {
    foreach (range(1, 51) as $number) {
        pageEntry($this->sam, 1000, [['party' => Party::of(PartyType::Member, $this->alex->id), 'amount_minor' => 1000]], "Entry {$number}", EntryKind::Debt);
    }

    $first = $this->actingAs($this->sam)->get('/ledger')->assertOk();
    $cursor = $first->inertiaProps('entries.meta.next_cursor');

    expect($first->inertiaProps('entries.data'))->toHaveCount(50)
        ->and($cursor)->toBeString();

    $this->actingAs($this->sam)
        ->get('/ledger?cursor='.urlencode($cursor))
        ->assertOk()
        ->assertInertia(fn (Assert $page): Assert => $page
            ->has('entries.data', 1)
            ->where('entries.data.0.description', 'Entry 1')
            ->where('entries.meta.next_cursor', null));
});

it('shows only the households ledger', function (): void {
    pageGiftAndDinner();
    pageEntry($this->stranger, 500000, [['party' => Party::of(PartyType::Contact, $this->strangerContact->id), 'amount_minor' => 500000]], 'Secret loan', EntryKind::Debt);

    $this->actingAs($this->sam)
        ->get('/ledger')
        ->assertOk()
        ->assertInertia(fn (Assert $page): Assert => $page
            ->has('entries.data', 2)
            ->has('balances', 2)
            ->has('parties', 3));

    // Another household's party is asked for by key: there is nothing to see of it.
    $this->actingAs($this->sam)
        ->get("/ledger?party=member:{$this->stranger->id}")
        ->assertOk()
        ->assertInertia(fn (Assert $page): Assert => $page->has('entries.data', 0));

    $this->actingAs($this->stranger)
        ->get('/ledger')
        ->assertOk()
        ->assertInertia(fn (Assert $page): Assert => $page
            ->has('entries.data', 1)
            ->where('entries.data.0.description', 'Secret loan')
            ->has('parties', 2));
});

it('requires authentication', function (): void {
    $this->get('/ledger')->assertRedirect('/login');
});

it('leaves a member outside any household without a page', function (): void {
    $this->actingAs(User::factory()->create())
        ->get('/ledger')
        ->assertNotFound();
});
