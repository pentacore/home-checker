<?php

declare(strict_types=1);

use App\Personal\PersonalShare;
use App\Personal\PersonalShares;
use App\Personal\ShareLevel;
use Illuminate\Support\Facades\DB;
use Tests\Support\AnswerWalk;

require_once __DIR__.'/../../Support/leaks.php';

beforeEach(fn () => prepareLeaks($this));

/*
 * Whole answers are compared here, and not only searched: a figure, a count, an id, an order or a status can tell too. Each
 * page, record and tool is asked for twice, with what Sam keeps to themselves and without it, and everything else the same.
 */
it('answers someone else the same whatever Sam has that is not shared with them', function (string $viewer, ?ShareLevel $level, ?bool $answer): void {
    $viewer = $this->{$viewer};
    ledgerOfSam($this->household, $this->alex, $this->sam, $this->kim);
    $ids = [];

    // What they may see is there both times.
    if ($level instanceof ShareLevel) {
        sharePicked($this->sam);
        PersonalShares::set($this->sam, $viewer, $level);
        PersonalShare::query()->update(['includes_expenses' => $answer]);
    }

    if ($level === ShareLevel::All) {
        $ids = keepToOneself($this->sam);
    }

    $walk = $this->walk->withTokensOf($viewer);
    $read = fn (array $ids): array => [...$walk->with($ids)->reads($viewer), ...$walk->with($ids)->writes($viewer)];

    DB::beginTransaction();

    if (! $level instanceof ShareLevel) {
        sharePicked($this->sam);
        PersonalShares::set($this->sam, $this->robin, ShareLevel::All, true);
    }

    $ids = [...$ids, ...$level === ShareLevel::All ? [] : keepToOneself($this->sam), ...spendAlone($this->sam)];
    $with = $read($ids);
    DB::rollBack();
    $without = $read($ids);

    $includes = $answer === true;
    $different = differences(bodies($without), bodies($with));
    $aboutOwner = array_column(array_filter($with, fn (array $given): bool => isAboutOwner($given['route'])), 'label');
    expect($with)->not->toBeEmpty()
        // With a yes, only the routes about Sam have it.
        ->and(array_values(array_diff($different, $includes ? $aboutOwner : [])))->toBe([]);

    $shown = $includes ? [...SPENT, $viewer->isManager() ? SPENT_WITH_DINNER : SPENT_ALONE, ...$ids['expense']] : [];
    expect(leaks($with, [...SPENT, SPENT_WITH_DINNER, SPENT_ALONE, ...$ids['expense']], $shown))->toBe([])
        ->and(foundBy($with, $shown))->toBe(array_fill_keys(AnswerWalk::CHANNELS, $shown));

    // The owner alone is told that the ledger has changed since a month was closed.
    expect(fieldsIn($with, ['ledger_change']))->toBe([]);

    if (! $includes) {
        // Whether the ledger counts says that there are expenses.
        expect(fieldsIn($with, ['counts_ledger']))->toBe([]);
    }

    if (! $viewer->isManager()) {
        // Nothing of an entry they have no part in, nor the figures from which one could be worked out.
        expect(leaks($with, ['Middagen utan Kim', 71834]))->toBe([])
            ->and(fieldsIn($with, ['moves', 'moves_out', 'covered', 'explanation']))->toBe([]);
    }
})->with(['another manager' => 'alex', 'a contributor' => 'kim'])->with([
    'nothing shared' => [null, null],
    'picked payments' => [ShareLevel::Picked, false],
    'the whole page, not asked' => [ShareLevel::All, null],
    'the whole page, with a no' => [ShareLevel::All, false],
    'the whole page, with a yes' => [ShareLevel::All, true],
]);
