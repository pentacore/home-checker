<?php

declare(strict_types=1);

use App\Households\Household;
use App\Models\User;

beforeEach(function (): void {
    $this->household = Household::factory()->create();
    $this->english = User::factory()->inHousehold($this->household)->create(['locale' => 'en']);
    $this->swedish = User::factory()->inHousehold($this->household)->create(['locale' => 'sv']);
});

it('answers a bearer token call in the locale of its user', function (string $user, string $message): void {
    resolve('auth')->forgetGuards();

    $this->withToken($this->{$user}->createToken('t', ['create'])->plainTextToken)
        ->postJson('/api/v1/members/'.$this->{$user}->id.'/incomes', [])
        ->assertUnprocessable()
        ->assertJsonPath('errors.valid_from.0', $message);
})->with([
    'english' => ['english', 'The valid from field is required.'],
    'swedish' => ['swedish', 'Fältet valid from måste fyllas i.'],
]);

it('answers a first party session call in the locale of its user', function (): void {
    $this->actingAs($this->swedish)
        ->withSession(['_token' => 'csrf-token'])
        ->withHeaders([
            'Origin' => 'http://localhost',
            'Referer' => 'http://localhost/dashboard',
            'X-CSRF-TOKEN' => 'csrf-token',
        ])
        ->postJson('/api/v1/members/'.$this->swedish->id.'/incomes', [])
        ->assertUnprocessable()
        ->assertJsonPath('errors.valid_from.0', 'Fältet valid from måste fyllas i.');
});
