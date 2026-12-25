<?php

declare(strict_types=1);

use App\Audit\Audit;
use App\Households\Contact;
use App\Households\Household;
use App\Ledger\EntryKind;
use App\Ledger\EntryRecorder;
use App\Ledger\LedgerEntry;
use App\Ledger\LedgerShare;
use App\Ledger\Party;
use App\Ledger\PartyType;
use App\Ledger\SplitMode;
use App\Mcp\ToolManifest;
use App\Models\User;
use Illuminate\Support\Facades\DB;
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
    $this->strangerContact = Contact::factory()->for($this->otherHousehold)->create(['name' => 'Granny']);
});

/**
 * @return array<string, string>
 */
function ledgerBearer(User $user, string ...$abilities): array
{
    // The test app is reused between requests; forget the user the last token resolved to.
    resolve('auth')->forgetGuards();

    return ['Authorization' => 'Bearer '.$user->createToken('t', array_values($abilities))->plainTextToken];
}

/**
 * @return array{type: string, id: int}
 */
function ledgerParty(User|Contact $who): array
{
    return ['type' => $who instanceof User ? 'member' : 'contact', 'id' => $who->id];
}

/**
 * The body of an equal expense of 100 kr paid by Sam for Sam and Alex, with anything overridden.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function ledgerBody(array $overrides = []): array
{
    $sam = User::query()->where('name', 'Sam')->firstOrFail();
    $alex = User::query()->where('name', 'Alex')->firstOrFail();

    return [
        'kind' => 'expense',
        'occurred_on' => '2026-12-10',
        'description' => 'Dinner',
        'payer' => ledgerParty($sam),
        'total_minor' => 10000,
        'currency' => 'SEK',
        'split' => 'equal',
        'parts' => [['party' => ledgerParty($sam)], ['party' => ledgerParty($alex)]],
        ...$overrides,
    ];
}

/**
 * Records an entry through the recorder, so it has shares and balances.
 *
 * @param  array<string, mixed>  $overrides
 */
function ledgerRecord(array $overrides = []): LedgerEntry
{
    $sam = User::query()->where('name', 'Sam')->firstOrFail();
    $alex = User::query()->where('name', 'Alex')->firstOrFail();
    $household = $sam->householdOrFail();

    return resolve(EntryRecorder::class)->record($household, $sam, [
        'kind' => EntryKind::Expense,
        'occurred_on' => '2026-12-10',
        'description' => 'Dinner',
        'payer' => Party::of(PartyType::Member, $sam->id),
        'total_minor' => 10000,
        'currency' => 'SEK',
        'split' => SplitMode::Equal,
        'parts' => [
            ['party' => Party::of(PartyType::Member, $sam->id)],
            ['party' => Party::of(PartyType::Member, $alex->id)],
        ],
        ...$overrides,
    ]);
}

it('creates an equal expense and returns the shares', function (): void {
    $response = $this->withHeaders(ledgerBearer($this->alex, 'create'))
        ->postJson('/api/v1/ledger/entries', ledgerBody(['payer' => ledgerParty($this->alex), 'total_minor' => 10001]))
        ->assertCreated();

    $entry = LedgerEntry::query()->sole();

    $response->assertExactJson(['data' => [
        'id' => $entry->id,
        'kind' => 'expense',
        'occurred_on' => '2026-12-10',
        'description' => 'Dinner',
        'category_id' => null,
        'payer' => ['type' => 'member', 'id' => $this->alex->id, 'name' => 'Alex'],
        'total' => ['minor' => 10001, 'currency' => 'SEK'],
        'base_total' => ['minor' => 10001, 'currency' => 'SEK'],
        'rate' => null,
        'rate_date' => null,
        'rate_overridden' => false,
        'shares' => [
            [
                'party' => ['type' => 'member', 'id' => $this->sam->id, 'name' => 'Sam'],
                'amount' => ['minor' => 5001, 'currency' => 'SEK'],
                'base_amount' => ['minor' => 5001, 'currency' => 'SEK'],
            ],
            [
                'party' => ['type' => 'member', 'id' => $this->alex->id, 'name' => 'Alex'],
                'amount' => ['minor' => 5000, 'currency' => 'SEK'],
                'base_amount' => ['minor' => 5000, 'currency' => 'SEK'],
            ],
        ],
        'created_by' => $this->alex->id,
        'created_at' => $entry->created_at?->toIso8601String(),
    ]]);

    $audit = Audit::query()->where('auditable_type', 'ledger_entry')->where('auditable_id', $entry->id)->sole();

    expect($audit->event)->toBe('created')
        ->and($audit->channel)->toBe('api')
        ->and($audit->user_id)->toBe($this->alex->id);
});

it('creates fixed amount and percentage expenses', function (): void {
    $headers = ledgerBearer($this->alex, 'create');

    $gift = $this->withHeaders($headers)->postJson('/api/v1/ledger/entries', ledgerBody([
        'description' => 'Gift for Mormor',
        'payer' => ledgerParty($this->alex),
        'total_minor' => 100000,
        'split' => 'amounts',
        'parts' => [
            ['party' => ledgerParty($this->mormor), 'amount_minor' => 40000],
            ['party' => ledgerParty($this->sam), 'amount_minor' => 30000],
            ['party' => ledgerParty($this->alex), 'amount_minor' => 30000],
        ],
    ]))->assertCreated();

    expect(collect($gift->json('data.shares'))->map(fn (array $share): array => [$share['party']['name'], $share['amount']['minor']])->all())
        ->toBe([['Mormor', 40000], ['Sam', 30000], ['Alex', 30000]]);

    // The percentages may come as strings or as numbers.
    $percentages = $this->withHeaders($headers)->postJson('/api/v1/ledger/entries', ledgerBody([
        'description' => 'Three ways',
        'total_minor' => 10000,
        'split' => 'percentages',
        'parts' => [
            ['party' => ledgerParty($this->sam), 'percent' => '33.33'],
            ['party' => ledgerParty($this->alex), 'percent' => 33.33],
            ['party' => ledgerParty($this->mormor), 'percent' => '33.34'],
        ],
    ]))->assertCreated();

    expect(collect($percentages->json('data.shares'))->pluck('amount.minor')->all())->toBe([3333, 3333, 3334])
        ->and(collect($percentages->json('data.shares'))->sum('amount.minor'))->toBe(10000)
        ->and(LedgerEntry::query()->count())->toBe(2);
});

it('creates an iou and a payment', function (): void {
    $headers = ledgerBearer($this->sam, 'create');

    $iou = $this->withHeaders($headers)->postJson('/api/v1/ledger/entries', [
        'kind' => 'debt',
        'occurred_on' => '2026-12-11',
        'description' => 'Lunch money',
        'payer' => ledgerParty($this->sam),
        'total_minor' => 5000,
        'currency' => 'SEK',
        'parts' => [['party' => ledgerParty($this->alex)]],
    ])->assertCreated();

    // The split is ignored for a debt and a payment, and may be sent anyway.
    $payment = $this->withHeaders($headers)->postJson('/api/v1/ledger/entries', [
        'kind' => 'payment',
        'occurred_on' => '2026-12-12',
        'description' => 'Paid back',
        'payer' => ledgerParty($this->alex),
        'total_minor' => 5000,
        'currency' => 'SEK',
        'split' => 'percentages',
        'parts' => [['party' => ledgerParty($this->sam)]],
    ])->assertCreated();

    expect($iou->json('data.kind'))->toBe('debt')
        ->and($iou->json('data.shares'))->toHaveCount(1)
        ->and($iou->json('data.shares.0.party.name'))->toBe('Alex')
        ->and($iou->json('data.shares.0.amount'))->toBe(['minor' => 5000, 'currency' => 'SEK'])
        ->and($payment->json('data.kind'))->toBe('payment')
        ->and($payment->json('data.payer.name'))->toBe('Alex')
        ->and($payment->json('data.shares.0.party.name'))->toBe('Sam');
});

it('rejects a party of another household with 422', function (): void {
    $headers = ledgerBearer($this->sam, 'create');

    $this->withHeaders($headers)->postJson('/api/v1/ledger/entries', ledgerBody(['payer' => ledgerParty($this->stranger)]))
        ->assertUnprocessable()
        ->assertExactJson(['message' => 'Everyone in an entry must be a member or contact of the household.']);

    $this->withHeaders($headers)->postJson('/api/v1/ledger/entries', ledgerBody(['parts' => [['party' => ledgerParty($this->sam)], ['party' => ledgerParty($this->strangerContact)]]]))
        ->assertUnprocessable()
        ->assertExactJson(['message' => 'Everyone in an entry must be a member or contact of the household.']);

    // An id that exists nowhere is the same answer: nothing says which ids exist.
    $this->withHeaders($headers)->postJson('/api/v1/ledger/entries', ledgerBody(['parts' => [['party' => ledgerParty($this->sam)], ['party' => ['type' => 'contact', 'id' => 999999]]]]))
        ->assertUnprocessable();

    expect(LedgerEntry::query()->count())->toBe(0)
        ->and(LedgerShare::query()->count())->toBe(0);
});

it('rejects shares that do not add up with 422', function (): void {
    $headers = ledgerBearer($this->sam, 'create');

    $this->withHeaders($headers)->postJson('/api/v1/ledger/entries', ledgerBody([
        'split' => 'amounts',
        'parts' => [
            ['party' => ledgerParty($this->sam), 'amount_minor' => 4000],
            ['party' => ledgerParty($this->alex), 'amount_minor' => 5000],
        ],
    ]))->assertUnprocessable()->assertExactJson(['message' => 'The amounts of the shares must add up to the total.']);

    $this->withHeaders($headers)->postJson('/api/v1/ledger/entries', ledgerBody([
        'split' => 'percentages',
        'parts' => [
            ['party' => ledgerParty($this->sam), 'percent' => '50'],
            ['party' => ledgerParty($this->alex), 'percent' => '49.99'],
        ],
    ]))->assertUnprocessable()->assertExactJson(['message' => 'The percentages of the shares must add up to exactly 100.']);

    $this->withHeaders($headers)->postJson('/api/v1/ledger/entries', ledgerBody(['parts' => [['party' => ledgerParty($this->sam)]]]))
        ->assertUnprocessable()
        ->assertExactJson(['message' => 'An expense needs someone besides the payer who holds a share.']);

    $this->withHeaders($headers)->postJson('/api/v1/ledger/entries', ledgerBody([
        'kind' => 'payment',
        'parts' => [['party' => ledgerParty($this->sam)]],
    ]))->assertUnprocessable()->assertExactJson(['message' => 'The payer cannot owe themselves.']);

    expect(LedgerEntry::query()->count())->toBe(0);
});

it('refuses a hand typed rate that cannot be right and an entry that is worth nothing', function (): void {
    $headers = ledgerBearer($this->sam, 'create');

    $this->withHeaders($headers)->postJson('/api/v1/ledger/entries', ledgerBody(['rate' => '10']))
        ->assertUnprocessable()
        ->assertExactJson(['message' => 'A rate cannot be given for an amount in the base currency.']);

    $this->withHeaders($headers)->postJson('/api/v1/ledger/entries', ledgerBody(['currency' => 'EUR', 'total_minor' => 100, 'rate' => '0.001']))
        ->assertUnprocessable()
        ->assertExactJson(['message' => 'The total is worth less than the smallest unit of the base currency.']);

    expect(LedgerEntry::query()->count())->toBe(0);
});

it('keeps a hand typed rate and shows it', function (): void {
    Http::fake();

    $response = $this->withHeaders(ledgerBearer($this->sam, 'create'))
        ->postJson('/api/v1/ledger/entries', ledgerBody(['currency' => 'EUR', 'total_minor' => 1000, 'rate' => '10.5']))
        ->assertCreated();

    expect($response->json('data.total'))->toBe(['minor' => 1000, 'currency' => 'EUR'])
        ->and($response->json('data.base_total'))->toBe(['minor' => 10500, 'currency' => 'SEK'])
        ->and($response->json('data.rate'))->toBe('10.50000000')
        ->and($response->json('data.rate_date'))->toBe('2026-12-10')
        ->and($response->json('data.rate_overridden'))->toBeTrue()
        ->and($response->json('data.shares.0.amount.currency'))->toBe('EUR')
        ->and($response->json('data.shares.0.base_amount'))->toBe(['minor' => 5250, 'currency' => 'SEK']);

    Http::assertNothingSent();
});

it('returns 503 and writes nothing when the rate is unavailable', function (): void {
    Http::fake(['api.frankfurter.dev/*' => Http::response('', 500)]);
    $auditsBefore = Audit::query()->count();

    $this->withHeaders(ledgerBearer($this->sam, 'create'))
        ->postJson('/api/v1/ledger/entries', ledgerBody(['currency' => 'EUR']))
        ->assertStatus(503)
        ->assertExactJson(['message' => 'No exchange rate from EUR to SEK is available right now. Try again later.']);

    expect(LedgerEntry::query()->count())->toBe(0)
        ->and(LedgerShare::query()->count())->toBe(0)
        ->and(Audit::query()->count())->toBe($auditsBefore);
});

it('validates the body', function (array $overrides, string $field): void {
    $this->withHeaders(ledgerBearer($this->sam, 'create'))
        ->postJson('/api/v1/ledger/entries', ledgerBody($overrides))
        ->assertUnprocessable()
        ->assertJsonValidationErrors([$field]);

    expect(LedgerEntry::query()->count())->toBe(0);
})->with([
    'an unknown kind' => [['kind' => 'gift'], 'kind'],
    'a day that does not exist' => [['occurred_on' => '2026-02-30'], 'occurred_on'],
    'a date time' => [['occurred_on' => '2026-12-10T10:00:00'], 'occurred_on'],
    'a day without zeros' => [['occurred_on' => '2026-1-5'], 'occurred_on'],
    'a day before 2000' => [['occurred_on' => '1999-12-31'], 'occurred_on'],
    'a day more than a year ahead' => [['occurred_on' => '2027-12-18'], 'occurred_on'],
    'a day that is not a string' => [['occurred_on' => 20261210], 'occurred_on'],
    'an empty description' => [['description' => ''], 'description'],
    'a long description' => [['description' => str_repeat('a', 256)], 'description'],
    'a total of zero' => [['total_minor' => 0], 'total_minor'],
    'a negative total' => [['total_minor' => -5], 'total_minor'],
    'a total above the limit' => [['total_minor' => 100000000000], 'total_minor'],
    'a total with decimals' => [['total_minor' => 100.5], 'total_minor'],
    'a total as a string with decimals' => [['total_minor' => '100.5'], 'total_minor'],
    'a total as an exponent string' => [['total_minor' => '1e3'], 'total_minor'],
    'a total as a huge float' => [['total_minor' => 1.0e30], 'total_minor'],
    'a total as a huge string' => [['total_minor' => '99999999999999999999'], 'total_minor'],
    'a total as a string above the limit' => [['total_minor' => '100000000000'], 'total_minor'],
    'a party id as a huge float' => [['payer' => ['type' => 'member', 'id' => 1.0e30]], 'payer.id'],
    'a party id as a huge string' => [['payer' => ['type' => 'member', 'id' => '99999999999999999999']], 'payer.id'],
    'a party id above the limit' => [['payer' => ['type' => 'member', 'id' => '1000000000000000000']], 'payer.id'],
    'an amount as a huge float' => [['split' => 'amounts', 'parts' => [['party' => ['type' => 'member', 'id' => 1], 'amount_minor' => 1.0e30]]], 'parts.0.amount_minor'],
    'a lowercase currency' => [['currency' => 'sek'], 'currency'],
    'a rate that is not a number' => [['currency' => 'EUR', 'rate' => 'abc'], 'rate'],
    'a rate of zero' => [['currency' => 'EUR', 'rate' => '0.00'], 'rate'],
    'a negative rate' => [['currency' => 'EUR', 'rate' => '-1'], 'rate'],
    'an unknown split' => [['split' => 'random'], 'split'],
    'no split for an expense' => [['split' => null], 'split'],
    'no parts' => [['parts' => []], 'parts'],
    'too many parts' => [['parts' => array_fill(0, 51, ['party' => ['type' => 'contact', 'id' => 1]])], 'parts'],
    'a party without a type' => [['parts' => [['party' => ['id' => 1]]]], 'parts.0.party.type'],
    'an unknown party type' => [['payer' => ['type' => 'pet', 'id' => 1]], 'payer.type'],
    'a party id of zero' => [['payer' => ['type' => 'member', 'id' => 0]], 'payer.id'],
    'a party id that is not a number' => [['payer' => ['type' => 'member', 'id' => 'abc']], 'payer.id'],
    'a negative amount' => [['split' => 'amounts', 'parts' => [['party' => ['type' => 'member', 'id' => 1], 'amount_minor' => -1]]], 'parts.0.amount_minor'],
    'a percentage that is not a number' => [['split' => 'percentages', 'parts' => [['party' => ['type' => 'member', 'id' => 1], 'percent' => 'half']]], 'parts.0.percent'],
]);

it('reads ids and amounts sent as numeric strings or whole floats as integers', function (): void {
    $response = $this->withHeaders(ledgerBearer($this->alex, 'create'))
        ->postJson('/api/v1/ledger/entries', ledgerBody([
            'payer' => ['type' => 'member', 'id' => (string) $this->alex->id],
            'total_minor' => '10000',
            'split' => 'amounts',
            'parts' => [
                ['party' => ['type' => 'member', 'id' => (string) $this->sam->id], 'amount_minor' => '4000'],
                ['party' => ['type' => 'contact', 'id' => (float) $this->mormor->id], 'amount_minor' => 6000.0],
            ],
        ]))
        ->assertCreated();

    expect($response->json('data.payer.id'))->toBe($this->alex->id)
        ->and($response->json('data.total'))->toBe(['minor' => 10000, 'currency' => 'SEK'])
        ->and(collect($response->json('data.shares'))->map(fn (array $share): array => [$share['party']['type'], $share['party']['id'], $share['amount']['minor']])->all())
        ->toBe([['member', $this->sam->id, 4000], ['contact', $this->mormor->id, 6000]]);

    // A percentage stays the string it was sent as.
    $this->withHeaders(ledgerBearer($this->alex, 'create'))
        ->postJson('/api/v1/ledger/entries', ledgerBody([
            'split' => 'percentages',
            'parts' => [
                ['party' => ledgerParty($this->sam), 'percent' => '33.5'],
                ['party' => ledgerParty($this->alex), 'percent' => '66.5'],
            ],
        ]))
        ->assertCreated()
        ->assertJsonPath('data.shares.0.amount.minor', 3350);
});

it('accepts the first and the last day a date may have', function (string $day): void {
    $this->withHeaders(ledgerBearer($this->sam, 'create'))
        ->postJson('/api/v1/ledger/entries', ledgerBody(['occurred_on' => $day]))
        ->assertCreated()
        ->assertJsonPath('data.occurred_on', $day);
})->with(['2000-01-01', '2027-12-17']);

it('shows an entry with its shares', function (): void {
    $entry = ledgerRecord(['description' => 'Pizza']);

    $this->withHeaders(ledgerBearer($this->alex, 'read'))
        ->getJson('/api/v1/ledger/entries/'.$entry->id)
        ->assertOk()
        ->assertJsonPath('data.id', $entry->id)
        ->assertJsonPath('data.description', 'Pizza')
        ->assertJsonPath('data.payer.name', 'Sam')
        ->assertJsonCount(2, 'data.shares')
        ->assertJsonMissingPath('data.pair_effect');
});

it('replaces an entry on update and keeps one audit trail', function (): void {
    $entry = ledgerRecord();
    $id = $entry->id;
    $this->travelTo('2026-12-18 10:00:00');

    $response = $this->withHeaders(ledgerBearer($this->alex, 'update'))
        ->putJson('/api/v1/ledger/entries/'.$id, ledgerBody([
            'description' => 'Dinner and drinks',
            'total_minor' => 30000,
            'split' => 'amounts',
            'parts' => [
                ['party' => ledgerParty($this->mormor), 'amount_minor' => 10000],
                ['party' => ledgerParty($this->alex), 'amount_minor' => 20000],
            ],
        ]))
        ->assertOk()
        ->assertJsonPath('data.id', $id)
        ->assertJsonPath('data.description', 'Dinner and drinks')
        ->assertJsonPath('data.total.minor', 30000)
        // The author stays the one who made the entry.
        ->assertJsonPath('data.created_by', $this->sam->id);

    expect(collect($response->json('data.shares'))->map(fn (array $share): array => [$share['party']['name'], $share['amount']['minor']])->all())
        ->toBe([['Mormor', 10000], ['Alex', 20000]])
        ->and(LedgerEntry::query()->count())->toBe(1)
        ->and(LedgerShare::query()->where('ledger_entry_id', $id)->count())->toBe(2);

    $updates = Audit::query()->where('auditable_type', 'ledger_entry')->where('auditable_id', $id)->where('event', 'updated')->get();

    expect($updates)->toHaveCount(1)
        ->and($updates->first()?->user_id)->toBe($this->alex->id)
        ->and($updates->first()?->channel)->toBe('api')
        ->and($updates->first()?->old_values['description'] ?? null)->toBe('Dinner')
        ->and($updates->first()?->new_values['description'] ?? null)->toBe('Dinner and drinks')
        ->and(Audit::query()->where('auditable_type', 'ledger_entry')->where('auditable_id', $id)->count())->toBe(2)
        ->and(Audit::query()->where('auditable_type', 'ledger_share')->where('event', 'deleted')->count())->toBe(2);
});

it('keeps the old entry when an update is invalid', function (): void {
    $entry = ledgerRecord();

    $this->withHeaders(ledgerBearer($this->sam, 'update'))
        ->putJson('/api/v1/ledger/entries/'.$entry->id, ledgerBody(['description' => 'Changed', 'split' => 'amounts', 'parts' => [['party' => ledgerParty($this->alex), 'amount_minor' => 1]]]))
        ->assertUnprocessable();

    expect($entry->fresh()?->description)->toBe('Dinner')
        ->and($entry->shares()->count())->toBe(2);
});

it('deletes an entry', function (): void {
    $entry = ledgerRecord();

    $this->withHeaders(ledgerBearer($this->alex, 'delete'))
        ->deleteJson('/api/v1/ledger/entries/'.$entry->id)
        ->assertNoContent();

    expect(LedgerEntry::query()->count())->toBe(0)
        ->and(LedgerShare::query()->count())->toBe(0)
        ->and(Audit::query()->where('auditable_type', 'ledger_entry')->where('auditable_id', $entry->id)->where('event', 'deleted')->sole()->channel)->toBe('api');
});

it('filters by kind, party pair and dates and pages with a cursor', function (): void {
    $dinner = ledgerRecord(['description' => 'Dinner', 'occurred_on' => '2026-12-01']);
    $iou = ledgerRecord(['kind' => EntryKind::Debt, 'description' => 'Lunch', 'occurred_on' => '2026-12-05', 'total_minor' => 5000, 'parts' => [['party' => Party::of(PartyType::Member, $this->alex->id)]]]);
    $gift = ledgerRecord([
        'description' => 'Gift',
        'occurred_on' => '2026-12-05',
        'payer' => Party::of(PartyType::Member, $this->alex->id),
        'split' => SplitMode::Equal,
        'parts' => [['party' => Party::of(PartyType::Contact, $this->mormor->id)], ['party' => Party::of(PartyType::Member, $this->alex->id)]],
    ]);
    $headers = ledgerBearer($this->sam, 'read');
    $ids = fn (string $query): array => collect($this->withHeaders($headers)->getJson('/api/v1/ledger/entries?'.$query)->assertOk()->json('data'))->pluck('id')->all();

    // Newest day first, then the later entry first.
    expect($ids(''))->toBe([$gift->id, $iou->id, $dinner->id])
        ->and($ids('kind=debt'))->toBe([$iou->id])
        ->and($ids('kind=expense'))->toBe([$gift->id, $dinner->id])
        ->and($ids('party=contact:'.$this->mormor->id))->toBe([$gift->id])
        ->and($ids('party=member:'.$this->sam->id))->toBe([$iou->id, $dinner->id])
        ->and($ids('party=member:'.$this->alex->id.'&with=member:'.$this->sam->id))->toBe([$iou->id, $dinner->id])
        ->and($ids('party=member:'.$this->alex->id.'&with=contact:'.$this->mormor->id))->toBe([$gift->id])
        ->and($ids('party=member:'.$this->sam->id.'&with=contact:'.$this->mormor->id))->toBe([])
        ->and($ids('from=2026-12-05'))->toBe([$gift->id, $iou->id])
        ->and($ids('to=2026-12-04'))->toBe([$dinner->id])
        ->and($ids('from=2026-12-02&to=2026-12-05&kind=expense'))->toBe([$gift->id]);

    foreach (['kind=gift', 'party=sam', 'party=member:0', 'party=member:1&with=member:1', 'with=member:1', 'from=yesterday', 'from=2026-12-05&to=2026-12-01'] as $bad) {
        $this->withHeaders($headers)->getJson('/api/v1/ledger/entries?'.$bad)->assertUnprocessable();
    }
});

it('pages the entries 50 at a time with a cursor', function (): void {
    $payer = Party::of(PartyType::Member, $this->sam->id);

    foreach (range(1, 52) as $day) {
        LedgerEntry::factory()->for($this->household)->paidBy($payer)->create(['occurred_on' => '2026-11-01', 'description' => 'Entry '.$day]);
    }

    $headers = ledgerBearer($this->sam, 'read');
    $first = $this->withHeaders($headers)->getJson('/api/v1/ledger/entries')->assertOk();

    expect($first->json('data'))->toHaveCount(50)
        ->and($first->json('meta.next_cursor'))->not->toBeNull();

    $second = $this->withHeaders($headers)->getJson('/api/v1/ledger/entries?cursor='.$first->json('meta.next_cursor'))->assertOk();
    $all = [...collect($first->json('data'))->pluck('id')->all(), ...collect($second->json('data'))->pluck('id')->all()];

    expect($second->json('data'))->toHaveCount(2)
        ->and($second->json('meta.next_cursor'))->toBeNull()
        ->and(count(array_unique($all)))->toBe(52)
        ->and($all)->toBe(collect($all)->sortDesc()->values()->all());
});

it('adds the pair effect when both parties are given', function (): void {
    $dinner = ledgerRecord(['description' => 'Dinner']);
    $payback = ledgerRecord([
        'kind' => EntryKind::Payment,
        'description' => 'Paid back',
        'occurred_on' => '2026-12-12',
        'payer' => Party::of(PartyType::Member, $this->alex->id),
        'total_minor' => 2000,
        'parts' => [['party' => Party::of(PartyType::Member, $this->sam->id)]],
    ]);
    $headers = ledgerBearer($this->sam, 'read');

    $fromSam = $this->withHeaders($headers)
        ->getJson('/api/v1/ledger/entries?party=member:'.$this->sam->id.'&with=member:'.$this->alex->id)
        ->assertOk();
    $fromAlex = $this->withHeaders($headers)
        ->getJson('/api/v1/ledger/entries?party=member:'.$this->alex->id.'&with=member:'.$this->sam->id)
        ->assertOk();

    // Alex owes Sam 50 kr for the dinner, and paid 20 kr back: from Sam's side +5000 and -2000.
    expect($fromSam->json('data.0.id'))->toBe($payback->id)
        ->and($fromSam->json('data.0.pair_effect'))->toBe(['minor' => -2000, 'currency' => 'SEK'])
        ->and($fromSam->json('data.1.id'))->toBe($dinner->id)
        ->and($fromSam->json('data.1.pair_effect'))->toBe(['minor' => 5000, 'currency' => 'SEK'])
        ->and($fromAlex->json('data.0.pair_effect'))->toBe(['minor' => 2000, 'currency' => 'SEK'])
        ->and($fromAlex->json('data.1.pair_effect'))->toBe(['minor' => -5000, 'currency' => 'SEK']);

    // A listing of one party alone has no pair to be an effect on.
    $this->withHeaders($headers)
        ->getJson('/api/v1/ledger/entries?party=member:'.$this->sam->id)
        ->assertOk()
        ->assertJsonMissingPath('data.0.pair_effect');
});

it('does not show another households entry', function (): void {
    $foreign = LedgerEntry::factory()->for($this->otherHousehold)->create();
    $own = ledgerRecord();

    foreach (['getJson' => 'read', 'deleteJson' => 'delete'] as $method => $ability) {
        $this->withHeaders(ledgerBearer($this->sam, $ability))
            ->{$method}('/api/v1/ledger/entries/'.$foreign->id)
            ->assertNotFound()
            ->assertExactJson(['message' => 'Not found.']);
    }

    $this->withHeaders(ledgerBearer($this->sam, 'update'))
        ->putJson('/api/v1/ledger/entries/'.$foreign->id, ledgerBody())
        ->assertNotFound()
        ->assertExactJson(['message' => 'Not found.']);

    $ids = collect($this->withHeaders(ledgerBearer($this->sam, 'read'))->getJson('/api/v1/ledger/entries')->assertOk()->json('data'))->pluck('id')->all();

    expect($ids)->toBe([$own->id])
        ->and(LedgerEntry::query()->whereKey($foreign->id)->exists())->toBeTrue();
});

it('requires the matching ability for each route', function (): void {
    $entry = ledgerRecord();
    $url = '/api/v1/ledger/entries/'.$entry->id;

    $this->withHeaders(ledgerBearer($this->sam, 'create', 'update', 'delete'))->getJson('/api/v1/ledger/entries')->assertForbidden();
    $this->withHeaders(ledgerBearer($this->sam, 'create', 'update', 'delete'))->getJson($url)->assertForbidden();
    $this->withHeaders(ledgerBearer($this->sam, 'read', 'update', 'delete'))->postJson('/api/v1/ledger/entries', ledgerBody())->assertForbidden();
    $this->withHeaders(ledgerBearer($this->sam, 'read', 'create', 'delete'))->putJson($url, ledgerBody())->assertForbidden();
    $this->withHeaders(ledgerBearer($this->sam, 'read', 'create', 'update'))->deleteJson($url)->assertForbidden();
    $this->withHeaders(ledgerBearer($this->sam, '*'))->getJson('/api/v1/ledger/entries')->assertForbidden();

    // The headers of the last call stay on the test until they are flushed.
    $this->flushHeaders();
    resolve('auth')->forgetGuards();
    $this->getJson('/api/v1/ledger/entries')->assertUnauthorized();

    expect(LedgerEntry::query()->count())->toBe(1);
});

it('answers 404 for an entry id that is not an id', function (): void {
    foreach (['abc', '0x1', '1234567890123456789'] as $id) {
        $this->withHeaders(ledgerBearer($this->sam, 'read'))->getJson('/api/v1/ledger/entries/'.$id)->assertNotFound();
    }
});

it('lists entries with a constant number of queries', function (): void {
    $queries = function (): int {
        resolve('auth')->forgetGuards();
        $headers = ledgerBearer($this->sam, 'read');

        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->withHeaders($headers)->getJson('/api/v1/ledger/entries?party=member:'.$this->sam->id.'&with=contact:'.$this->mormor->id)->assertOk();
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    };

    $entry = fn (int $n): LedgerEntry => ledgerRecord([
        'description' => 'Entry '.$n,
        'currency' => $n % 2 === 0 ? 'EUR' : 'SEK',
        'rate' => $n % 2 === 0 ? '11.5' : null,
        'split' => SplitMode::Equal,
        'parts' => [
            ['party' => Party::of(PartyType::Member, $this->sam->id)],
            ['party' => Party::of(PartyType::Member, $this->alex->id)],
            ['party' => Party::of(PartyType::Contact, $this->mormor->id)],
        ],
    ]);

    $entry(1);
    $withOne = $queries();

    foreach (range(2, 20) as $n) {
        $entry($n);
    }

    expect(LedgerEntry::query()->count())->toBe(20)
        ->and($queries())->toBe($withOne);
});

it('names the payer and the shares of a contact in the list', function (): void {
    ledgerRecord([
        'description' => 'Granny paid',
        'payer' => Party::of(PartyType::Contact, $this->mormor->id),
        'parts' => [['party' => Party::of(PartyType::Member, $this->sam->id)], ['party' => Party::of(PartyType::Member, $this->alex->id)]],
    ]);

    $this->withHeaders(ledgerBearer($this->sam, 'read'))
        ->getJson('/api/v1/ledger/entries')
        ->assertOk()
        ->assertJsonPath('data.0.payer', ['type' => 'contact', 'id' => $this->mormor->id, 'name' => 'Mormor'])
        ->assertJsonPath('data.0.shares.1.party.name', 'Alex');
});

it('is exposed as mcp tools', function (): void {
    $manifest = resolve(ToolManifest::class);

    foreach (['list', 'show', 'create', 'update', 'delete'] as $verb) {
        expect($manifest->tool('homechecker_ledger_entries_'.$verb))->not->toBeNull();
    }

    expect($manifest->tool('homechecker_ledger_balances_list'))->not->toBeNull();

    $call = fn (string $tool, array|stdClass $arguments, string ...$abilities) => $this->postJson('/mcp', [
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => 'tools/call',
        'params' => ['name' => $tool, 'arguments' => $arguments],
    ], ledgerBearer($this->sam, ...$abilities))->assertOk();

    $created = $call('homechecker_ledger_entries_create', ['body' => ledgerBody(['description' => 'Through mcp'])], 'create');
    $id = json_decode((string) $created->json('result.content.0.text'), true)['data']['id'];
    $list = $call('homechecker_ledger_entries_list', ['party' => 'member:'.$this->sam->id, 'with' => 'member:'.$this->alex->id], 'read');
    $rejected = $call('homechecker_ledger_entries_create', ['body' => ledgerBody(['total_minor' => 0])], 'create');

    expect($created->json('result.isError'))->toBeFalse()
        ->and(json_decode((string) $list->json('result.content.0.text'), true)['data'][0]['pair_effect'])->toBe(['minor' => 5000, 'currency' => 'SEK'])
        ->and($rejected->json('result.isError'))->toBeTrue()
        ->and(Audit::query()->where('auditable_type', 'ledger_entry')->where('auditable_id', $id)->sole()->tool)->toBe('homechecker_ledger_entries_create')
        ->and(Audit::query()->where('auditable_type', 'ledger_entry')->where('auditable_id', $id)->sole()->channel)->toBe('mcp');
});

it('refuses an amount that overflows 64 bits once converted, with 422 and no rows', function (): void {
    Http::fake();
    $headers = ledgerBearer($this->sam, 'create');
    $auditsBefore = Audit::query()->count();

    // JPY has no minor unit, so the rate is shifted by 100 before it multiplies: 99 999 999 999 x 999 999 x 100 is far beyond a bigint.
    $this->withHeaders($headers)
        ->postJson('/api/v1/ledger/entries', ledgerBody(['currency' => 'JPY', 'total_minor' => 99999999999, 'rate' => '999999']))
        ->assertUnprocessable()
        ->assertExactJson(['message' => 'The total is too large once converted to SEK.']);

    // The same through MCP is an error result, not a JSON-RPC error or a 5xx.
    $this->postJson('/mcp', [
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => 'tools/call',
        'params' => ['name' => 'homechecker_ledger_entries_create', 'arguments' => ['body' => ledgerBody(['currency' => 'JPY', 'total_minor' => 99999999999, 'rate' => '999999'])]],
    ], ledgerBearer($this->sam, 'create'))->assertOk()->assertJsonPath('result.isError', true);

    expect(LedgerEntry::query()->count())->toBe(0)
        ->and(LedgerShare::query()->count())->toBe(0)
        ->and(Audit::query()->count())->toBe($auditsBefore);
});

it('refuses a base total above the cap even when it fits in 64 bits', function (): void {
    Http::fake();

    // 99 999 999 999 EUR minor units at 1 000 000 is 1e17 in SEK: a valid bigint, but not a sane amount.
    $this->withHeaders(ledgerBearer($this->sam, 'create'))
        ->postJson('/api/v1/ledger/entries', ledgerBody(['currency' => 'EUR', 'total_minor' => 99999999999, 'rate' => '1000000']))
        ->assertUnprocessable()
        ->assertExactJson(['message' => 'The total is too large once converted to SEK.']);

    expect(LedgerEntry::query()->count())->toBe(0);
});

it('keeps the balances working however many entries sit at the cap', function (): void {
    Http::fake();
    $headers = ledgerBearer($this->sam, 'create');

    // The largest entry there is, in the base currency and (at a rate of exactly 1) in a foreign one.
    foreach (range(1, 5) as $n) {
        $this->withHeaders($headers)
            ->postJson('/api/v1/ledger/entries', ledgerBody(['kind' => 'debt', 'total_minor' => 99999999999, 'parts' => [['party' => ledgerParty($this->alex)]]]))
            ->assertCreated();
        $this->withHeaders($headers)
            ->postJson('/api/v1/ledger/entries', ledgerBody(['kind' => 'debt', 'currency' => 'EUR', 'rate' => '1', 'total_minor' => 99999999999, 'parts' => [['party' => ledgerParty($this->alex)]]]))
            ->assertCreated();
    }

    $balances = $this->withHeaders(ledgerBearer($this->sam, 'read'))->getJson('/api/v1/ledger/balances')->assertOk();

    expect($balances->json('data.0.amount'))->toBe(['minor' => 10 * 99999999999, 'currency' => 'SEK']);
});

it('refuses a duplicate party in an entry with 422', function (): void {
    $this->withHeaders(ledgerBearer($this->sam, 'create'))
        ->postJson('/api/v1/ledger/entries', ledgerBody(['parts' => [['party' => ledgerParty($this->sam)], ['party' => ledgerParty($this->alex)], ['party' => ledgerParty($this->alex)]]]))
        ->assertUnprocessable()
        ->assertExactJson(['message' => 'A person can only appear once in an entry.']);

    expect(LedgerEntry::query()->count())->toBe(0);
});

it('answers 422, not 500, to a list day that is before 2000 or has no year', function (string $parameter, string $day): void {
    $this->withHeaders(ledgerBearer($this->sam, 'read'))
        ->getJson('/api/v1/ledger/entries?'.$parameter.'='.$day)
        ->assertUnprocessable()
        ->assertJsonValidationErrors([$parameter]);

    $call = $this->postJson('/mcp', [
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => 'tools/call',
        'params' => ['name' => 'homechecker_ledger_entries_list', 'arguments' => [$parameter => $day]],
    ], ledgerBearer($this->sam, 'read'))->assertOk();

    expect($call->json('result.isError'))->toBeTrue()
        ->and((string) $call->json('result.content.0.text'))->toContain('422');

    $this->actingAs($this->sam)->get('/ledger?'.$parameter.'='.$day)->assertRedirect('/ledger');
})->with([
    'from in year 0' => ['from', '0000-01-01'],
    'to in year 0' => ['to', '0000-01-01'],
    'from in 1999' => ['from', '1999-12-31'],
]);

it('still lists from the first day of 2000', function (): void {
    ledgerRecord(['occurred_on' => '2000-01-01']);

    $this->withHeaders(ledgerBearer($this->sam, 'read'))
        ->getJson('/api/v1/ledger/entries?from=2000-01-01&to=2000-01-01')
        ->assertOk()
        ->assertJsonCount(1, 'data');
});

/**
 * A cursor as the paginator writes it: base64 of the JSON, `-` and `_` for `+` and `/`, no padding.
 *
 * @param  array<string, mixed>|string  $payload
 */
function ledgerCursor(array|string $payload): string
{
    return str_replace(['+', '/', '='], ['-', '_', ''], base64_encode(is_string($payload) ? $payload : json_encode($payload, JSON_THROW_ON_ERROR)));
}

it('answers 422, not 500, to a cursor the paginator did not write', function (string $cursor): void {
    $this->withHeaders(ledgerBearer($this->sam, 'read'))
        ->getJson('/api/v1/ledger/entries?cursor='.urlencode($cursor))
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['cursor']);

    $call = $this->postJson('/mcp', [
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => 'tools/call',
        'params' => ['name' => 'homechecker_ledger_entries_list', 'arguments' => ['cursor' => $cursor]],
    ], ledgerBearer($this->sam, 'read'))->assertOk();

    expect($call->json('result.isError'))->toBeTrue();

    $this->actingAs($this->sam)->get('/ledger?cursor='.urlencode($cursor))->assertRedirect('/ledger');
})->with([
    'text that is not base64 json' => ['not a cursor!'],
    'json that is not an object' => [fn (): string => ledgerCursor('"x"')],
    'an object without any key' => [fn (): string => ledgerCursor(['_pointsToNextItems' => true])],
    'an object without the direction' => [fn (): string => ledgerCursor(['occurred_on' => '2026-12-10 00:00:00', 'id' => 3])],
    'an extra key' => [fn (): string => ledgerCursor(['occurred_on' => '2026-12-10 00:00:00', 'id' => 3, 'kind' => 'x', '_pointsToNextItems' => true])],
    'a day that is not a day' => [fn (): string => ledgerCursor(['occurred_on' => 'x', 'id' => 3, '_pointsToNextItems' => true])],
    'a day in year 0' => [fn (): string => ledgerCursor(['occurred_on' => '0000-01-01 00:00:00', 'id' => 3, '_pointsToNextItems' => true])],
    'a day with SQL in it' => [fn (): string => ledgerCursor(['occurred_on' => "2026-12-10' OR 1=1 --", 'id' => 3, '_pointsToNextItems' => true])],
    'an id that is text' => [fn (): string => ledgerCursor(['occurred_on' => '2026-12-10 00:00:00', 'id' => 'abc', '_pointsToNextItems' => true])],
    'an id of zero' => [fn (): string => ledgerCursor(['occurred_on' => '2026-12-10 00:00:00', 'id' => 0, '_pointsToNextItems' => true])],
    'an id that is a list' => [fn (): string => ledgerCursor(['occurred_on' => '2026-12-10 00:00:00', 'id' => [1], '_pointsToNextItems' => true])],
    'a direction that is text' => [fn (): string => ledgerCursor(['occurred_on' => '2026-12-10 00:00:00', 'id' => 3, '_pointsToNextItems' => 'yes'])],
]);

it('pages through the entries with the cursor it hands out', function (): void {
    foreach (range(1, 52) as $n) {
        ledgerRecord(['description' => 'Entry '.$n]);
    }

    $first = $this->withHeaders(ledgerBearer($this->sam, 'read'))->getJson('/api/v1/ledger/entries')->assertOk();
    $next = $first->json('meta.next_cursor');

    $second = $this->withHeaders(ledgerBearer($this->sam, 'read'))->getJson('/api/v1/ledger/entries?cursor='.$next)->assertOk();
    $previous = $second->json('meta.prev_cursor');

    expect($first->json('data'))->toHaveCount(50)
        ->and($second->json('data'))->toHaveCount(2)
        ->and($previous)->toBeString();

    $this->withHeaders(ledgerBearer($this->sam, 'read'))->getJson('/api/v1/ledger/entries?cursor='.$previous)->assertOk()->assertJsonCount(50, 'data');
    $this->actingAs($this->sam)->get('/ledger?cursor='.$next)->assertOk();
});

it('refuses a code that is no currency with 422 on the currency, with or without a rate', function (): void {
    Http::fake();
    $headers = ledgerBearer($this->sam, 'create');

    // Without a rate the source would answer 404, which is not "try again later"; with one the entry would be stored.
    foreach ([[], ['rate' => '10.5']] as $extra) {
        $this->withHeaders($headers)
            ->postJson('/api/v1/ledger/entries', ledgerBody(['currency' => 'XYZ', ...$extra]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['currency'])
            ->assertJsonPath('errors.currency.0', 'Unknown currency code.');
    }

    Http::assertNothingSent();

    expect(LedgerEntry::query()->count())->toBe(0);
});
