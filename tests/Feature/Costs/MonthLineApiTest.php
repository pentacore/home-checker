<?php

declare(strict_types=1);

use App\Audit\Audit;
use App\Costs\CostGroup;
use App\Costs\CostItem;
use App\Costs\CostItemVersion;
use App\Costs\CostMonth;
use App\Costs\CostMonthLine;
use App\Costs\LineSource;
use App\Costs\MonthOpener;
use App\Costs\SplitRule;
use App\Households\Household;
use App\Households\MemberIncome;
use App\Models\User;
use App\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\Middleware\TrimStrings;
use Illuminate\Support\Facades\Http;

beforeEach(function (): void {
    $this->travelTo('2026-12-17 10:00:00');

    $this->household = Household::factory()->create(['name' => 'Home', 'partner_rounding_minor' => 10000]);
    $this->sam = User::factory()->inHousehold($this->household)->create(['name' => 'Sam', 'locale' => 'en']);
    $this->alex = User::factory()->inHousehold($this->household)->create(['name' => 'Alex', 'locale' => 'sv']);
    $this->household->update(['payer_id' => $this->sam->id]);
    MemberIncome::factory()->for($this->sam)->create(['amount' => Money::of(3800000, 'SEK'), 'valid_from' => '2026-08-01']);
    MemberIncome::factory()->for($this->alex)->create(['amount' => Money::of(2100000, 'SEK'), 'valid_from' => '2026-08-01']);

    $this->group = CostGroup::factory()->for($this->household)->create(['name' => 'Boende']);
    $this->rent = CostItem::factory()->for($this->household)->for($this->group, 'group')->create(['name' => 'Avgift']);
    CostItemVersion::factory()->for($this->rent, 'item')->create(['amount_minor' => 784550, 'split_rule' => SplitRule::IncomeShare, 'valid_from' => '2026-08-01']);
    $this->broadband = CostItem::factory()->for($this->household)->for($this->group, 'group')->create(['name' => 'Bredband']);
    CostItemVersion::factory()->for($this->broadband, 'item')->create(['amount_minor' => 39900, 'split_rule' => SplitRule::Equal, 'valid_from' => '2026-08-01']);

    $this->otherHousehold = Household::factory()->create(['name' => 'Other']);
    $this->stranger = User::factory()->inHousehold($this->otherHousehold)->create(['name' => 'Stranger']);
    $strangerPartner = User::factory()->inHousehold($this->otherHousehold)->create(['name' => 'Stranger partner']);
    $this->otherHousehold->update(['payer_id' => $this->stranger->id]);
    $this->foreignMonth = CostMonth::factory()->for($this->otherHousehold)->create(['month' => '2026-12-01', 'payer_id' => $this->stranger->id, 'partner_id' => $strangerPartner->id]);
    $this->foreignLine = CostMonthLine::factory()->for($this->foreignMonth, 'month')->create(['item_name' => 'Secret', 'planned_minor' => 99999999, 'base_minor' => 99999999]);
});

/**
 * @return array<string, string>
 */
function lineBearer(User $user, string ...$abilities): array
{
    // The test app is reused between requests; forget the user the last token resolved to.
    resolve('auth')->forgetGuards();

    return ['Authorization' => 'Bearer '.$user->createToken('t', array_values($abilities))->plainTextToken];
}

function lineDecember(): CostMonth
{
    return resolve(MonthOpener::class)->open(Household::query()->where('name', 'Home')->firstOrFail(), CarbonImmutable::parse('2026-12-01'));
}

function lineNamed(CostMonth $month, string $name): CostMonthLine
{
    return CostMonthLine::query()->where('cost_month_id', $month->id)->where('item_name', $name)->firstOrFail();
}

function lineUrl(CostMonth|CostMonthLine $record, ?CostMonthLine $line = null): string
{
    $month = $record instanceof CostMonthLine ? $record->month : $record;
    $line ??= $record instanceof CostMonthLine ? $record : null;

    return '/api/v1/months/'.$month->month->format('Y-m').'/lines'.($line instanceof CostMonthLine ? '/'.$line->id : '');
}

it('sets an actual and recomputes the base, shares and totals', function (): void {
    $month = lineDecember();
    $rent = lineNamed($month, 'Avgift');

    $response = $this->withHeaders(lineBearer($this->sam, 'update'))
        ->patchJson(lineUrl($month, $rent), ['actual_minor' => 810000])
        ->assertOk()
        ->assertJsonPath('data.id', $rent->id)
        ->assertJsonPath('data.planned', ['minor' => 784550, 'currency' => 'SEK'])
        ->assertJsonPath('data.actual', ['minor' => 810000, 'currency' => 'SEK'])
        ->assertJsonPath('data.original', ['minor' => 810000, 'currency' => 'SEK'])
        ->assertJsonPath('data.base', ['minor' => 810000, 'currency' => 'SEK'])
        ->assertJsonPath('data.shared', ['minor' => 810000, 'currency' => 'SEK'])
        ->assertJsonPath('data.basis', 'rule');

    expect($response->json('data.partner_part.minor') + $response->json('data.payer_part.minor'))->toBe(810000)
        ->and($rent->fresh()?->base_minor)->toBe(810000);

    $this->withHeaders(lineBearer($this->sam, 'read'))
        ->getJson('/api/v1/months/2026-12')
        ->assertOk()
        ->assertJsonPath('data.totals.total', ['minor' => 849900, 'currency' => 'SEK'])
        ->assertJsonPath('data.totals.shared', ['minor' => 849900, 'currency' => 'SEK'])
        ->assertJsonPath('data.totals.partner_parts.minor', $response->json('data.partner_part.minor') + 19950);
});

it('clears an actual back to the planned amount', function (): void {
    $month = lineDecember();
    $rent = lineNamed($month, 'Avgift');
    $rent->update(['actual_minor' => 810000, 'base_minor' => 810000]);

    $this->withHeaders(lineBearer($this->sam, 'update'))
        ->patchJson(lineUrl($month, $rent), ['actual_minor' => null])
        ->assertOk()
        ->assertJsonPath('data.actual', null)
        ->assertJsonPath('data.original', ['minor' => 784550, 'currency' => 'SEK'])
        ->assertJsonPath('data.base', ['minor' => 784550, 'currency' => 'SEK']);

    expect($rent->fresh()?->actual_minor)->toBeNull();
});

it('converts a foreign line at its own date and flags a hand-typed rate', function (): void {
    Http::fake(['api.frankfurter.dev/*' => Http::response('{"amount":1.0,"base":"EUR","date":"2026-12-05","rates":{"SEK":11.5}}')]);
    $month = lineDecember();

    $created = $this->withHeaders(lineBearer($this->sam, 'create'))
        ->postJson(lineUrl($month), ['name' => 'Netflix', 'currency' => 'EUR', 'amount_minor' => 1299, 'split_rule' => 'equal', 'occurred_on' => '2026-12-05'])
        ->assertCreated()
        ->assertJsonPath('data.original', ['minor' => 1299, 'currency' => 'EUR'])
        ->assertJsonPath('data.base', ['minor' => 14939, 'currency' => 'SEK'])
        ->assertJsonPath('data.rate', '11.50000000')
        ->assertJsonPath('data.rate_date', '2026-12-05')
        ->assertJsonPath('data.rate_overridden', false);

    $line = CostMonthLine::query()->findOrFail($created->json('data.id'));

    $this->withHeaders(lineBearer($this->sam, 'update'))
        ->patchJson(lineUrl($month, $line), ['rate' => '10.5'])
        ->assertOk()
        ->assertJsonPath('data.base', ['minor' => 13640, 'currency' => 'SEK'])
        ->assertJsonPath('data.rate', '10.50000000')
        ->assertJsonPath('data.rate_overridden', true);

    // A rate typed by hand is not for a line in the base currency.
    $this->withHeaders(lineBearer($this->sam, 'update'))
        ->patchJson(lineUrl($month, lineNamed($month, 'Avgift')), ['rate' => '10.5'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('rate');

    // Clearing the rate hands the line back to the day's rate.
    $this->withHeaders(lineBearer($this->sam, 'update'))
        ->patchJson(lineUrl($month, $line), ['rate' => null])
        ->assertOk()
        ->assertJsonPath('data.base', ['minor' => 14939, 'currency' => 'SEK'])
        ->assertJsonPath('data.rate_overridden', false);
});

it('keeps a hand-typed rate when the amount changes', function (): void {
    Http::fake(['api.frankfurter.dev/*' => Http::response('{"amount":1.0,"base":"EUR","date":"2026-12-05","rates":{"SEK":11.5}}')]);
    $month = lineDecember();
    $line = CostMonthLine::factory()->for($month, 'month')->create(['item_name' => 'Netflix', 'currency' => 'EUR', 'planned_minor' => 1299, 'actual_minor' => 1299, 'base_minor' => 12990, 'rate' => '10.00000000', 'rate_date' => '2026-12-01', 'rate_overridden' => true]);

    $this->withHeaders(lineBearer($this->sam, 'update'))
        ->patchJson(lineUrl($month, $line), ['actual_minor' => 2000, 'occurred_on' => '2026-12-09'])
        ->assertOk()
        ->assertJsonPath('data.base', ['minor' => 20000, 'currency' => 'SEK'])
        ->assertJsonPath('data.rate', '10.00000000')
        ->assertJsonPath('data.rate_overridden', true);

    Http::assertNothingSent();
});

it('applies funding from savings to the shared amount and the transfer', function (): void {
    // The sheet's first loan month in invented figures: a cost of 19 086 kr, 4 000 kr of it from savings.
    $month = CostMonth::factory()->for($this->household)->create(['month' => '2026-11-01']);
    $loan = CostMonthLine::factory()->for($month, 'month')->create(['item_name' => 'Lån', 'planned_minor' => 1908600, 'actual_minor' => 1908600, 'base_minor' => 1908600, 'split_rule' => SplitRule::IncomeShare]);

    $response = $this->withHeaders(lineBearer($this->sam, 'update'))
        ->patchJson(lineUrl($month, $loan), ['from_savings_minor' => 400000, 'note' => 'Från sparande'])
        ->assertOk()
        ->assertJsonPath('data.from_savings', ['minor' => 400000, 'currency' => 'SEK'])
        ->assertJsonPath('data.note', 'Från sparande')
        ->assertJsonPath('data.shared', ['minor' => 1508600, 'currency' => 'SEK']);

    $partner = $response->json('data.partner_part.minor');

    expect($partner + $response->json('data.payer_part.minor'))->toBe(1508600);

    $this->withHeaders(lineBearer($this->sam, 'read'))
        ->getJson('/api/v1/months/2026-11')
        ->assertOk()
        ->assertJsonPath('data.totals.total', ['minor' => 1908600, 'currency' => 'SEK'])
        ->assertJsonPath('data.totals.from_savings', ['minor' => 400000, 'currency' => 'SEK'])
        ->assertJsonPath('data.totals.shared', ['minor' => 1508600, 'currency' => 'SEK'])
        ->assertJsonPath('data.transfer.calculated.minor', (int) (ceil($partner / 10000) * 10000));
});

it('rejects savings above the converted cost', function (): void {
    $month = lineDecember();
    $rent = lineNamed($month, 'Avgift');

    foreach ([784551, -1] as $savings) {
        $this->withHeaders(lineBearer($this->sam, 'update'))
            ->patchJson(lineUrl($month, $rent), ['from_savings_minor' => $savings])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('from_savings_minor');
    }

    // The cost may be lowered below what was funded from savings only if the funding follows.
    $this->withHeaders(lineBearer($this->sam, 'update'))->patchJson(lineUrl($month, $rent), ['from_savings_minor' => 784550])->assertOk();
    $this->withHeaders(lineBearer($this->sam, 'update'))
        ->patchJson(lineUrl($month, $rent), ['actual_minor' => 700000])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('from_savings_minor');

    expect($rent->fresh()?->from_savings_minor)->toBe(784550)
        ->and($rent->fresh()?->actual_minor)->toBeNull();
});

it('adds and deletes a one-off line but not a rule line', function (): void {
    $month = lineDecember();

    $created = $this->withHeaders(lineBearer($this->sam, 'create'))
        ->postJson(lineUrl($month), ['name' => 'Present', 'cost_group_id' => $this->group->id, 'currency' => 'SEK', 'amount_minor' => 39900, 'split_rule' => 'equal', 'note' => 'Birthday'])
        ->assertCreated()
        ->assertJsonPath('data.name', 'Present')
        ->assertJsonPath('data.group', 'Boende')
        ->assertJsonPath('data.source', 'manual')
        ->assertJsonPath('data.item_id', null)
        ->assertJsonPath('data.actual', ['minor' => 39900, 'currency' => 'SEK'])
        ->assertJsonPath('data.occurred_on', '2026-12-01')
        ->assertJsonPath('data.partner_part', ['minor' => 19950, 'currency' => 'SEK'])
        ->assertJsonPath('data.note', 'Birthday');

    $line = CostMonthLine::query()->findOrFail($created->json('data.id'));

    expect($line->source)->toBe(LineSource::Manual)
        ->and($line->cost_month_id)->toBe($month->id);

    // A name and a split rule can be changed on a one-off line.
    $this->withHeaders(lineBearer($this->sam, 'update'))
        ->patchJson(lineUrl($month, $line), ['name' => 'Gåva', 'split_rule' => 'income_share'])
        ->assertOk()
        ->assertJsonPath('data.name', 'Gåva')
        ->assertJsonPath('data.split_rule', 'income_share');

    $this->withHeaders(lineBearer($this->sam, 'delete'))->deleteJson(lineUrl($month, $line))->assertNoContent();

    expect(CostMonthLine::query()->whereKey($line->id)->exists())->toBeFalse();

    // A rule line is corrected through its actual: it keeps its name and split rule, and it cannot be deleted.
    $rent = lineNamed($month, 'Avgift');

    $this->withHeaders(lineBearer($this->sam, 'delete'))
        ->deleteJson(lineUrl($month, $rent))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('line');

    foreach (['name' => 'Hyra', 'split_rule' => 'equal'] as $field => $value) {
        $this->withHeaders(lineBearer($this->sam, 'update'))
            ->patchJson(lineUrl($month, $rent), [$field => $value])
            ->assertUnprocessable()
            ->assertJsonValidationErrors($field);
    }

    expect($rent->fresh()?->item_name)->toBe('Avgift')
        ->and($rent->fresh()?->split_rule)->toBe(SplitRule::IncomeShare);
});

it('validates a new line and the day of a line', function (): void {
    $month = lineDecember();
    $valid = ['name' => 'Present', 'currency' => 'SEK', 'amount_minor' => 39900, 'split_rule' => 'equal'];

    foreach ([
        ['name' => ''],
        ['currency' => 'sek'],
        ['amount_minor' => -1],
        ['amount_minor' => 12.5],
        ['split_rule' => 'thirds'],
        ['occurred_on' => '2026-11-30'],
        ['occurred_on' => '2027-01-01'],
        ['cost_group_id' => $this->group->id + 9999],
        ['from_savings_minor' => 40000],
    ] as $invalid) {
        $this->withHeaders(lineBearer($this->sam, 'create'))
            ->postJson(lineUrl($month), [...$valid, ...$invalid])
            ->assertUnprocessable();
    }

    $this->withHeaders(lineBearer($this->sam, 'update'))
        ->patchJson(lineUrl($month, lineNamed($month, 'Bredband')), ['occurred_on' => '2026-01-05'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('occurred_on');

    expect(CostMonthLine::query()->where('cost_month_id', $month->id)->count())->toBe(2);
});

it('answers 422, not 500, to a line currency with a trailing newline', function (): void {
    // Laravel trims input before validation; without that the rule itself must still refuse the newline.
    $this->withoutMiddleware(TrimStrings::class);

    $month = lineDecember();

    $this->withHeaders(lineBearer($this->sam, 'create'))
        ->postJson(lineUrl($month), ['name' => 'Present', 'currency' => "SEK\n", 'amount_minor' => 39900, 'split_rule' => 'equal'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['currency']);

    expect(CostMonthLine::query()->where('cost_month_id', $month->id)->count())->toBe(2);
});

it('refuses every change on a closed month with 409', function (): void {
    $month = CostMonth::factory()->for($this->household)->closed()->create(['month' => '2026-11-01']);
    $manual = CostMonthLine::factory()->for($month, 'month')->create(['item_name' => 'Present', 'planned_minor' => 39900, 'actual_minor' => 39900, 'base_minor' => 39900]);
    $before = $manual->fresh()?->getAttributes();

    $this->withHeaders(lineBearer($this->sam, 'create'))
        ->postJson(lineUrl($month), ['name' => 'Another', 'currency' => 'SEK', 'amount_minor' => 100, 'split_rule' => 'equal'])
        ->assertConflict()
        ->assertExactJson(['message' => 'The month 2026-11 is closed. Reopen it before changing it.']);

    $this->withHeaders(lineBearer($this->alex, 'update'))
        ->patchJson(lineUrl($month, $manual), ['actual_minor' => 100])
        ->assertConflict()
        ->assertExactJson(['message' => 'Månaden 2026-11 är stängd. Öppna den igen innan du ändrar den.']);

    $this->withHeaders(lineBearer($this->sam, 'delete'))->deleteJson(lineUrl($month, $manual))->assertConflict();

    expect(CostMonthLine::query()->where('cost_month_id', $month->id)->count())->toBe(1)
        ->and($manual->fresh()?->getAttributes())->toBe($before);
});

it('answers 409 for a month that is not opened and 404 for a line that is not theirs', function (): void {
    $this->withHeaders(lineBearer($this->sam, 'create'))
        ->postJson('/api/v1/months/2026-09/lines', ['name' => 'Present', 'currency' => 'SEK', 'amount_minor' => 100, 'split_rule' => 'equal'])
        ->assertConflict();

    $month = lineDecember();
    $own = lineNamed($month, 'Avgift');

    // Another household's line, a line of another month, and one that does not exist.
    foreach ([$this->foreignLine->id, 999999999, $own->id + 100000] as $id) {
        $this->withHeaders(lineBearer($this->sam, 'update'))
            ->patchJson('/api/v1/months/2026-12/lines/'.$id, ['actual_minor' => 1])
            ->assertNotFound()
            ->assertExactJson(['message' => 'Not found.']);
    }

    $november = CostMonth::factory()->for($this->household)->create(['month' => '2026-11-01']);
    $this->withHeaders(lineBearer($this->sam, 'update'))
        ->patchJson('/api/v1/months/2026-11/lines/'.$own->id, ['actual_minor' => 1])
        ->assertNotFound();

    expect($own->fresh()?->actual_minor)->toBeNull()
        ->and($november->lines()->count())->toBe(0)
        ->and($this->foreignLine->fresh()?->actual_minor)->toBeNull();
});

it('requires the matching ability for each line operation', function (): void {
    $month = lineDecember();
    $rent = lineNamed($month, 'Avgift');

    $this->withHeaders(lineBearer($this->sam, 'read', 'update', 'delete'))
        ->postJson(lineUrl($month), ['name' => 'Present', 'currency' => 'SEK', 'amount_minor' => 100, 'split_rule' => 'equal'])
        ->assertForbidden();
    $this->withHeaders(lineBearer($this->sam, 'read', 'create', 'delete'))->patchJson(lineUrl($month, $rent), ['actual_minor' => 1])->assertForbidden();
    $this->withHeaders(lineBearer($this->sam, 'read', 'create', 'update'))->deleteJson(lineUrl($month, $rent))->assertForbidden();
    $this->withHeaders(lineBearer($this->sam, '*'))->patchJson(lineUrl($month, $rent), ['actual_minor' => 1])->assertForbidden();
});

it('audits a line change with who and channel', function (): void {
    $month = lineDecember();
    $rent = lineNamed($month, 'Avgift');

    $this->withHeaders(lineBearer($this->alex, 'update'))->patchJson(lineUrl($month, $rent), ['actual_minor' => 810000, 'note' => 'Higher'])->assertOk();

    $audit = Audit::query()->where('auditable_type', 'cost_month_line')->where('auditable_id', $rent->id)->where('event', 'updated')->sole();

    expect($audit->user_id)->toBe($this->alex->id)
        ->and($audit->channel)->toBe('api')
        ->and($audit->old_values['actual_minor'] ?? null)->toBeNull()
        ->and($audit->new_values['actual_minor'])->toBe(810000)
        ->and($audit->new_values['note'])->toBe('Higher');
});

it('lists a one-off line without a group under the same group whatever the language of the member', function (): void {
    $month = lineDecember();
    $line = ['name' => 'Present', 'currency' => 'SEK', 'amount_minor' => 39900, 'split_rule' => 'equal'];

    foreach ([$this->sam, $this->alex] as $member) {
        $this->withHeaders(lineBearer($member, 'create'))
            ->postJson(lineUrl($month), $line)
            ->assertCreated()
            ->assertJsonPath('data.group', 'Övrigt');
    }

    expect(CostMonthLine::query()->where('cost_month_id', $month->id)->where('item_name', 'Present')->pluck('group_name')->all())->toBe(['Övrigt', 'Övrigt']);
});

it('refuses a hand-typed rate that overflows the base amount of a line, with 422 and the line unchanged', function (): void {
    Http::fake(['api.frankfurter.dev/*' => Http::response('{"amount":1.0,"base":"JPY","date":"2026-12-01","rates":{"SEK":0.07}}')]);
    $month = lineDecember();
    $line = CostMonthLine::factory()->for($month, 'month')->create(['item_name' => 'Import', 'currency' => 'JPY', 'planned_minor' => 1000000000000, 'actual_minor' => 1000000000000, 'base_minor' => 1000, 'rate' => '0.01000000', 'rate_date' => '2026-12-01', 'rate_overridden' => true]);

    // JPY has no minor unit: 1e12 x 999 999 x 100 does not fit in 64 bits. A rate that does fit but is absurd is refused too.
    foreach (['999999', '50000'] as $rate) {
        $this->withHeaders(lineBearer($this->sam, 'update'))
            ->patchJson(lineUrl($month, $line), ['rate' => $rate])
            ->assertUnprocessable()
            ->assertJsonPath('message', 'The amount is too large once converted to SEK.');
    }

    expect($line->fresh()?->base_minor)->toBe(1000)
        ->and($line->fresh()?->rate)->toBe('0.01000000');

    // A one-off line that would count for more than a line may be typed as is refused on creation, too: it is not written.
    $this->withHeaders(lineBearer($this->sam, 'create'))
        ->postJson(lineUrl($month), ['name' => 'Big', 'currency' => 'JPY', 'amount_minor' => 1000000000000, 'split_rule' => 'equal'])
        ->assertUnprocessable()
        ->assertJsonPath('message', 'The amount is too large once converted to SEK.');

    expect(CostMonthLine::query()->where('item_name', 'Big')->exists())->toBeFalse();
});

it('refuses a code that is no currency for a one-off line', function (): void {
    $month = lineDecember();

    $this->withHeaders(lineBearer($this->sam, 'create'))
        ->postJson(lineUrl($month), ['name' => 'Present', 'currency' => 'XYZ', 'amount_minor' => 39900, 'split_rule' => 'equal'])
        ->assertUnprocessable()
        ->assertJsonPath('errors.currency.0', 'Unknown currency code.');

    expect(CostMonthLine::query()->where('cost_month_id', $month->id)->count())->toBe(2);
});
