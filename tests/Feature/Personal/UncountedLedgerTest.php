<?php

declare(strict_types=1);

use App\Ledger\EntryKind;
use App\Ledger\LedgerEntry;
use App\Models\User;
use App\Personal\PersonalShares;
use App\Personal\ShareLevel;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\SpendingHome;

/*
 * A month opened before the ledger counted: the owner is told that it does not, and is shown what is not counted.
 */

beforeEach(function (): void {
    $this->travelTo('2026-12-17 10:00:00');

    $this->home = SpendingHome::make();
    $this->sam = $this->home->sam;
    $this->alex = $this->home->alex;
    $this->kim = User::factory()->inHousehold($this->home->household)->contributor()->create(['name' => 'Kim', 'locale' => 'en']);
    $this->kim->contributions()->delete();
});

/** What a path of the personal API answers someone with. */
function askedBy(User $user, string $path): mixed
{
    resolve('auth')->forgetGuards();

    return test()->getJson('/api/v1/me/personal'.$path, ['Authorization' => 'Bearer '.$user->createToken('t', ['read', 'personal'])->plainTextToken])->assertOk()->json('data');
}

/** December of Sam as it is the day of the upgrade, with a dinner Sam paid by card, one that Alex paid, a loan, and a dinner in January. */
function withUncounted(bool $closed = false): LedgerEntry
{
    $home = test()->home;
    $home->entry(test()->alex, 40000, '2026-12-28');
    $home->entry(test()->sam, 500, kind: EntryKind::Payment);
    $home->entry(test()->sam, 80000, '2027-01-03');

    $paid = $home->entry(test()->sam, 60000, '2026-12-12', card: $home->card());
    $month = $closed ? $home->close() : $home->open();
    DB::table('personal_months')->where('id', $month->id)->update(['counts_ledger' => false, ...($closed ? ['expenses_minor' => null, 'moves_minor' => null, 'moves_out_minor' => null] : [])]);

    return $paid;
}

it('says which months do not count the ledger, to the owner', function (bool $closed): void {
    withUncounted($closed);

    expect(askedBy($this->sam, '/months/2026-12')['counts_ledger'])->toBeFalse()
        ->and(askedBy($this->sam, '/expenses?month=2026-12')['counts_ledger'])->toBeFalse()
        ->and(askedBy($this->sam, '/expenses?month=2026-11')['counts_ledger'])->toBeTrue()
        ->and(askedBy($this->sam, '/coming')[0]['counts_ledger'])->toBeTrue()
        ->and(array_column(askedBy($this->sam, '/overview?month=2026-12')['months'], 'counts_ledger', 'month'))->toMatchArray(['2026-11' => true, '2026-12' => false]);
})->with(['open' => false, 'closed' => true]);

it('lists the shared expenses that do not count, marked, and in no figure', function (): void {
    $this->home->open();
    $none = [askedBy($this->sam, '/months/2026-12'), askedBy($this->sam, '/overview?month=2026-12')['months'][11]];
    $entry = withUncounted();
    $shared = askedBy($this->sam, '/expenses?month=2026-12')['shared'];

    expect(array_map(fn (array $each): array => [$each['occurred_on'], $each['counts'], $each['share']['minor'], $each['total']['minor'] ?? null, $each['card']['name'] ?? null], $shared))->toBe([
        ['2026-12-12', false, 30000, 60000, 'Kortet'],
        ['2026-12-28', false, 20000, null, null],
    ])->and($shared[0]['id'])->toBe($entry->id);

    // Nothing of them is counted: the month and its overview are as they were without them, but for saying so.
    $figures = ['left', 'spread', 'expenses', 'upcoming', 'on_card', 'moves', 'moves_out'];
    expect(array_intersect_key(askedBy($this->sam, '/months/2026-12'), array_flip($figures)))->toBe(array_intersect_key($none[0], array_flip($figures)));
    $overview = askedBy($this->sam, '/overview?month=2026-12')['months'][11];
    expect([$overview['total'], $overview['explanation']])->toBe([$none[1]['total'], $none[1]['explanation']])
        ->and(json_encode($overview['rows']))->not->toContain('Middag');

    // A month that counts it says so of each.
    expect(array_column(askedBy($this->sam, '/expenses?month=2027-01')['shared'], 'counts'))->toBe([true]);
});

it('marks what is to come too, and asks nothing about what does not count', function (): void {
    withUncounted();
    $this->home->expense(60000, '2026-12-12', 'Middag');

    $this->actingAs($this->sam)->get('/personal/expenses')->assertInertia(fn (Assert $page): Assert => $page
        ->where('expenses.data.counts_ledger', false)
        ->where('coming.data.counts_ledger', null)
        ->where('coming.data.shared', fn (mixed $shared): bool => array_column(collect($shared)->toArray(), 'counts', 'occurred_on') === ['2026-12-28' => false, '2027-01-03' => true])
        // Together they would not count twice.
        ->where('samePurchases', [])
        ->where('uncountedMonths', ['2026-12'])
        ->etc());
    $this->actingAs($this->sam)->get('/personal/months')->assertInertia(fn (Assert $page): Assert => $page->where('month.data.counts_ledger', false)->where('uncountedMonths', ['2026-12'])->etc());
});

it('tells someone else that the ledger does not count only with a yes, and shows them no more than before', function (string $who, ?bool $answer): void {
    withUncounted();
    PersonalShares::set($this->sam, $this->{$who}, ShareLevel::All, $answer);
    $of = fn (string $path): mixed => askedBy($this->{$who}, '/shared/'.$this->sam->id.$path);
    $month = $of('/months/2026-12');

    if ($answer !== true) {
        expect($month)->not->toHaveKey('counts_ledger')
            ->and($of('/coming')[0])->not->toHaveKey('counts_ledger');

        return;
    }

    expect($month['counts_ledger'])->toBeFalse()
        ->and($of('/overview?month=2026-12')['months'][11]['counts_ledger'])->toBeFalse()
        ->and($of('/expenses?month=2026-12'))->toMatchArray(['counts_ledger' => false, 'shared' => []])
        ->and($of('/expenses?month=2026-12')['ledger']['minor'] ?? 0)->toBe(0);
    $this->actingAs($this->{$who})->get('/personal/shared/'.$this->sam->id.'/expenses')->assertInertia(fn (Assert $page): Assert => $page
        ->where('expenses.data.shared', [])->where('uncountedMonths', [])->etc());
})->with(['another manager' => 'alex', 'a contributor' => 'kim'])->with(['unanswered' => [null], 'a no' => [false], 'a yes' => [true]]);
