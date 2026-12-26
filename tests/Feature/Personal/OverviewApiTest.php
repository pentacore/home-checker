<?php

declare(strict_types=1);

use App\Categories\DefaultCategories;
use App\Costs\CostItem;
use App\Mcp\ToolManifest;
use App\Models\User;
use App\Money\Money;
use App\Personal\Debts\DebtEditor;
use App\Personal\Expenses\PersonalExpense;
use App\Personal\PersonalPayment;
use App\Utilities\UtilityKind;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\Support\PersonalHome;
use Tests\Support\SpendingHome;

beforeEach(function (): void {
    $this->travelTo('2026-12-17 10:00:00');

    $this->home = SpendingHome::make();
    $this->sam = $this->home->sam;
    $this->alex = $this->home->alex;

    DefaultCategories::seed($this->home->household);
    $this->categories = $this->home->household->categories()->pluck('id', 'name')->all();
    CostItem::query()->update(['category_id' => $this->categories['Boende']]);
    $this->home->withExample();
    PersonalExpense::query()->where('description', 'Veckohandling')->update(['category_id' => $this->categories['Mat']]);
    PersonalExpense::query()->where('description', 'Bio')->update(['category_id' => $this->categories['Nöjen']]);
    PersonalPayment::query()->update(['category_id' => $this->categories['Abonnemang']]);
});

function overviewCall(User $user, string $query = ''): TestResponse
{
    resolve('auth')->forgetGuards();

    return test()->getJson('/api/v1/me/personal/overview'.$query, ['Authorization' => 'Bearer '.$user->createToken('t', ['read', 'personal'])->plainTextToken]);
}

/**
 * @return array{minor: int, currency: string}
 */
function overviewSek(int $minor): array
{
    return ['minor' => $minor, 'currency' => 'SEK'];
}

it('answers with the example to the öre, and what the total and Kvar differ by', function (): void {
    $this->home->entry($this->sam, card: $this->home->card(), categoryId: $this->categories['Mat']);
    $this->home->open();

    $data = overviewCall($this->sam, '?month=2026-12')->assertOk()->json('data');
    $month = array_pop($data['months']);

    expect(array_keys($data))->toBe(['base_currency', 'months'])
        ->and($data['base_currency'])->toBe('SEK')
        ->and(array_column($data['months'], 'month'))->toBe(['2026-01', '2026-02', '2026-03', '2026-04', '2026-05', '2026-06', '2026-07', '2026-08', '2026-09', '2026-10', '2026-11'])
        ->and(array_diff_key($month, ['rows' => true]))->toBe([
            'month' => '2026-12', 'running' => true, 'total' => overviewSek(1199000), 'missing' => [], 'incomplete' => false, 'without_figure' => [], 'shares_unknown' => false, 'counts_ledger' => true,
            'explanation' => [
                'out' => overviewSek(1169000), 'laid_out' => overviewSek(30000), 'lent_and_repaid' => overviewSek(0), 'share_of_others' => overviewSek(0),
                'card_purchases' => overviewSek(60000), 'bills_left_out' => overviewSek(0), 'changed' => overviewSek(0),
            ],
        ])
        ->and(array_map(fn (array $row): array => [$row['kind'], $row['category_id'], $row['amount']['minor']], $month['rows']))->toBe([
            ['category', $this->categories['Boende'], 600000], ['category', $this->categories['Mat'], 350000], ['category', $this->categories['Skulder'], 100000],
            ['category', $this->categories['Nöjen'], 85000], ['category', $this->categories['Abonnemang'], 64000],
        ])
        ->and($month['rows'][1]['entries'][0])->toBe([
            'day' => '2026-12-05', 'name' => 'Veckohandling', 'amount' => overviewSek(320000), 'source' => 'expense',
            'id' => PersonalExpense::query()->where('description', 'Veckohandling')->sole()->id, 'calculated' => false, 'covered' => null,
        ]);
});

it('says of a month before the start that it is not whole, and gives entries of the asked month alone', function (): void {
    $this->home->expense(10000, '2026-11-05');
    $this->home->open();

    $november = overviewCall($this->sam)->assertOk()->json('data.months.10');

    expect([$november['month'], $november['total'], $november['missing'], $november['explanation'], $november['running']])->toBe(['2026-11', null, ['before_start'], null, false])
        ->and($november['rows'])->toBe([['kind' => 'uncategorised', 'category_id' => null, 'amount' => overviewSek(10000)]]);
    expect(overviewCall($this->sam, '?month=2026-11')->json('data.months.11.rows.0.entries.0.name'))->toBe('Bio');
});

it('names what a month lacks', function (): void {
    $this->home->open();
    $electricity = PersonalHome::cost($this->home->household, 0);
    $electricity->forceFill(['utility_kind' => UtilityKind::Electricity])->save();
    $month = overviewCall($this->sam)->json('data.months.11');
    expect([$month['missing'], $month['incomplete'], $month['without_figure']])->toBe([[], true, [$electricity->name]])->and($month['total'])->not->toBeNull();

    Http::fake(['*' => Http::response(status: 500)]);
    PersonalHome::payment($this->sam, 'Klubben', 1000, currency: 'EUR');
    $month = overviewCall($this->sam)->assertOk()->json('data.months.11');
    expect([$month['total'], $month['missing'], $month['explanation']])->toBe([null, ['rate'], null])
        // What is known is there.
        ->and(array_column($month['rows'], 'category_id'))->toContain($this->categories['Mat']);
});

it("tells the part of a card's bill that is written down already", function (): void {
    $card = $this->home->card();
    $this->home->expense(200000, '2026-12-08', card: $card);
    $line = $this->home->open()->lines()->where('personal_debt_id', $card->id)->first();
    expect($line)->not->toBeNull();
    $this->travelTo('2027-01-17 10:00:00');
    $debt = $card->refresh();
    resolve(DebtEditor::class)->setBalance($debt, PersonalHome::month('2027-01'), Money::of(250000, 'SEK'));

    $rows = overviewCall($this->sam)->assertOk()->json('data.months.11.rows');
    $bill = collect($rows)->flatMap(fn (array $row): array => $row['entries'])->firstWhere('id', $card->id);
    expect([$bill['source'], $bill['amount'], $bill['covered']])->toBe(['debt', overviewSek(50000), overviewSek(200000)]);
});

it('says in the texts of the tools what they do not do', function (string $tool, array $words): void {
    expect(new ToolManifest()->tool($tool)['description'] ?? '')->toContain(...$words);
})->with([
    'the overview' => ['homechecker_personal_overview_show', ['minor', 'incomplete', 'never compare', 'missing', 'private']],
    'what someone shares' => ['homechecker_personal_shared_overview', ['ledger', 'incomplete', 'never compare', 'private']],
    'adding one' => ['homechecker_personal_expenses_create', ['minor', 'ledger', 'private']],
    'sharing one' => ['homechecker_personal_expenses_share', ['`create`', '`delete`', 'everyone', 'cannot']],
    'the card' => ['homechecker_personal_ledger_card_update', ['nobody else']],
    'the shares' => ['homechecker_personal_shares_update', ['expenses', 'overview', 'card', '`includes_expenses`']],
    'closing' => ['homechecker_personal_months_close', ['to come']],
    'the household' => ['homechecker_statistics_categories', ['`from_savings`', 'incomplete', 'never compare', 'open']],
]);
