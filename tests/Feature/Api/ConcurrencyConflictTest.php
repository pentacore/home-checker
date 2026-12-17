<?php

declare(strict_types=1);

use App\Households\Household;
use App\Http\Middleware\SetLocale;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

beforeEach(function (): void {
    $this->household = Household::factory()->create();
    $this->english = User::factory()->inHousehold($this->household)->create(['locale' => 'en']);
    $this->swedish = User::factory()->inHousehold($this->household)->create(['locale' => 'sv']);
});

/**
 * Registers an API route that fails with a PostgreSQL error of this SQLSTATE, raised by the database itself, inside a
 * transaction (a savepoint under the test's own) or as a plain statement.
 */
function concurrencyRoute(string $state, bool $inTransaction): string
{
    $uri = '/api/v1/concurrency-test-'.strtolower($state).($inTransaction ? '-tx' : '');
    $raise = "do \$\$ begin raise exception 'simulated' using errcode = '{$state}'; end \$\$";

    Route::middleware(['api', 'auth:sanctum', SetLocale::class])->get($uri, function () use ($raise, $inTransaction): string {
        $inTransaction ? DB::transaction(fn () => DB::statement($raise)) : DB::statement($raise);

        return 'unreachable';
    });

    return $uri;
}

it('answers a deadlock with a 409 that tells the client to look first', function (bool $inTransaction): void {
    $this->actingAs($this->english)->getJson(concurrencyRoute('40P01', $inTransaction))
        ->assertConflict()
        ->assertExactJson(['message' => 'The request conflicted with another change; check the current state before trying again.']);
})->with(['in a transaction' => true, 'as a plain statement' => false]);

it('answers a serialization failure with a 409 that tells the client to look first', function (bool $inTransaction): void {
    $this->actingAs($this->english)->getJson(concurrencyRoute('40001', $inTransaction))
        ->assertConflict()
        ->assertExactJson(['message' => 'The request conflicted with another change; check the current state before trying again.']);
})->with(['in a transaction' => true, 'as a plain statement' => false]);

it('says it in Swedish to a Swedish caller', function (): void {
    $this->actingAs($this->swedish)->getJson(concurrencyRoute('40P01', true))
        ->assertConflict()
        ->assertExactJson(['message' => 'Begäran kolliderade med en annan ändring. Kontrollera nuläget innan du försöker igen.']);
});

it('leaves any other database error a 500', function (): void {
    $this->actingAs($this->english)->getJson(concurrencyRoute('22012', true))->assertServerError();
});
