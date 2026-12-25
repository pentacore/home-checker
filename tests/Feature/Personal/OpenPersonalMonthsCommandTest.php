<?php

declare(strict_types=1);

use App\Personal\PersonalMonth;
use App\Personal\PersonalMonthEditor;
use App\Personal\PersonalMonthLine;
use Illuminate\Console\Scheduling\Event as ScheduledEvent;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Log;
use Tests\Support\PersonalHome;

beforeEach(function (): void {
    $this->home = PersonalHome::make();
    $this->editor = resolve(PersonalMonthEditor::class);

    // Sam and Kim started in November, Robin never did.
    $this->travelTo('2026-11-17 10:00:00');
    foreach ([$this->home->sam, $this->home->kim] as $member) {
        PersonalHome::payment($member, 'Hemlig gym', 7654321);
        $this->editor->open($member, PersonalHome::month('2026-11'));
    }
    PersonalHome::payment($this->home->robin, 'Hemlig gym', 7654321);
    $this->travelTo('2026-12-01 02:35:00');
});

/**
 * Who has December open, by user id.
 *
 * @return list<int>
 */
function openedDecember(): array
{
    return array_values(PersonalMonth::query()->where('month', '2026-12-01')->orderBy('user_id')->pluck('user_id')->all());
}

it('opens for those who have started and nobody else', function (): void {
    $this->artisan('homechecker:open-personal-months')->doesntExpectOutputToContain('Hemlig')->assertSuccessful();
    expect(openedDecember())->toBe([$this->home->sam->id, $this->home->kim->id])
        ->and(PersonalMonthLine::query()->count())->toBe(4);

    // Once more changes nothing.
    $this->artisan('homechecker:open-personal-months')->assertSuccessful();
    expect(PersonalMonth::query()->count())->toBe(4)
        ->and(PersonalMonthLine::query()->count())->toBe(4);
});

it('skips a deactivated member', function (): void {
    $this->home->kim->forceFill(['deactivated_at' => now()])->save();

    $this->artisan('homechecker:open-personal-months')->assertSuccessful();

    expect(openedDecember())->toBe([$this->home->sam->id]);
});

it('goes on after one failure and logs no personal text', function (): void {
    Log::spy();
    $sam = $this->home->sam->id;
    PersonalMonth::creating(function (PersonalMonth $month) use ($sam): void {
        throw_if($month->user_id === $sam, RuntimeException::class, 'Failing row contains (Hemlig gym, 7654321).');
    });

    $this->artisan('homechecker:open-personal-months')
        ->expectsOutputToContain('user '.$sam)
        ->doesntExpectOutputToContain('Hemlig')
        ->assertFailed();

    expect(openedDecember())->toBe([$this->home->kim->id]);

    Log::shouldHaveReceived('error')->once()->withArgs(function (string $message, array $context): bool {
        $logged = $message.json_encode($context, JSON_THROW_ON_ERROR);

        return $context['user_id'] === $this->home->sam->id
            && $context['exception'] === RuntimeException::class
            && ! str_contains($logged, 'Hemlig')
            && ! str_contains($logged, '7654321');
    });
});

it('is scheduled daily after the household months', function (): void {
    $events = collect(resolve(Schedule::class)->events())
        ->filter(fn (ScheduledEvent $event): bool => str_contains($event->command ?? '', 'homechecker:open-personal-months'));

    expect($events)->toHaveCount(1)
        ->and($events->first()->expression)->toBe('35 2 * * *')
        ->and($events->first()->onOneServer)->toBeTrue();
});
