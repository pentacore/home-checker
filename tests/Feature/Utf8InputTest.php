<?php

declare(strict_types=1);

use App\Households\Contact;
use App\Households\Household;
use App\Models\User;

beforeEach(function (): void {
    $this->household = Household::factory()->create(['name' => 'Home']);
    $this->sam = User::factory()->inHousehold($this->household)->create(['name' => 'Sam', 'locale' => 'en']);
    $this->household->update(['payer_id' => $this->sam->id]);
});

/**
 * @return array<string, string>
 */
function utf8Bearer(User $user, string ...$abilities): array
{
    // The test app is reused between requests; forget the user the last token resolved to.
    resolve('auth')->forgetGuards();

    return ['Authorization' => 'Bearer '.$user->createToken('t', array_values($abilities))->plainTextToken];
}

it('refuses text that is not utf-8 in a query string with a 422 instead of failing in the database', function (): void {
    $this->withHeaders(utf8Bearer($this->sam, 'read'))
        ->getJson('/api/v1/statistics/items?group=%FF')
        ->assertStatus(422)
        ->assertJsonPath('message', 'Begäran innehåller text som inte är giltig UTF-8. / The request contains text that is not valid UTF-8.');
});

it('refuses text that is not utf-8 in a form body, in a key and deep in an array, even where no rule reads it', function (): void {
    $server = $this->transformHeadersToServerVars([...utf8Bearer($this->sam, 'create'), 'Accept' => 'application/json']);

    // The name is valid and the rest is read by no rule, so only the middleware stands between these and a 201.
    $this->call('POST', '/api/v1/contacts', ['name' => 'Mormor', 'note' => "Mor\xFFmor"], server: $server)->assertStatus(422);
    $this->call('POST', '/api/v1/contacts', ['name' => 'Mormor', "no\xFFte" => 'x'], server: $server)->assertStatus(422);
    $this->call('POST', '/api/v1/contacts', ['name' => 'Mormor', 'note' => ['a' => ['b' => "\xC0\xAF"]]], server: $server)->assertStatus(422);

    expect(Contact::query()->count())->toBe(0);

    // The same body without the bytes is made.
    $this->call('POST', '/api/v1/contacts', ['name' => 'Mormor', 'note' => 'ok'], server: $server)->assertCreated();
});

it('accepts text that is valid utf-8', function (): void {
    $this->withHeaders(utf8Bearer($this->sam, 'create'))
        ->postJson('/api/v1/contacts', ['name' => 'Åsa Öberg 🏠'])
        ->assertCreated()
        ->assertJsonPath('data.name', 'Åsa Öberg 🏠');
});

it('refuses text that is not utf-8 in the query of a web page, whatever the page reads', function (): void {
    $this->call('GET', '/login?redirect=%FF')->assertStatus(422);
    $this->call('GET', '/login?redirect=ok')->assertOk();
});

it('answers in both languages, since it runs before the callers language is known', function (): void {
    $message = $this->withHeaders(utf8Bearer($this->sam, 'read'))->getJson('/api/v1/statistics/overview?x=%FF')->assertStatus(422)->json('message');

    expect($message)->toBe('Begäran innehåller text som inte är giltig UTF-8. / The request contains text that is not valid UTF-8.');
});
