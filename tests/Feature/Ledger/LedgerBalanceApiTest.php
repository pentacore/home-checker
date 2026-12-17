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
use Illuminate\Support\Facades\Http;

beforeEach(function (): void {
    $this->travelTo('2026-12-17 10:00:00');

    $this->household = Household::factory()->create(['name' => 'Home']);
    $this->sam = User::factory()->inHousehold($this->household)->create(['name' => 'Sam', 'locale' => 'en']);
    $this->alex = User::factory()->inHousehold($this->household)->create(['name' => 'Alex', 'locale' => 'en']);
    $this->household->update(['payer_id' => $this->sam->id]);
    $this->mormor = Contact::factory()->for($this->household)->create(['name' => 'Mormor']);

    $this->otherHousehold = Household::factory()->create(['name' => 'Other']);
    $this->stranger = User::factory()->inHousehold($this->otherHousehold)->create(['name' => 'Stranger', 'locale' => 'en']);
});

/**
 * @return array<string, string>
 */
function balanceBearer(User $user, string ...$abilities): array
{
    // The test app is reused between requests; forget the user the last token resolved to.
    resolve('auth')->forgetGuards();

    return ['Authorization' => 'Bearer '.$user->createToken('t', array_values($abilities))->plainTextToken];
}

/**
 * Records an entry of the household of Sam and Alex through the recorder.
 *
 * @param  list<array{party: Party, amount_minor?: int}>  $parts
 */
function balanceEntry(User $payer, int $total, array $parts, EntryKind $kind = EntryKind::Expense, string $day = '2026-12-10', SplitMode $split = SplitMode::Amounts): LedgerEntry
{
    return resolve(EntryRecorder::class)->record($payer->householdOrFail(), $payer, [
        'kind' => $kind,
        'occurred_on' => $day,
        'description' => 'Entry',
        'payer' => Party::of(PartyType::Member, $payer->id),
        'total_minor' => $total,
        'currency' => 'SEK',
        'split' => $split,
        'parts' => $parts,
    ]);
}

it('returns net balances per pair in the base currency', function (): void {
    // Alex pays 1000 kr for the gift: Mormor holds 400, Sam 300, Alex 300.
    balanceEntry($this->alex, 100000, [
        ['party' => Party::of(PartyType::Contact, $this->mormor->id), 'amount_minor' => 40000],
        ['party' => Party::of(PartyType::Member, $this->sam->id), 'amount_minor' => 30000],
        ['party' => Party::of(PartyType::Member, $this->alex->id), 'amount_minor' => 30000],
    ]);
    // Sam pays 200 kr for himself and Alex, 100 each: Alex owes Sam 100, which nets against the 300.
    balanceEntry($this->sam, 20000, [
        ['party' => Party::of(PartyType::Member, $this->sam->id), 'amount_minor' => 10000],
        ['party' => Party::of(PartyType::Member, $this->alex->id), 'amount_minor' => 10000],
    ]);
    // Another household's ledger is nobody's business.
    balanceEntry($this->stranger, 5000, [
        ['party' => Party::of(PartyType::Member, $this->stranger->id), 'amount_minor' => 1000],
        ['party' => Party::of(PartyType::Contact, Contact::factory()->for($this->otherHousehold)->create()->id), 'amount_minor' => 4000],
    ]);

    $this->withHeaders(balanceBearer($this->sam, 'read'))
        ->getJson('/api/v1/ledger/balances')
        ->assertOk()
        ->assertExactJson(['data' => [
            [
                'creditor' => ['type' => 'member', 'id' => $this->alex->id, 'name' => 'Alex'],
                'debtor' => ['type' => 'contact', 'id' => $this->mormor->id, 'name' => 'Mormor'],
                'amount' => ['minor' => 40000, 'currency' => 'SEK'],
                'entries' => 1,
            ],
            [
                'creditor' => ['type' => 'member', 'id' => $this->alex->id, 'name' => 'Alex'],
                'debtor' => ['type' => 'member', 'id' => $this->sam->id, 'name' => 'Sam'],
                'amount' => ['minor' => 20000, 'currency' => 'SEK'],
                'entries' => 2,
            ],
        ]]);
});

it('returns nothing for a settled household', function (): void {
    $this->withHeaders(balanceBearer($this->sam, 'read'))
        ->getJson('/api/v1/ledger/balances')
        ->assertOk()
        ->assertExactJson(['data' => []]);

    balanceEntry($this->sam, 5000, [['party' => Party::of(PartyType::Member, $this->alex->id)]], EntryKind::Debt);
    balanceEntry($this->alex, 5000, [['party' => Party::of(PartyType::Member, $this->sam->id)]], EntryKind::Payment, '2026-12-12');

    $this->withHeaders(balanceBearer($this->alex, 'read'))
        ->getJson('/api/v1/ledger/balances')
        ->assertOk()
        ->assertExactJson(['data' => []]);
});

it('explains a balance with the entries behind it', function (): void {
    balanceEntry($this->sam, 20000, [
        ['party' => Party::of(PartyType::Member, $this->sam->id), 'amount_minor' => 5000],
        ['party' => Party::of(PartyType::Member, $this->alex->id), 'amount_minor' => 15000],
    ], day: '2026-12-01');
    balanceEntry($this->alex, 7000, [
        ['party' => Party::of(PartyType::Member, $this->sam->id), 'amount_minor' => 4000],
        ['party' => Party::of(PartyType::Member, $this->alex->id), 'amount_minor' => 3000],
    ], day: '2026-12-03');
    balanceEntry($this->sam, 3333, [['party' => Party::of(PartyType::Member, $this->alex->id)]], EntryKind::Debt, '2026-12-05');
    balanceEntry($this->alex, 2000, [['party' => Party::of(PartyType::Member, $this->sam->id)]], EntryKind::Payment, '2026-12-06');
    // An entry that does not involve the pair is no part of its balance.
    balanceEntry($this->sam, 9000, [
        ['party' => Party::of(PartyType::Member, $this->sam->id), 'amount_minor' => 3000],
        ['party' => Party::of(PartyType::Contact, $this->mormor->id), 'amount_minor' => 6000],
    ], day: '2026-12-07');

    $headers = balanceBearer($this->sam, 'read');
    $balance = collect($this->withHeaders($headers)->getJson('/api/v1/ledger/balances')->assertOk()->json('data'))
        ->first(fn (array $row): bool => $row['debtor']['type'] === 'member' && $row['creditor']['type'] === 'member');

    // Alex owes Sam 150 + 33.33, and Sam owes her 40 and she has paid 20 back: 123.33.
    expect($balance['creditor']['name'])->toBe('Sam')
        ->and($balance['debtor']['name'])->toBe('Alex')
        ->and($balance['amount'])->toBe(['minor' => 12333, 'currency' => 'SEK'])
        ->and($balance['entries'])->toBe(4);

    $entries = $this->withHeaders($headers)
        ->getJson('/api/v1/ledger/entries?party=member:'.$balance['creditor']['id'].'&with=member:'.$balance['debtor']['id'])
        ->assertOk()
        ->json('data');

    expect($entries)->toHaveCount($balance['entries'])
        ->and(array_sum(array_column(array_column($entries, 'pair_effect'), 'minor')))->toBe($balance['amount']['minor']);
});

it('requires the read ability and a signed in caller', function (): void {
    $this->withHeaders(balanceBearer($this->sam, 'create', 'update', 'delete'))->getJson('/api/v1/ledger/balances')->assertForbidden();
    $this->withHeaders(balanceBearer($this->sam, '*'))->getJson('/api/v1/ledger/balances')->assertForbidden();

    // The headers of the last call stay on the test until they are flushed.
    $this->flushHeaders();
    resolve('auth')->forgetGuards();
    $this->getJson('/api/v1/ledger/balances')->assertUnauthorized();
});

it('explains the balance of a pair exactly for a foreign entry at an awkward rate that the payer shares in', function (): void {
    Http::fake(['api.frankfurter.dev/*' => Http::response('{"amount":1.0,"base":"EUR","date":"2026-12-05","rates":{"SEK":11.3333}}')]);
    $recorder = resolve(EntryRecorder::class);
    $record = fn (User $payer, int $total, array $parts, string $currency) => $recorder->record($payer->householdOrFail(), $payer, [
        'kind' => EntryKind::Expense,
        'occurred_on' => '2026-12-05',
        'description' => 'Trip',
        'payer' => Party::of(PartyType::Member, $payer->id),
        'total_minor' => $total,
        'currency' => $currency,
        'split' => SplitMode::Equal,
        'parts' => $parts,
    ]);
    $everyone = [
        ['party' => Party::of(PartyType::Member, $this->sam->id)],
        ['party' => Party::of(PartyType::Member, $this->alex->id)],
        ['party' => Party::of(PartyType::Contact, $this->mormor->id)],
    ];

    // 10.00 EUR and 33.33 EUR between three, the payer among them: the base shares are 37.85 / 37.74 / 37.74 and so on.
    $record($this->sam, 1000, $everyone, 'EUR');
    $record($this->alex, 3333, $everyone, 'EUR');
    $record($this->sam, 777, $everyone, 'SEK');

    $headers = balanceBearer($this->sam, 'read');
    $balance = collect($this->withHeaders($headers)->getJson('/api/v1/ledger/balances')->assertOk()->json('data'))
        ->first(fn (array $row): bool => $row['debtor']['type'] === 'member' && $row['creditor']['type'] === 'member');

    $entries = $this->withHeaders($headers)
        ->getJson('/api/v1/ledger/entries?party=member:'.$balance['creditor']['id'].'&with=member:'.$balance['debtor']['id'])
        ->assertOk()
        ->json('data');

    expect($entries)->toHaveCount($balance['entries'])
        ->and(array_sum(array_column(array_column($entries, 'pair_effect'), 'minor')))->toBe($balance['amount']['minor'])
        ->and($balance['amount']['minor'])->toBeGreaterThan(0);

    // The other way round, from the debtor's side, the effects are the balance with the sign flipped.
    $reversed = $this->withHeaders($headers)
        ->getJson('/api/v1/ledger/entries?party=member:'.$balance['debtor']['id'].'&with=member:'.$balance['creditor']['id'])
        ->assertOk()
        ->json('data');

    expect(array_sum(array_column(array_column($reversed, 'pair_effect'), 'minor')))->toBe(-$balance['amount']['minor']);
});
