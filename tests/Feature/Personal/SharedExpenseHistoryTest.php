<?php

declare(strict_types=1);

use App\Audit\Audit;
use App\Categories\Category;
use App\Ledger\LedgerEntry;
use App\Models\User;
use App\Personal\Expenses\PersonalExpense;
use Illuminate\Testing\TestResponse;
use Tests\Support\SpendingHome;

beforeEach(function (): void {
    $this->travelTo('2026-12-17 10:00:00');

    $this->home = SpendingHome::make();
    $this->sam = $this->home->sam;
    $this->alex = $this->home->alex;
    $this->food = Category::factory()->for($this->home->household)->create(['name' => 'Mat'])->id;
    $this->token = $this->sam->createToken('t', ['read', 'create', 'update', 'delete', 'personal'])->plainTextToken;
});

/**
 * Sends a write as Sam from the browser, with a token, or by the tool of the same operation.
 *
 * @param  array<string, mixed>  $body
 */
function writeFrom(string $source, string $path, string $tool, array $body, ?string $expense = null): TestResponse
{
    resolve('auth')->forgetGuards();

    if ($source === 'web') {
        return test()->actingAs(test()->sam)->postJson('/api/v1'.$path, $body)->assertCreated();
    }

    $headers = ['Authorization' => 'Bearer '.test()->token, 'Accept' => 'application/json'];

    if ($source === 'api') {
        return test()->postJson('/api/v1'.$path, $body, $headers)->assertCreated();
    }

    $answer = test()->postJson('/mcp', [
        'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
        'params' => ['name' => $tool, 'arguments' => ['body' => $body, ...($expense === null ? [] : ['expense' => $expense])]],
    ], $headers)->assertOk();
    expect($answer->json('result.isError'))->toBeFalse();

    return $answer;
}

/**
 * What the household's history has come to since, as Alex is given it, with what is new in every entry by where it stands.
 */
function historySince(int $audit, int $entry): string
{
    resolve('auth')->forgetGuards();
    $rows = test()->getJson('/api/v1/audit', ['Authorization' => 'Bearer '.test()->alex->createToken('t', ['read'])->plainTextToken])->assertOk()->json('data');
    $rows = array_values(array_filter($rows, fn (array $row): bool => $row['id'] > $audit));
    $calls = array_values(array_unique(array_column($rows, 'call_id')));

    return json_encode(array_map(function (array $row) use ($rows, $entry, $calls): array {
        $row['call_id'] = $row['call_id'] === null ? null : array_search($row['call_id'], $calls, true);
        $row['id'] = $row['id'] - $rows[0]['id'];
        $row['auditable_id'] = $row['auditable_type'] === 'ledger_entry' ? $row['auditable_id'] - $entry : 'share';

        foreach (['id', 'ledger_entry_id'] as $own) {
            if (isset($row['new_values'][$own])) {
                $row['new_values'][$own] = 'new';
            }
        }

        return $row;
    }, $rows), JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT);
}

it('tells the household the same of an entry that was a private expense as of one written in the ledger', function (string $source, bool $withCard, bool $withCategory): void {
    $party = fn (User $member): array => ['type' => 'member', 'id' => $member->id];
    $category = $withCategory ? $this->food : null;
    $body = [
        'kind' => 'expense', 'occurred_on' => '2026-12-12', 'description' => 'Middag', 'payer' => $party($this->sam), 'total_minor' => 60000, 'currency' => 'SEK',
        'split' => 'equal', 'parts' => [['party' => $party($this->sam)], ['party' => $party($this->alex)]], 'category_id' => $category,
    ];
    $expense = $this->home->expense(60000, card: $withCard ? $this->home->card() : null, description: 'Hemlig');
    $expense->forceFill(['category_id' => $category])->save();

    $before = (int) Audit::query()->max('id');
    writeFrom($source, '/ledger/entries', 'homechecker_ledger_entries_create', $body);
    $written = historySince($before, LedgerEntry::query()->max('id'));

    // The category goes with the expense, so it need not be sent.
    unset($body['category_id']);
    $before = (int) Audit::query()->max('id');
    writeFrom($source, '/me/personal/expenses/'.$expense->id.'/share', 'homechecker_personal_expenses_share', $body, $expense->id);
    $shared = historySince($before, LedgerEntry::query()->max('id'));

    expect(PersonalExpense::query()->count())->toBe(0)
        ->and(LedgerEntry::query()->count())->toBe(2)
        ->and(json_decode($written))->toHaveCount(3)
        ->and($written)->toContain('"channel": "'.$source.'"')
        ->and($shared)->toBe($written);
})->with(['web', 'api', 'mcp'])->with(['a card' => [true], 'no card' => [false]])->with(['a category' => [true], 'no category' => [false]]);

it('leaves no name of a personal tool in the history, whatever they write', function (): void {
    $card = $this->home->card();
    $headers = ['Authorization' => 'Bearer '.$this->token, 'Accept' => 'application/json'];
    $audits = Audit::query()->count();
    $call = function (string $tool, array $arguments) use ($headers): void {
        resolve('auth')->forgetGuards();
        $answer = $this->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $tool, 'arguments' => $arguments]], $headers)->assertOk();
        expect($answer->json('result.isError'))->toBeFalse();
    };

    $call('homechecker_personal_expenses_create', ['body' => ['spent_on' => '2026-12-05', 'description' => 'Bio', 'total_minor' => 30000, 'currency' => 'SEK', 'debt_id' => $card->id]]);
    $call('homechecker_personal_expenses_update', ['expense' => PersonalExpense::query()->sole()->id, 'body' => ['category_id' => $this->food]]);
    $call('homechecker_personal_expenses_delete', ['expense' => PersonalExpense::query()->sole()->id]);
    $call('homechecker_personal_shares_update', ['member' => $this->alex->id, 'body' => ['level' => 'all', 'includes_expenses' => true]]);
    $call('homechecker_personal_months_open', ['body' => ['month' => '2026-12']]);
    expect(Audit::query()->count())->toBe($audits);
});
