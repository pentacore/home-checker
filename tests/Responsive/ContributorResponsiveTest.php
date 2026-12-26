<?php

declare(strict_types=1);

use App\Costs\ContributionKind;
use App\Costs\MonthCloser;
use App\Costs\MonthOpener;
use App\Households\Household;
use App\Households\MemberIncome;
use App\Ledger\EntryKind;
use App\Ledger\EntryRecorder;
use App\Ledger\Party;
use App\Ledger\PartyType;
use App\Ledger\SplitMode;
use App\Models\User;
use App\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Date;
use Tests\Support\PersonalHome;

/*
 * The pages of a contributor on a phone and on a wide screen: what they say in Swedish, that they fit, and that no link
 * on any page they can open leads to a refusal.
 */

const CONTRIBUTOR_FITS = 'document.documentElement.scrollWidth <= window.innerWidth';

beforeEach(function (): void {
    $this->travelTo('2027-01-17 10:00:00');

    $this->household = Household::factory()->create(['transfer_rounding_minor' => 100]);
    $this->sam = User::factory()->inHousehold($this->household)->create(['name' => 'Sam', 'locale' => 'sv']);
    $this->alex = User::factory()->inHousehold($this->household)->create(['name' => 'Alex', 'locale' => 'sv']);
    $this->kim = User::factory()->inHousehold($this->household)->contributor()->create(['name' => 'Kim', 'locale' => 'sv']);
    $this->kim->contributions()->sole()->update(['kind' => ContributionKind::Fixed, 'amount_minor' => 150000]);
    $this->household->update(['payer_id' => $this->sam->id]);

    foreach ([$this->sam, $this->alex] as $member) {
        MemberIncome::factory()->for($member)->create(['amount' => Money::of(3000000, 'SEK'), 'valid_from' => '2026-08-01']);
    }

    $this->actingAs($this->kim)->withSession(['auth.password_confirmed_at' => Date::now()->getTimestamp()]);
});

/**
 * November received and closed, December opened and not received.
 */
function contributorMonths(mixed $test): void
{
    foreach (['2026-11', '2026-12'] as $month) {
        $opened = resolve(MonthOpener::class)->open($test->household, CarbonImmutable::parse($month.'-01'));

        if ($month === '2026-11') {
            $opened->participants()->where('user_id', $test->kim->id)->sole()->update(['received_at' => '2026-11-28 09:00:00']);
            resolve(MonthCloser::class)->close($opened->refresh(), $test->sam);
        }
    }
}

function contributorLedger(mixed $test): void
{
    $party = fn (User $user): Party => Party::of(PartyType::Member, $user->id);
    $record = fn (User $payer, EntryKind $kind, string $description, string $day, array $parts) => resolve(EntryRecorder::class)->record($test->household, $test->sam, [
        'kind' => $kind,
        'occurred_on' => $day,
        'description' => $description,
        'payer' => $party($payer),
        'total_minor' => array_sum(array_column($parts, 1)),
        'currency' => 'SEK',
        'split' => SplitMode::Amounts,
        'parts' => array_map(fn (array $part): array => ['party' => $party($part[0]), 'amount_minor' => $part[1]], $parts),
    ]);

    $record($test->sam, EntryKind::Expense, 'Vinterskor och en jacka med en beskrivning som är för lång för en enda rad på en telefon', '2027-01-10', [[$test->kim, 89900], [$test->alex, 45000]]);
    $record($test->kim, EntryKind::Expense, 'Pizza', '2027-01-08', [[$test->kim, 12000], [$test->alex, 24000]]);
    $record($test->kim, EntryKind::Payment, 'Avbetalning', '2027-01-12', [[$test->sam, 20000]]);
}

/** The text of an element with ordinary spaces, or of the whole page. */
function shownText(mixed $page, string $selector = 'main'): string
{
    return (string) $page->script('document.querySelector('.json_encode($selector, JSON_THROW_ON_ERROR).').innerText.replace(/\s+/g, " ").trim()');
}

it('shows the month, the amount, the recipient and the status', function (int $width): void {
    contributorMonths($this);

    $page = visit('/dashboard')->resize($width, 812)->assertNoSmoke();
    $page->script(pageRenderedScript());

    expect($page->script("document.querySelector('h1').innerText.toLowerCase()"))->toBe('januari 2027')
        ->and(shownText($page, '[data-testid="own-transfer"]'))->toBe('Du betalar 1 500,00 kr Till Sam Status Inte mottagen')
        ->and(shownText($page, '[data-month="2026-12"]'))->toContain('1 500,00 kr')->toContain('Inte mottagen')
        ->and(shownText($page, '[data-month="2026-11"]'))->toContain('Mottagen')->toContain('28')
        ->and(shownText($page))->toContain('Tidigare månader')
        ->and($page->script(CONTRIBUTOR_FITS))->toBeTrue();
})->with([375, 1280]);

it('says that the month is not ready, and nothing about why', function (): void {
    $this->kim->contributions()->sole()->update(['kind' => ContributionKind::Share, 'amount_minor' => null]);

    $page = visit('/dashboard')->on()->mobile()->assertNoSmoke();
    $page->script(pageRenderedScript());

    // Kim has no income, so a share cannot be worked out.
    expect(shownText($page, '[data-testid="own-transfer"]'))->toBe('Du betalar Månaden är inte klar än. Till Sam')
        ->and(shownText($page))->not->toContain('inkomst');
});

it('says so when there is nothing to pay', function (): void {
    $this->kim->contributions()->sole()->update(['kind' => ContributionKind::None, 'amount_minor' => null]);

    $page = visit('/dashboard')->on()->mobile()->assertNoSmoke();
    $page->script(pageRenderedScript());

    expect(shownText($page, '[data-testid="no-contribution"]'))->toBe('Du bidrar inte till någon månad just nu.')
        ->and(shownText($page))->not->toContain('Tidigare månader')
        ->and($page->script(CONTRIBUTOR_FITS))->toBeTrue();
});

it('shows the balances and the own part of each entry, with nothing to change', function (int $width): void {
    contributorLedger($this);

    $page = visit('/ledger')->resize($width, 812)->assertNoSmoke();
    $page->script(pageRenderedScript());

    expect($page->script("[...document.querySelectorAll('[data-testid=\"own-balance\"]')].map((row) => row.innerText.replace(/\\s+/g, ' ').trim())"))
        ->toBe(['Du är skyldig Sam 699,00 kr', 'Alex är skyldig dig 240,00 kr'])
        ->and(shownText($page, '[data-entry^="Vinterskor"]'))->toContain('Betalat av Sam')->toContain('Din del 899,00 kr')->not->toContain('Du betalade')
        ->and(shownText($page, '[data-entry="Pizza"]'))->toContain('Betalat av dig')->toContain('Din del 120,00 kr')->toContain('Du betalade 360,00 kr')
        ->and(shownText($page, '[data-entry="Avbetalning"]'))->toContain('Du betalade 200,00 kr')->not->toContain('Du fick')
        ->and($page->script("document.querySelectorAll('main button:not([data-sidebar])').length"))->toBe(0)
        ->and($page->script(CONTRIBUTOR_FITS))->toBeTrue();
})->with([375, 1280]);

it('shows a contributor their own pages after home and the ledger', function (): void {
    $page = visit('/dashboard')->on()->mobile()->assertNoSmoke();
    $page->script(pageRenderedScript());
    $page->click('[data-sidebar="trigger"]');
    $page->script(waitUntilScript("document.querySelector('[data-mobile=\"true\"] a')"));

    expect($page->script("[...document.querySelectorAll('[data-sidebar=\"content\"] a')].map((link) => link.innerText.trim())"))
        ->toBe(['Hem', 'Skuldboken', 'Min månad', 'Mina utgifter', 'Mina betalningar', 'Mina skulder', 'Inställningar'])
        ->and($page->script("[...document.querySelectorAll('[data-sidebar=\"group-label\"]')].map((label) => label.innerText.trim())"))->toBe(['Personligt']);
});

it('has no link that leads to a refusal on any page a contributor can open', function (string $path): void {
    if ($path === '/dashboard') {
        contributorMonths($this);
    }

    if (str_starts_with($path, '/personal/')) {
        $debt = PersonalHome::debt($this->kim);
        $path = str_replace('{debt}', $debt->id, $path);
    }

    $page = visit($path)->on()->desktop()->assertNoSmoke();
    $page->script(pageRenderedScript());
    // The user menu has links of its own.
    $page->click('[data-test="sidebar-menu-button"]');
    $page->script(waitUntilScript("document.querySelector('[role=\"menu\"] a')"));

    $answers = $page->script(<<<'JS'
        (async () => {
            const paths = [...new Set([...document.querySelectorAll('a[href]')]
                .map((link) => new URL(link.href))
                .filter((url) => url.origin === window.location.origin)
                .map((url) => url.pathname + url.search))];

            return Promise.all(paths.map(async (path) => `${path}: ${(await fetch(path)).status}`));
        })()
        JS);

    expect(count($answers))->toBeGreaterThanOrEqual(3)
        ->and(array_values(array_filter($answers, fn (string $answer): bool => ! str_ends_with($answer, ': 200'))))->toBe([]);
})->with(['/dashboard', '/ledger', '/personal/months', '/personal/payments', '/personal/debts', '/personal/debts/{debt}', '/personal/shared', '/settings/profile', '/settings/security', '/settings/appearance', '/settings/api-tokens']);

it('promises a contributor nothing on the token page that only managers may do', function (): void {
    $page = visit('/settings/api-tokens')->on()->mobile()->assertNoSmoke();
    $page->script(pageRenderedScript());

    expect(shownText($page))->toContain('Se din profil, vad du betalar')->not->toContain('inkomst')->not->toContain('vem som betalar')
        ->and($page->script(CONTRIBUTOR_FITS))->toBeTrue();
});
