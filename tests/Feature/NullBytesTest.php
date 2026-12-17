<?php

declare(strict_types=1);

use App\Households\Contact;
use App\Households\Household;
use App\Ledger\LedgerEntry;
use App\Models\User;
use Illuminate\Support\Facades\Date;

beforeEach(function (): void {
    $this->household = Household::factory()->create(['name' => 'Home']);
    $this->sam = User::factory()->inHousehold($this->household)->create(['name' => 'Sam', 'locale' => 'en']);
    $this->alex = User::factory()->inHousehold($this->household)->create(['name' => 'Alex', 'locale' => 'en']);
    $this->household->update(['payer_id' => $this->sam->id]);
});

/**
 * @return array<string, string>
 */
function nullByteBearer(User $user, string ...$abilities): array
{
    // The test app is reused between requests; forget the user the last token resolved to.
    resolve('auth')->forgetGuards();

    return ['Authorization' => 'Bearer '.$user->createToken('t', array_values($abilities))->plainTextToken];
}

it('strips a null byte from the text of an api request instead of failing in the database', function (): void {
    $this->withHeaders(nullByteBearer($this->sam, 'create'))
        ->postJson('/api/v1/contacts', ['name' => "Mor\0mor"])
        ->assertCreated()
        ->assertJsonPath('data.name', 'Mormor');

    $this->withHeaders(nullByteBearer($this->sam, 'create'))
        ->postJson('/api/v1/ledger/entries', [
            'kind' => 'debt',
            'occurred_on' => '2026-12-10',
            'description' => "Lun\0ch\u{0000}",
            'payer' => ['type' => 'member', 'id' => $this->sam->id],
            'total_minor' => 5000,
            'currency' => 'SEK',
            'parts' => [['party' => ['type' => 'member', 'id' => $this->alex->id]]],
        ])
        ->assertCreated()
        ->assertJsonPath('data.description', 'Lunch');

    expect(Contact::query()->sole()->name)->toBe('Mormor')
        ->and(LedgerEntry::query()->sole()->description)->toBe('Lunch');
});

it('strips a null byte from the arguments of an mcp tool call', function (): void {
    $call = $this->postJson('/mcp', [
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => 'tools/call',
        'params' => ['name' => 'homechecker_contacts_create', 'arguments' => ['body' => ['name' => "Far\0far"]]],
    ], nullByteBearer($this->sam, 'create'))->assertOk();

    expect($call->json('result.isError'))->toBeFalse()
        ->and(Contact::query()->sole()->name)->toBe('Farfar');
});

it('strips a null byte from a query string and from a web form', function (): void {
    // An audit type of letters only is valid once the byte is gone; with it the request would be refused.
    $this->withHeaders(nullByteBearer($this->sam, 'read'))
        ->getJson('/api/v1/audit?auditable_type=house%00hold')
        ->assertOk();

    $this->actingAs($this->sam)
        ->withSession(['auth.password_confirmed_at' => Date::now()->getTimestamp()])
        ->patch('/settings/profile', ['name' => "Sa\0m", 'email' => 'sam-null@example.com'])
        ->assertSessionHasNoErrors();

    expect($this->sam->refresh()->name)->toBe('Sam');
});
