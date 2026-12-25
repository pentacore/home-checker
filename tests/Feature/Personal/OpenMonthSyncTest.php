<?php

declare(strict_types=1);

use App\Money\Money;
use App\Personal\Exceptions\PersonalChangeRefused;
use App\Personal\PaymentEditor;
use App\Personal\PaymentInterval;
use App\Personal\PaymentPrice;
use App\Personal\PersonalMonth;
use App\Personal\PersonalMonthEditor;
use App\Personal\PersonalMonthLine;
use App\Personal\PersonalPayment;
use Tests\Support\PersonalHome;

beforeEach(function (): void {
    $this->home = PersonalHome::make();
    $this->sam = $this->home->sam;
    $this->editor = resolve(PersonalMonthEditor::class);
    $this->payments = resolve(PaymentEditor::class);

    // October to December are open.
    foreach (['2026-10', '2026-11', '2026-12'] as $month) {
        $this->travelTo($month.'-17 10:00:00');
        $this->editor->open($this->sam, PersonalHome::month($month));
    }
});

/**
 * The lines of a month in short: the planned amount in öre by name.
 *
 * @return array<string, int>
 */
function plannedIn(string $month): array
{
    return PersonalMonth::query()->where('month', $month.'-01')->sole()->lines()->pluck('planned_minor', 'name')->all();
}

function syncedLine(string $month, string $name): PersonalMonthLine
{
    return PersonalMonth::query()->where('month', $month.'-01')->sole()->lines()->where('name', $name)->sole();
}

function newPrice(string $from, int $minor, PaymentInterval $interval = PaymentInterval::Month, string $currency = 'SEK'): PaymentPrice
{
    return new PaymentPrice(PersonalHome::month($from), Money::of($minor, $currency), $interval);
}

it('updates untouched lines and keeps what was typed', function (): void {
    $gym = PersonalHome::payment($this->sam, 'Gym', 30000, comment: 'Kort');
    $this->editor->setLine(syncedLine('2026-11', 'Gym'), Money::of(25000, 'SEK'), 'Halva månaden');
    $this->editor->setLine(syncedLine('2026-12', 'Gym'), null, 'Fråga om rabatt');

    $this->payments->update($gym, 'Simhall', 'Årskort', false, null);
    $this->payments->setPrice($gym, newPrice('2026-10', 4000, PaymentInterval::Month, 'EUR'));

    $columns = ['name', 'payment_comment', 'planned_minor', 'currency', 'actual_minor', 'actual_currency', 'note'];
    expect(syncedLine('2026-10', 'Simhall')->only($columns))->toBe(['name' => 'Simhall', 'payment_comment' => 'Årskort', 'planned_minor' => 4000, 'currency' => 'EUR', 'actual_minor' => null, 'actual_currency' => null, 'note' => null])
        // An actual amount keeps the whole line as it was.
        ->and(syncedLine('2026-11', 'Gym')->only($columns))->toBe(['name' => 'Gym', 'payment_comment' => 'Kort', 'planned_minor' => 30000, 'currency' => 'SEK', 'actual_minor' => 25000, 'actual_currency' => 'SEK', 'note' => 'Halva månaden'])
        // A note stays on a line that is updated.
        ->and(syncedLine('2026-12', 'Simhall')->only($columns))->toBe(['name' => 'Simhall', 'payment_comment' => 'Årskort', 'planned_minor' => 4000, 'currency' => 'EUR', 'actual_minor' => null, 'actual_currency' => null, 'note' => 'Fråga om rabatt']);
});

it('adds and removes lines when the schedule moves', function (): void {
    $insurance = PersonalHome::payment($this->sam, 'Försäkring', 240000, '2026-10', PaymentInterval::Year);
    expect([plannedIn('2026-10'), plannedIn('2026-11'), plannedIn('2026-12')])->toBe([['Försäkring' => 240000], [], []]);

    // Every quarter from November: the next one is in February.
    $this->payments->setPrice($insurance, newPrice('2026-11', 65000, PaymentInterval::Quarter));
    expect([plannedIn('2026-10'), plannedIn('2026-11'), plannedIn('2026-12')])->toBe([['Försäkring' => 240000], ['Försäkring' => 65000], []]);

    $later = $insurance->prices()->where('valid_from', '2026-11-01')->sole();
    $this->payments->setPrice($insurance, newPrice('2026-12', 30000));
    expect(plannedIn('2026-12'))->toBe(['Försäkring' => 30000]);

    // Without the quarterly price November has nothing due.
    $this->payments->removePrice($later);
    expect([plannedIn('2026-11'), plannedIn('2026-12')])->toBe([[], ['Försäkring' => 30000]]);

    // A last month takes the lines after it, and brings them back when it goes.
    $this->payments->update($insurance, 'Försäkring', null, false, PersonalHome::month('2026-10'));
    expect([plannedIn('2026-10'), plannedIn('2026-12')])->toBe([['Försäkring' => 240000], []]);
    $this->payments->update($insurance, 'Försäkring', null, false, null);
    expect(plannedIn('2026-12'))->toBe(['Försäkring' => 30000]);
});

it('keeps a line that is no longer due when something was typed on it', function (): void {
    $gym = PersonalHome::payment($this->sam, 'Gym', 30000);
    $this->editor->setLine(syncedLine('2026-11', 'Gym'), Money::of(25000, 'SEK'), null);
    $this->editor->setLine(syncedLine('2026-12', 'Gym'), null, 'Uppsagt');

    $this->payments->update($gym, 'Gym', null, false, PersonalHome::month('2026-10'));
    expect([plannedIn('2026-10'), plannedIn('2026-11'), plannedIn('2026-12')])->toBe([['Gym' => 30000], ['Gym' => 30000], ['Gym' => 30000]]);

    // With nothing typed any more the lines go.
    $this->editor->setLine(syncedLine('2026-11', 'Gym'), null, null);
    $this->editor->setLine(syncedLine('2026-12', 'Gym'), null, null);

    expect([plannedIn('2026-10'), plannedIn('2026-11'), plannedIn('2026-12')])->toBe([['Gym' => 30000], [], []]);
});

it('leaves the lines of other payments, other people and closed months alone', function (): void {
    $gym = PersonalHome::payment($this->sam, 'Gym', 30000);
    PersonalHome::payment($this->sam, 'Mobil', 29900);
    $kim = $this->home->kim;
    PersonalHome::payment($kim, 'Gym', 10000);
    $kims = $this->editor->open($kim, PersonalHome::month('2026-12'));
    $this->editor->close(PersonalMonth::query()->whereBelongsTo($this->sam)->where('month', '2026-10-01')->sole(), true);

    $this->payments->setPrice($gym, newPrice('2026-01', 35000));

    $planned = fn (string $month): array => PersonalMonth::query()->whereBelongsTo($this->sam)->where('month', $month.'-01')->sole()->lines()->pluck('planned_minor', 'name')->all();
    expect($planned('2026-10'))->toBe(['Gym' => 30000, 'Mobil' => 29900])
        ->and($planned('2026-11'))->toBe(['Gym' => 35000, 'Mobil' => 29900])
        ->and($kims->lines()->pluck('planned_minor', 'name')->all())->toBe(['Gym' => 10000]);
});

it('deletes a mistaken payment with its untouched lines', function (): void {
    $gym = PersonalHome::payment($this->sam, 'Gym', 30000);
    PersonalHome::payment($this->sam, 'Mobil', 29900);

    $this->payments->delete($gym);

    expect(PersonalPayment::query()->pluck('name')->all())->toBe(['Mobil'])
        ->and(PersonalMonthLine::query()->pluck('name')->unique()->all())->toBe(['Mobil'])
        ->and(PersonalMonthLine::query()->count())->toBe(3);
});

it('refuses to delete one that was used', function (Closure $use): void {
    $gym = PersonalHome::payment($this->sam, 'Gym', 30000);
    $use($this->editor);

    expect(fn () => $this->payments->delete($gym))->toThrow(PersonalChangeRefused::class, 'The payment has been used in a month. Give it a last month instead.')
        ->and($gym->fresh())->not->toBeNull()
        ->and(PersonalMonthLine::query()->count())->toBe(3);
})->with([
    'in a closed month' => [fn (PersonalMonthEditor $editor) => $editor->close(PersonalMonth::query()->where('month', '2026-10-01')->sole(), true)],
    'with an actual amount' => [fn (PersonalMonthEditor $editor) => $editor->setLine(syncedLine('2026-11', 'Gym'), Money::of(0, 'SEK'), null)],
    'with a note' => [fn (PersonalMonthEditor $editor) => $editor->setLine(syncedLine('2026-11', 'Gym'), null, 'Pausat')],
]);
