<?php

declare(strict_types=1);

use App\Audit\Audit;
use App\Currency\RateUnavailable;
use App\Households\Contact;
use App\Households\Household;
use App\Ledger\BalanceCalculator;
use App\Ledger\EntryKind;
use App\Ledger\EntryRecorder;
use App\Ledger\Exceptions\InvalidLedgerEntry;
use App\Ledger\LedgerEntry;
use App\Ledger\LedgerShare;
use App\Ledger\Party;
use App\Ledger\PartyType;
use App\Ledger\SplitMode;
use App\Models\User;
use App\Money\Money;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;

beforeEach(function (): void {
    $this->travelTo('2026-12-17 10:00:00');

    $this->household = Household::factory()->create(['name' => 'Home']);
    $this->sam = User::factory()->inHousehold($this->household)->create(['name' => 'Sam']);
    $this->alex = User::factory()->inHousehold($this->household)->create(['name' => 'Alex']);
    $this->mormor = Contact::factory()->for($this->household)->create(['name' => 'Mormor']);

    $this->otherHousehold = Household::factory()->create(['name' => 'Other']);
    $this->stranger = User::factory()->inHousehold($this->otherHousehold)->create(['name' => 'Stranger']);
    $this->strangerContact = Contact::factory()->for($this->otherHousehold)->create(['name' => 'Granny']);

    $this->recorder = resolve(EntryRecorder::class);
});

function recMember(User $user): Party
{
    return Party::of(PartyType::Member, $user->id);
}

function recContact(Contact $contact): Party
{
    return Party::of(PartyType::Contact, $contact->id);
}

/**
 * The input of an equal split expense of 100 kr paid by Sam, with anything overridden.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function recData(array $overrides = []): array
{
    return [
        'kind' => EntryKind::Expense,
        'occurred_on' => '2026-12-10',
        'description' => 'Dinner',
        'payer' => recMember(User::query()->where('name', 'Sam')->firstOrFail()),
        'total_minor' => 10000,
        'currency' => 'SEK',
        'split' => SplitMode::Equal,
        'parts' => [
            ['party' => recMember(User::query()->where('name', 'Sam')->firstOrFail())],
            ['party' => recMember(User::query()->where('name', 'Alex')->firstOrFail())],
        ],
        ...$overrides,
    ];
}

/**
 * @return array<string, int>
 */
function recShares(LedgerEntry $entry, string $column = 'amount_minor'): array
{
    return $entry->shares()->orderBy('id')->get()
        ->mapWithKeys(fn (LedgerShare $share): array => [$share->party()->key() => (int) $share->{$column}])
        ->all();
}

it('records the gift example', function (): void {
    $entry = $this->recorder->record($this->household, $this->alex, recData([
        'description' => 'Gift for Mormor',
        'payer' => recMember($this->alex),
        'total_minor' => 100000,
        'split' => SplitMode::Amounts,
        'parts' => [
            ['party' => recContact($this->mormor), 'amount_minor' => 40000],
            ['party' => recMember($this->sam), 'amount_minor' => 30000],
            ['party' => recMember($this->alex), 'amount_minor' => 30000],
        ],
    ]));

    expect($entry->exists)->toBeTrue()
        ->and($entry->household_id)->toBe($this->household->id)
        ->and($entry->kind)->toBe(EntryKind::Expense)
        ->and($entry->occurred_on->toDateString())->toBe('2026-12-10')
        ->and($entry->description)->toBe('Gift for Mormor')
        ->and($entry->payer()->key())->toBe('member:'.$this->alex->id)
        ->and($entry->total->equals(Money::of(100000, 'SEK')))->toBeTrue()
        ->and($entry->base_total_minor)->toBe(100000)
        ->and($entry->rate)->toBeNull()
        ->and($entry->rate_date)->toBeNull()
        ->and($entry->rate_overridden)->toBeFalse()
        ->and($entry->created_by)->toBe($this->alex->id)
        ->and(recShares($entry))->toBe([
            'contact:'.$this->mormor->id => 40000,
            'member:'.$this->sam->id => 30000,
            'member:'.$this->alex->id => 30000,
        ]);

    expect(Audit::query()->where('auditable_type', 'ledger_entry')->where('event', 'created')->where('household_id', $this->household->id)->count())->toBe(1)
        ->and(Audit::query()->where('auditable_type', 'ledger_share')->where('event', 'created')->where('household_id', $this->household->id)->count())->toBe(3);

    $pairs = BalanceCalculator::for($this->household)->pairs();

    expect($pairs)->toHaveCount(2)
        ->and(BalanceCalculator::for($this->household)->between(recMember($this->alex), recContact($this->mormor))->minor)->toBe(40000)
        ->and(BalanceCalculator::for($this->household)->between(recMember($this->alex), recMember($this->sam))->minor)->toBe(30000)
        ->and(BalanceCalculator::for($this->household)->between(recMember($this->sam), recMember($this->alex))->minor)->toBe(-30000);
});

it('records an iou and a payment as one share', function (): void {
    $iou = $this->recorder->record($this->household, $this->alex, recData([
        'kind' => EntryKind::Debt,
        'description' => 'Lunch money',
        'payer' => recMember($this->alex),
        'total_minor' => 5000,
        'split' => SplitMode::Percentages,
        'parts' => [['party' => recMember($this->sam), 'percent' => '12']],
    ]));

    // The split mode is ignored: the one holder owes the whole amount.
    expect(recShares($iou))->toBe(['member:'.$this->sam->id => 5000])
        ->and(recShares($iou, 'base_amount_minor'))->toBe(['member:'.$this->sam->id => 5000]);

    $payment = $this->recorder->record($this->household, $this->sam, recData([
        'kind' => EntryKind::Payment,
        'description' => 'Settling up',
        'payer' => recMember($this->sam),
        'total_minor' => 5000,
        'parts' => [['party' => recMember($this->alex)]],
    ]));

    expect(recShares($payment))->toBe(['member:'.$this->alex->id => 5000])
        ->and(BalanceCalculator::for($this->household)->pairs())->toBe([]);
});

/**
 * The input a scenario of an invalid entry changes from the default dinner.
 *
 * @return array<string, mixed>
 */
function recInvalid(string $scenario, object $test): array
{
    $sam = recMember($test->sam);
    $alex = recMember($test->alex);
    $mormor = recContact($test->mormor);

    return match ($scenario) {
        'payment to oneself' => ['kind' => EntryKind::Payment, 'parts' => [['party' => $sam]]],
        'debt to oneself' => ['kind' => EntryKind::Debt, 'parts' => [['party' => $sam]]],
        'debt with two holders' => ['kind' => EntryKind::Debt, 'parts' => [['party' => $alex], ['party' => $mormor]]],
        'payment with no holder' => ['kind' => EntryKind::Payment, 'parts' => []],
        'foreign member share' => ['parts' => [['party' => $sam], ['party' => recMember($test->stranger)]]],
        'foreign contact share' => ['parts' => [['party' => $sam], ['party' => recContact($test->strangerContact)]]],
        'foreign payer' => ['payer' => recMember($test->stranger)],
        'foreign payment holder' => ['kind' => EntryKind::Payment, 'parts' => [['party' => recContact($test->strangerContact)]]],
        'unknown member' => ['parts' => [['party' => $sam], ['party' => Party::of(PartyType::Member, 999999)]]],
        'only the payer holds a share' => ['parts' => [['party' => $sam]]],
        'the only other holder has a zero share' => ['split' => SplitMode::Amounts, 'parts' => [['party' => $sam, 'amount_minor' => 10000], ['party' => $alex, 'amount_minor' => 0]]],
        'duplicate party' => ['parts' => [['party' => $alex], ['party' => $alex]]],
        'zero total' => ['total_minor' => 0],
        'negative total' => ['total_minor' => -100],
        'unknown currency' => ['currency' => 'sek'],
        'a hand typed rate in the base currency' => ['rate' => '1.5'],
        'a malformed rate' => ['currency' => 'EUR', 'rate' => 'abc'],
        'fixed amounts that miss the total' => ['split' => SplitMode::Amounts, 'parts' => [['party' => $alex, 'amount_minor' => 9999]]],
    };
}

it('rejects a payment to oneself and a share for a foreign party', function (string $scenario): void {
    $before = [LedgerEntry::query()->count(), LedgerShare::query()->count(), Audit::query()->count()];

    expect(fn () => $this->recorder->record($this->household, $this->sam, recData(recInvalid($scenario, $this))))
        ->toThrow(InvalidLedgerEntry::class);

    expect([LedgerEntry::query()->count(), LedgerShare::query()->count(), Audit::query()->count()])->toBe($before);
})->with([
    'payment to oneself', 'debt to oneself', 'debt with two holders', 'payment with no holder', 'foreign member share',
    'foreign contact share', 'foreign payer', 'foreign payment holder', 'unknown member', 'only the payer holds a share',
    'the only other holder has a zero share', 'duplicate party', 'zero total', 'negative total', 'unknown currency',
    'a hand typed rate in the base currency', 'a malformed rate', 'fixed amounts that miss the total',
]);

it('converts a foreign total at the entry date and allocates the sek shares exactly', function (): void {
    Http::fake(['api.frankfurter.dev/*' => Http::response('{"amount":1.0,"base":"EUR","date":"2026-12-05","rates":{"SEK":11.3333}}')]);

    $entry = $this->recorder->record($this->household, $this->sam, recData([
        'occurred_on' => '2026-12-05',
        'currency' => 'EUR',
        'total_minor' => 1000,
        'parts' => [
            ['party' => recMember($this->sam)],
            ['party' => recMember($this->alex)],
            ['party' => recContact($this->mormor)],
        ],
    ]));

    $entryShares = recShares($entry);
    $baseShares = recShares($entry, 'base_amount_minor');

    // 10 EUR at 11.3333 is 113.33 SEK; the three base shares add up to it exactly.
    expect($entry->total->equals(Money::of(1000, 'EUR')))->toBeTrue()
        ->and($entry->base_total_minor)->toBe(11333)
        ->and($entry->rate)->toBe('11.33330000')
        ->and($entry->rate_date?->toDateString())->toBe('2026-12-05')
        ->and($entry->rate_overridden)->toBeFalse()
        ->and(array_sum($entryShares))->toBe(1000)
        ->and(array_values($entryShares))->toBe([334, 333, 333])
        ->and(array_sum($baseShares))->toBe(11333)
        ->and(array_values($baseShares))->toBe([3785, 3774, 3774]);

    Http::assertSentCount(1);

    // The balance is in SEK, from the base shares.
    expect(BalanceCalculator::for($this->household)->between(recMember($this->sam), recMember($this->alex))->minor)->toBe(3774);
});

it('keeps a hand typed rate and flags it', function (): void {
    $entry = $this->recorder->record($this->household, $this->sam, recData([
        'currency' => 'EUR',
        'total_minor' => 1000,
        'rate' => '10.5',
    ]));

    expect($entry->rate)->toBe('10.50000000')
        ->and($entry->rate_overridden)->toBeTrue()
        ->and($entry->rate_date?->toDateString())->toBe('2026-12-10')
        ->and($entry->base_total_minor)->toBe(10500)
        ->and(array_sum(recShares($entry, 'base_amount_minor')))->toBe(10500);

    Http::assertNothingSent();
});

it('refuses an entry whose total rounds to nothing in the base currency', function (): void {
    $auditsBefore = Audit::query()->count();

    // 1 EUR at 0.001 is a tenth of an öre: it would count in no balance.
    expect(fn () => $this->recorder->record($this->household, $this->sam, recData([
        'currency' => 'EUR',
        'total_minor' => 100,
        'rate' => '0.001',
    ])))->toThrow(InvalidLedgerEntry::class, 'The total is worth less than the smallest unit of the base currency.');

    expect(LedgerEntry::query()->count())->toBe(0)
        ->and(LedgerShare::query()->count())->toBe(0)
        ->and(Audit::query()->count())->toBe($auditsBefore);
});

it('writes nothing when the rate is unavailable', function (): void {
    Http::fake(['api.frankfurter.dev/*' => Http::response('', 500)]);
    $auditsBefore = Audit::query()->count();

    expect(fn () => $this->recorder->record($this->household, $this->sam, recData(['currency' => 'EUR'])))
        ->toThrow(RateUnavailable::class);

    expect(LedgerEntry::query()->count())->toBe(0)
        ->and(LedgerShare::query()->count())->toBe(0)
        ->and(Audit::query()->count())->toBe($auditsBefore);
});

it('replaces shares atomically and audits', function (): void {
    $entry = $this->recorder->record($this->household, $this->sam, recData());
    $oldShareIds = $entry->shares()->pluck('id')->all();
    $auditsBefore = Audit::query()->count();

    $replaced = $this->recorder->replace($entry, $this->alex, recData([
        'description' => 'Dinner with Mormor',
        'occurred_on' => '2026-12-11',
        'total_minor' => 9000,
        'split' => SplitMode::Percentages,
        'parts' => [
            ['party' => recContact($this->mormor), 'percent' => '50'],
            ['party' => recMember($this->alex), 'percent' => '50'],
        ],
    ]));

    expect($replaced->id)->toBe($entry->id)
        ->and($replaced->description)->toBe('Dinner with Mormor')
        ->and($replaced->occurred_on->toDateString())->toBe('2026-12-11')
        ->and($replaced->base_total_minor)->toBe(9000)
        // The author stays the one who recorded it; the trail says who edited.
        ->and($replaced->created_by)->toBe($this->sam->id)
        ->and(recShares($replaced))->toBe(['contact:'.$this->mormor->id => 4500, 'member:'.$this->alex->id => 4500])
        ->and(LedgerEntry::query()->count())->toBe(1)
        ->and(LedgerShare::query()->whereIn('id', $oldShareIds)->count())->toBe(0);

    $audits = Audit::query()->orderBy('id')->get()->slice($auditsBefore);

    expect($audits->where('auditable_type', 'ledger_entry')->pluck('event')->all())->toBe(['updated'])
        ->and($audits->where('auditable_type', 'ledger_share')->pluck('event')->countBy()->all())->toBe(['deleted' => 2, 'created' => 2]);

    $entryAudit = $audits->firstWhere('auditable_type', 'ledger_entry');
    expect($entryAudit?->old_values)->toMatchArray(['description' => 'Dinner', 'total_minor' => 10000])
        ->and($entryAudit?->new_values)->toMatchArray(['description' => 'Dinner with Mormor', 'total_minor' => 9000]);
});

it('removes an entry with its shares and audits', function (): void {
    $entry = $this->recorder->record($this->household, $this->sam, recData());
    $auditsBefore = Audit::query()->count();

    $this->recorder->remove($entry);

    expect(LedgerEntry::query()->count())->toBe(0)
        ->and(LedgerShare::query()->count())->toBe(0)
        ->and(BalanceCalculator::for($this->household)->pairs())->toBe([]);

    $audits = Audit::query()->orderBy('id')->get()->slice($auditsBefore);

    expect($audits->pluck('event')->unique()->all())->toBe(['deleted'])
        ->and($audits->where('auditable_type', 'ledger_share'))->toHaveCount(2)
        ->and($audits->where('auditable_type', 'ledger_entry'))->toHaveCount(1)
        ->and($audits->firstWhere('auditable_type', 'ledger_entry')?->old_values)->toMatchArray(['description' => 'Dinner', 'total_minor' => 10000]);
});

it('is race safe on a rolled back failure', function (): void {
    $keep = $this->recorder->record($this->household, $this->sam, recData());
    $auditsBefore = Audit::query()->count();
    $writes = 0;

    // The second share of every entry fails to write.
    Event::listen('eloquent.creating: '.LedgerShare::class, function () use (&$writes): void {
        throw_if(++$writes % 2 === 0, RuntimeException::class, 'The share could not be written.');
    });

    try {
        expect(fn () => $this->recorder->record($this->household, $this->sam, recData(['description' => 'Never saved'])))
            ->toThrow(RuntimeException::class);

        // A failed edit leaves the old entry and its shares as they were.
        $writes = 1;
        expect(fn () => $this->recorder->replace($keep, $this->sam, recData(['description' => 'Never edited', 'total_minor' => 4000])))
            ->toThrow(RuntimeException::class);
    } finally {
        Event::forget('eloquent.creating: '.LedgerShare::class);
    }

    expect(LedgerEntry::query()->count())->toBe(1)
        ->and(LedgerEntry::query()->firstOrFail()->description)->toBe('Dinner')
        ->and(LedgerEntry::query()->firstOrFail()->total_minor)->toBe(10000)
        ->and(recShares($keep->refresh()))->toBe(['member:'.$this->sam->id => 5000, 'member:'.$this->alex->id => 5000])
        ->and(Audit::query()->count())->toBe($auditsBefore);
});

it('marks a contact with entries as in use', function (): void {
    $lonely = Contact::factory()->for($this->household)->create(['name' => 'Lonely']);
    $payer = Contact::factory()->for($this->household)->create(['name' => 'Payer']);

    expect($this->mormor->isInUse())->toBeFalse();

    $entry = $this->recorder->record($this->household, $this->sam, recData(['parts' => [
        ['party' => recMember($this->sam)],
        ['party' => recContact($this->mormor)],
    ]]));

    expect($this->mormor->isInUse())->toBeTrue()
        ->and($lonely->isInUse())->toBeFalse();

    $this->recorder->record($this->household, $this->sam, recData(['kind' => EntryKind::Debt, 'payer' => recContact($payer), 'parts' => [['party' => recMember($this->sam)]]]));

    expect($payer->isInUse())->toBeTrue();

    $this->recorder->remove($entry);

    expect($this->mormor->isInUse())->toBeFalse();
});

it('answers an invalid entry with a 422 and its reason on the api', function (): void {
    Route::get('api/v1/ledger-invalid-probe', fn (): never => throw InvalidLedgerEntry::emptyShares());

    $this->getJson('/api/v1/ledger-invalid-probe')
        ->assertStatus(422)
        ->assertExactJson(['message' => 'An entry needs at least one share.']);
});

it('locks the entry before it replaces or removes it', function (): void {
    $entry = $this->recorder->record($this->household, $this->sam, recData());

    $statements = function (Closure $run): array {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $run();
        DB::disableQueryLog();

        return array_column(DB::getQueryLog(), 'query');
    };

    $replaced = $statements(fn () => $this->recorder->replace($entry, $this->sam, recData(['total_minor' => 4000])));
    $removed = $statements(fn () => $this->recorder->remove($entry));

    foreach ([$replaced, $removed] as $queries) {
        $lock = array_search(true, array_map(fn (string $sql): bool => str_contains($sql, 'from "ledger_entries"') && str_contains($sql, 'for update'), $queries), true);
        $firstShareWrite = array_search(true, array_map(fn (string $sql): bool => preg_match('/^(insert into|delete from) "ledger_shares"/', $sql) === 1, $queries), true);

        expect($lock)->toBeInt()
            ->and($firstShareWrite)->toBeInt()
            ->and($lock)->toBeLessThan($firstShareWrite);
    }
});

it('answers a replace or remove of an entry that is gone with not found, not a foreign key error', function (): void {
    $entry = $this->recorder->record($this->household, $this->sam, recData());
    $stale = LedgerEntry::query()->findOrFail($entry->id);

    // Another request got there first.
    $this->recorder->remove($entry);

    expect(fn () => $this->recorder->replace($stale, $this->sam, recData(['total_minor' => 4000])))->toThrow(ModelNotFoundException::class)
        ->and(fn () => $this->recorder->remove($stale))->toThrow(ModelNotFoundException::class)
        ->and(LedgerEntry::query()->count())->toBe(0)
        ->and(LedgerShare::query()->count())->toBe(0);
});

it('refuses a contact that was deleted while the rate was being fetched', function (): void {
    $gone = Contact::factory()->for($this->household)->create(['name' => 'Gone']);

    // The contact is deleted between the check of the parties and the transaction that writes the entry.
    Http::fake(['api.frankfurter.dev/*' => function () use ($gone) {
        Contact::query()->whereKey($gone->id)->delete();

        return Http::response('{"amount":1.0,"base":"EUR","date":"2026-12-10","rates":{"SEK":11.5}}');
    }]);

    expect(fn () => $this->recorder->record($this->household, $this->sam, recData([
        'currency' => 'EUR',
        'parts' => [['party' => recMember($this->sam)], ['party' => recContact($gone)]],
    ])))->toThrow(InvalidLedgerEntry::class, 'Everyone in an entry must be a member or contact of the household.');

    expect(LedgerEntry::query()->count())->toBe(0)
        ->and(LedgerShare::query()->count())->toBe(0);
});

it('holds a shared lock on the contacts of an entry while it writes it', function (): void {
    DB::flushQueryLog();
    DB::enableQueryLog();
    $this->recorder->record($this->household, $this->sam, recData(['parts' => [['party' => recMember($this->sam)], ['party' => recContact($this->mormor)]]]));
    DB::disableQueryLog();

    $locks = array_filter(array_column(DB::getQueryLog(), 'query'), fn (string $sql): bool => str_contains($sql, 'from "contacts"') && str_contains($sql, 'for share'));

    expect($locks)->not->toBeEmpty();
});

it('refuses a currency code that is no currency, before any rate is looked up', function (): void {
    Http::fake();

    expect(fn () => $this->recorder->record($this->household, $this->sam, recData(['currency' => 'XYZ', 'rate' => '10'])))
        ->toThrow(InvalidLedgerEntry::class, '"XYZ" is not a currency code.');

    Http::assertNothingSent();

    expect(LedgerEntry::query()->count())->toBe(0);
});

function recDeactivate(User $user): void
{
    $user->forceFill(['deactivated_at' => now()])->save();
}

it('records a payment but no new expense for a deactivated member', function (): void {
    recDeactivate($this->alex);

    $payment = $this->recorder->record($this->household, $this->sam, recData([
        'kind' => EntryKind::Payment,
        'payer' => recMember($this->alex),
        'parts' => [['party' => recMember($this->sam)]],
    ]));
    $back = $this->recorder->record($this->household, $this->sam, recData([
        'kind' => EntryKind::Payment,
        'parts' => [['party' => recMember($this->alex)]],
    ]));

    expect($payment->payer()->key())->toBe('member:'.$this->alex->id)
        ->and(recShares($back))->toBe(['member:'.$this->alex->id => 10000]);

    foreach ([
        'holds a share' => recData(),
        'paid' => recData(['payer' => recMember($this->alex)]),
        'owes' => recData(['kind' => EntryKind::Debt, 'parts' => [['party' => recMember($this->alex)]]]),
        'lent' => recData(['kind' => EntryKind::Debt, 'payer' => recMember($this->alex), 'parts' => [['party' => recMember($this->sam)]]]),
    ] as $case => $data) {
        expect(fn (): LedgerEntry => $this->recorder->record($this->household, $this->sam, $data))->toThrow(InvalidLedgerEntry::class, 'Alex', $case);
    }

    expect(LedgerEntry::query()->count())->toBe(2);
});

it('answers 422 for a new expense that names a deactivated member', function (): void {
    recDeactivate($this->alex);
    $this->sam->update(['locale' => 'en']);

    $this->actingAs($this->sam)->postJson('/api/v1/ledger/entries', [
        'kind' => 'expense', 'occurred_on' => '2026-12-10', 'description' => 'Dinner', 'payer' => ['type' => 'member', 'id' => $this->sam->id],
        'total_minor' => 10000, 'currency' => 'SEK', 'split' => 'equal',
        'parts' => [['party' => ['type' => 'member', 'id' => $this->alex->id]]],
    ])->assertUnprocessable()->assertJsonPath('message', 'Alex is deactivated: only a payment can still name them.');
});

it('keeps a deactivated member on an entry that is edited', function (): void {
    $kim = User::factory()->inHousehold($this->household)->create(['name' => 'Kim']);
    $entry = $this->recorder->record($this->household, $this->sam, recData());
    recDeactivate($this->alex);
    recDeactivate($kim);

    $edited = $this->recorder->replace($entry, $this->sam, recData(['description' => 'Late dinner', 'total_minor' => 20000]));

    expect($edited->description)->toBe('Late dinner')
        ->and(recShares($edited))->toBe(['member:'.$this->sam->id => 10000, 'member:'.$this->alex->id => 10000]);

    // Someone else who is deactivated cannot be put on it, and once taken off the first one cannot come back.
    $parts = fn (User ...$people): array => ['parts' => array_map(fn (User $user): array => ['party' => recMember($user)], $people)];

    expect(fn (): LedgerEntry => $this->recorder->replace($entry, $this->sam, recData($parts($this->sam, $this->alex, $kim))))->toThrow(InvalidLedgerEntry::class, 'Kim')
        ->and(recShares($entry->fresh()))->toHaveCount(2);

    $this->recorder->replace($entry, $this->sam, recData(['parts' => [['party' => recContact($this->mormor)]]]));

    expect(fn (): LedgerEntry => $this->recorder->replace($entry, $this->sam, recData()))->toThrow(InvalidLedgerEntry::class, 'Alex');
});

it('takes the lock a deactivation waits for before it looks at the members', function (): void {
    $entry = $this->recorder->record($this->household, $this->sam, recData());
    $locks = [];
    DB::listen(function ($query) use (&$locks): void {
        if (preg_match('/from "(\w+)".*\b(for update|for share|for key share)$/s', $query->sql, $match) === 1) {
            $locks[] = $match[1].' '.$match[2];
        }
    });

    $this->recorder->record($this->household, $this->sam, recData());
    $this->recorder->replace($entry, $this->sam, recData());

    expect($locks)->toBe(['households for key share', 'households for key share', 'ledger_entries for update']);
});
