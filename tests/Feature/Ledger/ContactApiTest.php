<?php

declare(strict_types=1);

use App\Audit\Audit;
use App\Households\Contact;
use App\Households\Household;
use App\Ledger\EntryKind;
use App\Ledger\EntryRecorder;
use App\Ledger\Party;
use App\Ledger\PartyType;
use App\Ledger\SplitMode;
use App\Mcp\ToolManifest;
use App\Models\User;
use Illuminate\Support\Facades\DB;

beforeEach(function (): void {
    $this->household = Household::factory()->create(['name' => 'Home']);
    $this->sam = User::factory()->inHousehold($this->household)->create(['name' => 'Sam', 'locale' => 'en']);
    $this->alex = User::factory()->inHousehold($this->household)->create(['name' => 'Alex']);
    $this->household->update(['payer_id' => $this->sam->id]);

    $this->otherHousehold = Household::factory()->create(['name' => 'Other']);
    $this->stranger = User::factory()->inHousehold($this->otherHousehold)->create(['name' => 'Stranger']);
});

/**
 * @return array<string, string>
 */
function contactBearer(User $user, string ...$abilities): array
{
    // The test app is reused between requests; forget the user the last token resolved to.
    resolve('auth')->forgetGuards();

    return ['Authorization' => 'Bearer '.$user->createToken('t', array_values($abilities))->plainTextToken];
}

it('lists, creates, renames and deletes contacts', function (): void {
    $mormor = Contact::factory()->for($this->household)->create(['name' => 'Mormor']);
    $anna = Contact::factory()->for($this->household)->create(['name' => 'Anna']);

    $this->withHeaders(contactBearer($this->sam, 'read'))
        ->getJson('/api/v1/contacts')
        ->assertOk()
        ->assertExactJson(['data' => [
            ['id' => $anna->id, 'name' => 'Anna'],
            ['id' => $mormor->id, 'name' => 'Mormor'],
        ]]);

    $created = $this->withHeaders(contactBearer($this->alex, 'create'))
        ->postJson('/api/v1/contacts', ['name' => 'Farfar'])
        ->assertCreated()
        ->assertJsonStructure(['data' => ['id', 'name']])
        ->assertJsonPath('data.name', 'Farfar');
    $id = $created->json('data.id');

    $this->withHeaders(contactBearer($this->sam, 'update'))
        ->patchJson('/api/v1/contacts/'.$id, ['name' => 'Morfar'])
        ->assertOk()
        ->assertJsonPath('data.name', 'Morfar');

    $this->withHeaders(contactBearer($this->sam, 'delete'))
        ->deleteJson('/api/v1/contacts/'.$id)
        ->assertNoContent();

    expect(Contact::query()->whereKey($id)->exists())->toBeFalse()
        ->and(Contact::query()->where('household_id', $this->household->id)->count())->toBe(2);

    $manifest = resolve(ToolManifest::class);

    expect($manifest->tool('homechecker_contacts_list'))->not->toBeNull()
        ->and($manifest->tool('homechecker_contacts_create'))->not->toBeNull()
        ->and($manifest->tool('homechecker_contacts_update'))->not->toBeNull()
        ->and($manifest->tool('homechecker_contacts_delete'))->not->toBeNull()
        ->and($manifest->tool('homechecker_ledger_parties_list'))->not->toBeNull();
});

it('requires a name', function (): void {
    $this->withHeaders(contactBearer($this->sam, 'create'))
        ->postJson('/api/v1/contacts', ['name' => ''])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['name']);

    $this->withHeaders(contactBearer($this->sam, 'create'))
        ->postJson('/api/v1/contacts', ['name' => str_repeat('a', 256)])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['name']);

    expect(Contact::query()->count())->toBe(0);
});

it('refuses a duplicate name in the same household but not in another', function (): void {
    $anna = Contact::factory()->for($this->household)->create(['name' => 'Anna']);
    $other = Contact::factory()->for($this->household)->create(['name' => 'Bo']);
    Contact::factory()->for($this->otherHousehold)->create(['name' => 'Mormor']);

    $this->withHeaders(contactBearer($this->sam, 'create'))
        ->postJson('/api/v1/contacts', ['name' => 'Anna'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['name']);

    $this->withHeaders(contactBearer($this->sam, 'update'))
        ->patchJson('/api/v1/contacts/'.$other->id, ['name' => 'Anna'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['name']);

    // Keeping its own name is not a duplicate.
    $this->withHeaders(contactBearer($this->sam, 'update'))
        ->patchJson('/api/v1/contacts/'.$anna->id, ['name' => 'Anna'])
        ->assertOk();

    // The same name in another household is fine.
    $this->withHeaders(contactBearer($this->sam, 'create'))
        ->postJson('/api/v1/contacts', ['name' => 'Mormor'])
        ->assertCreated();

    expect(Contact::query()->where('household_id', $this->household->id)->count())->toBe(3);
});

it('does not show or touch another households contact', function (): void {
    $mine = Contact::factory()->for($this->household)->create(['name' => 'Anna']);
    $foreign = Contact::factory()->for($this->otherHousehold)->create(['name' => 'Secret']);

    $response = $this->withHeaders(contactBearer($this->sam, 'read'))
        ->getJson('/api/v1/contacts')
        ->assertOk();

    expect(collect($response->json('data'))->pluck('id')->all())->toBe([$mine->id])
        ->and($response->getContent())->not->toContain('Secret');

    $this->withHeaders(contactBearer($this->sam, 'update'))
        ->patchJson('/api/v1/contacts/'.$foreign->id, ['name' => 'Taken over'])
        ->assertNotFound();
    $this->withHeaders(contactBearer($this->sam, 'delete'))
        ->deleteJson('/api/v1/contacts/'.$foreign->id)
        ->assertNotFound();

    expect($foreign->fresh()->name)->toBe('Secret');
});

it('has no ledger usage yet', function (): void {
    // Later tasks make `isInUse()` true for a contact with ledger entries or shares, and the delete answers 409 then.
    expect(Contact::factory()->for($this->household)->create(['name' => 'Anna'])->isInUse())->toBeFalse();
});

it('is audited with the channel', function (): void {
    $id = $this->withHeaders(contactBearer($this->sam, 'create'))
        ->postJson('/api/v1/contacts', ['name' => 'Mormor'])
        ->assertCreated()
        ->json('data.id');

    $this->withHeaders(contactBearer($this->sam, 'update'))
        ->patchJson('/api/v1/contacts/'.$id, ['name' => 'Morfar'])
        ->assertOk();

    $audits = Audit::query()->where('auditable_type', 'contact')->orderBy('id')->get();

    expect($audits)->toHaveCount(2)
        ->and($audits[0]->event)->toBe('created')
        ->and($audits[0]->channel)->toBe('api')
        ->and($audits[0]->household_id)->toBe($this->household->id)
        ->and($audits[0]->user_id)->toBe($this->sam->id)
        ->and($audits[0]->new_values)->toMatchArray(['name' => 'Mormor'])
        ->and($audits[1]->event)->toBe('updated')
        ->and($audits[1]->old_values)->toMatchArray(['name' => 'Mormor'])
        ->and($audits[1]->new_values)->toMatchArray(['name' => 'Morfar']);
});

it('lists members and contacts as parties', function (): void {
    $zorro = Contact::factory()->for($this->household)->create(['name' => 'Zorro']);
    $anna = Contact::factory()->for($this->household)->create(['name' => 'Anna']);
    Contact::factory()->for($this->otherHousehold)->create(['name' => 'Secret']);

    $response = $this->withHeaders(contactBearer($this->sam, 'read'))
        ->getJson('/api/v1/ledger/parties')
        ->assertOk()
        ->assertExactJson(['data' => [
            ['type' => 'member', 'id' => $this->alex->id, 'name' => 'Alex', 'active' => true],
            ['type' => 'member', 'id' => $this->sam->id, 'name' => 'Sam', 'active' => true],
            ['type' => 'contact', 'id' => $anna->id, 'name' => 'Anna', 'active' => true],
            ['type' => 'contact', 'id' => $zorro->id, 'name' => 'Zorro', 'active' => true],
        ]]);

    expect($response->getContent())->not->toContain('Stranger')->not->toContain('Secret');
});

it('requires the matching ability', function (): void {
    $contact = Contact::factory()->for($this->household)->create(['name' => 'Anna']);

    $this->withHeaders(contactBearer($this->sam, 'create'))->getJson('/api/v1/contacts')->assertForbidden();
    $this->withHeaders(contactBearer($this->sam, 'create'))->getJson('/api/v1/ledger/parties')->assertForbidden();
    $this->withHeaders(contactBearer($this->sam, 'read'))->postJson('/api/v1/contacts', ['name' => 'Bo'])->assertForbidden();
    $this->withHeaders(contactBearer($this->sam, 'read'))->patchJson('/api/v1/contacts/'.$contact->id, ['name' => 'Bo'])->assertForbidden();
    $this->withHeaders(contactBearer($this->sam, 'update'))->deleteJson('/api/v1/contacts/'.$contact->id)->assertForbidden();

    expect($contact->fresh()->name)->toBe('Anna');
});

it('records the deletion of a contact in the audit trail', function (): void {
    $mormor = Contact::factory()->for($this->household)->create(['name' => 'Mormor']);

    $this->withHeaders(contactBearer($this->sam, 'delete'))
        ->deleteJson('/api/v1/contacts/'.$mormor->id)
        ->assertNoContent();

    $audit = Audit::query()->where('auditable_type', 'contact')->where('auditable_id', $mormor->id)->where('event', 'deleted')->sole();

    expect($audit->channel)->toBe('api')
        ->and($audit->household_id)->toBe($this->household->id)
        ->and($audit->user_id)->toBe($this->sam->id)
        ->and($audit->old_values)->toMatchArray(['name' => 'Mormor']);
});

it('refuses to delete a contact that an entry names, and locks the contact while it decides', function (): void {
    $mormor = Contact::factory()->for($this->household)->create(['name' => 'Mormor']);
    resolve(EntryRecorder::class)->record($this->household, $this->sam, [
        'kind' => EntryKind::Debt,
        'occurred_on' => '2026-12-10',
        'description' => 'Lunch',
        'payer' => Party::of(PartyType::Contact, $mormor->id),
        'total_minor' => 5000,
        'currency' => 'SEK',
        'split' => SplitMode::Equal,
        'parts' => [['party' => Party::of(PartyType::Member, $this->sam->id)]],
    ]);

    DB::flushQueryLog();
    DB::enableQueryLog();
    $this->withHeaders(contactBearer($this->sam, 'delete'))
        ->deleteJson('/api/v1/contacts/'.$mormor->id)
        ->assertStatus(409)
        ->assertExactJson(['message' => 'A contact that is named by a ledger entry cannot be deleted.']);
    DB::disableQueryLog();

    $queries = array_column(DB::getQueryLog(), 'query');
    $lock = array_search(true, array_map(fn (string $sql): bool => str_contains($sql, 'from "contacts"') && str_contains($sql, 'for update'), $queries), true);
    $usage = array_search(true, array_map(fn (string $sql): bool => str_contains($sql, 'from "ledger_entries"'), $queries), true);

    expect(Contact::query()->whereKey($mormor->id)->exists())->toBeTrue()
        ->and($lock)->toBeInt()
        ->and($usage)->toBeInt()
        ->and($lock)->toBeLessThan($usage);
});
