<?php

declare(strict_types=1);

use App\Costs\LineConverter;
use App\Models\User;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Testing\TestResponse;
use Tests\Support\PersonalHome;

/*
 * 10 000 at 12 % for 24 months is 470,73 a month, and after six payments 7 719,27 is left.
 */
beforeEach(function (): void {
    $this->travelTo('2026-12-17 10:00:00');

    $this->home = PersonalHome::make();
    $this->sam = $this->home->sam;
    $this->kim = $this->home->kim;
});

/**
 * @param  array<string, mixed>  $changes
 * @param  list<string>  $abilities
 */
function askInstalment(array $changes = [], ?User $by = null, array $abilities = ['read', 'personal']): TestResponse
{
    resolve('auth')->forgetGuards();
    $token = ($by ?? test()->sam)->createToken('t', $abilities)->plainTextToken;
    $body = array_filter(['original_minor' => 1000000, 'currency' => 'SEK', 'percent' => '12', 'months' => 24, ...$changes], fn (mixed $value): bool => $value !== 'left out');

    return test()->json('POST', '/api/v1/me/personal/debts/instalment', $body, ['Authorization' => 'Bearer '.$token]);
}

it('answers with the amount a month and what is left', function (array $changes, int $monthly, int $left, string $currency): void {
    askInstalment($changes)->assertOk()->assertExactJson(['data' => [
        'monthly' => ['minor' => $monthly, 'currency' => $currency],
        'left' => ['minor' => $left, 'currency' => $currency],
    ]]);
})->with([
    'no payment made' => [[], 47073, 1000000, 'SEK'],
    'six payments made' => [['paid' => 6], 47073, 771927, 'SEK'],
    'all payments made' => [['paid' => 24], 47073, 0, 'SEK'],
    'in another currency' => [['currency' => 'EUR', 'percent' => '6.2575', 'months' => 36, 'paid' => 12], 30539, 687239, 'EUR'],
    'the most of everything' => [['original_minor' => LineConverter::MAX_BASE_MINOR, 'percent' => '100', 'months' => 600, 'paid' => 0], 83333333333, LineConverter::MAX_BASE_MINOR, 'SEK'],
    'the least of everything' => [['original_minor' => 1, 'percent' => '0', 'months' => 1, 'paid' => 1], 1, 0, 'SEK'],
]);

it('is there for a contributor too', function (): void {
    askInstalment(by: $this->kim)->assertOk()->assertJsonPath('data.monthly.minor', 47073);
});

it('refuses what is outside the limits, at the field it is about', function (string $field, mixed $value): void {
    $answer = askInstalment([$field => $value])->assertUnprocessable();

    expect(array_keys($answer->json('errors')))->toBe([$field])
        ->and($answer->getContent())->not->toContain('7654321');
})->with([
    'no amount' => ['original_minor', 'left out'],
    'an amount of 0' => ['original_minor', 0],
    'an amount below 0' => ['original_minor', -7654321],
    'an amount with decimals' => ['original_minor', 7654321.5],
    'too large an amount' => ['original_minor', LineConverter::MAX_BASE_MINOR + 1],
    'no currency' => ['currency', 'left out'],
    'a currency in small letters' => ['currency', 'sek'],
    'a currency there is not' => ['currency', 'QQQ'],
    'no percent' => ['percent', 'left out'],
    'a percent as a number' => ['percent', 12],
    'a percent below 0' => ['percent', '-1'],
    'a percent above 100' => ['percent', '100.0001'],
    'a percent with five decimals' => ['percent', '1.00001'],
    'no time' => ['months', 'left out'],
    'no month' => ['months', 0],
    'too many months' => ['months', 601],
    'half a month' => ['months', 1.5],
    'payments made below 0' => ['paid', -1],
    'more payments made than there are' => ['paid', 25],
    'half a payment made' => ['paid', 1.5],
    'no number of payments made' => ['paid', null],
]);

it('blames only the time when that is what is wrong', function (mixed $months, int $paid): void {
    $answer = askInstalment(['months' => $months, 'paid' => $paid])->assertUnprocessable();

    expect(array_keys($answer->json('errors')))->toBe(['months']);
})->with([
    'no time' => ['left out', 6],
    'no month' => [0, 6],
    'no number' => ['ett år', 6],
    'too many months, and more payments than that' => [601, 602],
]);

it('needs the abilities read and personal', function (array $abilities, string $lacks): void {
    askInstalment(abilities: $abilities)->assertForbidden()->assertExactJson(['message' => 'This token does not have the "'.$lacks.'" ability.']);
})->with([
    'without read' => [['create', 'update', 'delete', 'personal'], 'read'],
    'without personal' => [['read', 'create', 'update', 'delete'], 'personal'],
]);

it('needs somebody signed in', function (): void {
    $this->postJson('/api/v1/me/personal/debts/instalment', ['original_minor' => 1000000, 'currency' => 'SEK', 'percent' => '12', 'months' => 24])->assertUnauthorized();
});

it('stores and logs nothing', function (): void {
    PersonalHome::collected($this->sam);
    $tables = ['personal_debts', 'personal_debt_balances', 'personal_debt_plans', 'personal_debt_loans', 'personal_debt_loan_balances', 'personal_debt_loan_terms', 'audits'];
    $rows = fn (): array => array_map(fn (string $table): string => DB::table($table)->orderBy('id')->get()->toJson(), $tables);
    $before = $rows();
    $logged = [];
    Event::listen(function (MessageLogged $message) use (&$logged): void {
        $logged[] = $message->level;
    });

    askInstalment(['original_minor' => 7654321, 'paid' => 6])->assertOk();
    askInstalment(['original_minor' => 7654321, 'paid' => 25])->assertUnprocessable();

    expect($rows())->toBe($before)
        ->and($logged)->toBe([]);
});
