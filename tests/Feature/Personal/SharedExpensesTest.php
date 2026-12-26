<?php

declare(strict_types=1);

use App\Categories\Category;
use App\Costs\CostItem;
use App\Http\Middleware\HandleInertiaRequests;
use App\Ledger\EntryKind;
use App\Ledger\EntryRecorder;
use App\Ledger\Party;
use App\Ledger\PartyType;
use App\Ledger\SplitMode;
use App\Models\User;
use App\Personal\Debts\PersonalDebt;
use App\Personal\PersonalMonth;
use App\Personal\PersonalPayment;
use App\Personal\PersonalShare;
use App\Personal\PersonalShares;
use App\Personal\ShareLevel;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\SpendingHome;

beforeEach(function (): void {
    $this->travelTo('2026-12-17 10:00:00');

    $this->home = SpendingHome::make();
    $this->sam = $this->home->sam;
    $this->alex = $this->home->alex;
    $this->kim = User::factory()->inHousehold($this->home->household)->contributor()->create(['name' => 'Kim', 'locale' => 'en']);
    // Someone who pays nothing to the household, so that the parts of Sam and Alex are those of the example.
    $this->kim->contributions()->delete();
    $this->food = Category::factory()->for($this->home->household)->create(['name' => 'Mat'])->id;
    $this->home->withExample();
    $this->card = $this->home->card();
});

/**
 * @param  array<string, mixed>  $body
 */
function sharedCall(User $user, string $path, string $method = 'GET', array $body = []): TestResponse
{
    resolve('auth')->forgetGuards();

    return test()->json($method, '/api/v1/me/personal'.$path, $body, ['Authorization' => 'Bearer '.$user->createToken('t', ['read', 'create', 'update', 'delete', 'personal'])->plainTextToken]);
}

/**
 * What someone is given on a path under Sam's shared page.
 */
function ofSam(User $reader, string $path): mixed
{
    return sharedCall($reader, '/shared/'.test()->sam->id.$path)->assertOk()->json('data');
}

/** Shares the whole page of Sam as it was shared before the upgrade: without an answer about the expenses. */
function sharedBefore(User ...$recipients): void
{
    foreach ($recipients as $recipient) {
        PersonalShares::set(test()->sam, $recipient, ShareLevel::All, true);
    }

    PersonalShare::query()->update(['includes_expenses' => null]);
}

/** Everything of the new kind there can be about Sam in December and later. */
function spendInAllWays(): void
{
    $home = test()->home;
    $home->expense(120000, '2026-12-20', 'Hemlig resa');
    $home->expense(50000, '2026-12-08', 'Hemlig vara', card: test()->card);
    $home->expense(70000, '2027-02-08', 'Hemlig vara');
    $home->entry(test()->sam, 60000, '2026-12-13');
    $home->entry(test()->sam, 40000, '2026-12-14', card: test()->card);
    $home->entry(test()->alex, 30000, '2026-12-15');
    $home->entry(test()->sam, 25000, '2026-12-16', EntryKind::Debt);
    $home->entry(test()->alex, 15000, '2026-12-16', EntryKind::Payment);
    $home->entry(test()->sam, 80000, '2027-03-01');
    PersonalPayment::query()->update(['category_id' => test()->food]);
    PersonalDebt::query()->update(['category_id' => test()->food]);
}

/**
 * Whole answers about Sam's shared page, of the API and of the web.
 *
 * @return array<string, string>
 */
function answersAboutSam(User $reader): array
{
    $answers = ['/shared' => (string) sharedCall($reader, '/shared')->getContent()];
    $debts = PersonalDebt::query()->orderBy('id')->pluck('id')->all();

    foreach (['/payments', '/months', '/months/2026-12', '/coming', '/debts', ...array_map(fn (string $id): string => '/debts/'.$id, $debts), '/expenses', '/expenses?month=2026-12', '/overview', '/overview?month=2026-12'] as $path) {
        $answer = sharedCall($reader, '/shared/'.test()->sam->id.$path);
        $answers[$path] = $answer->getStatusCode().' '.$answer->getContent();
    }

    // As the page asks itself. Null where nothing is built, as in the job of CI that runs these.
    $version = (string) resolve(HandleInertiaRequests::class)->version(request());

    foreach (['', '/months', '/months/2026-12', '/payments', '/debts', ...array_map(fn (string $id): string => '/debts/'.$id, $debts)] as $path) {
        $answer = test()->actingAs($reader)->get('/personal/shared'.($path === '' ? '' : '/'.test()->sam->id.$path), ['X-Inertia' => 'true', 'X-Inertia-Version' => $version]);

        // Another version is answered with the same empty 409 whatever there is to tell.
        expect($answer->getStatusCode())->not->toBe(409);

        $answers['web'.$path] = $answer->getStatusCode().' '.preg_replace('/"signInMark":"\w+"/', '', (string) $answer->getContent());
    }

    return $answers;
}

/**
 * What a callback answers with everything it wrote taken back.
 */
function takenBack(Closure $callback): mixed
{
    DB::beginTransaction();

    try {
        return $callback();
    } finally {
        DB::rollBack();
    }
}

it('gives a share without a yes the same with and without anything spent', function (?bool $answer, string $who, string $state): void {
    $reader = $this->{$who};
    PersonalShares::set($this->sam, $reader, ShareLevel::All, true);
    PersonalShare::query()->update(['includes_expenses' => $answer]);

    // The page starts with the first month that is opened, and December is then planned.
    $state === 'planned' ? PersonalMonth::factory()->for($this->sam)->create(['month' => '2026-11-01']) : $this->home->open();

    $read = function (bool $spends) use ($reader, $state): array {
        if ($spends) {
            spendInAllWays();
        }

        if ($state === 'closed') {
            $this->home->close();
        }

        return answersAboutSam($reader);
    };
    $without = takenBack(fn (): array => $read(false));
    $with = takenBack(fn (): array => $read(true));

    expect($with)->toBe($without)
        ->and(substr($without['/months/2026-12'], 0, 4))->toBe('200 ')
        ->and($without['web/months/2026-12'])->toContain('"left_before_expenses":true')
        ->and($without['/overview'])->toBe('404 {"message":"Not found."}')
        ->and($without['/expenses'])->toBe('404 {"message":"Not found."}');
})->with(['unanswered' => null, 'no' => false])->with(['a manager' => 'alex', 'a contributor' => 'kim'])->with(['open', 'closed', 'planned']);

it('gives a share without a yes the month as it was before, field for field', function (string $who): void {
    sharedBefore($this->{$who});
    spendInAllWays();

    foreach (['planned', 'open', 'closed'] as $state) {
        $state === 'planned' ?: ($state === 'open' ? $this->home->open() : $this->home->close());
        $month = ofSam($this->{$who}, '/months/2026-12');

        expect(array_keys($month))->toBe(['month', 'status', 'base_currency', 'pay', 'household', 'left', 'spread', 'household_changed', 'lines', 'cards_without_purchases', 'left_before_expenses'])
            ->and($month['status'])->toBe($state)
            ->and($month['left_before_expenses'])->toBeTrue()
            ->and($month['left']['minor'])->toBe(2500000 - $month['household']['amount']['minor'] - 64000 - 100000)
            ->and($month['lines'][0])->not->toHaveKey('category_id');
        expect((string) json_encode([$month, ofSam($this->{$who}, '/coming'), ofSam($this->{$who}, '/payments'), ofSam($this->{$who}, '/debts'), sharedCall($this->{$who}, '/shared')->json()]))
            ->not->toContain('category_id')
            ->not->toContain('Hemlig')
            ->not->toMatch('/(?<!"left_before_)expenses":/')
            ->not->toContain('moves')
            ->not->toContain('on_card')
            ->not->toContain('upcoming')
            ->not->toContain('ledger');
    }

    expect(sharedCall($this->{$who}, '/shared')->json('data.0.views'))->toBe(['months', 'payments']);
})->with(['a manager' => 'alex', 'a contributor' => 'kim']);

it('does not count what was spent in a month closed before it counted', function (): void {
    $this->home->close();
    DB::table('personal_months')->update(['expenses_minor' => null, 'moves_minor' => null, 'moves_out_minor' => null, 'left_minor' => 1234500, 'spread_minor' => 1234000]);
    sharedBefore($this->alex);
    $figures = fn (): array => array_intersect_key(ofSam($this->alex, '/months/2026-12'), ['left' => 0, 'spread' => 0, 'left_before_expenses' => 0, 'expenses' => 0, 'moves' => 0]);
    expect($figures())->toEqual(['left' => ['minor' => 1234500, 'currency' => 'SEK'], 'spread' => ['minor' => 1234000, 'currency' => 'SEK'], 'left_before_expenses' => true]);

    PersonalShares::set($this->sam, $this->alex, ShareLevel::All, includesExpenses: true);
    expect($figures())->toEqual(['left' => ['minor' => 1234500, 'currency' => 'SEK'], 'spread' => ['minor' => 1234000, 'currency' => 'SEK'], 'left_before_expenses' => false, 'expenses' => null, 'moves' => null]);
});

it('gives picked payments nothing of it', function (string $who): void {
    PersonalPayment::query()->update(['shared' => true]);
    PersonalShares::set($this->sam, $this->{$who}, ShareLevel::Picked);
    $before = takenBack(fn (): array => answersAboutSam($this->{$who}));
    $nobody = answersAboutSam($this->{$who === 'alex' ? 'kim' : 'alex'});
    spendInAllWays();
    $after = answersAboutSam($this->{$who});

    expect($after)->toBe($before);

    // Word for word as for a person who shares nothing.
    foreach (['/expenses', '/expenses?month=2026-12', '/overview', '/overview?month=2026-12'] as $path) {
        expect($after[$path])->toBe('404 {"message":"Not found."}')->and($nobody[$path])->toBe($after[$path]);
    }
})->with(['a manager' => 'alex', 'a contributor' => 'kim']);

it('answers 422 for a month that is none, whoever asks', function (string $path): void {
    sharedBefore($this->kim);
    PersonalShares::set($this->sam, $this->alex, ShareLevel::All, true);

    foreach ([$this->alex, $this->kim, $this->sam] as $reader) {
        sharedCall($reader, '/shared/'.$this->sam->id.$path.'?month=december')->assertUnprocessable()->assertJsonValidationErrors(['month']);
    }
})->with(['/expenses', '/overview']);

it('gives a manager with a yes everything but what the owner alone is told', function (string $state): void {
    PersonalShares::set($this->sam, $this->alex, ShareLevel::All, true);
    spendInAllWays();
    $this->home->open();

    if ($state === 'closed') {
        $this->home->close();
        $this->home->entry($this->sam, 90000, '2026-12-16');
    }

    $own = sharedCall($this->sam, '/months/2026-12')->json('data');
    $seen = ofSam($this->alex, '/months/2026-12');
    // What can be entered as paid on a debt is only for the one who can.
    $told = fn (array $lines): array => array_map(fn (array $line): array => array_diff_key($line, ['debt_payable' => 0]), $lines);
    expect($own['ledger_change'])->toEqual($state === 'closed' ? ['minor' => -90000, 'currency' => 'SEK'] : null)
        ->and($seen)->not->toHaveKeys(['ledger_change'])->not->toHaveKey('ledger')
        ->and($seen['left_before_expenses'])->toBeFalse()
        ->and(array_diff_key($seen, ['left_before_expenses' => 0]))->toEqual(array_diff_key([...$own, 'lines' => $told($own['lines'])], ['ledger_change' => 0]))
        ->and(ofSam($this->alex, '/expenses?month=2026-12'))->toEqual(sharedCall($this->sam, '/expenses?month=2026-12')->json('data'))
        ->and(ofSam($this->alex, '/overview'))->toEqual(sharedCall($this->sam, '/overview')->json('data'))
        ->and(ofSam($this->alex, '/payments')[0]['category_id'])->toBe($this->food)
        ->and(ofSam($this->alex, '/debts')['debts'][0]['category_id'])->toBe($this->food)
        ->and(sharedCall($this->alex, '/shared')->json('data.0.views'))->toBe(['months', 'payments', 'expenses']);

    foreach (sharedCall($this->sam, '/coming')->json('data') as $index => $month) {
        expect(array_diff_key(ofSam($this->alex, '/coming')[$index], ['left_before_expenses' => 0]))->toEqual(array_diff_key([...$month, 'lines' => $told($month['lines'])], ['ledger_change' => 0]));
    }

    // The card marks are part of the yes.
    expect(array_column(ofSam($this->alex, '/expenses')['shared'], 'card'))->toContain(['id' => $this->card->id, 'name' => 'Kortet']);
})->with(['open', 'closed']);

/** An entry that Sam pays for Sam, Alex and Kim, 90 000 in three equal parts unless said. */
function entryWithKim(string $description = 'Med Kim', int $minor = 90000): int
{
    $party = fn (User $user): Party => Party::of(PartyType::Member, $user->id);

    return resolve(EntryRecorder::class)->record(test()->home->household, test()->alex, [
        ...test()->home->input(test()->sam, $minor), 'description' => $description, 'split' => SplitMode::Equal, 'category_id' => test()->food,
        'parts' => array_map(fn (User $user): array => ['party' => $party($user)], [test()->sam, test()->alex, test()->kim]),
    ])->id;
}

it('gives a contributor their own entries and the rest of the ledger as one figure', function (string $state): void {
    PersonalShares::set($this->sam, $this->kim, ShareLevel::All, true);
    spendInAllWays();
    $id = entryWithKim();
    CostItem::query()->update(['category_id' => $this->food]);
    $before = [...$this->home->household->ledgerEntries()->whereKeyNot($id)->pluck('id')->all()];

    // The page starts with the first month that is opened, and December is then planned.
    $state === 'planned' ? PersonalMonth::factory()->for($this->sam)->create(['month' => '2026-11-01']) : $this->home->open();

    if ($state === 'closed') {
        $this->home->close();
    }

    $answers = ['month' => ofSam($this->kim, '/months/2026-12'), 'coming' => ofSam($this->kim, '/coming'), 'expenses' => ofSam($this->kim, '/expenses'), 'later' => ofSam($this->kim, '/expenses?month=2027-03'), 'overview' => ofSam($this->kim, '/overview')];
    $text = (string) json_encode($answers);

    // Nothing of what is not for them, nor the text, the number or the id of an entry they are not part of.
    expect($text)->not->toContain('"moves')
        ->not->toContain('"covered')
        ->not->toContain('"explanation')
        ->not->toContain('"ledger_change')
        // Only whether something counts, never how many there are.
        ->not->toMatch('/"count(?!s"|s_ledger")/')
        ->not->toContain('Middag')
        ->and($text)->toContain('Med Kim', 'Hemlig resa');

    $month = $answers['month'];
    $own = sharedCall($this->sam, '/months/2026-12')->json('data');
    $spent = 405000 + 120000;
    expect(array_values(array_diff(array_keys($month), array_keys($own))))->toEqualCanonicalizing(['left_before_expenses', 'ledger'])
        ->and($month['left'])->toBe($own['left'])
        ->and($month['spread'])->toBe($own['spread'])
        ->and($month['left_before_expenses'])->toBeFalse()
        ->and($month['expenses']['minor'])->toBe($spent)
        ->and($month['upcoming']['minor'])->toBe($state === 'closed' ? 0 : 120000)
        ->and($month['on_card']['minor'])->toBe(50000)
        // What they paid for others and themselves, lent and got back.
        ->and($month['ledger']['minor'])->toBe(-60000 - 90000 - 25000 + 15000)
        ->and($month['left']['minor'])->toBe(2500000 - $month['household']['amount']['minor'] - 164000 - $spent + $month['ledger']['minor']);

    $expenses = $answers['expenses'];
    expect(array_column($expenses['shared'], 'id'))->toBe([$id])
        ->and($expenses['shared'][0]['total'])->toBeNull()
        ->and($expenses['shared'][0]['share']['minor'])->toBe(30000)
        ->and($expenses['ledger'])->toBe(['minor' => 30000 + 20000 + 15000, 'currency' => 'SEK'])
        ->and(count($expenses['expenses']))->toBe(4)
        ->and($answers['later']['shared'])->toBe([])
        ->and($answers['later']['ledger']['minor'])->toBe(40000);

    $overview = $answers['overview']['months'][11];
    $rows = collect($overview['rows']);
    expect($rows->firstWhere('kind', 'ledger'))->toBe(['kind' => 'ledger', 'category_id' => null, 'amount' => ['minor' => 65000, 'currency' => 'SEK'], 'entries' => []])
        ->and($rows->firstWhere('kind', 'household')['amount']['minor'])->toBe($month['household']['amount']['minor'])
        ->and($rows->firstWhere('kind', 'household')['entries'])->toHaveCount(1)
        ->and($rows->where('kind', 'adjustment')->all())->toBe([])
        ->and($overview['without_figure'])->toBe([])
        ->and($overview['total'])->toBe(sharedCall($this->sam, '/overview')->json('data.months.11.total'))
        ->and($rows->flatMap(fn (array $row): array => $row['entries'])->where('source', 'ledger')->pluck('id')->all())->toBe([$id])
        ->and($before)->not->toBe([]);

    // As for a planned month of the owner, those to come add up the same way.
    foreach ([1 => [70000, 0], 2 => [0, -80000]] as $index => [$spentThen, $ledger]) {
        expect([$answers['coming'][$index]['expenses']['minor'], $answers['coming'][$index]['ledger']['minor']])->toBe([$spentThen, $ledger]);
    }
})->with(['open', 'closed', 'planned']);

it('lets a closed month stand for a contributor when the ledger changes after it', function (): void {
    PersonalShares::set($this->sam, $this->kim, ShareLevel::All, true);
    spendInAllWays();
    $this->home->close();
    $read = fn (): array => [ofSam($this->kim, '/months/2026-12'), ofSam($this->kim, '/months'), ofSam($this->kim, '/coming')];
    $before = $read();
    $this->home->entry($this->sam, 7654321, '2026-12-16');
    $this->home->entry($this->alex, 1234567, '2026-12-16', EntryKind::Debt);

    expect($read())->toBe($before)->and(sharedCall($this->sam, '/months/2026-12')->json('data.ledger_change'))->not->toBeNull();
});

it('tells a contributor no name of a cost, nor that some lack a figure by name', function (): void {
    PersonalShares::set($this->sam, $this->kim, ShareLevel::All, true);
    CostItem::query()->update(['name' => 'Hemlig avgift', 'category_id' => $this->food]);
    $this->home->open();

    expect((string) json_encode([ofSam($this->kim, '/overview'), ofSam($this->kim, '/expenses')]))->not->toContain('Hemlig avgift');
    PersonalShares::set($this->sam, $this->alex, ShareLevel::All, true);
    expect((string) json_encode(ofSam($this->alex, '/overview')))->toContain('Hemlig avgift');
});

it('goes by the role the reader has now', function (): void {
    PersonalShares::set($this->sam, $this->alex, ShareLevel::All, true);
    $this->home->entry($this->alex);
    expect(ofSam($this->alex, '/expenses'))->not->toHaveKey('ledger');

    $this->alex->forceFill(['role' => $this->kim->role])->save();
    expect(ofSam($this->alex->refresh(), '/expenses'))->toHaveKey('ledger');
});

it('takes no answer for a yes, also for a share that is new', function (): void {
    $row = fn (): array => sharedCall($this->sam, '/shares')->assertOk()->json('data.0');
    $put = fn (array $body): TestResponse => sharedCall($this->sam, '/shares/'.$this->alex->id, 'PUT', $body);
    $told = fn (string $level, ?bool $includes): array => ['member_id' => $this->alex->id, 'name' => 'Alex', 'level' => $level, 'includes_expenses' => $includes];
    expect($row())->toBe($told('none', false));

    // New, and raised from less: nothing of the expenses is shown until the owner has said so.
    $put(['level' => 'all'])->assertOk()->assertExactJson(['data' => $told('all', null)]);
    sharedCall($this->alex, '/shared/'.$this->sam->id.'/expenses')->assertNotFound();
    $this->actingAs($this->sam)->get('/personal/expenses')->assertInertia(fn (Assert $page): Assert => $page->where('unanswered', [['member_id' => $this->alex->id, 'name' => 'Alex']])->etc());
    $put(['level' => 'picked'])->assertOk()->assertExactJson(['data' => $told('picked', false)]);
    $put(['level' => 'all'])->assertOk()->assertExactJson(['data' => $told('all', null)]);
    $put(['includes_expenses' => true])->assertOk()->assertExactJson(['data' => $told('all', true)]);
    sharedCall($this->alex, '/shared/'.$this->sam->id.'/expenses')->assertOk();

    // Shared before the upgrade: unanswered until the owner says, and saying the same level again is no answer.
    sharedBefore($this->alex);
    expect($row())->toBe($told('all', null));
    $put(['level' => 'all'])->assertOk()->assertExactJson(['data' => $told('all', null)]);
    $put(['level' => 'all', 'includes_expenses' => false])->assertOk()->assertExactJson(['data' => $told('all', false)]);
    $put(['level' => 'all'])->assertOk()->assertExactJson(['data' => $told('all', false)]);
    $put(['level' => 'all', 'includes_expenses' => true])->assertOk()->assertExactJson(['data' => $told('all', true)]);
    $put(['level' => 'all', 'includes_expenses' => '0'])->assertOk()->assertExactJson(['data' => $told('all', false)]);

    // Ended or lowered and raised again it is a new one.
    foreach (['none', 'picked'] as $lower) {
        $put(['level' => $lower])->assertOk();
        $put(['level' => 'all'])->assertOk()->assertExactJson(['data' => $told('all', null)]);
        $put(['level' => 'all', 'includes_expenses' => true])->assertOk()->assertExactJson(['data' => $told('all', true)]);
    }

    $put(['level' => 'none'])->assertOk();
    $put(['level' => 'all', 'includes_expenses' => false])->assertOk()->assertExactJson(['data' => $told('all', false)]);
});

it('refuses an answer about the expenses that is none, or for less than the whole page', function (array $body): void {
    sharedCall($this->sam, '/shares/'.$this->alex->id, 'PUT', $body)->assertUnprocessable()->assertJsonValidationErrors(['includes_expenses']);
    expect(PersonalShare::query()->count())->toBe(0);
})->with([
    'picked' => [['level' => 'picked', 'includes_expenses' => true]],
    'none' => [['level' => 'none', 'includes_expenses' => false]],
    'null' => [['level' => 'all', 'includes_expenses' => null]],
    'a word' => [['level' => 'all', 'includes_expenses' => 'perhaps']],
    'a list' => [['level' => 'all', 'includes_expenses' => [true]]],
    'null alone' => [['includes_expenses' => null]],
    'a word alone' => [['includes_expenses' => 'perhaps']],
]);

it('takes the answer alone, and changes nothing else', function (?bool $before, bool $answer): void {
    sharedBefore($this->alex, $this->kim);
    PersonalShare::query()->where('recipient_id', $this->alex->id)->update(['includes_expenses' => $before]);

    sharedCall($this->sam, '/shares/'.$this->alex->id, 'PUT', ['includes_expenses' => $answer])->assertOk()
        ->assertExactJson(['data' => ['member_id' => $this->alex->id, 'name' => 'Alex', 'level' => 'all', 'includes_expenses' => $answer]]);

    expect(PersonalShare::query()->orderBy('recipient_id')->pluck('includes_expenses')->all())->toBe([$answer, null]);
})->with(['unanswered' => null, 'yes' => true, 'no' => false])->with(['to yes' => true, 'to no' => false]);

it('never shares by an answer alone', function (?ShareLevel $level): void {
    PersonalShares::set($this->sam, $this->alex, $level);

    foreach ([true, false] as $answer) {
        sharedCall($this->sam, '/shares/'.$this->alex->id, 'PUT', ['includes_expenses' => $answer])->assertUnprocessable()->assertJsonValidationErrors(['includes_expenses']);
    }

    expect(PersonalShare::query()->get()->map(fn (PersonalShare $share): array => [$share->level, $share->includes_expenses])->all())
        ->toBe($level instanceof ShareLevel ? [[$level, false]] : []);
})->with(['nothing shared' => null, 'picked' => ShareLevel::Picked]);

it('goes by the share as it is once the lock is held', function (): void {
    sharedBefore($this->alex);
    $ended = false;

    // Another request ends the sharing just before this one gets the lock.
    DB::listen(function (QueryExecuted $query) use (&$ended): void {
        if (! $ended && str_contains($query->sql, 'for no key update')) {
            $ended = true;
            DB::table('personal_shares')->delete();
        }
    });

    sharedCall($this->sam, '/shares/'.$this->alex->id, 'PUT', ['includes_expenses' => true])->assertUnprocessable()->assertJsonValidationErrors(['includes_expenses']);

    // Its end was in the same transaction here, so the refusal took it back too.
    expect($ended)->toBeTrue()->and(PersonalShare::query()->sole()->includes_expenses)->toBeNull();
});

it('asks for a level when there is no answer either, and takes no empty one', function (array $body): void {
    sharedCall($this->sam, '/shares/'.$this->alex->id, 'PUT', $body)->assertUnprocessable()->assertJsonValidationErrors(['level']);
    expect(PersonalShare::query()->count())->toBe(0);
})->with([
    'nothing' => [[]],
    'an empty level' => [['level' => null, 'includes_expenses' => true]],
    'an unknown level' => [['level' => 'some', 'includes_expenses' => true]],
]);

it('takes no answer about oneself, a stranger or someone deactivated', function (): void {
    sharedBefore($this->alex);
    $this->alex->forceFill(['deactivated_at' => now()])->save();

    sharedCall($this->sam, '/shares/'.$this->sam->id, 'PUT', ['includes_expenses' => true])->assertUnprocessable();
    sharedCall($this->sam, '/shares/'.$this->alex->id, 'PUT', ['includes_expenses' => true])->assertUnprocessable();
    sharedCall($this->sam, '/shares/'.User::factory()->create()->id, 'PUT', ['includes_expenses' => true])->assertNotFound();

    expect(PersonalShare::query()->sole()->includes_expenses)->toBeNull();
});

it('does not tell the reader whether they were refused or not asked about', function (): void {
    $this->home->open();
    spendInAllWays();
    $answers = [];

    foreach ([null, false] as $answer) {
        PersonalShares::set($this->sam, $this->alex, ShareLevel::All, true);
        PersonalShare::query()->update(['includes_expenses' => $answer]);
        $answers[] = answersAboutSam($this->alex);
    }

    expect($answers[0])->toBe($answers[1]);
});

it('leaves the shares there are unanswered at the upgrade', function (): void {
    $migration = require database_path('migrations/2026_12_28_130000_add_expenses_to_personal_shares.php');
    $migration->down();
    DB::table('personal_shares')->insert([
        ['owner_id' => $this->sam->id, 'recipient_id' => $this->alex->id, 'level' => 'all'],
        ['owner_id' => $this->sam->id, 'recipient_id' => $this->kim->id, 'level' => 'picked'],
    ]);
    $migration->up();

    expect(DB::table('personal_shares')->orderBy('recipient_id')->pluck('includes_expenses')->all())->toBe([null, false]);
    ofSam($this->alex, '/months/2026-12');
    sharedCall($this->alex, '/shared/'.$this->sam->id.'/expenses')->assertNotFound();
});

it('keeps an answer to the whole page in the database too', function (): void {
    PersonalShares::set($this->sam, $this->alex, ShareLevel::Picked);

    expect(fn () => DB::transaction(fn () => DB::table('personal_shares')->update(['includes_expenses' => true])))->toThrow(QueryException::class)
        ->and(fn () => DB::transaction(fn () => DB::table('personal_shares')->update(['includes_expenses' => null])))->toThrow(QueryException::class);
});

it('stops at once when the answer is changed or the share ends', function (): void {
    foreach ([fn (): ?PersonalShare => PersonalShares::set($this->sam, $this->alex, ShareLevel::All, includesExpenses: false), fn (): ?PersonalShare => PersonalShares::set($this->sam, $this->alex, null)] as $end) {
        PersonalShares::set($this->sam, $this->alex, ShareLevel::All, includesExpenses: true);
        ofSam($this->alex, '/expenses');
        ofSam($this->alex, '/overview');
        $end();

        foreach (['/expenses', '/overview'] as $path) {
            sharedCall($this->alex, '/shared/'.$this->sam->id.$path)->assertNotFound()->assertExactJson(['message' => 'Not found.']);
        }
    }
});

it('gives the web pages the same as the api', function (string $who, ?bool $answer): void {
    PersonalShares::set($this->sam, $this->{$who}, ShareLevel::All, true);
    PersonalShare::query()->update(['includes_expenses' => $answer]);
    spendInAllWays();
    $this->home->open();
    [$month, $coming, $payments, $debts] = [ofSam($this->{$who}, '/months/2026-12'), ofSam($this->{$who}, '/coming'), ofSam($this->{$who}, '/payments'), ofSam($this->{$who}, '/debts')];
    $page = fn (string $path): TestResponse => $this->actingAs($this->{$who})->get('/personal/shared/'.$this->sam->id.$path)->assertOk();

    $page('/months/2026-12')->assertInertia(fn (Assert $page): Assert => $page->where('month.data', $month)->where('coming', $coming)->etc());
    $page('/payments')->assertInertia(fn (Assert $page): Assert => $page->where('payments', $payments)->etc());
    $page('/debts')->assertInertia(fn (Assert $page): Assert => $page->where('overview.data', $debts)->etc());
})->with(['a manager' => 'alex', 'a contributor' => 'kim'])->with(['unanswered' => null, 'yes' => true]);

it('asks the database no more often the more there is', function (string $path): void {
    PersonalShares::set($this->sam, $this->alex, ShareLevel::All, true);
    PersonalShares::set($this->sam, $this->kim, ShareLevel::All, true);
    $count = function (User $caller, string $address): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        sharedCall($caller, $address)->assertOk();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
    $all = fn (): array => [$count($this->sam, $path), $count($this->alex, '/shared/'.$this->sam->id.$path), $count($this->kim, '/shared/'.$this->sam->id.$path)];
    // Each debt has its own forecast to read, so the cards are the same all along.
    $other = $this->home->card(name: 'Andra kortet');
    spendInAllWays();
    $this->home->expense(10000, '2026-12-09', card: $other);
    $few = $all();

    foreach (range(1, 4) as $times) {
        spendInAllWays();
        $this->home->expense(10000 * $times, '2026-12-09', card: $other);
        $this->home->entry($this->sam, 10000 * $times, '2026-12-09', card: $other);
    }

    expect($all())->toBe($few);
})->with(['/expenses', '/overview']);
